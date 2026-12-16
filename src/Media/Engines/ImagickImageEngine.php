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

use ArtisanPackUI\SocialMedia\Media\ImagePreparer;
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
	 * path (frame ranges, format prefixes). It's pinged first (probe()): a file
	 * ImageMagick reads as any format but the one $mime names, or one too large
	 * to decode safely, is refused before it's decoded. CMYK JPEGs are
	 * converted to sRGB.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 * @param  string  $mime  Its MIME type.
	 *
	 * @throws RuntimeException When Imagick can't read it, it isn't the type $mime names, or it's too large to decode.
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
			$this->probe( $handle, $path, $mime );

			$image = new Imagick();
			$image->readImageFile( $handle );

			if ( ! $this->isFormat( $image->getImageFormat(), $mime ) ) {
				$image->clear();

				throw new RuntimeException( sprintf( 'The image at %s is not a %s file.', basename( $path ), $mime ) );
			}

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
	 * Pings an image before it's decoded, refusing the wrong format and decompression bombs.
	 *
	 * The header's dimensions are checked with `getimagesize()` first, so the
	 * limit holds whatever width and height limits the host's ImageMagick
	 * policy sets. Pinging reads only the headers. ImageMagick picks a
	 * decoder from the bytes, not the type that was checked, so a file whose
	 * bytes it reads as
	 * another format (a polyglot, or a delegate-backed format such as SVG or
	 * PDF) is refused before any decoder runs. So is an image whose frames add
	 * up to more than ImagePreparer::MAX_DECODE_FRAME_PIXELS, or one frame of
	 * which is over ImagePreparer::MAX_DECODE_PIXELS. The handle is rewound
	 * afterward. Imagick's process-wide resource limits are left alone,
	 * because they would change them for the host app too.
	 *
	 * @since 1.0.0
	 *
	 * @param  resource  $handle  The open file.
	 * @param  string    $path    The file's path, for messages.
	 * @param  string    $mime    The type the file was checked to be.
	 *
	 * @throws RuntimeException When the file isn't that type or is too large to decode.
	 * @throws ImagickException When ImageMagick can't read the headers.
	 *
	 * @return void
	 */
	protected function probe( mixed $handle, string $path, string $mime ): void
	{
		$size = @getimagesize( $path );

		if ( is_array( $size ) && $size[0] * $size[1] > ImagePreparer::MAX_DECODE_PIXELS ) {
			throw new RuntimeException( sprintf( 'The image at %s is too large to decode.', basename( $path ) ) );
		}

		$probe = new Imagick();

		try {
			$probe->pingImageFile( $handle );

			if ( ! $this->isFormat( $probe->getImageFormat(), $mime ) ) {
				throw new RuntimeException( sprintf( 'The image at %s is not a %s file.', basename( $path ), $mime ) );
			}

			$total = 0;

			foreach ( $probe as $frame ) {
				$pixels = $frame->getImageWidth() * $frame->getImageHeight();
				$total += max( $pixels, $frame->getImagePage()['width'] * $frame->getImagePage()['height'] );

				if ( $pixels > ImagePreparer::MAX_DECODE_PIXELS || $total > ImagePreparer::MAX_DECODE_FRAME_PIXELS ) {
					throw new RuntimeException( sprintf( 'The image at %s is too large to decode.', basename( $path ) ) );
				}
			}
		} finally {
			$probe->clear();
			rewind( $handle );
		}
	}

	/**
	 * Checks whether an ImageMagick format is the one a type maps to.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $format  The format ImageMagick read.
	 * @param  string  $mime    The type.
	 *
	 * @return bool Whether they match. `JPG` counts as `JPEG`.
	 */
	protected function isFormat( string $format, string $mime ): bool
	{
		$format = strtoupper( $format );

		return ( self::FORMATS[ $mime ] ?? null ) === ( 'JPG' === $format ? 'JPEG' : $format );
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
