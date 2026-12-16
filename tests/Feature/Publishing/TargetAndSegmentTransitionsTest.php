<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostFailed;
use ArtisanPackUI\SocialMedia\Events\PostPartiallyPublished;
use ArtisanPackUI\SocialMedia\Events\PostPublished;
use ArtisanPackUI\SocialMedia\Events\SegmentPublished;
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use ArtisanPackUI\SocialMedia\Events\TargetPublished;
use ArtisanPackUI\SocialMedia\Events\TargetSkipped;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );
	Event::fake( [
		SegmentPublished::class,
		TargetPublished::class,
		TargetFailed::class,
		TargetSkipped::class,
		PostPublished::class,
		PostPartiallyPublished::class,
		PostFailed::class,
	] );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Builds what a network returns for a published segment.
 *
 * @param  string  $id  The external post id.
 *
 * @return PublishedPost The result.
 */
function publishedPost( string $id = 'abc' ): PublishedPost
{
	return new PublishedPost(
		new PostReference( $id, 'https://example.test/' . $id, [ 'cid' => 'bafy' ] ),
		CarbonImmutable::parse( '2026-12-14 12:00:05', 'UTC' ),
	);
}

/**
 * Sends one segment through the publisher, as the job will.
 *
 * @param  SocialPostSegment  $segment  The segment.
 *
 * @return SocialPostSegment The segment.
 */
function sendSegment( SocialPostSegment $segment ): SocialPostSegment
{
	$publisher = app( SocialPublisher::class );
	$publisher->startSegment( $segment );

	return $publisher->segmentPublished( $segment, publishedPost( 'id-' . $segment->position ) );
}

dataset( 'target transition matrix', function (): Generator {
	$actions = [
		'claimTarget'   => [ 'pending' => TargetStatus::Publishing ],
		'skipTarget'    => [ 'pending' => TargetStatus::Skipped ],
		'requeueTarget' => [ 'publishing' => TargetStatus::Pending ],
		'failTarget'    => [ 'publishing' => TargetStatus::Failed ],
	];

	foreach ( $actions as $action => $allowed ) {
		foreach ( TargetStatus::cases() as $from ) {
			yield "{$action} from {$from->value}" => [ $action, $from, $allowed[ $from->value ] ?? null ];
		}
	}
} );

it( 'follows the target transition matrix', function ( string $action, TargetStatus $from, ?TargetStatus $to ): void {
	$target    = forceStatus( publishingTarget(), $from );
	$publisher = app( SocialPublisher::class );
	$run       = fn (): mixed => match ( $action ) {
		'claimTarget'   => $publisher->claimTarget( $target ),
		'skipTarget'    => $publisher->skipTarget( $target, 'Too long.' ),
		'requeueTarget' => $publisher->requeueTarget( $target ),
		'failTarget'    => $publisher->failTarget( $target, TargetErrorKind::Rejected, 'Refused.' ),
	};

	if ( null === $to ) {
		if ( 'claimTarget' === $action ) {
			expect( $run() )->toBeFalse();
		} else {
			expect( $run )->toThrow( IllegalTransitionException::class );
		}

		expect( $target->fresh()->status )->toBe( $from );

		return;
	}

	$run();

	expect( $target->status )->toBe( $to )
		->and( $target->fresh()->status )->toBe( $to );
} )->with( 'target transition matrix' );

dataset( 'segment transition matrix', function (): Generator {
	$actions = [
		'startSegment'     => [ 'pending' => SegmentStatus::Publishing ],
		'segmentPublished' => [ 'publishing' => SegmentStatus::Published, 'published' => SegmentStatus::Published ],
		'segmentRejected'  => [ 'publishing' => SegmentStatus::Pending ],
	];

	foreach ( $actions as $action => $allowed ) {
		foreach ( SegmentStatus::cases() as $from ) {
			yield "{$action} from {$from->value}" => [ $action, $from, $allowed[ $from->value ] ?? null ];
		}
	}
} );

it( 'follows the segment transition matrix', function ( string $action, SegmentStatus $from, ?SegmentStatus $to ): void {
	$segment   = forceStatus( publishingTarget( [ 'One', 'Two' ] )->segments->first(), $from );
	$publisher = app( SocialPublisher::class );
	$run       = fn (): mixed => match ( $action ) {
		'startSegment'     => $publisher->startSegment( $segment ),
		'segmentPublished' => $publisher->segmentPublished( $segment, publishedPost() ),
		'segmentRejected'  => $publisher->segmentRejected( $segment ),
	};

	if ( null === $to ) {
		expect( $run )->toThrow( IllegalTransitionException::class );
		expect( $segment->fresh()->status )->toBe( $from );

		return;
	}

	$run();

	expect( $segment->status )->toBe( $to )
		->and( $segment->fresh()->status )->toBe( $to );
} )->with( 'segment transition matrix' );

