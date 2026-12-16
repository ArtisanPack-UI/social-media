<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuth;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyIdentityResolver;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyJwt;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\SystemTxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( Bluesky::HOSTS ) );
	$this->dns = new StaticTxtResolver( [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ] ] );
	$this->app->instance( TxtResolver::class, $this->dns );

	Http::preventStrayRequests();

	$this->auth = fn (): BlueskyAuth => app( BlueskyAuth::class );

	$this->failure = function ( callable $callback ): NetworkException {
		try {
			$callback();
		} catch ( NetworkException $exception ) {
			return $exception;
		}

		throw new RuntimeException( 'Expected a NetworkException.' );
	};

	$this->sent = fn (): array => Http::recorded()->map( fn ( array $pair ): Request => $pair[0] )->values()->all();
} );

describe( 'resolving handles', function (): void {
	it( 'resolves a handle through DNS and verifies it against the DID document', function (): void {
		Http::fake( [ 'plc.directory/' . Bluesky::DID => Http::response( Bluesky::didDocument() ) ] );

		$identity = ( $this->auth )()->resolveHandle( '@Alice.Example.com' );

		expect( $identity->did )->toBe( Bluesky::DID )
			->and( $identity->handle )->toBe( Bluesky::HANDLE )
			->and( $identity->pdsUrl )->toBe( Bluesky::PDS )
			->and( $this->dns->lookups )->toBe( [ '_atproto.alice.example.com' ] );
	} );

	it( 'falls back to the well-known URL when DNS has no record', function (): void {
		$this->dns->records = [];

		Http::fake( [
			'alice.example.com/.well-known/atproto-did' => Http::response( Bluesky::DID . "\n" ),
			'plc.directory/*'                           => Http::response( Bluesky::didDocument() ),
		] );

		expect( ( $this->auth )()->resolveHandle( Bluesky::HANDLE )->did )->toBe( Bluesky::DID );
	} );

	it( 'falls back to the well-known URL within the DNS budget when the nameserver never answers', function (): void {
		$server = stream_socket_server( 'udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND );

		config( [ 'social-media.bluesky.dns_timeout' => 0.3 ] );

		$this->app->instance( TxtResolver::class, new SystemTxtResolver( [ 'udp://' . stream_socket_get_name( $server, false ) ] ) );

		Http::fake( [
			'alice.example.com/.well-known/atproto-did' => Http::response( Bluesky::DID . "\n" ),
			'plc.directory/*'                           => Http::response( Bluesky::didDocument() ),
		] );

		$started  = microtime( true );
		$identity = ( $this->auth )()->resolveHandle( Bluesky::HANDLE );
		$elapsed  = microtime( true ) - $started;

		fclose( $server );

		expect( $identity->did )->toBe( Bluesky::DID )
			->and( $elapsed )->toBeLessThan( 1.5 );
	} );

	it( 'resolves a did:web document from its host', function (): void {
		$this->dns->records = [ '_atproto.' . Bluesky::HANDLE => [ 'did=did:web:web.example' ] ];

		Http::fake( [ 'web.example/.well-known/did.json' => Http::response( Bluesky::didDocument( 'did:web:web.example', pds: 'https://pds2.example' ) ) ] );

		$identity = ( $this->auth )()->resolveHandle( Bluesky::HANDLE );

		expect( $identity->did )->toBe( 'did:web:web.example' )
			->and( $identity->pdsUrl )->toBe( 'https://pds2.example' );
	} );

	it( 'reads the PLC directory from config', function (): void {
		config( [ 'social-media.bluesky.plc_url' => 'https://web.example/plc' ] );

		Http::fake( [ 'web.example/plc/' . Bluesky::DID => Http::response( Bluesky::didDocument() ) ] );

		expect( ( $this->auth )()->resolveHandle( Bluesky::HANDLE )->pdsUrl )->toBe( Bluesky::PDS );
	} );

	it( 'refuses a handle the DID document does not claim', function (): void {
		Http::fake( [ 'plc.directory/*' => Http::response( Bluesky::didDocument( handles: [ 'someone.else.com' ] ) ) ] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->getMessage() )->toContain( 'not claimed' )
			->and( $exception->retryable )->toBeFalse();
	} );

	it( 'refuses a handle with conflicting DNS records', function (): void {
		$this->dns->records = [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID, 'did=did:plc:aaaaaaaaaaaaaaaaaaaaaaaa' ] ];

		Http::fake( [ 'alice.example.com/.well-known/atproto-did' => Http::response( '', 404 ) ] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) )->getMessage() )->toContain( 'could not be resolved' );
	} );

	it( 'refuses a handle that does not resolve', function (): void {
		$this->dns->records = [];

		Http::fake( [ 'alice.example.com/*' => Http::response( 'not a did' ) ] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) )->getMessage() )->toContain( 'could not be resolved' );
	} );

	it( 'refuses invalid handles without any lookup', function ( string $handle ): void {
		Http::fake();

		expect( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( $handle ) )->getMessage() )->toBe( 'That is not a valid Bluesky handle.' )
			->and( $this->dns->lookups )->toBe( [] );

		Http::assertNothingSent();
	} )->with( [ 'no dot' => [ 'alice' ], 'email' => [ 'alice@example.com' ], 'reserved TLD' => [ 'alice.local' ], 'empty' => [ '' ], 'leading hyphen' => [ '-alice.example.com' ] ] );

	it( 'reports a well-known lookup that may pass later as retryable', function ( Closure $response ): void {
		$this->dns->records = [];

		Http::fake( [ 'alice.example.com/.well-known/atproto-did' => $response ] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) );

		expect( $exception->getMessage() )->toContain( 'could not be resolved' )
			->and( $exception->retryable )->toBeTrue();
	} )->with( [
		'timeout' => fn () => fn () => throw new Illuminate\Http\Client\ConnectionException( 'timed out' ),
		'503'     => fn () => fn () => Http::response( 'down', 503 ),
		'429'     => fn () => fn () => Http::response( 'slow down', 429 ),
	] );

	it( 'uses only the document\'s first valid handle claim, validated as written', function (): void {
		$this->dns->records = [
			'_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ],
			'_atproto.new.example.com'    => [ 'did=' . Bluesky::DID ],
		];

		Http::fake( [ 'plc.directory/*' => Http::sequence()
			->push( Bluesky::didDocument( handles: [ '@old.example.com', 'new.example.com' ] ) )
			->push( Bluesky::didDocument( handles: [ Bluesky::HANDLE, 'new.example.com' ] ) )
			->push( Bluesky::didDocument( handles: [ Bluesky::HANDLE, 'new.example.com' ] ) ) ] );

		$skipsInvalid = app( BlueskyIdentityResolver::class )->resolveDid( Bluesky::DID );
		$firstOnly    = app( BlueskyIdentityResolver::class )->resolveDid( Bluesky::DID );

		expect( $skipsInvalid->handle )->toBe( 'new.example.com' )
			->and( $firstOnly->handle )->toBe( Bluesky::HANDLE )
			->and( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( 'new.example.com' ) )->getMessage() )->toContain( 'not claimed' );
	} );

	it( 'leaves the handle unverified when the first claim does not point back, even if a later one does', function (): void {
		$this->dns->records = [ '_atproto.new.example.com' => [ 'did=' . Bluesky::DID ] ];

		Http::fake( [
			'plc.directory/*'     => Http::response( Bluesky::didDocument( handles: [ Bluesky::HANDLE, 'new.example.com' ] ) ),
			'alice.example.com/*' => Http::response( '', 404 ),
		] );

		expect( app( BlueskyIdentityResolver::class )->resolveDid( Bluesky::DID )->handle )->toBeNull();
	} );

	it( 'refuses a PDS on a private address', function (): void {
		Http::fake( [ 'plc.directory/*' => Http::response( Bluesky::didDocument( pds: 'https://internal.example' ) ) ] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->context['reason'] )->toBe( 'private_address' )
			->and( $exception->retryable )->toBeFalse();
	} );

	it( 'refuses a DID document without a PDS, or for another DID', function ( array $document ): void {
		Http::fake( [ 'plc.directory/*' => Http::response( $document ) ] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) ) )->toBeInstanceOf( RejectedException::class );
	} )->with( [
		'no service'    => [ [ 'id' => Bluesky::DID, 'alsoKnownAs' => [ 'at://' . Bluesky::HANDLE ] ] ],
		'other DID'     => [ Bluesky::didDocument( 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa' ) ],
		'PDS with path' => [ Bluesky::didDocument( pds: 'https://pds.example/xrpc' ) ],
	] );

	it( 'reports an unreachable PLC directory as retryable', function (): void {
		Http::fake( [ 'plc.directory/*' => Http::response( 'down', 503 ) ] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->resolveHandle( Bluesky::HANDLE ) )->retryable )->toBeTrue();
	} );

	it( 'resolves a DID back to its handle only when the handle points at it', function (): void {
		Http::fake( [ 'plc.directory/*' => Http::response( Bluesky::didDocument() ) ] );

		$verified = app( BlueskyIdentityResolver::class )->resolveDid( Bluesky::DID );

		$this->dns->records = [ '_atproto.' . Bluesky::HANDLE => [ 'did=did:plc:aaaaaaaaaaaaaaaaaaaaaaaa' ] ];
		$unverified         = app( BlueskyIdentityResolver::class )->resolveDid( Bluesky::DID );

		expect( $verified->handle )->toBe( Bluesky::HANDLE )
			->and( $unverified->handle )->toBeNull()
			->and( $unverified->pdsUrl )->toBe( Bluesky::PDS );
	} );
} );

