<?php

/**
 * EditGuard.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;

/**
 * Enforces decision record 0003's editing rule on posts, targets and segments.
 *
 * Content (bodies, media, links and the set of targets) can change while the
 * post is `draft`, `scheduled`, `held` or `missed`. In `partial` and `failed`,
 * only the unpublished segments of a `failed` or `skipped` target can change,
 * ready for a retry. Everything else is refused with IllegalTransitionException.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class EditGuard
{
	/**
	 * The post statuses in which a target's unpublished segments may change, when the target is `failed` or `skipped`.
	 *
	 * @since 1.0.0
	 *
	 * @var list<PostStatus>
	 */
	private const RETRYABLE_POST_STATUSES = [ PostStatus::Partial, PostStatus::Failed ];

	/**
	 * The target statuses whose unpublished segments may change after a partial or failed post.
	 *
	 * @since 1.0.0
	 *
	 * @var list<TargetStatus>
	 */
	private const RETRYABLE_TARGET_STATUSES = [ TargetStatus::Failed, TargetStatus::Skipped ];

	/**
	 * Refuses a change to the post itself, such as adding or removing a target or changing a target's link.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post    The post, with its current status.
	 * @param  string      $action  The attempted action, for the exception.
	 *
	 * @throws IllegalTransitionException When the post's content can't change in its status.
	 *
	 * @return void
	 */
	public static function ensurePostEditable( SocialPost $post, string $action ): void
	{
		if ( ! $post->isEditable() ) {
			throw new IllegalTransitionException( $post, $post->status, $action );
		}
	}

	/**
	 * Refuses a change to a target's segments.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost          $post     The post, with its current status.
	 * @param  SocialPostTarget    $target   The target, with its current status.
	 * @param  string              $action   The attempted action, for the exception.
	 * @param  SegmentStatus|null  $segment  The status of the segment being changed or removed, or null for a new one.
	 *
	 * @throws IllegalTransitionException When the segment can't change.
	 *
	 * @return void
	 */
	public static function ensureSegmentEditable( SocialPost $post, SocialPostTarget $target, string $action, ?SegmentStatus $segment ): void
	{
		if ( $post->isEditable() ) {
			return;
		}

		if ( ! in_array( $post->status, self::RETRYABLE_POST_STATUSES, true ) ) {
			throw new IllegalTransitionException( $post, $post->status, $action );
		}

		if ( ! in_array( $target->status, self::RETRYABLE_TARGET_STATUSES, true ) ) {
			throw new IllegalTransitionException( $target, $target->status, $action, 'only a failed or skipped target can be edited after publishing' );
		}

		if ( SegmentStatus::Published === $segment ) {
			throw new IllegalTransitionException( $target, $target->status, $action, 'a published segment can\'t be changed' );
		}
	}

	/**
	 * Reads a post's current status, locking its row for the rest of the transaction.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string  $postId  The post's id.
	 *
	 * @return SocialPost The post.
	 */
	public static function lockPost( int|string $postId ): SocialPost
	{
		return SocialPost::query()->whereKey( $postId )->lockForUpdate()->firstOrFail();
	}
}
