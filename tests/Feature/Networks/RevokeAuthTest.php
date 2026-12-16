<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( [
		'mastodon.example' => [ '203.0.114.10' ],
		...Bluesky::HOSTS,
	] ) );

	Http::preventStrayRequests();

	$this->driver = fn ( string $network ) => app( NetworkRegistry::class )->driver( $network );

	$this->mastodon = fn ( ?MastodonAuthPayload $auth = null ): SocialAccount => SocialAccount::factory()->create( [
		'network'      => Network::MASTODON,
		'instance_url' => 'https://mastodon.example',
		'auth'         => $auth ?? new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token-123' ),
	] );

	$this->bluesky = fn ( ?BlueskyAuthPayload $auth = null ): SocialAccount => SocialAccount::factory()->create( [
		'network' => Network::BLUESKY,
		'auth'    => $auth ?? Bluesky::payload(),
	] );
} );

describe( 'Mastodon', function (): void {
	it( 'revokes the token with the app credentials stored in the payload', function (): void {
		Http::fake( [ 'mastodon.example/oauth/revoke' => Http::response( [] ) ] );

		expect( ( $this->driver )( Network::MASTODON )->revokeAuth( ( $this->mastodon )() ) )->toBeTrue();

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
			&& 'https://mastodon.example/oauth/revoke' === $request->url()
			&& [ 'client_id' => 'client-id', 'client_secret' => 'client-secret', 'token' => 'token-123' ] === $request->data() );
	} );

	it( 'has nothing to revoke without a token', function (): void {
		Http::fake();

		$account = ( $this->mastodon )( new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', '' ) );

		expect( ( $this->driver )( Network::MASTODON )->revokeAuth( $account ) )->toBeFalse();

		Http::assertNothingSent();
	} );

	it( 'reports a refused revoke', function (): void {
		Http::fake( [ 'mastodon.example/oauth/revoke' => Http::response( [ 'error' => 'unauthorized_client' ], 403 ) ] );

		expect( fn () => ( $this->driver )( Network::MASTODON )->revokeAuth( ( $this->mastodon )() ) )
			->toThrow( RejectedException::class, 'unauthorized_client' );
	} );

	it( 'reports an unusable stored instance URL as a rejection, without a request', function (): void {
		Http::fake();

		$account = ( $this->mastodon )( new MastodonAuthPayload( 'ftp://mastodon.example', '109', 'client-id', 'client-secret', 'token-123' ) );

		expect( fn () => ( $this->driver )( Network::MASTODON )->revokeAuth( $account ) )->toThrow( RejectedException::class );

		Http::assertNothingSent();
	} );
} );

describe( 'Bluesky', function (): void {
	it( 'deletes the stored session with its refresh JWT', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.deleteSession' => Http::response() ] );

		$account = ( $this->bluesky )();

		expect( ( $this->driver )( Network::BLUESKY )->revokeAuth( $account ) )->toBeTrue();

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), 'com.atproto.server.deleteSession' )
			&& 'Bearer ' . $account->auth->refreshJwt === $request->header( 'Authorization' )[0] );
	} );

	it( 'reports a session the PDS refuses as nothing revoked, since it isn\'t confirmed ended', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.deleteSession' => Http::response( [ 'error' => 'ExpiredToken', 'message' => 'Token has expired' ], 400 ) ] );

		expect( ( $this->driver )( Network::BLUESKY )->revokeAuth( ( $this->bluesky )() ) )->toBeFalse();
	} );

	it( 'has nothing to revoke without a session', function (): void {
		Http::fake();

		$payload = Bluesky::payload();
		$account = ( $this->bluesky )( new BlueskyAuthPayload( $payload->did, $payload->pdsUrl, $payload->appPassword, $payload->accessJwt, '', $payload->accessExpiresAt, $payload->refreshExpiresAt, $payload->handle ) );

		expect( ( $this->driver )( Network::BLUESKY )->revokeAuth( $account ) )->toBeFalse();

		Http::assertNothingSent();
	} );

	it( 'reports a PDS that fails', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.deleteSession' => Http::response( [ 'error' => 'InternalServerError' ], 500 ) ] );

		expect( fn () => ( $this->driver )( Network::BLUESKY )->revokeAuth( ( $this->bluesky )() ) )->toThrow( RejectedException::class );
	} );
} );

it( 'leaves Tumblr without a revoke', function (): void {
	expect( ( $this->driver )( Network::TUMBLR ) )->not->toBeInstanceOf( RevokesAuth::class );
} );
