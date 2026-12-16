<?php

/**
 * ImagickEditableImage.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media\Engines;

use Imagick;
use ImagickException;
use RuntimeException;

/**
 * An image opened with Imagick. A GIF holds every frame, coalesced.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class ImagickEditableImage implements EditableImage
{
	/**
	 * Creates the image.
	 *
	 * @since 1.0.0
	 *
	 * @param  Imagick|null  $image  The upright image, with every frame.
	 */
	public function __construct( protected ?Imagick $image )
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
		return $this->imagick()->getImageWidth();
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
		return $this->imagick()->getImageHeight();
	}

	/**
	 * Checks whether the image has more than one frame.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's animated.
	 */
	public function animated(): bool
	{
		return $this->imagick()->getNumberImages() > 1;
	}

	/**
	 * Writes the image, resized, with every frame and without metadata.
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
		$format = ImagickImageEngine::FORMATS[ strtolower( $mime ) ] ?? null;

		if ( null === $format ) {
			throw new RuntimeException( sprintf( 'Imagick can\'t write %s images.', $mime ) );
		}

		$copy = clone $this->imagick();

		try {
			$width  = max( 1, $width );
			$height = max( 1, $height );

			foreach ( $copy as $frame ) {
				$frame->resizeImage( $width, $height, Imagick::FILTER_LANCZOS, 1 );
				$frame->setImagePage( $width, $height, 0, 0 );
				$frame->setImageFormat( $format );
				$frame->stripImage();

				if ( null !== $quality && in_array( $format, [ 'JPEG', 'WEBP' ], true ) ) {
					$frame->setImageCompressionQuality( max( 1, min( 100, $quality ) ) );
				}
			}

			if ( 'PNG' === $format ) {
				$copy->setOption( 'png:compression-level', '9' );
			}

			if ( $copy->getNumberImages() > 1 ) {
				$frames = $copy->deconstructImages();
				$frames->writeImages( $format . ':' . $path, true );
				$frames->clear();
			} else {
				$copy->writeImage( $format . ':' . $path );
			}
		} catch ( ImagickException $exception ) {
			throw new RuntimeException( sprintf( 'Imagick couldn\'t write a %s image: %s', $mime, $exception->getMessage() ), 0, $exception );
		} finally {
			$copy->clear();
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
		$this->image?->clear();
		$this->image = null;
	}

	/**
	 * Gets the open image.
	 *
	 * @since 1.0.0
	 *
	 * @throws RuntimeException When the image was closed.
	 *
	 * @return Imagick The image.
	 */
	protected function imagick(): Imagick
	{
		if ( null === $this->image ) {
			throw new RuntimeException( 'The image was closed.' );
		}

		return $this->image;
	}
}
