<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Events\AccountConnected;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonApi;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAppRegistration;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuth;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Support\Pkce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( [
		'mastodon.example' => [ '203.0.114.10' ],
		'internal.example' => [ '10.0.0.5' ],
	] ) );

	Http::preventStrayRequests();

	$this->auth         = fn (): MastodonAuth => app( MastodonAuth::class );
	$this->registration = new MastodonAppRegistration( 'https://mastodon.example', 'client-id', 'client-secret', [ 'https://host.example/callback' ] );

	$this->instance = [
		'domain'        => 'mastodon.example',
		'configuration' => [
			'statuses'          => [ 'max_characters' => 1000, 'characters_reserved_per_url' => 23, 'max_media_attachments' => 4 ],
			'media_attachments' => [
				'image_size_limit'     => 10485760,
				'image_matrix_limit'   => 16777216,
				'supported_mime_types' => [ 'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'audio/mpeg' ],
				'description_limit'    => 10000,
			],
		],
	];

	$this->connectFakes = fn ( array $instance = [] ): array => [
		'mastodon.example/oauth/token'                        => Http::response( [ 'access_token' => 'token-123', 'token_type' => 'Bearer', 'scope' => 'read:accounts write:statuses', 'created_at' => 1765792800 ] ),
		'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'username' => 'jacob', 'acct' => 'jacob', 'display_name' => '', 'avatar' => 'https://files.example/a.png', 'url' => 'https://mastodon.example/@jacob' ] ),
		'mastodon.example/api/v2/instance'                    => Http::response( $instance ?: $this->instance ),
	];
} );

describe( 'normalizeInstanceUrl', function (): void {
	it( 'normalizes what an admin types to an https origin', function ( string $input ): void {
		expect( ( $this->auth )()->normalizeInstanceUrl( $input ) )->toBe( 'https://mastodon.example' );
	} )->with( [
		'bare host'       => 'mastodon.example',
		'uppercase'       => '  Mastodon.Example  ',
		'with a path'     => 'https://mastodon.example/@jacob',
		'trailing dot'    => 'https://mastodon.example./',
		'with a fragment' => 'https://mastodon.example/#about',
	] );

	it( 'keeps a non-default port', function (): void {
		expect( ( $this->auth )()->normalizeInstanceUrl( 'https://mastodon.example:8443' ) )->toBe( 'https://mastodon.example:8443' );
	} );

	it( 'refuses unusable instances with a non-retryable rejection', function ( string $input, string $reason ): void {
		try {
			( $this->auth )()->normalizeInstanceUrl( $input );
		} catch ( RejectedException $exception ) {
			expect( $exception->retryable )->toBeFalse()
				->and( $exception->network )->toBe( Network::MASTODON )
				->and( $exception->context['reason'] )->toBe( $reason );

			return;
		}

		throw new RuntimeException( 'Expected a RejectedException.' );
	} )->with( [
		'plain http'      => [ 'http://mastodon.example', UnsafeRequestException::INVALID_URL ],
		'private address' => [ 'internal.example', UnsafeRequestException::PRIVATE_ADDRESS ],
		'unknown host'    => [ 'nowhere.example', UnsafeRequestException::UNRESOLVABLE_HOST ],
		'empty'           => [ '', UnsafeRequestException::INVALID_URL ],
	] );
} );

describe( 'registerApp', function (): void {
	it( 'registers an app and returns credentials the host can store', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/apps' => Http::response( [ 'client_id' => 'abc', 'client_secret' => 'xyz', 'client_secret_expires_at' => 0 ] ) ] );

		$app = ( $this->auth )()->registerApp( 'mastodon.example', 'My Site', [ 'https://host.example/callback', 'https://host.example/other' ], 'https://host.example' );

		expect( $app->instanceUrl )->toBe( 'https://mastodon.example' )
			->and( $app->clientId )->toBe( 'abc' )
			->and( $app->clientSecret )->toBe( 'xyz' )
			->and( $app->redirectUris )->toBe( [ 'https://host.example/callback', 'https://host.example/other' ] )
			->and( $app->scopes )->toBe( MastodonAuth::DEFAULT_SCOPES )
			->and( MastodonAppRegistration::fromArray( $app->toArray() ) )->toEqual( $app );

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
			&& [
				'client_name'   => 'My Site',
				'redirect_uris' => "https://host.example/callback\nhttps://host.example/other",
				'scopes'        => 'read:accounts read:statuses write:statuses write:media',
				'website'       => 'https://host.example',
			] === $request->data()
			&& ! $request->hasHeader( 'Authorization' ) );
	} );

	it( 'refuses a registration without credentials', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/apps' => Http::response( [ 'client_id' => 'abc' ] ) ] );

		expect( fn () => ( $this->auth )()->registerApp( 'mastodon.example', 'My Site', [ 'https://host.example/callback' ] ) )
			->toThrow( RejectedException::class );
	} );

	it( 'needs a redirect URI', function (): void {
		Http::fake();

		expect( fn () => ( $this->auth )()->registerApp( 'mastodon.example', 'My Site', [ ' ' ] ) )->toThrow( InvalidArgumentException::class );

		Http::assertNothingSent();
	} );

	it( 'refuses to rebuild a stored registration with missing fields', function (): void {
		expect( fn () => MastodonAppRegistration::fromArray( [ 'instance_url' => 'https://mastodon.example', 'client_id' => 'abc' ] ) )
			->toThrow( InvalidArgumentException::class );
	} );
} );