it( 'claims a target once, stamping the start and counting the attempt', function (): void {
	$target = publishingTarget();
	$other  = SocialPostTarget::query()->findOrFail( $target->id );

	expect( app( SocialPublisher::class )->claimTarget( $target ) )->toBeTrue()
		->and( app( SocialPublisher::class )->claimTarget( $other ) )->toBeFalse()
		->and( $target->attempts )->toBe( 1 )
		->and( $target->publishing_started_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
		->and( $target->fresh()->attempts )->toBe( 1 );
} );

it( 'doesn\'t count an attempt after a rate limit', function (): void {
	$target = forceStatus( publishingTarget(), TargetStatus::Pending, [ 'attempts' => 2 ] );

	app( SocialPublisher::class )->claimTarget( $target, countAttempt: false );

	expect( $target->fresh()->attempts )->toBe( 2 );
} );

it( 'counts attempts from the database, not a stale copy', function (): void {
	$target = forceStatus( publishingTarget(), TargetStatus::Pending, [ 'attempts' => 1 ] );
	$stale  = SocialPostTarget::query()->findOrFail( $target->id );
	forceStatus( $target, TargetStatus::Pending, [ 'attempts' => 2 ] );

	app( SocialPublisher::class )->claimTarget( $stale );

	expect( $stale->attempts )->toBe( 3 );
} );

it( 'requeues a target without an event and clears its start time', function (): void {
	$target = publishingTarget();
	app( SocialPublisher::class )->claimTarget( $target );

	app( SocialPublisher::class )->requeueTarget( $target );

	expect( $target->fresh()->status )->toBe( TargetStatus::Pending )
		->and( $target->fresh()->publishing_started_at )->toBeNull()
		->and( $target->fresh()->attempts )->toBe( 1 );
	Event::assertNothingDispatched();
} );

it( 'skips a target with a rejected error and rolls the post up', function (): void {
	$target = publishingTarget();

	app( SocialPublisher::class )->skipTarget( $target, 'The text is too long.' );

	expect( $target->fresh() )
		->status->toBe( TargetStatus::Skipped )
		->error->toBe( 'The text is too long.' )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Failed );
	Event::assertDispatched( TargetSkipped::class, fn ( TargetSkipped $event ): bool => $event->target->is( $target ) );
	Event::assertDispatched( PostFailed::class );
} );