describe( 'creating a session', function (): void {
	it( 'signs in on the account\'s own PDS and returns the connected account', function (): void {
		Http::fake( [
			'plc.directory/*'                                         => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession'       => Http::response( Bluesky::session() ),
			'pds.example/xrpc/app.bsky.actor.getProfile*'             => Http::response( [ 'did' => Bluesky::DID, 'displayName' => 'Alice', 'avatar' => 'https://cdn.example/a.jpg' ] ),
		] );

		$account = ( $this->auth )()->createSession( '@alice.example.com', ' abcd-efgh-ijkl-mnop ' );

		expect( $account->network )->toBe( Network::BLUESKY )
			->and( $account->externalId )->toBe( Bluesky::DID )
			->and( $account->handle )->toBe( '@alice.example.com' )
			->and( $account->displayName )->toBe( 'Alice' )
			->and( $account->avatarUrl )->toBe( 'https://cdn.example/a.jpg' )
			->and( $account->profileUrl )->toBe( 'https://bsky.app/profile/alice.example.com' )
			->and( $account->instanceUrl )->toBeNull()
			->and( $account->metadata )->toBe( [ 'did' => Bluesky::DID, 'pds_url' => Bluesky::PDS ] )
			->and( $account->auth )->toBeInstanceOf( BlueskyAuthPayload::class )
			->and( $account->auth->appPassword )->toBe( 'abcd-efgh-ijkl-mnop' )
			->and( $account->auth->pdsUrl )->toBe( Bluesky::PDS )
			->and( $account->auth->expiresAt()?->getTimestamp() )->toBe( BlueskyJwt::expiry( $account->auth->accessJwt ) )
			->and( $account->auth->credentialKey() )->toBe( 'bluesky:' . Bluesky::DID );

		$login = collect( ( $this->sent )() )->first( fn ( Request $request ): bool => str_contains( $request->url(), 'createSession' ) );

		expect( $login->data() )->toBe( [ 'identifier' => Bluesky::DID, 'password' => 'abcd-efgh-ijkl-mnop' ] );
	} );

	it( 'accepts a DID as the identifier', function (): void {
		Http::fake( [
			'plc.directory/*'                                   => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession' => Http::response( Bluesky::session() ),
			'pds.example/xrpc/app.bsky.actor.getProfile*'       => Http::response( [], 500 ),
		] );

		$account = ( $this->auth )()->createSession( Bluesky::DID, 'abcd-efgh-ijkl-mnop' );

		expect( $account->externalId )->toBe( Bluesky::DID )
			->and( $account->displayName )->toBe( Bluesky::HANDLE );
	} );

	it( 'refuses and ends a session made with the account password', function (): void {
		Http::fake( [
			'plc.directory/*'                                   => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession' => Http::response( Bluesky::session( scope: 'com.atproto.access' ) ),
			'pds.example/xrpc/com.atproto.server.deleteSession' => Http::response(),
		] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->createSession( Bluesky::HANDLE, 'main-password' ) );

		expect( $exception->getMessage() )->toContain( 'app password' );

		Http::assertSent( fn ( Request $request ): bool => str_contains( $request->url(), 'deleteSession' ) );
	} );

	it( 'reports a wrong password as an authentication failure', function (): void {
		Http::fake( [
			'plc.directory/*'                                   => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession' => Http::response( [ 'error' => 'AuthenticationRequired', 'message' => 'Invalid identifier or password' ], 401 ),
		] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->createSession( Bluesky::HANDLE, 'wrong' ) );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->getMessage() )->toContain( 'Invalid identifier or password' );
	} );

	it( 'reports a sign-in rate limit with its reset time', function (): void {
		Http::fake( [
			'plc.directory/*'                                   => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession' => Http::response( [ 'error' => 'RateLimitExceeded' ], 429, [ 'ratelimit-reset' => (string) ( time() + 300 ) ] ),
		] );

		$exception = ( $this->failure )( fn () => ( $this->auth )()->createSession( Bluesky::HANDLE, 'abcd-efgh-ijkl-mnop' ) );

		expect( $exception )->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryAfter )->toBeGreaterThan( 290 )->toBeLessThanOrEqual( 300 );
	} );

	it( 'refuses a session for another DID', function (): void {
		Http::fake( [
			'plc.directory/*'                                   => Http::response( Bluesky::didDocument() ),
			'pds.example/xrpc/com.atproto.server.createSession' => Http::response( Bluesky::session( 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa' ) ),
			'pds.example/xrpc/com.atproto.server.deleteSession' => Http::response(),
		] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->createSession( Bluesky::HANDLE, 'abcd-efgh-ijkl-mnop' ) )->getMessage() )->toContain( 'different account' );
	} );

	it( 'needs an app password', function (): void {
		Http::fake();

		expect( ( $this->failure )( fn () => ( $this->auth )()->createSession( Bluesky::HANDLE, '  ' ) )->getMessage() )->toContain( 'app password' );

		Http::assertNothingSent();
	} );
} );

