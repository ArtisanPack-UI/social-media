<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuth;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyIdentity;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonApi;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->ignoreArgs = ini_get( 'zend.exception_ignore_args' );
	ini_set( 'zend.exception_ignore_args', '0' );

	$this->app->instance( HostResolver::class, new StaticHostResolver( Bluesky::HOSTS + [
		'mastodon.example' => [ '203.0.114.30' ],
		'api.tumblr.com'   => [ '203.0.114.31' ],
	] ) );

	$this->app->instance( TxtResolver::class, new StaticTxtResolver( [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ] ] ) );

	Http::preventStrayRequests();

	$this->trace = function ( callable $callback ): string {
		try {
			$callback();
		} catch ( Throwable $exception ) {
			$traces = '';

			for ( $current = $exception; null !== $current; $current = $current->getPrevious() ) {
				$traces .= $current->getTraceAsString() . "\n";
			}

			return $traces;
		}

		throw new RuntimeException( 'Expected an exception.' );
	};
} );

afterEach( function (): void {
	ini_set( 'zend.exception_ignore_args', (string) $this->ignoreArgs );
} );

it( 'keeps the app password out of the trace when createSession fails', function (): void {
	Http::fake( [ '*' => Http::response( [ 'error' => 'InternalServerError' ], 500 ) ] );

	$trace = ( $this->trace )( fn () => app( BlueskyAuth::class )->startSession( new BlueskyIdentity( Bluesky::DID, Bluesky::HANDLE, Bluesky::PDS ), 'abcd-efgh-ijkl-mnop', 'createSession' ) );

	expect( $trace )->toContain( 'startSession' )
		->and( $trace )->toContain( 'SensitiveParameterValue' )
		->and( $trace )->not->toContain( 'abcd-efgh' );
} );

it( 'keeps the app password out of the trace when refreshAuth falls back to createSession and is rate limited', function (): void {
	Http::fake( [
		'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ),
		'plc.directory/*'                                    => Http::response( Bluesky::didDocument() ),
		'pds.example/xrpc/com.atproto.server.createSession'  => Http::response( [ 'error' => 'RateLimitExceeded' ], 429, [ 'ratelimit-reset' => (string) ( time() + 60 ) ] ),
	] );

	$account = SocialAccount::factory()->create( [
		'network'     => Network::BLUESKY,
		'external_id' => Bluesky::DID . '#' . Str::random( 6 ),
		'auth'        => Bluesky::payload(),
	] );

	$trace = ( $this->trace )( fn () => app( NetworkRegistry::class )->driver( Network::BLUESKY )->client( $account )->refreshAuth() );

	expect( $trace )->toContain( 'startSession' )
		->and( $trace )->not->toContain( 'abcd-efgh' );
} );

it( 'keeps a Mastodon bearer token out of the trace when a request fails', function (): void {
	Http::fake( [ '*' => Http::response( [ 'error' => 'Server error' ], 500 ) ] );

	$trace = ( $this->trace )( fn () => app( MastodonApi::class )->send( 'GET', 'https://mastodon.example', '/api/v1/accounts/verify_credentials', 'verifyAuth', [], 'mastodon-secret-token-value' ) );

	expect( $trace )->toContain( 'send' )
		->and( $trace )->not->toContain( 'mastodon-secre' );
} );

it( 'keeps a Tumblr bearer token out of the trace when a request fails', function (): void {
	Http::fake( [ '*' => Http::response( [ 'meta' => [ 'status' => 500 ] ], 500 ) ] );

	$trace = ( $this->trace )( fn () => app( TumblrApi::class )->send( 'GET', '/v2/user/info', 'verifyAuth', [], 'tumblr-secret-token-value' ) );

	expect( $trace )->toContain( 'send' )
		->and( $trace )->not->toContain( 'tumblr-secret' );
} );
