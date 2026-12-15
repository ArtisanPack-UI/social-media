<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	config( [ 'queue.default' => 'database' ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'mastodon.example' => [ '203.0.114.10' ] ] ) );

	Http::preventStrayRequests();

	$this->target = function ( array|string $segments ): SocialPostTarget {
		$account = SocialAccount::factory()->create( [
			'network'      => Network::MASTODON,
			'external_id'  => '109@mastodon.example',
			'instance_url' => 'https://mastodon.example',
			'auth'         => new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token-123' ),
		] );

		$post = SocialPost::factory()->create();
		$post->addTarget( $account, $segments );

		return forceStatus( $post, PostStatus::Publishing )->targets()->firstOrFail();
	};

	$this->run = function ( SocialPostTarget $target ): SocialPostTarget {
		( new PublishToTarget( $target ) )->handle( app( TargetSender::class ) );

		return $target->fresh();
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'publishes a thread through the real client, each status replying to the one before', function (): void {
	Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::sequence()
		->push( [ 'id' => '201', 'url' => 'https://mastodon.example/@jacob/201', 'created_at' => '2026-12-15T12:00:00Z' ] )
		->push( [ 'id' => '202', 'url' => 'https://mastodon.example/@jacob/202', 'created_at' => '2026-12-15T12:00:01Z' ] ) ] );

	$target   = ( $this->run )( ( $this->target )( [ 'One', 'Two' ] ) );
	$segments = $target->segments()->get();

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $segments->pluck( 'status' )->all() )->toBe( [ SegmentStatus::Published, SegmentStatus::Published ] )
		->and( $segments->pluck( 'external_post_id' )->all() )->toBe( [ '201', '202' ] )
		->and( $segments[1]->external_url )->toBe( 'https://mastodon.example/@jacob/202' )
		->and( $target->post->status )->toBe( PostStatus::Published );

	$sent = Http::recorded()->map( fn ( array $pair ): Request => $pair[0] )->values();

	expect( $sent )->toHaveCount( 2 )
		->and( $sent[0]->data() )->toBe( [ 'status' => 'One' ] )
		->and( $sent[1]->data() )->toBe( [ 'status' => 'Two', 'in_reply_to_id' => '201' ] )
		->and( $sent[0]->header( 'Idempotency-Key' )[0] )->toBe( $segments[0]->idempotency_key )
		->and( $sent[1]->header( 'Idempotency-Key' )[0] )->toBe( $segments[1]->idempotency_key );
} );

it( 'retries an ambiguous post inside the hour, with the same idempotency key', function (): void {
	Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'error' => 'Unavailable' ], 503 ) ] );

	$target = ( $this->run )( ( $this->target )( 'Hello' ) );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->retry_at )->not->toBeNull()
		->and( $target->segments()->firstOrFail()->status )->toBe( SegmentStatus::Publishing );
} );

it( 'fails the target with Mastodon\'s own error text on a validation error', function (): void {
	Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'error' => 'Validation failed: Text character limit of 500 exceeded' ], 422 ) ] );

	$target = ( $this->run )( ( $this->target )( 'Hello' ) );

	expect( $target->status )->toBe( TargetStatus::Failed )
		->and( $target->error_kind )->toBe( TargetErrorKind::Rejected )
		->and( $target->error )->toContain( 'Text character limit of 500 exceeded' );
} );
