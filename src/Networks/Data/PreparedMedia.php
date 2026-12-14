<?php

/**
 * PreparedMedia value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * An image ready to upload, already within the network's limits.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class PreparedMedia
{
	/**
	 * Creates the prepared media.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $path     Readable local file path.
	 * @param  string       $mime     MIME type.
	 * @param  string|null  $altText  Alt text, if any.
	 * @param  int          $width    Width in pixels.
	 * @param  int          $height   Height in pixels.
	 * @param  int          $bytes    File size in bytes.
	 */
	public function __construct(
		public string $path,
		public string $mime,
		public ?string $altText,
		public int $width,
		public int $height,
		public int $bytes,
	) {
	}
}
