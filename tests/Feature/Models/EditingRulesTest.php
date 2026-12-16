<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

/**
 * Creates a thread target whose first segment is published, on a post and target in the given statuses.
 *
 * @param  PostStatus    $postStatus    The post's status.
 * @param  TargetStatus  $targetStatus  The target's status.
 *
 * @return SocialPostTarget The target.
 */
function partlyPublishedTarget( PostStatus $postStatus = PostStatus::Partial, TargetStatus $targetStatus = TargetStatus::Failed ): SocialPostTarget
{
	$target = postWithTarget( $postStatus, [ 'One', 'Two', 'Three' ] )->targets()->firstOrFail();

	forceStatus( $target, $targetStatus );
	forceStatus( $target->segments()->where( 'position', 0 )->firstOrFail(), SegmentStatus::Published );

	return $target->fresh();
}

it( 'lists the editable statuses from decision record 0003', function (): void {
	expect( SocialPost::EDITABLE_STATUSES )->toBe( [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Held, PostStatus::Missed ] );

	foreach ( PostStatus::cases() as $status ) {
		expect( forceStatus( SocialPost::factory()->create(), $status )->isEditable() )
			->toBe( in_array( $status, SocialPost::EDITABLE_STATUSES, true ) );
	}
} );

it( 'allows every content change while the post is editable', function ( PostStatus $status ): void {
	$post   = postWithTarget( $status, [ 'One', 'Two' ] );
	$target = $post->targets()->firstOrFail();

	$target->setSegments( [ 'Changed' ] );
	$target->forceFill( [ 'link' => 'https://example.com' ] )->save();
	$post->addTarget( SocialAccount::factory()->create(), 'Another' );
	$target->delete();

	expect( $post->targets()->count() )->toBe( 1 );
} )->with( [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Held, PostStatus::Missed ] );

it( 'refuses content changes while the post is being sent or is finished', function ( PostStatus $status ): void {
	$post    = postWithTarget( $status, 'Hello world' );
	$target  = $post->targets()->firstOrFail();
	$segment = $target->segments()->firstOrFail();

	expect( fn () => $target->setSegments( [ 'Changed' ] ) )->toThrow( IllegalTransitionException::class, 'Can\'t edit SocialPost' )
		->and( fn () => $post->addTarget( SocialAccount::factory()->create(), 'Another' ) )->toThrow( IllegalTransitionException::class, 'Can\'t addTarget SocialPost' )
		->and( fn () => $target->forceFill( [ 'link' => 'https://example.com' ] )->save() )->toThrow( IllegalTransitionException::class )
		->and( fn () => $target->delete() )->toThrow( IllegalTransitionException::class, 'Can\'t removeTarget SocialPost' )
		->and( fn () => $segment->fill( [ 'body' => 'Changed' ] )->save() )->toThrow( IllegalTransitionException::class )
		->and( $segment->fresh()->body )->toBe( 'Hello world' )
		->and( $post->targets()->count() )->toBe( 1 );
} )->with( [ PostStatus::Publishing, PostStatus::Published, PostStatus::Canceled ] );

it( 'refuses moving a target to another account or post once the post is past editing', function (): void {
	$target = postWithTarget( PostStatus::Published )->targets()->firstOrFail();
	$draft  = SocialPost::factory()->create();

	expect( fn () => $target->forceFill( [ 'social_account_id' => SocialAccount::factory()->create()->id ] )->save() )->toThrow( IllegalTransitionException::class )
		->and( fn () => $target->fresh()->forceFill( [ 'social_post_id' => $draft->id ] )->save() )->toThrow( IllegalTransitionException::class );

	$editable = postWithTarget()->targets()->firstOrFail();

	expect( fn () => $editable->forceFill( [ 'social_post_id' => postWithTarget( PostStatus::Published )->id ] )->save() )->toThrow( IllegalTransitionException::class, 'Can\'t addTarget' );
} );

it( 'still lets the publisher record delivery on a post past editing', function (): void {
	$segment = postWithTarget( PostStatus::Publishing )->targets()->firstOrFail()->segments()->firstOrFail();

	$segment->forceFill( [ 'status' => SegmentStatus::Published, 'external_post_id' => '1' ] )->save();

	expect( $segment->fresh()->status )->toBe( SegmentStatus::Published );
} );

it( 'lets a failed or skipped target change its unpublished segments after a partial or failed post', function ( PostStatus $postStatus, TargetStatus $targetStatus ): void {
	$target = partlyPublishedTarget( $postStatus, $targetStatus );
	$keys   = $target->segments()->orderBy( 'position' )->pluck( 'idempotency_key' )->all();

	$target->setSegments( [ 'One', 'Two, edited', 'Three, edited', 'Four' ] );

	expect( $target->segments()->orderBy( 'position' )->pluck( 'body' )->all() )->toBe( [ 'One', 'Two, edited', 'Three, edited', 'Four' ] )
		->and( array_slice( $target->segments()->orderBy( 'position' )->pluck( 'idempotency_key' )->all(), 0, 3 ) )->toBe( $keys );

	$target->setSegments( [ 'One', 'Two only' ] );

	expect( $target->segments()->orderBy( 'position' )->pluck( 'body' )->all() )->toBe( [ 'One', 'Two only' ] );
} )->with( [
	'partial, failed'  => [ PostStatus::Partial, TargetStatus::Failed ],
	'failed, failed'   => [ PostStatus::Failed, TargetStatus::Failed ],
	'partial, skipped' => [ PostStatus::Partial, TargetStatus::Skipped ],
] );

