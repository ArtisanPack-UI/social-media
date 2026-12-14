<?php

/**
 * AltTextLimits value object.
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
 * A network's alt-text limit.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class AltTextLimits
{
	/**
	 * Creates the limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  int       $maxLength  The longest alt text.
	 * @param  TextUnit  $unit       The unit it's counted in.
	 */
	public function __construct(
		public int $maxLength,
		public TextUnit $unit,
	) {
	}

	/**
	 * Rebuilds the limit from its serialized form. Unknown keys are ignored.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The `media.alt_text` part of serialized capabilities.
	 *
	 * @throws InvalidArgumentException When a value is missing or invalid.
	 *
	 * @return self The limit.
	 */
	public static function fromArray( array $data ): self
	{
		$unit = TextUnit::tryFrom( ArrayReader::string( $data, 'unit', 'media.alt_text.unit' ) );

		if ( null === $unit ) {
			throw new InvalidArgumentException( 'Capability value [media.alt_text.unit] is not a known text unit.' );
		}

		return new self(
			maxLength: ArrayReader::int( $data, 'max_length', 'media.alt_text.max_length' ),
			unit: $unit,
		);
	}

	/**
	 * Serializes the limit.
	 *
	 * @since 1.0.0
	 *
	 * @return array{max_length: int, unit: string} The limit.
	 */
	public function toArray(): array
	{
		return [
			'max_length' => $this->maxLength,
			'unit'       => $this->unit->value,
		];
	}
}
