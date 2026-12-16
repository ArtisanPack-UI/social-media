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
 * An image that already fits is used as it is, except that EXIF, XMP, IPTC
 * and text metadata (GPS coordinates, camera serial numbers, captions) is
 * removed without re-encoding (MetadataStripper). One that doesn't fit is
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
	 * The most pixels an image may declare before it's decoded: 100 megapixels, the largest any bundled network accepts.
	 *
	 * The ceiling holds whatever the network's limits are, so a small file
	 * declaring huge dimensions (a decompression bomb) never reaches an image
	 * library. Larger images are `media_too_large`.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_DECODE_PIXELS = 100_000_000;

	/**
	 * The most pixels all of a GIF's frames may add up to before it's decoded: 400 megapixels.
	 *
	 * Opening an animated GIF expands every frame to the full canvas, so a
	 * small file with thousands of frames is a decompression bomb too.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_DECODE_FRAME_PIXELS = 400_000_000;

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
	 * Removes metadata from images that already fit.
	 *
	 * @since 1.0.0
	 *
	 * @var MetadataStripper
	 */
	protected MetadataStripper $stripper;

	/**
	 * Creates the preparer.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<ImageEngine>|null  $engines  The engines to try, in order. Null means Imagick, then GD.
	 */
	public function __construct( ?array $engines = null )
	{
		$this->engines  = $engines ?? [ new ImagickImageEngine(), new GdImageEngine() ];
		$this->stripper = new MetadataStripper();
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
	 * When the image is re-encoded or its metadata is removed, the result is a
	 * new temporary file, and the caller deletes it after the upload. Otherwise
	 * it's the resolved file itself.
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

		if ( ! $this->safeToDecode( $path, $width, $height, $gif ) ) {
			throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
		}

		$fits = $bytes <= $maxBytes && $this->fitScale( $width, $height, $pixels, $limits->maxDimension ) >= 1.0;

		if ( $fits && ! $this->isRotated( $path, $mime ) ) {
			$stripped = $this->withoutMetadata( $path, $mime, $altText, $width, $height, $bytes );

			if ( null !== $stripped ) {
				return $stripped;
			}
		}

		$engine = $this->engineFor( $mime );

		if ( null === $engine ) {
			if ( $fits ) {
				return $this->withoutMetadata( $path, $mime, $altText, $width, $height, $bytes ) ?? new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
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
					return $this->withoutMetadata( $path, $mime, $altText, $width, $height, $bytes ) ?? new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
				}

				throw MediaPreparationException::make( Violation::MEDIA_TOO_LARGE, limit: $maxBytes, actual: $bytes );
			}

			return $this->encode( $image, $mime, $maxBytes, $pixels, $limits->maxDimension, $altText, $bytes );
		} finally {
			$image->close();
		}
	}

	/**
	 * Copies an image that already fits without its EXIF, XMP and text metadata.
	 *
	 * The metadata is removed without re-encoding (MetadataStripper), so the
	 * image keeps its quality and dimensions, and location data never leaves
	 * the server.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $path     The file.
	 * @param  string       $mime     Its type.
	 * @param  string|null  $altText  The alt text.
	 * @param  int          $width    Its width.
	 * @param  int          $height   Its height.
	 * @param  int          $bytes    Its size.
	 *
	 * @return PreparedMedia|null The file itself when it carries no metadata, a new temporary file without it, or null when its structure can't be read and it has to be re-encoded instead.
	 */
	protected function withoutMetadata( string $path, string $mime, ?string $altText, int $width, int $height, int $bytes ): ?PreparedMedia
	{
		$contents = @file_get_contents( $path );

		if ( ! is_string( $contents ) ) {
			return null;
		}

		try {
			$stripped = $this->stripper->strip( $contents, $mime );
		} catch ( RuntimeException ) {
			return null;
		}

		if ( null === $stripped ) {
			return new PreparedMedia( $path, $mime, $altText, $width, $height, $bytes );
		}

		$output = $this->temporaryFile();

		if ( false === @file_put_contents( $output, $stripped ) ) {
			@unlink( $output );

			return null;
		}

		return new PreparedMedia( $output, $mime, $altText, $width, $height, strlen( $stripped ) );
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
	 * Checks an image's declared size against the absolute decode ceilings.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path    The file.
	 * @param  int     $width   The width its header declares.
	 * @param  int     $height  The height its header declares.
	 * @param  bool    $gif     Whether it's a GIF.
	 *
	 * @return bool Whether it's within MAX_DECODE_PIXELS and, for a GIF, MAX_DECODE_FRAME_PIXELS.
	 */
	protected function safeToDecode( string $path, int $width, int $height, bool $gif ): bool
	{
		if ( $width <= 0 || $height <= 0 || $width * $height > self::MAX_DECODE_PIXELS ) {
			return false;
		}

		return ! $gif || $this->gifDecodePixels( $path, $width * $height ) <= self::MAX_DECODE_FRAME_PIXELS;
	}

	/**
	 * Adds up the pixels decoding every frame of a GIF allocates.
	 *
	 * Walks the GIF's blocks without decoding them. Each frame counts as the
	 * larger of its own size and the canvas, because opening an animation
	 * expands every frame to the canvas. A frame larger than MAX_DECODE_PIXELS
	 * makes the total exceed MAX_DECODE_FRAME_PIXELS. A file that ends early
	 * counts the frames read so far.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path    The GIF.
	 * @param  int     $canvas  The canvas's pixels.
	 *
	 * @return int The pixels.
	 */
	protected function gifDecodePixels( string $path, int $canvas ): int
	{
		$handle = @fopen( $path, 'rb' );

		if ( false === $handle ) {
			return $canvas;
		}

		try {
			$header = (string) fread( $handle, 13 );

			if ( 13 !== strlen( $header ) ) {
				return $canvas;
			}

			$flags = ord( $header[10] );

			if ( 0 !== ( $flags & 0x80 ) ) {
				fseek( $handle, 3 * ( 2 << ( $flags & 0x07 ) ), SEEK_CUR );
			}

			$total = 0;

			while ( ! feof( $handle ) && $total <= self::MAX_DECODE_FRAME_PIXELS ) {
				$block = fread( $handle, 1 );

				if ( false === $block || '' === $block || "\x3B" === $block ) {
					break;
				}

				if ( "\x21" === $block ) {
					fread( $handle, 1 );
					$this->skipSubBlocks( $handle );

					continue;
				}

				if ( "\x2C" !== $block ) {
					break;
				}

				$descriptor = (string) fread( $handle, 9 );

				if ( 9 !== strlen( $descriptor ) ) {
					break;
				}

				$size   = unpack( 'vleft/vtop/vwidth/vheight', $descriptor );
				$frame  = $size['width'] * $size['height'];
				$total += $frame > self::MAX_DECODE_PIXELS ? self::MAX_DECODE_FRAME_PIXELS + 1 : max( $frame, $canvas );
				$flags  = ord( $descriptor[8] );

				if ( 0 !== ( $flags & 0x80 ) ) {
					fseek( $handle, 3 * ( 2 << ( $flags & 0x07 ) ), SEEK_CUR );
				}

				fread( $handle, 1 );
				$this->skipSubBlocks( $handle );
			}

			return max( $total, $canvas );
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Skips a GIF's data sub-blocks, up to and including the terminator.
	 *
	 * @since 1.0.0
	 *
	 * @param  resource  $handle  The open GIF, at the first sub-block.
	 *
	 * @return void
	 */
	protected function skipSubBlocks( mixed $handle ): void
	{
		while ( true ) {
			$length = fread( $handle, 1 );

			if ( false === $length || '' === $length || "\x00" === $length ) {
				return;
			}

			fseek( $handle, ord( $length ), SEEK_CUR );
		}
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
