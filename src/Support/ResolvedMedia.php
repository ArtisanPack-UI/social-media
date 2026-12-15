<?php

/**
 * ResolvedMedia value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Support;

/**
 * A host media item resolved to a local file, as a MediaResolver returns it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class ResolvedMedia
{
	/**
	 * Creates the resolved media.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $path       A readable local file path.
	 * @param  string       $mime       The MIME type, such as `image/png`.
	 * @param  string|null  $altText    The default alt text. A segment's own alt text wins.
	 * @param  int          $width      The width in pixels, or 0 when unknown. The image preparer reads the real size from the file.
	 * @param  int          $height     The height in pixels, or 0 when unknown.
	 * @param  bool         $temporary  Whether the package deletes the file after the upload, as for a download from a remote disk.
	 */
	public function __construct(
		public string $path,
		public string $mime,
		public ?string $altText = null,
		public int $width = 0,
		public int $height = 0,
		public bool $temporary = false,
	) {
	}
}
