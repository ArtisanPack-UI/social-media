<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostCreated;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
} );

/**
 * Creates a failed thread target: segment 0 published, 1 in an unknown state, 2 failed, 3 pending.
 *
 * @param  PostStatus    $postStatus    The post's status.
 * @param  TargetStatus  $targetStatus  The target's status.
 *
 * @return SocialPostTarget The target.
 */
function failedThreadTarget( PostStatus $postStatus = PostStatus::Partial, TargetStatus $targetStatus = TargetStatus::Failed ): SocialPostTarget
{
	$target = postWithTarget( $postStatus, [ 'One', 'Two', 'Three', 'Four' ] )->targets()->firstOrFail();

	forceStatus( $target, $targetStatus, [
		'attempts'   => 3,
		'error'      => 'This may have posted.',
		'error_kind' => TargetErrorKind::Ambiguous,
	] );

	$statuses = [ SegmentStatus::Published, SegmentStatus::Publishing, SegmentStatus::Failed, SegmentStatus::Pending ];

	foreach ( $target->segments as $index => $segment ) {
		forceStatus( $segment, $statuses[ $index ] );
	}

	return $target->unsetRelation( 'segments' );
}

it( 'retries a failed target from where its thread stopped', function (): void {
	$target = failedThreadTarget();

	app( SocialPublisher::class )->retryTarget( $target );

	expect( $target->fresh() )
		->status->toBe( TargetStatus::Pending )
		->attempts->toBe( 0 )
		->error->toBeNull()
		->error_kind->toBeNull()
		->and( $target->segments()->pluck( 'status' )->all() )->toBe( [
			SegmentStatus::Published,
			SegmentStatus::Pending,
			SegmentStatus::Pending,
			SegmentStatus::Pending,
		] )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Publishing );
	Bus::assertDispatched( PublishToTarget::class, fn ( PublishToTarget $job ): bool => $job->target->is( $target ) );
} );

it( 'retries a skipped target of a failed post', function (): void {
	$target = failedThreadTarget( PostStatus::Failed, TargetStatus::Skipped );

	app( SocialPublisher::class )->retryTarget( $target );

	expect( $target->fresh()->status )->toBe( TargetStatus::Pending )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Publishing );
} );

dataset( 'retry matrix', function (): Generator {
	foreach ( PostStatus::cases() as $post ) {
		foreach ( TargetStatus::cases() as $target ) {
			$allowed = in_array( $post, [ PostStatus::Partial, PostStatus::Failed, PostStatus::Publishing ], true )
				&& in_array( $target, [ TargetStatus::Failed, TargetStatus::Skipped ], true );

			yield "post {$post->value}, target {$target->value}" => [ $post, $target, $allowed ];
		}
	}
} );

it( 'retries only failed or skipped targets of partial or failed posts', function ( PostStatus $postStatus, TargetStatus $targetStatus, bool $allowed ): void {
	$target = failedThreadTarget( $postStatus, $targetStatus );

	if ( $allowed ) {
		app( SocialPublisher::class )->retryTarget( $target );

		expect( $target->fresh()->status )->toBe( TargetStatus::Pending );

		return;
	}

	expect( fn () => app( SocialPublisher::class )->retryTarget( $target ) )->toThrow( IllegalTransitionException::class );

	expect( $target->status )->toBe( $targetStatus )
		->and( $target->attempts )->toBe( 3 )
		->and( $target->fresh()->status )->toBe( $targetStatus )
		->and( $target->fresh()->attempts )->toBe( 3 )
		->and( $target->post->fresh()->status )->toBe( $postStatus )
		->and( $target->segments()->pluck( 'status' )->all() )->toContain( SegmentStatus::Failed );
	Bus::assertNothingDispatched();
} )->with( 'retry matrix' );

