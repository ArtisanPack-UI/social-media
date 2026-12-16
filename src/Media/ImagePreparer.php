<?php

/**
 * ImagePreparer.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Media\Engines\EditableImage;
use ArtisanPackUI\SocialMedia\Media\Engines\GdImageEngine;
use ArtisanPackUI\SocialMedia\Media\Engines\ImageEngine;
use ArtisanPackUI\SocialMedia\Media\Engines\ImagickImageEngine;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use RuntimeException;

/**
 * Brings an image under a network's byte and pixel ceilings before upload.
 *
 * An image that already fits is used as it is. One that doesn't is
 * downscaled to the pixel and per-side limits, then re-encoded in its own
 * type, lowering the quality of JPEG and WebP first and the size after, until
 * the file fits. A JPEG with an EXIF rotation is re-encoded upright, so it
 * shows the same way on every network. Re-encoded files carry no metadata.
 *
 * Imagick is used when it handles the type, else GD. GD keeps only the first
 * frame of an animated GIF, so an animated GIF over the limits needs Imagick.
 * An image that can't be brought under the limits is `media_too_large`. One
 * the network doesn't accept, or that isn't an image at all, is
 * `media_type_unsupported`: types are never converted. The type is read from
 * the file itself, not taken from the resolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class ImagePreparer
{
	/**
	 * The largest link-card thumbnail, in bytes. Bluesky's external embed limit.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const THUMBNAIL_MAX_BYTES = 1_000_000;

	/**
	 * The qualities tried for JPEG and WebP before the image is made smaller.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	protected const QUALITIES = [ 85, 75, 65 ];

	/**
	 * The most encodes tried before giving up.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const MAX_ATTEMPTS = 12;

	/**
	 * The shortest a longest side may become before giving up.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const MIN_SIDE = 32;

	/**
	 * The engines to try, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<ImageEngine>
	 */
	protected array $engines;

	/**
	 * Creates the preparer.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<ImageEngine>|null  $engines  The engines to try, in order. Null means Imagick, then GD.
	 */
	public function __construct( ?array $engines = null )
	{
		$this->engines = $engines ?? [ new ImagickImageEngine(), new GdImageEngine() ];
	}

	/**
	 * Gets the limits a link-card thumbnail is prepared to: the network's image limits, capped at THUMBNAIL_MAX_BYTES.
	 *
	 * @since 1.0.0
	 *
	 * @param  ImageLimits  $limits  The network's image limits.
	 *
	 * @return ImageLimits The thumbnail limits.
	 */
	public static function thumbnailLimits( ImageLimits $limits ): ImageLimits
	{
		return new ImageLimits(
			mimeTypes: $limits->mimeTypes,
			maxBytes: min( $limits->maxBytes, self::THUMBNAIL_MAX_BYTES ),
			maxPixels: $limits->maxPixels,
			maxDimension: $limits->maxDimension,
			gifMaxBytes: min( $limits->gifMaxBytes ?? $limits->maxBytes, self::THUMBNAIL_MAX_BYTES ),
			gifMaxPixels: $limits->gifMaxPixels,
		);
	}

	/**
	 * Prepares an image for a network.
	 *
	 * When the image is re-encoded, the result is a new temporary file, and the
	 * caller deletes it after the upload. Otherwise it's the resolved file itself.
	 *
	 * @since 1.0.0
	 *
	 * @param  ResolvedMedia  $media    The resolved image.
	 * @param  ImageLimits    $limits   The network's image limits.
	 * @param  string|null    $altText  The alt text to send with it.
	 *
	 * @throws MediaPreparationException When the file is missing, its type isn't accepted, or it can't be brought under the limits.
	 *
	 * @return PreparedMedia The image, within the limits.
	 */
	public function prepare( ResolvedMedia $media, ImageLimits $limits, ?string $altText = null ): PreparedMedia
	{
		$path = $media->path;

		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			throw MediaPreparationException::make( Violation::MEDIA_NOT_FOUND );
		}

		$info = @getimagesize( $path );

		if ( false === $info || ! $limits->accepts( $info['mime'] ) ) {
			throw MediaPreparationException::make( Violation::MEDIA_TYPE_UNSUPPORTED );
		}

		$mime     = strtolower( $info['mime'] );
		$width    = (int) $info[0];
		$height   = (int) $info[1];
		$bytes    = (int) filesize( $path );
		$gif      = 'image/gif' === $mime;
		$maxBytes = $gif && null !== $limits->gifMaxBytes ? min( $limits->maxBytes, $limits->gifMaxBytes ) : $limits->maxBytes;
		$pixels   = $this->maxPixels( $limits, $gif );

		$fits = $bytes <= $maxBytes && $this->fitScale( $width, $height, $pixels, $limits->maxDimension ) >= 1.0;

		if ( $fits && ! $this->isRotated( $path, $mime ) ) {
			return new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
		}

		$engine = $this->engineFor( $mime );

		if ( null === $engine ) {
			if ( $fits ) {
				return new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
			}

			throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
		}

		try {
			$image = $engine->open( $path, $mime );
		} catch ( RuntimeException ) {
			throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
		}

		try {
			if ( $image->animated() && ! $engine->keepsAnimation() ) {
				if ( $fits ) {
					return new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
				}

				throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
			}

			return $this->encode( $image, $mime, $maxBytes, $pixels, $limits->maxDimension, $altText, $bytes );
		} finally {
			$image->close();
		}
	}

	/**
	 * Re-encodes an open image until it fits.
	 *
	 * @since 1.0.0
	 *
	 * @param  EditableImage  $image         The upright image.
	 * @param  string         $mime          Its type, which the result keeps.
	 * @param  int            $maxBytes      The byte ceiling.
	 * @param  int|null       $maxPixels     The pixel ceiling.
	 * @param  int|null       $maxDimension  The per-side ceiling.
	 * @param  string|null    $altText       The alt text.
	 * @param  int            $bytes         The source's size, for the violation.
	 *
	 * @throws MediaPreparationException When it can't be made to fit.
	 *
	 * @return PreparedMedia The re-encoded image, in a new temporary file.
	 */
	protected function encode( EditableImage $image, string $mime, int $maxBytes, ?int $maxPixels, ?int $maxDimension, ?string $altText, int $bytes ): PreparedMedia
	{
		$sourceWidth  = $image->width();
		$sourceHeight = $image->height();
		$scale        = min( 1.0, $this->fitScale( $sourceWidth, $sourceHeight, $maxPixels, $maxDimension ) );
		$lossy        = in_array( $mime, [ 'image/jpeg', 'image/webp' ], true );
		$step         = 0;
		$output       = $this->temporaryFile();

		for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++ ) {
			[ $width, $height ] = $this->dimensions( $sourceWidth, $sourceHeight, $scale, $maxPixels, $maxDimension );

			try {
				$image->save( $output, $mime, $width, $height, $lossy ? self::QUALITIES[ $step ] : null );
			} catch ( RuntimeException ) {
				break;
			}

			clearstatcache( true, $output );
			$size = (int) filesize( $output );

			if ( $size > 0 && $size <= $maxBytes ) {
				return new PreparedMedia( $output, $mime, $altText, $width, $height, $size );
			}

			if ( $lossy && $step < count( self::QUALITIES ) - 1 ) {
				$step++;

				continue;
			}

			$scale *= max( 0.5, min( 0.9, sqrt( $maxBytes / max( 1, $size ) ) * 0.95 ) );

			if ( max( $sourceWidth, $sourceHeight ) * $scale < self::MIN_SIDE ) {
				break;
			}
		}

		@unlink( $output );

		throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
	}

	/**
	 * Gets the pixel ceiling for an image type.
	 *
	 * @since 1.0.0
	 *
	 * @param  ImageLimits  $limits  The limits.
	 * @param  bool         $gif     Whether the image is a GIF.
	 *
	 * @return int|null The ceiling, or null for none.
	 */
	protected function maxPixels( ImageLimits $limits, bool $gif ): ?int
	{
		$ceilings = array_filter( [ $limits->maxPixels, $gif ? $limits->gifMaxPixels : null ], static fn ( ?int $ceiling ): bool => null !== $ceiling );

		return [] === $ceilings ? null : min( $ceilings );
	}

	/**
	 * Gets the scale that brings an image within the pixel and per-side ceilings.
	 *
	 * @since 1.0.0
	 *
	 * @param  int       $width         The width.
	 * @param  int       $height        The height.
	 * @param  int|null  $maxPixels     The pixel ceiling.
	 * @param  int|null  $maxDimension  The per-side ceiling.
	 *
	 * @return float The scale. 1 or more means it already fits.
	 */
	protected function fitScale( int $width, int $height, ?int $maxPixels, ?int $maxDimension ): float
	{
		$scale = 1.0;

		if ( null !== $maxDimension && max( $width, $height ) > $maxDimension ) {
			$scale = min( $scale, $maxDimension / max( $width, $height ) );
		}

		if ( null !== $maxPixels && $width * $height > $maxPixels ) {
			$scale = min( $scale, sqrt( $maxPixels / ( $width * $height ) ) );
		}

		return $scale;
	}

	/**
	 * Gets whole-pixel dimensions at a scale, kept within the ceilings despite rounding.
	 *
	 * @since 1.0.0
	 *
	 * @param  int       $width         The source width.
	 * @param  int       $height        The source height.
	 * @param  float     $scale         The scale.
	 * @param  int|null  $maxPixels     The pixel ceiling.
	 * @param  int|null  $maxDimension  The per-side ceiling.
	 *
	 * @return array{0: int, 1: int} The width and height.
	 */
	protected function dimensions( int $width, int $height, float $scale, ?int $maxPixels, ?int $maxDimension ): array
	{
		do {
			$scaledWidth  = max( 1, (int) floor( $width * $scale ) );
			$scaledHeight = max( 1, (int) floor( $height * $scale ) );
			$scale *= 0.999;
		} while (
			( null !== $maxPixels && $scaledWidth * $scaledHeight > $maxPixels && $scaledWidth * $scaledHeight > 1 )
			|| ( null !== $maxDimension && max( $scaledWidth, $scaledHeight ) > $maxDimension && max( $scaledWidth, $scaledHeight ) > 1 )
		);

		return [ $scaledWidth, $scaledHeight ];
	}

	/**
	 * Checks whether a JPEG's EXIF orientation turns it, so it should be re-encoded upright.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 * @param  string  $mime  Its type.
	 *
	 * @return bool Whether it's turned. False when the exif extension isn't installed.
	 */
	protected function isRotated( string $path, string $mime ): bool
	{
		if ( 'image/jpeg' !== $mime || ! function_exists( 'exif_read_data' ) ) {
			return false;
		}

		$exif        = @exif_read_data( $path );
		$orientation = is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1;

		return is_int( $orientation ) && $orientation > 1 && $orientation <= 8;
	}

	/**
	 * Finds the first installed engine that handles a type.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $mime  The type.
	 *
	 * @return ImageEngine|null The engine, or null when none does.
	 */
	protected function engineFor( string $mime ): ?ImageEngine
	{
		foreach ( $this->engines as $engine ) {
			if ( $engine->available() && $engine->supports( $mime ) ) {
				return $engine;
			}
		}

		return null;
	}

	/**
	 * Creates an empty temporary file for a re-encoded image.
	 *
	 * @since 1.0.0
	 *
	 * @throws MediaPreparationException When no temporary file can be created.
	 *
	 * @return string Its path.
	 */
	protected function temporaryFile(): string
	{
		$path = tempnam( sys_get_temp_dir(), 'social-media-' );

		if ( false === $path ) {
			throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE );
		}

		return $path;
	}
}
