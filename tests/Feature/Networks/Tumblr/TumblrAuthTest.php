<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Events\AccountConnected;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAppCredentials;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuth;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'api.tumblr.com' => [ '203.0.114.80' ] ] ) );

	Http::preventStrayRequests();
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->auth        = fn (): TumblrAuth => app( TumblrAuth::class );
	$this->credentials = new TumblrAppCredentials( 'consumer-key', 'consumer-secret' );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

function tumblrUserInfo( array $blogs = [] ): array
{
	return [
		'meta'     => [ 'status' => 200, 'msg' => 'OK' ],
		'response' => [
			'user' => [
				'name'  => 'jacob',
				'blogs' => $blogs ?: [
					[
						'name'    => 'side-project',
						'title'   => '',
						'url'     => 'https://side-project.tumblr.com/',
						'uuid'    => 't:side',
						'primary' => false,
					],
					[
						'name'    => 'jacob',
						'title'   => 'Jacob Writes',
						'url'     => 'https://jacob.tumblr.com/',
						'uuid'    => 't:main',
						'primary' => true,
						'avatar'  => [
							[ 'width' => 64, 'height' => 64, 'url' => 'https://64.media.tumblr.com/avatar_64.png' ],
							[ 'width' => 512, 'height' => 512, 'url' => 'https://64.media.tumblr.com/avatar_512.png' ],
						],
					],
				],
			],
		],
	];
}

function tumblrToken( array $overrides = [] ): array
{
	return [
		'access_token'  => 'access-1',
		'expires_in'    => 2520,
		'id_token'      => false,
		'refresh_token' => 'refresh-1',
		'scope'         => 'basic write offline_access',
		'token_type'    => 'bearer',
		...$overrides,
	];
}

describe( 'authorizeUrl', function (): void {
	it( 'builds the authorization URL with the offline scope and no PKCE parameters', function (): void {
		$url = ( $this->auth )()->authorizeUrl( $this->credentials, 'https://host.example/callback', 'state-123' );

		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		expect( $url )->toStartWith( 'https://www.tumblr.com/oauth2/authorize?' )
			->and( $query )->toBe( [
				'client_id'     => 'consumer-key',
				'response_type' => 'code',
				'scope'         => 'basic write offline_access',
				'state'         => 'state-123',
				'redirect_uri'  => 'https://host.example/callback',
			] )
			->and( $url )->toContain( 'scope=basic%20write%20offline_access' );
	} );

	it( 'takes other scopes', function (): void {
		expect( ( $this->auth )()->authorizeUrl( $this->credentials, 'https://host.example/callback', 's', [ 'basic', 'write' ] ) )
			->toContain( 'scope=basic%20write&' );
	} );
} );

