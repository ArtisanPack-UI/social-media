<?php

/**
 * TextLimits value object.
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
 * A network's text limits, and the counter that measures text against them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TextLimits
{
	/**
	 * Creates the limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $counter                The counting rule: `mastodon`, `bluesky`, `tumblr`, or the class name of your own TextCounter.
	 * @param  TextUnit  $unit                   The unit `maxLength` and `maxBlockLength` are counted in.
	 * @param  int|null  $maxLength              The longest text, or null for no practical limit.
	 * @param  int|null  $maxBytes               The most UTF-8 bytes of the text that's sent.
	 * @param  int|null  $maxBlockLength         The longest single line (text block).
	 * @param  int|null  $urlLength              The fixed weight of a URL.
	 * @param  bool      $emptyAllowedWithMedia  Whether a post with images may have no text.
	 */
	public function __construct(
		public string $counter,
		public TextUnit $unit,
		public ?int $maxLength = null,
		public ?int $maxBytes = null,
		public ?int $maxBlockLength = null,
		public ?int $urlLength = null,
		public bool $emptyAllowedWithMedia = true,
	) {
	}

	/**
	 * Rebuilds the limits from their serialized form. Unknown keys are ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The `text` part of serialized capabilities.
	 *
	 * @throws InvalidArgumentException When a value is missing or invalid.
	 *
	 * @return self The limits.
	 */
	public static function fromArray( array $data ): self
	{
		$unit = TextUnit::tryFrom( ArrayReader::string( $data, 'unit', 'text.unit' ) );

		if ( null === $unit ) {
			throw new InvalidArgumentException( 'Capability value [text.unit] is not a known text unit.' );
		}

		return new self(
			counter: ArrayReader::string( $data, 'counter', 'text.counter' ),
			unit: $unit,
			maxLength: ArrayReader::nullableInt( $data, 'max_length', 'text.max_length' ),
			maxBytes: ArrayReader::nullableInt( $data, 'max_bytes', 'text.max_bytes' ),
			maxBlockLength: ArrayReader::nullableInt( $data, 'max_block_length', 'text.max_block_length' ),
			urlLength: ArrayReader::nullableInt( $data, 'url_length', 'text.url_length' ),
			emptyAllowedWithMedia: ArrayReader::bool( $data, 'empty_allowed_with_media', 'text.empty_allowed_with_media', true ),
		);
	}

	/**
	 * Serializes the limits.
	 *
	 * @since 1.0.0
	 *
	 * @return array{counter: string, unit: string, max_length: int|null, max_bytes: int|null, max_block_length: int|null, url_length: int|null, empty_allowed_with_media: bool} The limits.
	 */
	public function toArray(): array
	{
		return [
			'counter'                  => $this->counter,
			'unit'                     => $this->unit->value,
			'max_length'               => $this->maxLength,
			'max_bytes'                => $this->maxBytes,
			'max_block_length'         => $this->maxBlockLength,
			'url_length'               => $this->urlLength,
			'empty_allowed_with_media' => $this->emptyAllowedWithMedia,
		];
	}
}
