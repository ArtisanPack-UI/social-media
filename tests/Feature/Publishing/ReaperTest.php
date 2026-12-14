<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostFailed;
use ArtisanPackUI\SocialMedia\Events\PostPublished;
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Publishing\Reaper;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	Event::fake( [ TargetFailed::class, PostFailed::class, PostPublished::class ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$this->fake = SocialMedia::fake()->withIdempotency( IdempotencyGuarantee::forSeconds( 3600 ) );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Creates a target that a worker claimed some minutes ago and never finished.
 *
 * @param  int                  $minutesAgo  How long ago it was claimed.
 * @param  int                  $attempts    Its attempts so far.
 * @param  bool                 $inFlight    Whether its first segment is `publishing`.
 * @param  list<string>|string  $segments    Its content.
 *
 * @return SocialPostTarget The target, `publishing`.
 */
function stuckTarget( int $minutesAgo = 16, int $attempts = 1, bool $inFlight = true, array|string $segments = 'Hello world' ): SocialPostTarget
{
	$startedAt = CarbonImmutable::now( 'UTC' )->subMinutes( $minutesAgo );
	$target    = publishingTarget( $segments );

	forceStatus( $target, TargetStatus::Publishing, [ 'publishing_started_at' => $startedAt, 'attempts' => $attempts ] );

	if ( $inFlight ) {
		forceStatus( $target->segments()->firstOrFail(), SegmentStatus::Publishing, [ 'first_attempted_at' => $startedAt ] );
	}

	return $target;
}

/**
 * Creates a `publishing` post that hasn't changed for some minutes.
 *
 * @param  int  $minutesAgo  When it last changed.
 * @param  int  $targets     How many `pending` targets it has.
 *
 * @return SocialPost The post.
 */
function stuckPost( int $minutesAgo = 16, int $targets = 1 ): SocialPost
{
	$post = SocialPost::factory()->create();

	for ( $index = 0; $index < $targets; $index++ ) {
		$post->addTarget( SocialAccount::factory()->create(), 'Hello world' );
	}

	forceStatus( $post, PostStatus::Publishing );
	SocialPost::query()->whereKey( $post->getKey() )->toBase()->update( [
		'updated_at' => CarbonImmutable::now( 'UTC' )->subMinutes( $minutesAgo )->format( 'Y-m-d H:i:s' ),
	] );

	return $post->fresh();
}

/**
 * Runs the reaper.
 *
 * @return array{requeued: int, failed: int, redispatched: int, rolled_up: int} What it did.
 */
function reap(): array
{
	return app( Reaper::class )->reap();
}

describe( 'stuck targets', function (): void {
	it( 'returns a covered target with attempts left to pending and re-dispatches it', function (): void {
		$target = stuckTarget();

		expect( reap() )->toMatchArray( [ 'requeued' => 1, 'failed' => 0 ] );

		expect( $target->fresh() )
			->status->toBe( TargetStatus::Pending )
			->publishing_started_at->toBeNull()
			->attempts->toBe( 1 )
			->and( $target->fresh()->retry_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
			->and( $target->segments()->firstOrFail()->status )->toBe( SegmentStatus::Publishing );

		Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => $job->target->is( $target ) && $job->countAttempt );
		Event::assertNotDispatched( TargetFailed::class );
	} );

	it( 'leaves a target claimed within stale_minutes alone', function (): void {
		$target = stuckTarget( minutesAgo: 15 );

		expect( reap() )->toMatchArray( [ 'requeued' => 0, 'failed' => 0 ] )
			->and( $target->fresh()->status )->toBe( TargetStatus::Publishing );

		Bus::assertNothingDispatched();
	} );

	it( 'honors a configured stale_minutes', function (): void {
		config( [ 'social-media.publishing.stale_minutes' => 5 ] );

		$target = stuckTarget( minutesAgo: 6 );

		reap();

		expect( $target->fresh()->status )->toBe( TargetStatus::Pending );
	} );

	it( 'fails the target as ambiguous when the network has no idempotency', function (): void {
		$this->fake->withIdempotency( IdempotencyGuarantee::none() );

		$target = stuckTarget();

		expect( reap() )->toMatchArray( [ 'requeued' => 0, 'failed' => 1 ] );

		expect( $target->fresh() )
			->status->toBe( TargetStatus::Failed )
			->error_kind->toBe( TargetErrorKind::Ambiguous )
			->error->toBe( TargetSender::mayHavePostedMessage() )
			->publishing_started_at->toBeNull()
			->and( $target->segments()->firstOrFail()->status )->toBe( SegmentStatus::Failed )
			->and( $target->post->fresh()->status )->toBe( PostStatus::Failed );

		Bus::assertNotDispatched( PublishToTarget::class );
		Event::assertDispatched( TargetFailed::class, static fn ( TargetFailed $event ): bool => TargetErrorKind::Ambiguous === $event->errorKind );
		Event::assertDispatched( PostFailed::class );
	} );

	it( 'fails the target once the idempotency window no longer covers the first attempt', function (): void {
		$this->fake->withIdempotency( IdempotencyGuarantee::forSeconds( 600 ) );

		$target = stuckTarget();

		reap();

		expect( $target->fresh() )->status->toBe( TargetStatus::Failed )->error_kind->toBe( TargetErrorKind::Ambiguous );
	} );

	it( 'fails the target as ambiguous when no attempts remain', function (): void {
		$target = stuckTarget( attempts: 3 );

		reap();

		expect( $target->fresh() )->status->toBe( TargetStatus::Failed )->error_kind->toBe( TargetErrorKind::Ambiguous );
		Bus::assertNotDispatched( PublishToTarget::class );
	} );

	it( 'fails the target when its in-flight segment has no first attempt time', function (): void {
		$target = stuckTarget();
		$target->segments()->firstOrFail()->forceFill( [ 'first_attempted_at' => null ] )->saveQuietly();

		reap();

		expect( $target->fresh() )->status->toBe( TargetStatus::Failed )->error_kind->toBe( TargetErrorKind::Ambiguous );
	} );

	it( 'returns a target with no segment in flight to pending, whatever the network', function (): void {
		$this->fake->withIdempotency( IdempotencyGuarantee::none() );

		$target = stuckTarget( inFlight: false );

		reap();

		expect( $target->fresh()->status )->toBe( TargetStatus::Pending );
		Bus::assertDispatched( PublishToTarget::class );
	} );

	it( 'fails a target with no segment in flight and no attempts left as rejected', function (): void {
		$target = stuckTarget( attempts: 3, inFlight: false, segments: [ 'One', 'Two' ] );
		$first  = $target->segments()->orderBy( 'position' )->firstOrFail();
		forceStatus( $first, SegmentStatus::Published, [ 'external_post_id' => '1', 'published_at' => CarbonImmutable::now( 'UTC' ) ] );

		reap();

		expect( $target->fresh() )
			->status->toBe( TargetStatus::Failed )
			->error_kind->toBe( TargetErrorKind::Rejected )
			->error->toBe( 'Sending was interrupted, and no attempts remain.' )
			->and( $target->segments()->orderBy( 'position' )->pluck( 'status' )->all() )->toBe( [ SegmentStatus::Published, SegmentStatus::Failed ] )
			->and( $target->post->fresh()->status )->toBe( PostStatus::Partial );
	} );

	it( 'leaves a target alone when a new worker claimed it after the reaper read it', function (): void {
		$target = stuckTarget();
		$stale  = SocialPostTarget::query()->findOrFail( $target->getKey() );

		forceStatus( $target, TargetStatus::Publishing, [ 'publishing_started_at' => CarbonImmutable::now( 'UTC' ) ] );

		$publisher = SocialMedia::publisher();
		$cutoff    = CarbonImmutable::now( 'UTC' )->subMinutes( 15 );

		expect( $publisher->reapTarget( $stale, $cutoff ) )->toBeFalse()
			->and( $publisher->failStuckTarget( $stale, $cutoff, TargetErrorKind::Ambiguous, 'Gone.', $stale->segments()->firstOrFail() ) )->toBeFalse()
			->and( $target->fresh()->status )->toBe( TargetStatus::Publishing )
			->and( $target->segments()->firstOrFail()->status )->toBe( SegmentStatus::Publishing );

		Event::assertNotDispatched( TargetFailed::class );
	} );

	it( 'resolves each stuck target once when two reapers run together', function (): void {
		$target = stuckTarget();
		$stale  = SocialPostTarget::query()->findOrFail( $target->getKey() );
		$cutoff = CarbonImmutable::now( 'UTC' )->subMinutes( 15 );

		expect( SocialMedia::publisher()->reapTarget( $target, $cutoff ) )->toBeTrue()
			->and( SocialMedia::publisher()->reapTarget( $stale, $cutoff ) )->toBeFalse();
	} );

	it( 'fails a stuck target whose network can no longer be resolved, and goes on', function (): void {
		$broken = stuckTarget();
		SocialAccount::query()->whereKey( $broken->social_account_id )->toBase()->update( [ 'network' => 'unknown' ] );
		$healthy = stuckTarget();

		reap();

		expect( $broken->fresh() )->status->toBe( TargetStatus::Failed )->error_kind->toBe( TargetErrorKind::Ambiguous )
			->and( $healthy->fresh()->status )->toBe( TargetStatus::Pending );
	} );
} );

describe( 'stuck posts', function (): void {
	it( 're-dispatches the pending targets of a post whose fan-out died', function (): void {
		$post = stuckPost( targets: 2 );

		expect( reap() )->toMatchArray( [ 'redispatched' => 2 ] );

		Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
		expect( $post->fresh()->updated_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' );
	} );

	it( 'leaves a post that changed within stale_minutes alone', function (): void {
		stuckPost( minutesAgo: 15 );

		reap();

		Bus::assertNothingDispatched();
	} );

	it( 'leaves a post with a target still publishing to the target reaper', function (): void {
		$post   = stuckPost( targets: 2 );
		$target = $post->targets()->orderBy( 'id' )->firstOrFail();
		forceStatus( $target, TargetStatus::Publishing, [ 'publishing_started_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 2 ) ] );

		reap();

		Bus::assertNothingDispatched();
	} );

	it( 'never dispatches a target that is waiting out a backoff or a rate limit', function (): void {
		$post = stuckPost();
		forceStatus( $post->targets()->firstOrFail(), TargetStatus::Pending, [ 'retry_at' => CarbonImmutable::now( 'UTC' )->addHours( 5 ) ] );

		expect( reap() )->toMatchArray( [ 'redispatched' => 0 ] );

		Bus::assertNothingDispatched();
		expect( $post->fresh()->updated_at->toIso8601String() )->toBe( '2026-12-14T11:44:00+00:00' );
	} );

	it( 'waits stale_minutes past a retry\'s due time before treating its job as lost', function (): void {
		$post   = stuckPost();
		$target = $post->targets()->firstOrFail();

		forceStatus( $target, TargetStatus::Pending, [ 'retry_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 15 ) ] );
		reap();
		Bus::assertNothingDispatched();

		forceStatus( $target, TargetStatus::Pending, [ 'retry_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 16 ) ] );
		reap();
		Bus::assertDispatchedTimes( PublishToTarget::class, 1 );
	} );

	it( 'dispatches a stuck post once, however often the reaper runs', function (): void {
		stuckPost();

		reap();
		reap();

		Bus::assertDispatchedTimes( PublishToTarget::class, 1 );

		CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 16 ) );
		reap();

		Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
	} );

	it( 'does not dispatch a target it just reaped a second time as a stuck post', function (): void {
		stuckTarget();

		SocialPost::query()->toBase()->update( [ 'updated_at' => '2026-12-14 11:00:00' ] );

		expect( reap() )->toMatchArray( [ 'requeued' => 1, 'redispatched' => 0 ] );

		Bus::assertDispatchedTimes( PublishToTarget::class, 1 );
	} );

	it( 'rolls up a post whose targets are all finished', function (): void {
		$post = stuckPost();
		forceStatus( $post->targets()->firstOrFail(), TargetStatus::Published, [ 'published_at' => CarbonImmutable::now( 'UTC' ) ] );
		SocialPostSegment::query()->update( [ 'status' => SegmentStatus::Published->value, 'external_post_id' => '1' ] );

		expect( reap() )->toMatchArray( [ 'rolled_up' => 1 ] )
			->and( $post->fresh()->status )->toBe( PostStatus::Published );

		Event::assertDispatched( PostPublished::class );
	} );
} );