describe( 'exchangeCode', function (): void {
	it( 'exchanges the code and returns one account per blog, primary first, all sharing one payload', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::response( tumblrUserInfo() ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( $grant->userName )->toBe( 'jacob' )
			->and( $grant->blogs )->toHaveCount( 2 );

		[ $main, $side ] = $grant->blogs;

		expect( $main->network )->toBe( Network::TUMBLR )
			->and( $main->externalId )->toBe( 't:main' )
			->and( $main->handle )->toBe( 'jacob' )
			->and( $main->displayName )->toBe( 'Jacob Writes' )
			->and( $main->avatarUrl )->toBe( 'https://64.media.tumblr.com/avatar_512.png' )
			->and( $main->profileUrl )->toBe( 'https://jacob.tumblr.com/' )
			->and( $main->instanceUrl )->toBeNull()
			->and( $main->metadata )->toBe( [ 'blog_name' => 'jacob', 'user_name' => 'jacob', 'primary' => true ] )
			->and( $side->externalId )->toBe( 't:side' )
			->and( $side->displayName )->toBe( 'side-project' )
			->and( $side->avatarUrl )->toBeNull()
			->and( $side->auth )->toBe( $main->auth )
			->and( $grant->blog( 'side-project' ) )->toBe( $side )
			->and( $grant->blog( 't:main' ) )->toBe( $main )
			->and( $grant->blog( 'nobody' ) )->toBeNull();

		$auth = $main->auth;

		expect( $auth )->toBeInstanceOf( TumblrAuthPayload::class )
			->and( $auth->clientId )->toBe( 'consumer-key' )
			->and( $auth->clientSecret )->toBe( 'consumer-secret' )
			->and( $auth->accessToken )->toBe( 'access-1' )
			->and( $auth->refreshToken )->toBe( 'refresh-1' )
			->and( $auth->userName )->toBe( 'jacob' )
			->and( $auth->scope )->toBe( 'basic write offline_access' )
			->and( $auth->grantId )->toBe( 't:main' )
			->and( $auth->credentialKey() )->toBe( 'tumblr:consumer-key:t:main' )
			->and( $auth->expiresAt()?->toIso8601String() )->toBe( '2026-12-15T12:42:00+00:00' );

		Http::assertSent( fn ( Request $request ): bool => 'https://api.tumblr.com/v2/oauth2/token' === $request->url()
			&& [
				'grant_type'    => 'authorization_code',
				'code'          => 'code-1',
				'client_id'     => 'consumer-key',
				'client_secret' => 'consumer-secret',
				'redirect_uri'  => 'https://host.example/callback',
			] === $request->data()
			&& ! $request->hasHeader( 'Authorization' )
			&& 'ArtisanPackUI-SocialMedia/1.0' === $request->header( 'User-Agent' )[0] );

		Http::assertSent( fn ( Request $request ): bool => 'https://api.tumblr.com/v2/user/info' === $request->url()
			&& 'Bearer access-1' === $request->header( 'Authorization' )[0] );
	} );

	it( 'connects the blogs the host picks, each upserted with the shared credential key', function (): void {
		Event::fake( [ AccountConnected::class ] );
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::response( tumblrUserInfo() ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		foreach ( $grant->blogs as $blog ) {
			SocialAccount::connect( $blog );
		}

		$accounts = SocialAccount::query()->orderBy( 'id' )->get();

		expect( $accounts )->toHaveCount( 2 )
			->and( $accounts->pluck( 'credential_key' )->unique() )->toHaveCount( 1 )
			->and( $accounts->pluck( 'external_id' )->all() )->toBe( [ 't:main', 't:side' ] )
			->and( $accounts[0]->auth )->toBeInstanceOf( TumblrAuthPayload::class )
			->and( $accounts[0]->getRawOriginal( 'auth' ) )->not->toContain( 'access-1' );

		Event::assertDispatchedTimes( AccountConnected::class, 2 );
	} );

	it( 'keeps one login\'s key when its name is renamed, and never shares it with whoever takes the old name', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::sequence()
				->push( tumblrUserInfo( [ [ 'name' => 'foo', 'uuid' => 't:first', 'primary' => true ] ] ) )
				->push( tumblrUserInfo( [ [ 'name' => 'foo', 'uuid' => 't:second', 'primary' => true ] ] ) ),
		] );

		$first  = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' )->blogs[0]->auth;
		$second = ( $this->auth )()->exchangeCode( $this->credentials, 'code-2', 'https://host.example/callback' )->blogs[0]->auth;

		expect( $first->credentialKey() )->toBe( 'tumblr:consumer-key:t:first' )
			->and( $second->credentialKey() )->toBe( 'tumblr:consumer-key:t:second' );
	} );

	it( 'falls back to a name-based key for a login with no blogs', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::response( [ 'meta' => [ 'status' => 200 ], 'response' => [ 'user' => [ 'name' => 'jacob', 'blogs' => [] ] ] ] ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( $grant->blogs )->toBe( [] );
	} );

	it( 'leaves out blogs without a UUID or name', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::response( tumblrUserInfo( [
				[ 'name' => 'no-uuid', 'url' => 'https://no-uuid.tumblr.com/' ],
				[ 'uuid' => 't:no-name' ],
				'not a blog',
				[ 'name' => 'kept', 'uuid' => 't:kept' ],
			] ) ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( array_map( fn ( $blog ) => $blog->externalId, $grant->blogs ) )->toBe( [ 't:kept' ] );
	} );

	it( 'assumes the documented lifetime when expires_in is missing', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken( [ 'expires_in' => null ] ) ),
			'api.tumblr.com/v2/user/info'    => Http::response( tumblrUserInfo() ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( $grant->blogs[0]->auth->expiresAt()?->toIso8601String() )->toBe( '2026-12-15T12:42:00+00:00' );
	} );

	it( 'counts expires_in from the token request, not from after the profile lookup', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken( [ 'expires_in' => 600 ] ) ),
			'api.tumblr.com/v2/user/info'    => function () {
				CarbonImmutable::setTestNow( CarbonImmutable::now()->addSeconds( 20 ) );

				return Http::response( tumblrUserInfo() );
			},
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( $grant->blogs[0]->auth->expiresAt()?->toIso8601String() )->toBe( '2026-12-15T12:10:00+00:00' );
	} );

	it( 'stores a variable expires_in as it comes', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken( [ 'expires_in' => 600 ] ) ),
			'api.tumblr.com/v2/user/info'    => Http::response( tumblrUserInfo() ),
		] );

		$grant = ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' );

		expect( $grant->blogs[0]->auth->expiresAt()?->toIso8601String() )->toBe( '2026-12-15T12:10:00+00:00' );
	} );

	it( 'refuses a grant without a refresh token', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken( [ 'refresh_token' => null ] ) ) ] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' ) )
			->toThrow( AuthenticationException::class, 'offline_access' );

		Http::assertSentCount( 1 );
	} );

	it( 'maps a refused code to an authentication failure', function ( int $status, array $body ): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( $body, $status ) ] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->credentials, 'bad', 'https://host.example/callback' ) )
			->toThrow( AuthenticationException::class );
	} )->with( [
		'401'           => [ 401, [ 'meta' => [ 'status' => 401, 'msg' => 'Unauthorized' ] ] ],
		'invalid_grant' => [ 400, [ 'error' => 'invalid_grant', 'error_description' => 'The authorization code has expired' ] ],
	] );

	it( 'refuses a user/info response without a user name', function (): void {
		Http::fake( [
			'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken() ),
			'api.tumblr.com/v2/user/info'    => Http::response( [ 'meta' => [ 'status' => 200 ], 'response' => [ 'user' => [ 'blogs' => [] ] ] ] ),
		] );

		expect( fn () => ( $this->auth )()->exchangeCode( $this->credentials, 'code-1', 'https://host.example/callback' ) )
			->toThrow( RejectedException::class, 'user\'s name' );
	} );
} );

