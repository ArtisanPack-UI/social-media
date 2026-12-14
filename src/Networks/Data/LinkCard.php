<?php

/**
 * LinkCard value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * A link preview, built from a target's `link_preview`. Sent on segment 0 only.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class LinkCard
{
	/**
	 * Creates the link card.
	 *
	 * @since 1.0.0
	 *
	 * @param  string              $url          The linked URL.
	 * @param  string|null         $title        Preview title.
	 * @param  string|null         $description  Preview description.
	 * @param  PreparedMedia|null  $thumbnail    Preview image.
	 */
	public function __construct(
		public string $url,
		public ?string $title = null,
		public ?string $description = null,
		public ?PreparedMedia $thumbnail = null,
	) {
	}
}
