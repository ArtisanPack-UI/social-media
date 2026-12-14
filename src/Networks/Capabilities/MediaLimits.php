<?php

/**
 * MediaLimits value object.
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
 * A network's media limits. v1.1 adds a nullable `video` group alongside `images`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class MediaLimits
{
	/**
	 * Creates the limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  int            $maxItems  The most media items on one post.
	 * @param  ImageLimits    $images    The image limits.
	 * @param  AltTextLimits  $altText   The alt-text limit.
	 */
	public function __construct(
		public int $maxItems,
		public ImageLimits $images,
		public AltTextLimits $altText,
	) {
	}

	/**
	 * Rebuilds the limits from their serialized form. Unknown keys are ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The `media` part of serialized capabilities.
	 *
	 * @throws InvalidArgumentException When a value is missing or invalid.
	 *
	 * @return self The limits.
	 */
	public static function fromArray( array $data ): self
	{
		return new self(
			maxItems: ArrayReader::int( $data, 'max_items', 'media.max_items' ),
			images: ImageLimits::fromArray( ArrayReader::array( $data, 'images', 'media.images' ) ),
			altText: AltTextLimits::fromArray( ArrayReader::array( $data, 'alt_text', 'media.alt_text' ) ),
		);
	}

	/**
	 * Serializes the limits.
	 *
	 * @since 1.0.0
	 *
	 * @return array{max_items: int, images: array<string, mixed>, alt_text: array{max_length: int, unit: string}} The limits.
	 */
	public function toArray(): array
	{
		return [
			'max_items' => $this->maxItems,
			'images'    => $this->images->toArray(),
			'alt_text'  => $this->altText->toArray(),
		];
	}
}
