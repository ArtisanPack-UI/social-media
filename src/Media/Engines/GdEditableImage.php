<?php

/**
 * GdEditableImage.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media\Engines;

use GdImage;
use RuntimeException;

/**
 * An image opened with GD.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class GdEditableImage implements EditableImage
{
	/**
	 * Creates the image.
	 *
	 * @since 1.0.0
	 *
	 * @param  GdImage|null  $image     The upright, true-color image.
	 * @param  bool          $animated  Whether the source file had more than one frame.
	 */
	public function __construct( protected ?GdImage $image, protected bool $animated = false )
	{
	}

	/**
	 * Gets the width.
	 *
	 * @since 1.0.0
	 *
	 * @return int The width in pixels.
	 */
	public function width(): int
	{
		return imagesx( $this->gd() );
	}

	/**
	 * Gets the height.
	 *
	 * @since 1.0.0
	 *
	 * @return int The height in pixels.
	 */
	public function height(): int
	{
		return imagesy( $this->gd() );
	}

	/**
	 * Checks whether the source file had more than one frame.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's animated.
	 */
	public function animated(): bool
	{
		return $this->animated;
	}

	/**
	 * Writes the image, resized. GD writes no metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $path     Where to write it.
	 * @param  string    $mime     The type to encode as.
	 * @param  int       $width    The width in pixels.
	 * @param  int       $height   The height in pixels.
	 * @param  int|null  $quality  The quality from 1 to 100, for JPEG and WebP.
	 *
	 * @throws RuntimeException When the image can't be written.
	 *
	 * @return void
	 */
	public function save( string $path, string $mime, int $width, int $height, ?int $quality ): void
	{
		$source = $this->gd();
		$mime   = strtolower( $mime );
		$target = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );

		if ( ! $target instanceof GdImage ) {
			throw new RuntimeException( 'GD couldn\'t create the resized image.' );
		}

		if ( 'image/jpeg' === $mime ) {
			imagefill( $target, 0, 0, (int) imagecolorallocate( $target, 255, 255, 255 ) );
		} else {
			imagealphablending( $target, false );
			imagesavealpha( $target, true );
			imagefill( $target, 0, 0, (int) imagecolorallocatealpha( $target, 0, 0, 0, 127 ) );
		}

		imagecopyresampled( $target, $source, 0, 0, 0, 0, imagesx( $target ), imagesy( $target ), imagesx( $source ), imagesy( $source ) );

		$quality = max( 1, min( 100, $quality ?? 90 ) );

		$written = match ( $mime ) {
			'image/jpeg' => imagejpeg( $target, $path, $quality ),
			'image/png'  => imagepng( $target, $path, 9 ),
			'image/gif'  => imagegif( $target, $path ),
			'image/webp' => imagewebp( $target, $path, $quality ),
			default      => false,
		};

		unset( $target );

		if ( true !== $written ) {
			throw new RuntimeException( sprintf( 'GD couldn\'t write a %s image.', $mime ) );
		}
	}

	/**
	 * Frees the image.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function close(): void
	{
		$this->image = null;
	}

	/**
	 * Gets the open image.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the image was closed.
	 *
	 * @return GdImage The image.
	 */
	protected function gd(): GdImage
	{
		if ( null === $this->image ) {
			throw new RuntimeException( 'The image was closed.' );
		}

		return $this->image;
	}
}