describe( 'authorizeUrl', function (): void {
	it( 'builds the authorization URL', function (): void {
		$url = ( $this->auth )()->authorizeUrl( $this->registration, 'https://host.example/callback', 'state-1' );

		expect( strtok( $url, '?' ) )->toBe( 'https://mastodon.example/oauth/authorize' );

		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		expect( $query )->toBe( [
			'response_type' => 'code',
			'client_id'     => 'client-id',
			'redirect_uri'  => 'https://host.example/callback',
			'scope'         => 'read:accounts read:statuses write:statuses write:media',
			'state'         => 'state-1',
		] );
	} );

	it( 'adds a PKCE challenge', function (): void {
		$pkce = Pkce::generate();
		$url  = ( $this->auth )()->authorizeUrl( $this->registration, 'https://host.example/callback', 'state-1', $pkce['challenge'] );

		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		expect( $query['code_challenge'] )->toBe( $pkce['challenge'] )
			->and( $query['code_challenge_method'] )->toBe( 'S256' );
	} );

	it( 'refuses any redirect URI when the registration lists none', function (): void {
		$registration = ( $this->auth )()->registrationFor( new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token' ) );

		expect( fn () => ( $this->auth )()->authorizeUrl( $registration, 'https://host.example/callback', 'state-1' ) )
			->toThrow( InvalidArgumentException::class );
	} );

	it( 'refuses a registration whose instance URL is not an http or https origin', function ( string $url ): void {
		expect( fn () => new MastodonAppRegistration( $url, 'client-id', 'client-secret', [ 'https://host.example/callback' ] ) )
			->toThrow( InvalidArgumentException::class )
			->and( fn () => MastodonAppRegistration::fromArray( [ 'instance_url' => $url, 'client_id' => 'a', 'client_secret' => 'b' ] ) )
			->toThrow( InvalidArgumentException::class );
	} )->with( [
		'javascript' => 'javascript:alert(1)//',
		'with path'  => 'https://mastodon.example/evil',
		'user info'  => 'https://user@mastodon.example',
		'no scheme'  => 'mastodon.example',
	] );

	it( 'refuses a redirect URI the app did not register', function (): void {
		expect( fn () => ( $this->auth )()->authorizeUrl( $this->registration, 'https://evil.example/callback', 'state-1' ) )
			->toThrow( InvalidArgumentException::class );
	} );
} );

describe( 'exchangeCode', function (): void {
	it( 'exchanges the code and returns the account with its instance limits', function (): void {
		Http::fake( ( $this->connectFakes )() );

		$connection = ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback', 'verifier-1' );

		expect( $connection->network )->toBe( Network::MASTODON )
			->and( $connection->externalId )->toBe( '109@mastodon.example' )
			->and( $connection->handle )->toBe( '@jacob@mastodon.example' )
			->and( $connection->displayName )->toBe( 'jacob' )
			->and( $connection->instanceUrl )->toBe( 'https://mastodon.example' )
			->and( $connection->metadata['instance_limits'] )->toBe( [
				'max_characters'              => 1000,
				'characters_reserved_per_url' => 23,
				'max_media_attachments'       => 4,
				'image_size_limit'            => 10485760,
				'image_matrix_limit'          => 16777216,
				'supported_mime_types'        => [ 'image/jpeg', 'image/png', 'image/webp' ],
				'description_limit'           => 10000,
			] )
			->and( $connection->auth )->toEqual( new MastodonAuthPayload(
				'https://mastodon.example',
				'109',
				'client-id',
				'client-secret',
				'token-123',
				'Bearer',
				'read:accounts write:statuses',
				1765792800,
			) );

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/oauth/token' ) && [
			'grant_type'    => 'authorization_code',
			'code'          => 'code-1',
			'client_id'     => 'client-id',
			'client_secret' => 'client-secret',
			'redirect_uri'  => 'https://host.example/callback',
			'code_verifier' => 'verifier-1',
		] === $request->data() );
		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/verify_credentials' ) && 'Bearer token-123' === $request->header( 'Authorization' )[0] );
	} );

	it( 'leaves out the PKCE verifier when none was used', function (): void {
		Http::fake( ( $this->connectFakes )() );

		( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' );

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/oauth/token' ) && ! array_key_exists( 'code_verifier', $request->data() ) );
	} );

	it( 'gives a connection the host can store with SocialAccount::connect()', function (): void {
		Event::fake( [ AccountConnected::class ] );
		Http::fake( ( $this->connectFakes )() );

		$account = SocialAccount::connect( ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' ) );
		$fresh   = $account->fresh();

		expect( $fresh->network )->toBe( Network::MASTODON )
			->and( $fresh->external_id )->toBe( '109@mastodon.example' )
			->and( $fresh->instance_url )->toBe( 'https://mastodon.example' )
			->and( $fresh->auth )->toBeInstanceOf( MastodonAuthPayload::class )
			->and( app( NetworkRegistry::class )->driver( Network::MASTODON )->capabilities( $fresh )->text->maxLength )->toBe( 1000 )
			->and( app( NetworkRegistry::class )->driver( Network::MASTODON )->capabilities( $fresh )->media->altText->maxLength )->toBe( 10000 );

		Event::assertDispatched( AccountConnected::class );
	} );

	it( 'falls back to the v1 instance API on servers before 4.0 and assumes the old alt-text limit', function (): void {
		Http::fake( [
			...( $this->connectFakes )(),
			'mastodon.example/api/v2/instance' => Http::response( [ 'error' => 'Not found' ], 404 ),
			'mastodon.example/api/v1/instance' => Http::response( [ 'configuration' => [
				'statuses'          => [ 'max_characters' => 500 ],
				'media_attachments' => [ 'supported_mime_types' => [ 'image/jpeg', 'image/heic', 'video/mp4' ] ],
			] ] ),
		] );

		$connection = ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' );
		$limits     = $connection->metadata['instance_limits'];

		expect( $limits )->toBe( [ 'max_characters' => 500, 'supported_mime_types' => [ 'image/jpeg', 'image/heic' ] ] )
			->and( MastodonCapabilities::make( $limits )->media->altText->maxLength )->toBe( 1500 );
	} );

	it( 'builds the handle from the instance domain on split-domain instances', function (): void {
		$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'social.example.com' => [ '203.0.114.11' ] ] ) );

		Http::fake( [
			'social.example.com/oauth/token'                        => Http::response( [ 'access_token' => 'token-123' ] ),
			'social.example.com/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'username' => 'jacob' ] ),
			'social.example.com/api/v2/instance'                    => Http::response( [ 'domain' => 'example.com' ] ),
		] );

		$registration = new MastodonAppRegistration( 'https://social.example.com', 'client-id', 'client-secret', [ 'https://host.example/callback' ] );
		$connection   = ( $this->auth )()->exchangeCode( $registration, 'code-1', 'https://host.example/callback' );

		expect( $connection->handle )->toBe( '@jacob@example.com' )
			->and( $connection->externalId )->toBe( '109@social.example.com' );
	} );

	it( 'keeps the API host in the handle when the instance names a domain it is not part of', function (): void {
		Http::fake( ( $this->connectFakes )( [ ...$this->instance, 'domain' => 'mastodon.social' ] ) );

		$connection = ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' );

		expect( $connection->handle )->toBe( '@jacob@mastodon.example' );
	} );

	it( 'reads the account domain from the v2 domain or the v1 uri', function ( array $instance, string $url, string $expected ): void {
		expect( MastodonApi::accountDomain( $instance, $url ) )->toBe( $expected );
	} )->with( [
		'v2 domain'           => [ [ 'domain' => 'Example.com' ], 'https://social.example.com', 'example.com' ],
		'v1 uri'              => [ [ 'uri' => 'example.com' ], 'https://social.example.com', 'example.com' ],
		'v1 uri with scheme'  => [ [ 'uri' => 'https://example.com/' ], 'https://social.example.com', 'example.com' ],
		'same host'           => [ [ 'domain' => 'mastodon.example' ], 'https://mastodon.example', 'mastodon.example' ],
		'unrelated domain'    => [ [ 'domain' => 'mastodon.social' ], 'https://social.example.com', 'social.example.com' ],
		'lookalike suffix'    => [ [ 'domain' => 'ample.com' ], 'https://social.example.com', 'social.example.com' ],
		'not a hostname'      => [ [ 'domain' => 'exa mple.com' ], 'https://social.example.com', 'social.example.com' ],
		'missing'             => [ [], 'https://social.example.com', 'social.example.com' ],
	] );

	it( 'never assumes HEIC, HEIF or AVIF when the instance does not list them', function (): void {
		$limits = MastodonApi::extractLimits( [ 'configuration' => [ 'media_attachments' => [ 'supported_mime_types' => [ 'image/jpeg', 'image/png' ] ] ] ] );

		expect( MastodonCapabilities::make( $limits )->media->images->mimeTypes )->not->toContain( 'image/heic', 'image/heif', 'image/avif' );
	} );

	it( 'drops malformed limits so the stock values apply', function (): void {
		expect( MastodonApi::extractLimits( [ 'configuration' => [
			'statuses'          => [ 'max_characters' => '1000', 'max_media_attachments' => 0 ],
			'media_attachments' => [ 'supported_mime_types' => 'image/png', 'description_limit' => -1 ] ],
		] ) )->toBe( [] );
	} );

	it( 'maps a refused code to an authentication failure', function (): void {
		Http::fake( [ 'mastodon.example/oauth/token' => Http::response( [ 'error' => 'invalid_grant', 'error_description' => 'The provided authorization grant is invalid.' ], 401 ) ] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->registration, 'bad', 'https://host.example/callback' ) )
			->toThrow( AuthenticationException::class, 'invalid_grant The provided authorization grant is invalid.' );
	} );

	it( 'refuses a token response without an access token', function (): void {
		Http::fake( [ 'mastodon.example/oauth/token' => Http::response( [ 'token_type' => 'Bearer' ] ) ] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' ) )
			->toThrow( AuthenticationException::class );
	} );

	it( 'revokes the new token when reading the account fails', function (): void {
		Http::fake( [
			...( $this->connectFakes )(),
			'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'error' => 'Unavailable' ], 503 ),
			'mastodon.example/oauth/revoke'                       => Http::response( [] ),
		] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' ) )
			->toThrow( RejectedException::class );

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/oauth/revoke' ) && 'token-123' === $request->data()['token'] );
	} );

	it( 'still reports the original failure when the cleanup revoke fails too', function (): void {
		Http::fake( [
			...( $this->connectFakes )(),
			'mastodon.example/api/v2/instance' => Http::response( [ 'error' => 'Forbidden' ], 403 ),
			'mastodon.example/oauth/revoke'    => Http::response( [], 500 ),
		] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' ) )
			->toThrow( RejectedException::class, 'Forbidden' );
	} );

	it( 'refuses an account without an id', function (): void {
		Http::fake( [
			...( $this->connectFakes )(),
			'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'username' => 'jacob' ] ),
			'mastodon.example/oauth/revoke'                       => Http::response( [] ),
		] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->registration, 'code-1', 'https://host.example/callback' ) )
			->toThrow( RejectedException::class );
	} );
} );