it( 'sets the first attempt time once and never changes it', function (): void {
	$segment   = publishingTarget()->segments->first();
	$publisher = app( SocialPublisher::class );

	$publisher->startSegment( $segment );
	$publisher->segmentRejected( $segment );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:30:00', 'UTC' ) );
	$publisher->startSegment( $segment );

	expect( $segment->first_attempted_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
		->and( $segment->fresh()->first_attempted_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
		->and( $segment->fresh()->status )->toBe( SegmentStatus::Publishing );
} );

it( 'keeps the first attempt time even when a stale copy starts the segment', function (): void {
	$segment = publishingTarget()->segments->first();
	$stale   = SocialPostSegment::query()->findOrFail( $segment->id );
	forceStatus( $segment, SegmentStatus::Pending, [ 'first_attempted_at' => CarbonImmutable::parse( '2026-12-14 11:00:00', 'UTC' ) ] );

	app( SocialPublisher::class )->startSegment( $stale );

	expect( $stale->first_attempted_at->toIso8601String() )->toBe( '2026-12-14T11:00:00+00:00' );
} );

it( 'records a published segment and announces it', function (): void {
	$segment = publishingTarget( [ 'One', 'Two' ] )->segments->first();

	sendSegment( $segment );

	expect( $segment->fresh() )
		->status->toBe( SegmentStatus::Published )
		->external_post_id->toBe( 'id-0' )
		->external_url->toBe( 'https://example.test/id-0' )
		->external_meta->toBe( [ 'cid' => 'bafy' ] )
		->and( $segment->fresh()->published_at->toIso8601String() )->toBe( '2026-12-14T12:00:05+00:00' );
	Event::assertDispatched( SegmentPublished::class, fn ( SegmentPublished $event ): bool => $event->segment->is( $segment ) );
	Event::assertNotDispatched( TargetPublished::class );
} );

it( 'publishes the target with its last segment and rolls the post up', function (): void {
	$target = publishingTarget( [ 'One', 'Two', 'Three' ] );
	app( SocialPublisher::class )->claimTarget( $target );

	$target->segments->each( fn ( SocialPostSegment $segment ): SocialPostSegment => sendSegment( $segment ) );

	expect( $target->fresh() )
		->status->toBe( TargetStatus::Published )
		->publishing_started_at->toBeNull()
		->and( $target->fresh()->published_at )->not->toBeNull()
		->and( $target->post->fresh()->status )->toBe( PostStatus::Published );
	Event::assertDispatchedTimes( SegmentPublished::class, 3 );
	Event::assertDispatchedTimes( TargetPublished::class, 1 );
	Event::assertDispatchedTimes( PostPublished::class, 1 );
} );

it( 'fails only the segment being sent and reports n of m sent', function (): void {
	$target = publishingTarget( [ 'One', 'Two', 'Three' ] );
	app( SocialPublisher::class )->claimTarget( $target );
	[ $first, $second ] = $target->segments->all();
	sendSegment( $first );
	app( SocialPublisher::class )->startSegment( $second );

	app( SocialPublisher::class )->failTarget( $target, TargetErrorKind::Ambiguous, 'This may have posted.', $second );

	expect( $target->fresh() )
		->status->toBe( TargetStatus::Failed )
		->error->toBe( 'This may have posted.' )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->publishing_started_at->toBeNull()
		->and( $target->segments()->pluck( 'status' )->all() )->toBe( [ SegmentStatus::Published, SegmentStatus::Failed, SegmentStatus::Pending ] )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Partial );
	Event::assertDispatched( TargetFailed::class, fn ( TargetFailed $event ): bool => TargetErrorKind::Ambiguous === $event->errorKind
		&& 1 === $event->segmentsPublished
		&& 3 === $event->segmentsTotal );
	Event::assertDispatched( PostPartiallyPublished::class );
} );

it( 'refuses to fail a segment of another target', function (): void {
	$target = publishingTarget();
	$other  = publishingTarget()->segments->first();

	app( SocialPublisher::class )->failTarget( forceStatus( $target, TargetStatus::Publishing ), TargetErrorKind::Rejected, 'No.', $other );
} )->throws( InvalidArgumentException::class, 'another target' );

it( 'leaves the target untouched when its segment can\'t be failed', function (): void {
	$target  = forceStatus( publishingTarget(), TargetStatus::Publishing );
	$segment = forceStatus( $target->segments->first(), SegmentStatus::Published );

	expect( fn () => app( SocialPublisher::class )->failTarget( $target, TargetErrorKind::Rejected, 'No.', $segment ) )
		->toThrow( IllegalTransitionException::class );
	expect( $target->status )->toBe( TargetStatus::Publishing )
		->and( $target->fresh()->status )->toBe( TargetStatus::Publishing )
		->and( $target->fresh()->error )->toBeNull();
	Event::assertNotDispatched( TargetFailed::class );
} );

it( 'returns a segment that is already published without throwing or announcing it again', function (): void {
	$target  = forceStatus( publishingTarget(), TargetStatus::Publishing );
	$segment = $target->segments()->firstOrFail();
	$late    = SocialPostSegment::query()->findOrFail( $segment->id );

	sendSegment( $segment );

	Event::assertDispatchedTimes( SegmentPublished::class, 1 );
	Event::assertDispatchedTimes( TargetPublished::class, 1 );

	$result = app( SocialPublisher::class )->segmentPublished( $late, publishedPost( 'id-0' ) );

	expect( $result->status )->toBe( SegmentStatus::Published )
		->and( $result->external_post_id )->toBe( 'id-0' );
	Event::assertDispatchedTimes( SegmentPublished::class, 1 );
	Event::assertDispatchedTimes( TargetPublished::class, 1 );
} );

it( 'stores a published segment\'s URL only when it is an http(s) URL', function ( ?string $url, ?string $stored ): void {
	$segment   = publishingTarget()->segments()->firstOrFail();
	$publisher = app( SocialPublisher::class );
	$publisher->startSegment( $segment );

	$publisher->segmentPublished( $segment, new PublishedPost( new PostReference( '1', $url ), CarbonImmutable::now( 'UTC' ) ) );

	expect( $segment->fresh()->external_url )->toBe( $stored );
} )->with( [
	'javascript' => [ 'javascript:alert(1)', null ],
	'data'       => [ 'data:text/html,hi', null ],
	'relative'   => [ '/posts/1', null ],
	'https'      => [ 'https://example.test/posts/1', 'https://example.test/posts/1' ],
	'none'       => [ null, null ],
] );
