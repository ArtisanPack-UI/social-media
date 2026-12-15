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
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	config( [ 'queue.default' => 'database' ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'api.tumblr.com' => [ '203.0.114.80' ] ] ) );

	Http::preventStrayRequests();

	$this->target = function ( string $body = 'Hello Tumblr' ): SocialPostTarget {
		$account = SocialAccount::factory()->create( [
			'network'     => Network::TUMBLR,
			'external_id' => 't:main',
			'handle'      => 'jacob',
			'metadata'    => [ 'blog_name' => 'jacob', 'user_name' => 'jacob', 'primary' => true ],
			'auth'        => new TumblrAuthPayload( 'consumer-key', 'consumer-secret', 'access-1', 'refresh-1', 1797338520, 'basic write offline_access', 'jacob', grantId: 't:main' ),
		] );

		$post = SocialPost::factory()->create();
		$post->addTarget( $account, $body );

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

it( 'publishes through the real client and records the post id and permalink', function (): void {
	Http::fake( [ 'api.tumblr.com/v2/blog/t:main/posts' => Http::response( [ 'meta' => [ 'status' => 201 ], 'response' => [ 'id' => '7654321098765432' ] ], 201 ) ] );

	$target  = ( $this->run )( ( $this->target )() );
	$segment = $target->segments()->firstOrFail();

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $segment->status )->toBe( SegmentStatus::Published )
		->and( $segment->external_post_id )->toBe( '7654321098765432' )
		->and( $segment->external_url )->toBe( 'https://www.tumblr.com/jacob/7654321098765432' )
		->and( $target->post->status )->toBe( PostStatus::Published );
} );

it( 'fails an ambiguous post straight away with the may-have-posted warning, without sending it again', function (): void {
	Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 500, 'msg' => 'Internal Server Error' ] ], 500 ) ] );

	$target = ( $this->run )( ( $this->target )() );

	expect( $target->status )->toBe( TargetStatus::Failed )
		->and( $target->error_kind )->toBe( TargetErrorKind::Ambiguous )
		->and( $target->error )->toContain( 'may have posted' )
		->and( $target->retry_at )->toBeNull();

	Http::assertSentCount( 1 );
} );

it( 'retries a post whose connection was never made', function (): void {
	Http::fake( [ 'api.tumblr.com/*' => Http::failedConnection( 'cURL error 7: Failed to connect to api.tumblr.com port 443' ) ] );

	$target = ( $this->run )( ( $this->target )() );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->retry_at )->not->toBeNull();
} );

it( 'waits for the daily reset when the blog hits its posting limit close to midnight', function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-16 02:00:00', 'UTC' ) );
	Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 403 ], 'errors' => [ [ 'title' => 'Daily limit', 'code' => 8023 ] ] ], 403 ) ] );

	$target = ( $this->run )( ( $this->target )() );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->retry_at?->toIso8601String() )->toBe( '2026-12-16T05:00:00+00:00' );
} );

it( 'fails a target whose daily reset is further off than the longest rate-limit wait', function (): void {
	Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 403 ], 'errors' => [ [ 'title' => 'Daily limit', 'code' => 8023 ] ] ], 403 ) ] );

	$target = ( $this->run )( ( $this->target )() );

	expect( $target->status )->toBe( TargetStatus::Failed )
		->and( $target->error_kind )->toBe( TargetErrorKind::RateLimited )
		->and( $target->error )->toContain( 'daily posting limit' );
} );

it( 'fails the target with Tumblr\'s own error text on a validation error', function (): void {
	Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 400 ], 'errors' => [ [ 'title' => 'Invalid NPF', 'code' => 8001 ] ] ], 400 ) ] );

	$target = ( $this->run )( ( $this->target )() );

	expect( $target->status )->toBe( TargetStatus::Failed )
		->and( $target->error_kind )->toBe( TargetErrorKind::Rejected )
		->and( $target->error )->toContain( 'Invalid NPF' );
} );