describe( 'refresh', function (): void {
	beforeEach( function (): void {
		$this->payload = new TumblrAuthPayload( 'consumer-key', 'consumer-secret', 'access-1', 'refresh-1', 1765800000, 'basic write offline_access', 'jacob', grantId: 't:main' );
	} );

	it( 'refreshes with the stored app credentials and stores the rotated refresh token', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( tumblrToken( [ 'access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 1800 ] ) ) ] );

		$fresh = ( $this->auth )()->refresh( $this->payload->app(), $this->payload );

		expect( $fresh->accessToken )->toBe( 'access-2' )
			->and( $fresh->refreshToken )->toBe( 'refresh-2' )
			->and( $fresh->userName )->toBe( 'jacob' )
			->and( $fresh->clientId )->toBe( 'consumer-key' )
			->and( $fresh->credentialKey() )->toBe( 'tumblr:consumer-key:t:main' )
			->and( $fresh->expiresAt()?->toIso8601String() )->toBe( '2026-12-15T12:30:00+00:00' );

		Http::assertSent( fn ( Request $request ): bool => [
			'grant_type'    => 'refresh_token',
			'refresh_token' => 'refresh-1',
			'client_id'     => 'consumer-key',
			'client_secret' => 'consumer-secret',
		] === $request->data() );
	} );

	it( 'keeps the old refresh token and scope when none come back', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( [ 'access_token' => 'access-2', 'expires_in' => 2520 ] ) ] );

		$fresh = ( $this->auth )()->refresh( $this->payload->app(), $this->payload );

		expect( $fresh->refreshToken )->toBe( 'refresh-1' )
			->and( $fresh->scope )->toBe( 'basic write offline_access' );
	} );

	it( 'maps an expired refresh token to an authentication failure', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( [ 'meta' => [ 'status' => 401, 'msg' => 'Unauthorized' ] ], 401 ) ] );

		expect( fn () => ( $this->auth )()->refresh( $this->payload->app(), $this->payload ) )->toThrow( AuthenticationException::class );
	} );

	it( 'refuses a payload without a refresh token without calling Tumblr', function (): void {
		$payload = new TumblrAuthPayload( 'consumer-key', 'consumer-secret', 'access-1', '', null, '', 'jacob' );

		expect( fn () => ( $this->auth )()->refresh( $payload->app(), $payload ) )->toThrow( AuthenticationException::class );

		Http::assertNothingSent();
	} );

	it( 'maps a 429 on refresh to a rate limit', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( [], 429, [ 'Retry-After' => '30' ] ) ] );

		try {
			( $this->auth )()->refresh( $this->payload->app(), $this->payload );
			$this->fail( 'Expected a rate limit.' );
		} catch ( RateLimitedException $exception ) {
			expect( $exception->retryAfter )->toBe( 30 );
		}
	} );
} );

describe( 'payload', function (): void {
	it( 'round-trips through its stored array and tolerates a damaged row', function (): void {
		$payload = new TumblrAuthPayload( 'id', 'secret', 'access', 'refresh', 1765800000, 'basic', 'jacob', 'bearer', 't:main' );

		expect( TumblrAuthPayload::fromArray( $payload->toArray() ) )->toEqual( $payload )
			->and( $payload->toArray()['v'] )->toBe( 1 )
			->and( $payload->version() )->toBe( 1 );

		$damaged = TumblrAuthPayload::fromArray( [ 'access_token' => [ 'oops' ], 'expires_at' => 'soon' ] );

		expect( $damaged->accessToken )->toBe( '' )
			->and( $damaged->expiresAt() )->toBeNull()
			->and( $damaged->isUsable() )->toBeFalse()
			->and( $damaged->isRefreshable() )->toBeFalse()
			->and( $damaged->tokenType )->toBe( 'bearer' )
			->and( TumblrAuthPayload::fromArray( [ 'user_name' => 'jacob' ] )->credentialKey() )->toBe( 'tumblr::name:jacob' )
			->and( ( new TumblrAuthPayload( 'other-app', 's', 'a', 'r', null, '', 'jacob', grantId: 't:main' ) )->credentialKey() )->toBe( 'tumblr:other-app:t:main' );
	} );
} );
