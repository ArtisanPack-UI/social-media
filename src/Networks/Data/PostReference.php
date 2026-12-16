<?php

/**
 * PostReference value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * Identifies a post on its network.
 *
 * `id` is the Mastodon status id, the Bluesky AT-URI or the Tumblr post id.
 * `meta` holds what threading needs beyond the id, such as the Bluesky `cid`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class PostReference
{
	/**
	 * Creates the post reference.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                     $id    The network's post id.
	 * @param  string|null                $url   The post's public http(s) URL, or null. The publisher drops any other scheme before storing it as `external_url`.
	 * @param  array<string, scalar>      $meta  Extra identifiers the network needs.
	 */
	public function __construct(
		public string $id,
		public ?string $url = null,
		public array $meta = [],
	) {
	}
}
