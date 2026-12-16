<?php

/**
 * ImageEngine contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media\Engines;

use RuntimeException;

/**
 * An image library the image preparer resizes and re-encodes with: GD or Imagick.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
interface ImageEngine
{
	/**
	 * Checks whether the library is installed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it can be used.
	 */
	public function available(): bool;

	/**
	 * Checks whether the library can both read and write an image type.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $mime  The MIME type.
	 *
	 * @return bool Whether it can.
	 */
	public function supports( string $mime ): bool;

	/**
	 * Checks whether a resized animated image keeps its animation.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it does. GD keeps only the first frame.
	 */
	public function keepsAnimation(): bool;

	/**
	 * Opens an image, turned upright when its EXIF orientation says so.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 * @param  string  $mime  Its MIME type.
	 *
	 * @throws RuntimeException When the file can't be read.
	 *
	 * @return EditableImage The image.
	 */
	public function open( string $path, string $mime ): EditableImage;
}
