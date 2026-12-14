<?php

/**
 * PostMetrics value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * A post's engagement counts. `null` means the network doesn't report the value,
 * never 0. Tumblr reports `notes` only.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class PostMetrics
{
	/**
	 * Creates the post metrics.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null  $likes    Likes or favorites.
	 * @param  int|null  $reposts  Reposts or boosts.
	 * @param  int|null  $replies  Replies.
	 * @param  int|null  $quotes   Quote posts.
	 * @param  int|null  $notes    Tumblr notes.
	 */
	public function __construct(
		public ?int $likes = null,
		public ?int $reposts = null,
		public ?int $replies = null,
		public ?int $quotes = null,
		public ?int $notes = null,
	) {
	}
}
