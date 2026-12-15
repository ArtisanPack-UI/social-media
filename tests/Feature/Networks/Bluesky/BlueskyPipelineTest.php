<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyClient;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyRecordKey;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	config( [ 'queue.default' => 'database' ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->app->instance( HostResolver::class, new StaticHostResolver( Bluesky::HOSTS ) );
	$this->app->instance( TxtResolver::class, new StaticTxtResolver() );

	Http::preventStrayRequests();

	$this->target = function ( array|string $segments, ?BlueskyAuthPayload $auth = null ): SocialPostTarget {
		$account = SocialAccount::factory()->create( [
			'network'     => Network::BLUESKY,
			'external_id' => Bluesky::DID,
			'auth'        => $auth ?? Bluesky::payload(),
		] );

		$post = SocialPost::factory()->create();
		$post->addTarget( $account, $segments );

		return forceStatus( $post, PostStatus::Publishing )->targets()->firstOrFail();
	};

	$this->run = function ( SocialPostTarget $target ): SocialPostTarget {
		( new PublishToTarget( $target ) )->handle( app( TargetSender::class ) );

		return $target->fresh();
	};

	$this->creates = fn (): array => Http::recorded()
		->map( fn ( array $pair ): Request => $pair[0] )
		->filter( fn ( Request $request ): bool => str_contains( $request->url(), 'createRecord' ) )
		->values()
		->all();

	$this->createRecord = fn () => function ( Request $request ): mixed {
		$rkey = $request->data()['rkey'];

		return Http::response( [ 'uri' => 'at://' . Bluesky::DID . '/app.bsky.feed.post/' . $rkey, 'cid' => 'bafy' . $rkey ] );
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'publishes a thread, each reply carrying the root and parent CIDs', function (): void {
	Http::fake( [
		'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::response( [ 'error' => 'RecordNotFound' ], 400 ),
		'pds.example/xrpc/com.atproto.repo.createRecord' => ( $this->createRecord )(),
	] );

	$target   = ( $this->run )( ( $this->target )( [ 'One', 'Two', 'Three' ] ) );
	$segments = $target->segments()->get();
	$rkeys    = $segments->map( fn ( $segment ): string => BlueskyRecordKey::fromIdempotencyKey( $segment->idempotency_key ) )->all();
	$creates  = ( $this->creates )();

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $segments->pluck( 'status' )->unique()->all() )->toBe( [ SegmentStatus::Published ] )
		->and( $segments[0]->external_post_id )->toBe( 'at://' . Bluesky::DID . '/app.bsky.feed.post/' . $rkeys[0] )
		->and( $segments[0]->external_meta )->toBe( [ 'cid' => 'bafy' . $rkeys[0] ] )
		->and( $creates )->toHaveCount( 3 )
		->and( $creates[0]->data()['record'] )->not->toHaveKey( 'reply' )
		->and( $creates[2]->data()['rkey'] )->toBe( $rkeys[2] )
		->and( $creates[2]->data()['record']['reply'] )->toBe( [
			'root'   => [ 'uri' => $segments[0]->external_post_id, 'cid' => 'bafy' . $rkeys[0] ],
			'parent' => [ 'uri' => $segments[1]->external_post_id, 'cid' => 'bafy' . $rkeys[1] ],
		] );
} );

it( 'refreshes an expired session once, stores it, and publishes', function (): void {
	Http::fake( [
		'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( Bluesky::session() ),
		'pds.example/xrpc/com.atproto.repo.getRecord*'       => Http::response( [ 'error' => 'RecordNotFound' ], 400 ),
		'pds.example/xrpc/com.atproto.repo.createRecord'     => ( $this->createRecord )(),
	] );

	$stale  = Bluesky::payload( ttl: 5 );
	$target = ( $this->run )( ( $this->target )( 'Hello', $stale ) );
	$stored = $target->account->fresh()->auth;

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $stored->refreshJwt )->not->toBe( $stale->refreshJwt )
		->and( $stored->accessExpired() )->toBeFalse()
		->and( ( $this->creates )() )->toHaveCount( 1 );

	Http::assertSent( fn ( Request $request ): bool => str_contains( $request->url(), 'refreshSession' ) && $request->hasHeader( 'Authorization', 'Bearer ' . $stale->refreshJwt ) );
} );

it( 'asks for a reconnect when neither the refresh JWT nor the app password works', function (): void {
	Http::fake( [
		'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ),
		'plc.directory/*'                                    => Http::response( Bluesky::didDocument() ),
		'alice.example.com/.well-known/atproto-did'          => Http::response( Bluesky::DID ),
		'pds.example/xrpc/com.atproto.server.createSession'  => Http::response( [ 'error' => 'AuthenticationRequired', 'message' => 'Invalid identifier or password' ], 401 ),
	] );

	$target = ( $this->run )( ( $this->target )( 'Hello', Bluesky::payload( ttl: 5 ) ) );

	expect( $target->status )->toBe( TargetStatus::Failed )
		->and( $target->account->fresh()->status )->toBe( AccountStatus::ReconnectRequired )
		->and( ( $this->creates )() )->toBe( [] );
} );

it( 'retries an ambiguous post and finds it on the next attempt instead of posting twice', function (): void {
	$target = ( $this->target )( 'Hello' );
	$key    = $target->segments()->firstOrFail()->idempotency_key;

	Http::fake( [
		'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::sequence()
			->push( [ 'error' => 'RecordNotFound' ], 400 )
			->push( [ 'error' => 'RecordNotFound' ], 400 )
			->push( [ 'uri' => 'at://' . Bluesky::DID . '/app.bsky.feed.post/x', 'cid' => 'bafylanded', 'value' => [ 'createdAt' => '2026-12-15T12:00:00.000Z', BlueskyClient::KEY_FIELD => $key ] ] ),
		'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( [ 'error' => 'InternalServerError' ], 503 ),
	] );

	$target = ( $this->run )( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->segments()->firstOrFail()->status )->toBe( SegmentStatus::Publishing );

	CarbonImmutable::setTestNow( $target->retry_at );

	$target = ( $this->run )( $target );

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $target->segments()->firstOrFail()->external_meta )->toBe( [ 'cid' => 'bafylanded' ] )
		->and( ( $this->creates )() )->toHaveCount( 1 );
} );
