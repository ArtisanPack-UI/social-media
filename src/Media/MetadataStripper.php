<?php

/**
 * MetadataStripper.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use RuntimeException;

/**
 * Removes EXIF, XMP, IPTC and text metadata from an image without re-encoding it.
 *
 * Only the container is rewritten: the compressed image data is copied
 * byte for byte, so quality and dimensions never change.
 *
 * - JPEG: APP1 (EXIF and XMP), APP3 to APP13 (IPTC and others), APP15 and
 *   comment segments are dropped, and so is anything after the end-of-image
 *   marker (the extra images some phones append). APP0 (JFIF), APP2 ICC
 *   profiles and APP14 (Adobe color transform) are kept, because they change
 *   how the image looks. An EXIF orientation is kept in a minimal EXIF
 *   segment that holds nothing else, so a turned photo still shows upright.
 * - PNG: `eXIf`, `tEXt`, `zTXt`, `iTXt` and `tIME` chunks are dropped, and so
 *   is anything after `IEND`.
 * - WebP: `EXIF` and `XMP ` chunks are dropped and their `VP8X` flags cleared.
 * - GIF carries no location metadata, so it's left alone.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class MetadataStripper
{
	/**
	 * The PNG chunks that carry metadata.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected const PNG_METADATA_CHUNKS = [ 'eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME' ];

	/**
	 * The WebP chunks that carry metadata.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected const WEBP_METADATA_CHUNKS = [ 'EXIF', 'XMP ' ];

	/**
	 * The WebP `VP8X` flag bits for EXIF and XMP.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const WEBP_METADATA_FLAGS = 0x08 | 0x04;

	/**
	 * Removes an image's metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes  The image file's contents.
	 * @param  string  $mime   Its type, as read from the file.
	 *
	 * @throws RuntimeException When the file's structure can't be read.
	 *
	 * @return string|null The image without its metadata, or null when it carries none.
	 */
	public function strip( string $bytes, string $mime ): ?string
	{
		$stripped = match ( strtolower( $mime ) ) {
			'image/jpeg' => $this->jpeg( $bytes ),
			'image/png'  => $this->png( $bytes ),
			'image/webp' => $this->webp( $bytes ),
			default      => $bytes,
		};

		return $stripped === $bytes ? null : $stripped;
	}

	/**
	 * Rewrites a JPEG without its metadata segments.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes  The JPEG.
	 *
	 * @throws RuntimeException When the segments can't be read.
	 *
	 * @return string The JPEG without metadata.
	 */
	protected function jpeg( string $bytes ): string
	{
		$length = strlen( $bytes );

		if ( $length < 4 || "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
			throw new RuntimeException( 'The file is not a JPEG.' );
		}

		$output = "\xFF\xD8";
		$offset = 2;

		while ( $offset < $length ) {
			if ( "\xFF" !== $bytes[ $offset ] ) {
				throw new RuntimeException( 'The JPEG has a damaged segment.' );
			}

			while ( $offset < $length && "\xFF" === $bytes[ $offset ] ) {
				$offset++;
			}

			if ( $offset >= $length ) {
				break;
			}

			$marker = ord( $bytes[ $offset ] );
			$offset++;

			if ( 0xD9 === $marker ) {
				return $output . "\xFF\xD9";
			}

			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$output .= "\xFF" . chr( $marker );

				continue;
			}

			if ( $offset + 2 > $length ) {
				throw new RuntimeException( 'The JPEG ends inside a segment.' );
			}

			$size = ( ord( $bytes[ $offset ] ) << 8 ) | ord( $bytes[ $offset + 1 ] );

			if ( $size < 2 || $offset + $size > $length ) {
				throw new RuntimeException( 'The JPEG has a damaged segment length.' );
			}

			$segment = substr( $bytes, $offset + 2, $size - 2 );
			$offset += $size;

			if ( 0xDA === $marker ) {
				$end     = $this->scanEnd( $bytes, $offset );
				$output .= "\xFF\xDA" . pack( 'n', $size ) . $segment . substr( $bytes, $offset, $end - $offset );
				$offset  = $end;

				continue;
			}

			if ( $this->keepsJpegSegment( $marker, $segment ) ) {
				$output .= "\xFF" . chr( $marker ) . pack( 'n', $size ) . $segment;

				continue;
			}

			if ( 0xE1 === $marker && str_starts_with( $segment, "Exif\x00\x00" ) ) {
				$orientation = $this->exifOrientation( substr( $segment, 6 ) );

				if ( $orientation > 1 ) {
					$output .= $this->orientationSegment( $orientation );
				}
			}
		}

		throw new RuntimeException( 'The JPEG has no end-of-image marker.' );
	}

	/**
	 * Checks whether a JPEG segment is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param  int     $marker   The segment's marker.
	 * @param  string  $segment  Its payload.
	 *
	 * @return bool Whether it's kept.
	 */
	protected function keepsJpegSegment( int $marker, string $segment ): bool
	{
		return match ( true ) {
			0xE2 === $marker                       => str_starts_with( $segment, "ICC_PROFILE\x00" ),
			0xE0 === $marker, 0xEE === $marker     => true,
			0xFE === $marker                       => false,
			$marker >= 0xE1 && $marker <= 0xEF     => false,
			default                                => true,
		};
	}

	/**
	 * Finds where a JPEG scan's entropy-coded data ends.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes   The JPEG.
	 * @param  int     $offset  Where the scan's data starts.
	 *
	 * @throws RuntimeException When the data runs to the end of the file.
	 *
	 * @return int The offset of the next marker.
	 */
	protected function scanEnd( string $bytes, int $offset ): int
	{
		$length = strlen( $bytes );

		while ( true ) {
			$offset = strpos( $bytes, "\xFF", $offset );

			if ( false === $offset || $offset + 1 >= $length ) {
				throw new RuntimeException( 'The JPEG ends inside its image data.' );
			}

			$next = ord( $bytes[ $offset + 1 ] );

			if ( 0x00 === $next || 0xFF === $next || ( $next >= 0xD0 && $next <= 0xD7 ) ) {
				$offset += 0xFF === $next ? 1 : 2;

				continue;
			}

			return $offset;
		}
	}

	/**
	 * Reads the orientation from an EXIF block.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $tiff  The EXIF block, starting at its TIFF header.
	 *
	 * @return int The orientation, 1 to 8. 1 when it's missing or unreadable.
	 */
	protected function exifOrientation( string $tiff ): int
	{
		$order = substr( $tiff, 0, 2 );

		if ( 'II' !== $order && 'MM' !== $order ) {
			return 1;
		}

		$short = static fn ( int $at ): ?int => $at + 2 <= strlen( $tiff ) ? unpack( 'II' === $order ? 'v' : 'n', $tiff, $at )[1] : null;
		$long  = static fn ( int $at ): ?int => $at + 4 <= strlen( $tiff ) ? unpack( 'II' === $order ? 'V' : 'N', $tiff, $at )[1] : null;
		$ifd   = $long( 4 );
		$count = null === $ifd ? null : $short( $ifd );

		for ( $entry = 0; null !== $count && $entry < $count; $entry++ ) {
			$at = $ifd + 2 + $entry * 12;

			if ( 0x0112 === $short( $at ) && 3 === $short( $at + 2 ) ) {
				$value = $short( $at + 8 );

				return null !== $value && $value >= 1 && $value <= 8 ? $value : 1;
			}
		}

		return 1;
	}

	/**
	 * Builds an APP1 EXIF segment that holds only an orientation.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $orientation  The orientation, 2 to 8.
	 *
	 * @return string The segment, marker included.
	 */
	protected function orientationSegment( int $orientation ): string
	{
		$tiff = "MM\x00\x2A" . pack( 'N', 8 ) . pack( 'n', 1 ) . pack( 'nnNnn', 0x0112, 3, 1, $orientation, 0 ) . pack( 'N', 0 );
		$data = "Exif\x00\x00" . $tiff;

		return "\xFF\xE1" . pack( 'n', strlen( $data ) + 2 ) . $data;
	}

	/**
	 * Rewrites a PNG without its metadata chunks.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes  The PNG.
	 *
	 * @throws RuntimeException When the chunks can't be read.
	 *
	 * @return string The PNG without metadata.
	 */
	protected function png( string $bytes ): string
	{
		$length = strlen( $bytes );

		if ( "\x89PNG\r\n\x1A\n" !== substr( $bytes, 0, 8 ) ) {
			throw new RuntimeException( 'The file is not a PNG.' );
		}

		$output = substr( $bytes, 0, 8 );
		$offset = 8;

		while ( $offset + 12 <= $length ) {
			$size  = unpack( 'N', $bytes, $offset )[1];
			$type  = substr( $bytes, $offset + 4, 4 );
			$total = 12 + $size;

			if ( $offset + $total > $length ) {
				throw new RuntimeException( 'The PNG has a damaged chunk length.' );
			}

			if ( ! in_array( $type, self::PNG_METADATA_CHUNKS, true ) ) {
				$output .= substr( $bytes, $offset, $total );
			}

			$offset += $total;

			if ( 'IEND' === $type ) {
				return $output;
			}
		}

		throw new RuntimeException( 'The PNG has no IEND chunk.' );
	}

	/**
	 * Rewrites a WebP without its metadata chunks.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes  The WebP.
	 *
	 * @throws RuntimeException When the chunks can't be read.
	 *
	 * @return string The WebP without metadata.
	 */
	protected function webp( string $bytes ): string
	{
		$length = strlen( $bytes );

		if ( $length < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			throw new RuntimeException( 'The file is not a WebP.' );
		}

		$end    = min( $length, 8 + unpack( 'V', $bytes, 4 )[1] );
		$body   = '';
		$offset = 12;

		while ( $offset + 8 <= $end ) {
			$type  = substr( $bytes, $offset, 4 );
			$size  = unpack( 'V', $bytes, $offset + 4 )[1];
			$total = 8 + $size + ( $size % 2 );

			if ( $offset + 8 + $size > $end ) {
				throw new RuntimeException( 'The WebP has a damaged chunk length.' );
			}

			$chunk = substr( $bytes, $offset, $total );

			if ( 'VP8X' === $type && $size >= 1 ) {
				$chunk[8] = chr( ord( $chunk[8] ) & ~self::WEBP_METADATA_FLAGS );
			}

			if ( ! in_array( $type, self::WEBP_METADATA_CHUNKS, true ) ) {
				$body .= $chunk;
			}

			$offset += $total;
		}

		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}
}
