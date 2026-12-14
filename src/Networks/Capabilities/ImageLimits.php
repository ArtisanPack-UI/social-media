<?php

/**
 * ImageLimits value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

use ArtisanPackUI\SocialMedia\Networks\Support\ArrayReader;
use InvalidArgumentException;

/**
 * A network's image limits.
 *
 * The byte and pixel ceilings are targets for the image preparer, not
 * rejections: an image is only reported when it can't be brought under them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class ImageLimits
{
	/**
	 * Creates the limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<string>  $mimeTypes     The image types the network accepts.
	 * @param  int           $maxBytes      The largest image file.
	 * @param  int|null      $maxPixels     The most pixels (width × height).
	 * @param  int|null      $maxDimension  The longest side, in pixels.
	 * @param  int|null      $gifMaxBytes   The largest GIF file, when lower than `maxBytes`.
	 * @param  int|null      $gifMaxPixels  The most pixels in a GIF, when lower than `maxPixels`.
	 */
	public function __construct(
		public array $mimeTypes,
		public int $maxBytes,
		public ?int $maxPixels = null,
		public ?int $maxDimension = null,
		public ?int $gifMaxBytes = null,
		public ?int $gifMaxPixels = null,
	) {
	}

	/**
	 * Rebuilds the limits from their serialized form. Unknown keys are ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The `media.images` part of serialized capabilities.
	 *
	 * @throws InvalidArgumentException When a value is missing or invalid.
	 *
	 * @return self The limits.
	 */
	public static function fromArray( array $data ): self
	{
		return new self(
			mimeTypes: ArrayReader::stringList( $data, 'mime_types', 'media.images.mime_types' ),
			maxBytes: ArrayReader::int( $data, 'max_bytes', 'media.images.max_bytes' ),
			maxPixels: ArrayReader::nullableInt( $data, 'max_pixels', 'media.images.max_pixels' ),
			maxDimension: ArrayReader::nullableInt( $data, 'max_dimension', 'media.images.max_dimension' ),
			gifMaxBytes: ArrayReader::nullableInt( $data, 'gif_max_bytes', 'media.images.gif_max_bytes' ),
			gifMaxPixels: ArrayReader::nullableInt( $data, 'gif_max_pixels', 'media.images.gif_max_pixels' ),
		);
	}

	/**
	 * Checks whether the network accepts an image type.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $mimeType  The MIME type, such as `image/png`.
	 *
	 * @return bool Whether it's accepted.
	 */
	public function accepts( string $mimeType ): bool
	{
		return in_array( strtolower( $mimeType ), array_map( 'strtolower', $this->mimeTypes ), true );
	}

	/**
	 * Serializes the limits.
	 *
	 * @since 1.0.0
	 *
	 * @return array{mime_types: list<string>, max_bytes: int, max_pixels: int|null, max_dimension: int|null, gif_max_bytes: int|null, gif_max_pixels: int|null} The limits.
	 */
	public function toArray(): array
	{
		return [
			'mime_types'     => $this->mimeTypes,
			'max_bytes'      => $this->maxBytes,
			'max_pixels'     => $this->maxPixels,
			'max_dimension'  => $this->maxDimension,
			'gif_max_bytes'  => $this->gifMaxBytes,
			'gif_max_pixels' => $this->gifMaxPixels,
		];
	}
}
