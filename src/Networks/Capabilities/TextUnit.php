<?php

/**
 * TextUnit enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

use ArtisanPackUI\SocialMedia\Networks\Support\GraphemeCounter;
use InvalidArgumentException;
use RuntimeException;

/**
 * The unit a network counts text in.
 *
 * Graphemes are counted with PCRE's `\X` rather than `grapheme_strlen()`, so the
 * package doesn't need the `intl` extension. GraphemeCounter corrects for
 * PCRE2 versions whose `\X` joins adjacent emoji.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum TextUnit: string
{
	/**
	 * UAX #29 extended grapheme clusters: what a reader sees as one character.
	 *
	 * @since 1.0.0
	 */
	case Graphemes = 'graphemes';

	/**
	 * Unicode code points.
	 *
	 * @since 1.0.0
	 */
	case CodePoints = 'code_points';

	/**
	 * UTF-16 code units, which is JavaScript's `string.length`.
	 *
	 * @since 1.0.0
	 */
	case Utf16 = 'utf16';

	/**
	 * UTF-8 bytes.
	 *
	 * @since 1.0.0
	 */
	case Utf8Bytes = 'utf8_bytes';

	/**
	 * Measures text in this unit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  UTF-8 text.
	 *
	 * @throws InvalidArgumentException When the text isn't valid UTF-8.
	 * @throws RuntimeException         When the text can't be measured in graphemes.
	 *
	 * @return int The length.
	 */
	public function measure( string $text ): int
	{
		if ( '' === $text ) {
			return 0;
		}

		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			throw new InvalidArgumentException( 'Text must be valid UTF-8 to be measured.' );
		}

		return match ( $this ) {
			self::Graphemes  => GraphemeCounter::count( $text ),
			self::CodePoints => mb_strlen( $text, 'UTF-8' ),
			self::Utf16      => intdiv( strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ), 2 ),
			self::Utf8Bytes  => strlen( $text ),
		};
	}
}
