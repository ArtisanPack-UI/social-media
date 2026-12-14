<?php

/**
 * AccountMetrics value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * An account's counts. `null` means the network doesn't report the value, never 0.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class AccountMetrics
{
	/**
	 * Creates the account metrics.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null  $followers  Follower count.
	 * @param  int|null  $following  Following count.
	 * @param  int|null  $posts      Post count.
	 */
	public function __construct(
		public ?int $followers = null,
		public ?int $following = null,
		public ?int $posts = null,
	) {
	}
}
