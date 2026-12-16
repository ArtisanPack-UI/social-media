<?php

/**
 * EditableImage contract.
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
 * An image opened by an ImageEngine, which can be saved at any size as often as needed.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
interface EditableImage
{
	/**
	 * Gets the upright width.
	 *
	 * @since 1.0.0
	 *
	 * @return int The width in pixels.
	 */
	public function width(): int;

	/**
	 * Gets the upright height.
	 *
	 * @since 1.0.0
	 *
	 * @return int The height in pixels.
	 */
	public function height(): int;

	/**
	 * Checks whether the image has more than one frame.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's animated.
	 */
	public function animated(): bool;

	/**
	 * Writes the image, resized, without its metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $path     Where to write it.
	 * @param  string    $mime     The type to encode as.
	 * @param  int       $width    The width in pixels.
	 * @param  int       $height   The height in pixels.
	 * @param  int|null  $quality  The quality from 1 to 100, for lossy types.
	 *
	 * @throws RuntimeException When the image can't be written.
	 *
	 * @return void
	 */
	public function save( string $path, string $mime, int $width, int $height, ?int $quality ): void;

	/**
	 * Frees the image's memory.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function close(): void;
}
