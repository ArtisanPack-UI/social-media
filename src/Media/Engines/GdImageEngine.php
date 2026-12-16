<?php

/**
 * GdImageEngine.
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
 * Resizes and re-encodes images with GD.
 *
 * GD reads only the first frame of an animated GIF, so it never keeps an
 * animation. Which types it handles depends on how PHP was built: a GD
 * without JPEG or WebP support simply doesn't support those types.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class GdImageEngine implements ImageEngine
{
	/**
	 * The most memory a decode may need when PHP has no memory limit: 2 GiB.
	 *
	 * Without a limit, a decompression bomb would otherwise run the worker
	 * into the operating system's out-of-memory killer.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const UNLIMITED_MEMORY_CAP = 2_147_483_648;

	/**
	 * Each type's GD type flag, reader and writer.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, array{0: string, 1: string, 2: string}>
	 */
	protected const TYPES = [
		'image/jpeg' => [ 'IMG_JPG', 'imagecreatefromjpeg', 'imagejpeg' ],
		'image/png'  => [ 'IMG_PNG', 'imagecreatefrompng', 'imagepng' ],
		'image/gif'  => [ 'IMG_GIF', 'imagecreatefromgif', 'imagegif' ],
		'image/webp' => [ 'IMG_WEBP', 'imagecreatefromwebp', 'imagewebp' ],
	];

	/**
	 * Checks whether GD is installed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it is.
	 */
	public function available(): bool
	{
		return extension_loaded( 'gd' ) && function_exists( 'imagetypes' );
	}

	/**
	 * Checks whether this GD build can read and write a type.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $mime  The MIME type.
	 *
	 * @return bool Whether it can.
	 */
	public function supports( string $mime ): bool
	{
		$type = self::TYPES[ strtolower( $mime ) ] ?? null;

		if ( null === $type || ! $this->available() || ! defined( $type[0] ) ) {
			return false;
		}

		return 0 !== ( imagetypes() & constant( $type[0] ) ) && function_exists( $type[1] ) && function_exists( $type[2] );
	}

	/**
	 * GD never keeps an animation.
	 *
	 * @since 1.0.0
	 *
	 * @return bool False.
	 */
	public function keepsAnimation(): bool
	{
		return false;
	}

	/**
	 * Opens an image, applying a JPEG's EXIF orientation when the exif extension can read it.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 * @param  string  $mime  Its MIME type.
	 *
	 * @throws RuntimeException When GD can't read it.
	 *
	 * @return EditableImage The image.
	 */
	public function open( string $path, string $mime ): EditableImage
	{
		$mime = strtolower( $mime );

		if ( ! $this->supports( $mime ) ) {
			throw new RuntimeException( sprintf( 'GD can\'t read %s images.', $mime ) );
		}

		$this->ensureMemoryFor( $path );

		$reader = self::TYPES[ $mime ][1];
		$image  = @$reader( $path );

		if ( ! $image instanceof GdImage ) {
			throw new RuntimeException( sprintf( 'GD couldn\'t read the image at %s.', $path ) );
		}

		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}

		$image = $this->orient( $image, 'image/jpeg' === $mime ? $this->orientation( $path ) : 1 );

		return new GdEditableImage( $image, 'image/gif' === $mime && $this->gifIsAnimated( $path ) );
	}

	/**
	 * Refuses to decode an image that would run PHP out of memory.
	 *
	 * Running out of memory is a fatal error that can't be caught, so a small
	 * file declaring huge dimensions (a decompression bomb) would kill the
	 * worker. The decoded size is estimated from the header before decoding:
	 * the source, a resized copy and a rotated copy, at 4 bytes per pixel plus
	 * overhead. With no memory limit, UNLIMITED_MEMORY_CAP is the ceiling.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 *
	 * @throws RuntimeException When the image wouldn't fit in the memory that's left.
	 *
	 * @return void
	 */
	protected function ensureMemoryFor( string $path ): void
	{
		$info  = @getimagesize( $path );
		$limit = $this->memoryLimit();

		if ( false === $info ) {
			return;
		}

		$needed    = (int) ceil( $info[0] * $info[1] * 4 * 2.5 );
		$available = null === $limit ? self::UNLIMITED_MEMORY_CAP : $limit - memory_get_usage();

		if ( $needed > $available ) {
			throw new RuntimeException( sprintf( 'Decoding a %d × %d image needs more memory than PHP has left.', $info[0], $info[1] ) );
		}
	}

	/**
	 * Gets PHP's memory limit in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null The limit, or null when there's none.
	 */
	protected function memoryLimit(): ?int
	{
		$value = trim( (string) ini_get( 'memory_limit' ) );

		if ( '' === $value || '-1' === $value ) {
			return null;
		}

		$number = (int) $value;

		return match ( strtolower( substr( $value, -1 ) ) ) {
			'g'     => $number * 1024 ** 3,
			'm'     => $number * 1024 ** 2,
			'k'     => $number * 1024,
			default => $number,
		};
	}

	/**
	 * Reads a JPEG's EXIF orientation.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 *
	 * @return int The orientation, 1 to 8. 1 when it's missing or unreadable.
	 */
	protected function orientation( string $path ): int
	{
		if ( ! function_exists( 'exif_read_data' ) ) {
			return 1;
		}

		$exif        = @exif_read_data( $path );
		$orientation = is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1;

		return is_int( $orientation ) && $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
	}

	/**
	 * Turns an image upright for its EXIF orientation.
	 *
	 * @since 1.0.0
	 *
	 * @param  GdImage  $image        The image.
	 * @param  int      $orientation  The EXIF orientation.
	 *
	 * @return GdImage The upright image.
	 */
	protected function orient( GdImage $image, int $orientation ): GdImage
	{
		$angle = match ( $orientation ) {
			3, 4    => 180,
			5, 6    => 270,
			7, 8    => 90,
			default => 0,
		};

		if ( 0 !== $angle ) {
			$rotated = imagerotate( $image, $angle, 0 );

			if ( $rotated instanceof GdImage ) {
				$image = $rotated;
			}
		}

		if ( in_array( $orientation, [ 2, 4, 5, 7 ], true ) ) {
			imageflip( $image, IMG_FLIP_HORIZONTAL );
		}

		return $image;
	}

	/**
	 * Checks whether a GIF has more than one frame.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 *
	 * @return bool Whether it's animated.
	 */
	protected function gifIsAnimated( string $path ): bool
	{
		$data = @file_get_contents( $path );

		if ( ! is_string( $data ) ) {
			return false;
		}

		return preg_match_all( '#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $data ) > 1;
	}
}