describe( 'refreshing and deleting sessions', function (): void {
	it( 'refreshes with the refresh JWT and keeps the app password', function (): void {
		$stored = Bluesky::payload();

		Http::fake( [ 'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( Bluesky::session() ) ] );

		$fresh = ( $this->auth )()->refreshSession( $stored );

		expect( $fresh->accessJwt )->not->toBe( $stored->accessJwt )
			->and( $fresh->refreshJwt )->not->toBe( $stored->refreshJwt )
			->and( $fresh->appPassword )->toBe( $stored->appPassword )
			->and( $fresh->handle )->toBe( Bluesky::HANDLE );

		Http::assertSent( fn ( Request $request ): bool => $request->hasHeader( 'Authorization', 'Bearer ' . $stored->refreshJwt ) );
	} );

	it( 'reports a lapsed refresh JWT as an authentication failure', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken', 'message' => 'Token has expired' ], 400 ) ] );

		expect( ( $this->failure )( fn () => ( $this->auth )()->refreshSession( Bluesky::payload() ) ) )->toBeInstanceOf( AuthenticationException::class );
	} );

	it( 'deletes a session, and reports one the PDS refuses as not confirmed, without an error', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.deleteSession' => Http::sequence()->push()->push( [ 'error' => 'ExpiredToken' ], 400 ) ] );

		expect( ( $this->auth )()->deleteSession( Bluesky::payload() ) )->toBeTrue()
			->and( ( $this->auth )()->deleteSession( Bluesky::payload() ) )->toBeFalse();

		Http::assertSentCount( 2 );
	} );
} );