describe( 'revoke', function (): void {
	it( 'revokes a token with the app\'s credentials', function (): void {
		Http::fake( [ 'mastodon.example/oauth/revoke' => Http::response( [] ) ] );

		( $this->auth )()->revoke( $this->registration, 'token-123' );

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
			&& [ 'client_id' => 'client-id', 'client_secret' => 'client-secret', 'token' => 'token-123' ] === $request->data() );
	} );

	it( 'revokes with the app credentials copied into a stored payload', function (): void {
		Http::fake( [ 'mastodon.example/oauth/revoke' => Http::response( [] ) ] );

		$payload = new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token-123' );

		( $this->auth )()->revoke( ( $this->auth )()->registrationFor( $payload ), $payload->accessToken );

		Http::assertSent( fn ( Request $request ): bool => [ 'client_id' => 'client-id', 'client_secret' => 'client-secret', 'token' => 'token-123' ] === $request->data() );
	} );

	it( 'reports a refused revoke', function (): void {
		Http::fake( [ 'mastodon.example/oauth/revoke' => Http::response( [ 'error' => 'unauthorized_client' ], 403 ) ] );

		expect( fn () => ( $this->auth )()->revoke( $this->registration, 'token-123' ) )->toThrow( RejectedException::class, 'unauthorized_client' );
	} );
} );