it( 'duplicates a post as a new draft with new idempotency keys', function (): void {
	Event::fake( [ PostCreated::class ] );
	$source = failedThreadTarget()->post;
	$source->forceFill( [ 'source_type' => 'post', 'source_id' => '7', 'created_by_user_id' => '3', 'scheduled_at' => CarbonImmutable::now( 'UTC' ) ] )->save();
	$account = SocialAccount::factory()->disconnected()->create();
	$media   = [ [ 'kind' => 'image', 'media_id' => '42', 'alt_text' => 'A red bicycle' ] ];
	whileEditable( $source, function () use ( $source, $account, $media ): void {
		$source->addTarget( $account, 'Short one', 'https://example.com', [ 'title' => 'Example' ] );
		$source->targets()->orderBy( 'id' )->first()->setSegments( [ 'One', [ 'body' => 'Two', 'media' => $media ], 'Three', 'Four' ] );
	} );

	$copy = app( SocialPublisher::class )->duplicate( $source );

	expect( $copy->is( $source ) )->toBeFalse()
		->and( $copy->status )->toBe( PostStatus::Draft )
		->and( $copy->scheduled_at )->toBeNull()
		->and( $copy->source_type )->toBe( 'post' )
		->and( $copy->source_id )->toBe( '7' )
		->and( $copy->created_by_user_id )->toBe( '3' )
		->and( $copy->targets )->toHaveCount( 2 )
		->and( $copy->targets->pluck( 'social_account_id' )->all() )->toBe( $source->targets()->orderBy( 'id' )->pluck( 'social_account_id' )->all() )
		->and( $copy->targets->every( fn ( SocialPostTarget $target ): bool => TargetStatus::Pending === $target->status && 0 === $target->attempts && null === $target->error ) )->toBeTrue()
		->and( $copy->targets[0]->segments->pluck( 'body' )->all() )->toBe( [ 'One', 'Two', 'Three', 'Four' ] )
		->and( $copy->targets[0]->segments[1]->media )->toEqual( $media )
		->and( $copy->targets[0]->segments->every( fn ( $segment ): bool => SegmentStatus::Pending === $segment->status && null === $segment->external_post_id ) )->toBeTrue()
		->and( $copy->targets[1]->link )->toBe( 'https://example.com' )
		->and( $copy->targets[1]->link_preview )->toBe( [ 'title' => 'Example' ] )
		->and( $copy->targets[1]->account->is( $account ) )->toBeTrue()
		->and( $copy->segments()->pluck( 'idempotency_key' )->intersect( $source->segments()->pluck( 'idempotency_key' ) ) )->toBeEmpty();
	Event::assertDispatched( PostCreated::class, fn ( PostCreated $event ): bool => $event->post->is( $copy ) );
} );

it( 'duplicates a post in any status', function ( PostStatus $status ): void {
	$copy = app( SocialPublisher::class )->duplicate( postWithTarget( $status ) );

	expect( $copy->status )->toBe( PostStatus::Draft )
		->and( $copy->targets )->toHaveCount( 1 );
} )->with( PostStatus::cases() );

it( 'duplicates a post with no targets', function (): void {
	$copy = app( SocialPublisher::class )->duplicate( SocialPost::factory()->create() );

	expect( $copy->targets )->toHaveCount( 0 );
} );

it( 'retries a second target of a post whose first target is already being retried', function (): void {
	$first  = failedThreadTarget( PostStatus::Failed );
	$second = whileEditable( $first->post, fn (): SocialPostTarget => $first->post->addTarget( SocialAccount::factory()->create(), 'Second' ) );
	forceStatus( $second, TargetStatus::Failed, [ 'attempts' => 3, 'error' => 'Refused.', 'error_kind' => TargetErrorKind::Rejected ] );

	app( SocialPublisher::class )->retryTarget( $first );
	app( SocialPublisher::class )->retryTarget( $second );

	expect( $first->fresh()->status )->toBe( TargetStatus::Pending )
		->and( $second->fresh()->status )->toBe( TargetStatus::Pending )
		->and( $first->post->fresh()->status )->toBe( PostStatus::Publishing );
	Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
} );

it( 'retries a target whose cached post relation is stale', function (): void {
	$target = failedThreadTarget( PostStatus::Failed );
	$target->post->setRawAttributes( [ 'status' => PostStatus::Draft->value ] + $target->post->getAttributes() );

	app( SocialPublisher::class )->retryTarget( $target );

	expect( $target->fresh()->status )->toBe( TargetStatus::Pending )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Publishing );
} );

it( 'keeps the language when it duplicates a post', function (): void {
	$copy = app( SocialPublisher::class )->duplicate( SocialPost::factory()->inLanguage( 'de' )->create() );

	expect( $copy->language )->toBe( 'de' );
} );
