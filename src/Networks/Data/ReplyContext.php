<?php

/**
 * ReplyContext value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * Where a reply goes in its thread. Mastodon uses `parent` only; Bluesky needs both.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class ReplyContext
{
	/**
	 * Creates the reply context.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $root    The thread's first post.
	 * @param  PostReference  $parent  The post being replied to.
	 */
	public function __construct(
		public PostReference $root,
		public PostReference $parent,
	) {
	}
}