it( 'never changes or removes a published segment', function (): void {
	$target = partlyPublishedTarget();

	expect( fn () => $target->setSegments( [ 'One, edited', 'Two', 'Three' ] ) )->toThrow( IllegalTransitionException::class, 'a published segment can\'t be changed' )
		->and( fn () => $target->segments()->where( 'position', 0 )->firstOrFail()->delete() )->toThrow( IllegalTransitionException::class )
		->and( $target->segments()->orderBy( 'position' )->pluck( 'body' )->all() )->toBe( [ 'One', 'Two', 'Three' ] );
} );

it( 'rolls back the whole edit when one segment is refused', function (): void {
	$target = partlyPublishedTarget();

	expect( fn () => $target->setSegments( [ 'One, edited', 'Two, edited' ] ) )->toThrow( IllegalTransitionException::class );

	expect( $target->segments()->orderBy( 'position' )->pluck( 'body' )->all() )->toBe( [ 'One', 'Two', 'Three' ] );
} );

it( 'refuses edits to a published target, and to links, targets and other targets\' content after a partial post', function (): void {
	$published = partlyPublishedTarget( PostStatus::Partial, TargetStatus::Published );
	$failed    = partlyPublishedTarget();

	expect( fn () => $published->setSegments( [ 'One', 'Two, edited', 'Three' ] ) )->toThrow( IllegalTransitionException::class, 'only a failed or skipped target can be edited' )
		->and( fn () => $failed->forceFill( [ 'link' => 'https://example.com' ] )->save() )->toThrow( IllegalTransitionException::class )
		->and( fn () => $failed->post->addTarget( SocialAccount::factory()->create(), 'Another' ) )->toThrow( IllegalTransitionException::class );
} );

it( 'reads the post\'s current status, not a stale copy', function (): void {
	$post   = postWithTarget( PostStatus::Draft );
	$target = $post->targets()->firstOrFail();

	forceStatus( SocialPost::query()->findOrFail( $post->id ), PostStatus::Publishing );

	expect( fn () => $target->setSegments( [ 'Changed' ] ) )->toThrow( IllegalTransitionException::class )
		->and( fn () => $post->addTarget( SocialAccount::factory()->create(), 'Another' ) )->toThrow( IllegalTransitionException::class );
} );

it( 'lets factories build content for posts in any status', function (): void {
	$post   = SocialPost::factory()->published()->create();
	$target = SocialPostTarget::factory()->thread( 3 )->published()->create( [ 'social_post_id' => $post->id ] );

	expect( $target->segments()->count() )->toBe( 3 )
		->and( $target->segments()->where( 'body', '' )->exists() )->toBeFalse();
} );

it( 'refuses to delete a post while it is publishing, and keeps its targets', function (): void {
	$post  = postWithTarget( PostStatus::Publishing );
	$stale = SocialPost::query()->findOrFail( $post->id );
	$stale->setRawAttributes( [ 'status' => PostStatus::Draft->value ] + $stale->getAttributes() );

	expect( fn () => $stale->delete() )->toThrow( IllegalTransitionException::class, 'a send is in flight' );
	expect( SocialPost::query()->whereKey( $post->id )->exists() )->toBeTrue()
		->and( $post->targets()->count() )->toBe( 1 );
} );

it( 'still deletes a post that isn\'t publishing', function ( PostStatus $status ): void {
	$post = postWithTarget( $status );

	$post->delete();

	expect( SocialPost::query()->whereKey( $post->id )->exists() )->toBeFalse()
		->and( SocialPostTarget::query()->where( 'social_post_id', $post->id )->exists() )->toBeFalse();
} )->with( [ PostStatus::Draft, PostStatus::Canceled, PostStatus::Published ] );

it( 'stores a post\'s language trimmed, and an empty one as null', function ( ?string $given, ?string $stored ): void {
	$post = SocialPost::query()->create( [ 'language' => $given ] );

	expect( $post->fresh()->language )->toBe( $stored );
} )->with( [
	'tag'        => [ 'en', 'en' ],
	'region'     => [ ' pt-BR ', 'pt-BR' ],
	'blank'      => [ '   ', null ],
	'empty'      => [ '', null ],
	'none'       => [ null, null ],
] );

it( 'refuses a language longer than a BCP-47 tag can be', function (): void {
	SocialPost::factory()->create()->fill( [ 'language' => str_repeat( 'a', 36 ) ] );
} )->throws( InvalidArgumentException::class );

it( 'changes a post\'s language only while its content can change', function ( PostStatus $status, bool $allowed ): void {
	$post = postWithTarget( $status );

	if ( $allowed ) {
		$post->update( [ 'language' => 'fr' ] );

		expect( $post->fresh()->language )->toBe( 'fr' );

		return;
	}

	expect( fn () => $post->update( [ 'language' => 'fr' ] ) )->toThrow( IllegalTransitionException::class );
	expect( $post->fresh()->language )->toBeNull();
} )->with( [
	'draft'      => [ PostStatus::Draft, true ],
	'scheduled'  => [ PostStatus::Scheduled, true ],
	'held'       => [ PostStatus::Held, true ],
	'missed'     => [ PostStatus::Missed, true ],
	'publishing' => [ PostStatus::Publishing, false ],
	'published'  => [ PostStatus::Published, false ],
	'partial'    => [ PostStatus::Partial, false ],
	'failed'     => [ PostStatus::Failed, false ],
	'canceled'   => [ PostStatus::Canceled, false ],
] );
