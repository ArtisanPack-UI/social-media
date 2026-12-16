<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostFailed;
use ArtisanPackUI\SocialMedia\Events\PostPartiallyPublished;
use ArtisanPackUI\SocialMedia\Events\PostPublished;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Event::fake( [ PostPublished::class, PostPartiallyPublished::class, PostFailed::class ] );
} );

/**
 * Creates a publishing post whose targets are in the given statuses.
 *
 * Each target is a two-segment thread. A `published` target has both segments
 * published; any other target has the number of published segments given.
 *
 * @param  list<array{0: TargetStatus, 1?: int}>  $targets  Each target's status and published segment count.
 *
 * @return SocialPost The post.
 */
function postWithTargets( array $targets ): SocialPost
{
	$post = SocialPost::factory()->create();

	foreach ( $targets as $spec ) {
		[ $status, $published ] = $spec + [ 1 => 0 ];
		$target                 = forceStatus( $post->addTarget( SocialAccount::factory()->create(), [ 'One', 'Two' ] ), $status );

		$count = TargetStatus::Published === $status ? 2 : $published;

		$target->segments->take( $count )->each( fn ( $segment ) => forceStatus( $segment, SegmentStatus::Published ) );
	}

	return forceStatus( $post, PostStatus::Publishing );
}

it( 'rolls up to published when every target published', function (): void {
	$post = postWithTargets( [ [ TargetStatus::Published ], [ TargetStatus::Published ] ] );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBe( PostStatus::Published )
		->and( $post->fresh()->status )->toBe( PostStatus::Published );
	Event::assertDispatched( PostPublished::class );
} );

it( 'rolls up to partial when something published and something didn\'t', function ( array $targets ): void {
	$post = postWithTargets( $targets );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBe( PostStatus::Partial );
	Event::assertDispatched( PostPartiallyPublished::class );
} )->with( [
	'one target failed'                => [ [ [ TargetStatus::Published ], [ TargetStatus::Failed ] ] ],
	'one target skipped'               => [ [ [ TargetStatus::Published ], [ TargetStatus::Skipped ] ] ],
	'a half-sent thread on its own'    => [ [ [ TargetStatus::Failed, 1 ] ] ],
	'half-sent threads, none complete' => [ [ [ TargetStatus::Failed, 1 ], [ TargetStatus::Skipped ] ] ],
] );

it( 'rolls up to failed when no segment published anywhere', function (): void {
	$post = postWithTargets( [ [ TargetStatus::Failed ], [ TargetStatus::Skipped ] ] );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBe( PostStatus::Failed );
	Event::assertDispatched( PostFailed::class );
} );

it( 'waits while a target is pending or publishing', function ( TargetStatus $unfinished ): void {
	$post = postWithTargets( [ [ TargetStatus::Published ], [ $unfinished ] ] );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBeNull()
		->and( $post->fresh()->status )->toBe( PostStatus::Publishing );
	Event::assertNothingDispatched();
} )->with( [ TargetStatus::Pending, TargetStatus::Publishing ] );

it( 'rolls a post up only once', function (): void {
	$post  = postWithTargets( [ [ TargetStatus::Published ] ] );
	$other = SocialPost::query()->findOrFail( $post->id );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBe( PostStatus::Published )
		->and( app( SocialPublisher::class )->rollUp( $other ) )->toBeNull();
	Event::assertDispatchedTimes( PostPublished::class, 1 );
} );

it( 'doesn\'t roll up a post that isn\'t publishing', function (): void {
	$post = forceStatus( postWithTargets( [ [ TargetStatus::Published ] ] ), PostStatus::Partial );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBeNull()
		->and( $post->fresh()->status )->toBe( PostStatus::Partial );
} );
