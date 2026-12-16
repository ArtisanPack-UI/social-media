<?php

/**
 * ImagickImageEngine.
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
 * Resizes and re-encodes images with Imagick, keeping GIF animations.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class ImagickImageEngine implements ImageEngine
{
	/**
	 * Each type's ImageMagick format.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	public const FORMATS = [
		'image/jpeg' => 'JPEG',
		'image/png'  => 'PNG',
		'image/gif'  => 'GIF',
		'image/webp' => 'WEBP',
	];

	/**
	 * Checks whether Imagick is installed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it is.
	 */
	public function available(): bool
	{
		return extension_loaded( 'imagick' ) && class_exists( Imagick::class );
	}

	/**
	 * Checks whether this ImageMagick build handles a type.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $mime  The MIME type.
	 *
	 * @return bool Whether it does.
	 */
	public function supports( string $mime ): bool
	{
		$format = self::FORMATS[ strtolower( $mime ) ] ?? null;

		return null !== $format && $this->available() && [] !== Imagick::queryFormats( $format );
	}

	/**
	 * Imagick resizes every frame, so animations are kept.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True.
	 */
	public function keepsAnimation(): bool
	{
		return true;
	}

	/**
	 * Opens an image, coalescing a GIF's frames and turning other images upright.
	 *
	 * The file is read through a handle, so ImageMagick never interprets the
	 * path (frame ranges, format prefixes). It picks the decoder from the file's
	 * signature, which the image preparer has already checked is one of the
	 * types in FORMATS. CMYK JPEGs are converted to sRGB.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 * @param  string  $mime  Its MIME type.
	 *
	 * @throws RuntimeException When Imagick can't read it.
	 *
	 * @return EditableImage The image.
	 */
	public function open( string $path, string $mime ): EditableImage
	{
		$mime = strtolower( $mime );

		if ( ! $this->supports( $mime ) ) {
			throw new RuntimeException( sprintf( 'Imagick can\'t read %s images.', $mime ) );
		}

		$handle = @fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new RuntimeException( sprintf( 'Imagick couldn\'t open the image at %s.', $path ) );
		}

		try {
			$image = new Imagick();
			$image->readImageFile( $handle );

			if ( Imagick::COLORSPACE_CMYK === $image->getImageColorspace() ) {
				$image->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			}

			if ( 'image/gif' === $mime ) {
				$image = $image->coalesceImages();
			} else {
				$this->orient( $image );
			}

			return new ImagickEditableImage( $image );
		} catch ( ImagickException $exception ) {
			throw new RuntimeException( sprintf( 'Imagick couldn\'t read the image at %s: %s', $path, $exception->getMessage() ), 0, $exception );
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Turns an image upright for its EXIF orientation.
	 *
	 * @since 1.0.0
	 *
	 * @param  Imagick  $image  The image.
	 *
	 * @throws ImagickException When a transform fails.
	 *
	 * @return void
	 */
	protected function orient( Imagick $image ): void
	{
		$orientation = $image->getImageOrientation();
		$degrees     = match ( $orientation ) {
			Imagick::ORIENTATION_BOTTOMRIGHT, Imagick::ORIENTATION_BOTTOMLEFT => 180,
			Imagick::ORIENTATION_LEFTTOP, Imagick::ORIENTATION_RIGHTTOP       => 90,
			Imagick::ORIENTATION_RIGHTBOTTOM, Imagick::ORIENTATION_LEFTBOTTOM => 270,
			default                                                           => 0,
		};

		if ( 0 !== $degrees ) {
			$image->rotateImage( 'none', $degrees );
		}

		if ( in_array( $orientation, [ Imagick::ORIENTATION_TOPRIGHT, Imagick::ORIENTATION_BOTTOMLEFT, Imagick::ORIENTATION_LEFTTOP, Imagick::ORIENTATION_RIGHTBOTTOM ], true ) ) {
			$image->flopImage();
		}

		$image->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
	}
}
