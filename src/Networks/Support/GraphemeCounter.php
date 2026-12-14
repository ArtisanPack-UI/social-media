<?php

/**
 * GraphemeCounter helper.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Support;

use RuntimeException;

/**
 * Counts extended grapheme clusters without requiring the `intl` extension.
 *
 * PCRE's `\X` is used when it's correct. PCRE2 before 10.44 never breaks
 * between two Extended_Pictographic characters, so `👍👍` or two adjacent ZWJ
 * families count as one. On those versions the corrected pattern below is
 * used, which matches emoji sequences itself and leaves everything else to
 * `\X`. Where PCRE2 is too old for `\p{Extended_Pictographic}` (before
 * 10.40), `grapheme_strlen()` is used when `intl` is loaded. Otherwise the
 * plain `\X` count is the best available.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class GraphemeCounter
{
	/**
	 * The plain grapheme pattern.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PATTERN = '/\X/u';

	/**
	 * The grapheme pattern for PCRE2 before 10.44: an emoji ZWJ sequence, or else `\X`.
	 *
	 * An Extended_Pictographic character takes its extending marks (grapheme
	 * extenders and emoji modifiers), then any `ZWJ + pictograph` links, and
	 * keeps a trailing ZWJ, which always extends the cluster before it.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const CORRECTED_PATTERN = '/\p{Extended_Pictographic}[\p{Grapheme_Extend}\p{Emoji_Modifier}]*(?:\x{200D}\p{Extended_Pictographic}[\p{Grapheme_Extend}\p{Emoji_Modifier}]*)*\x{200D}?|\X/u';

	/**
	 * The strategy found to work on this runtime: `pcre`, `corrected` or `intl`.
	 *
	 * @since 1.0.0
	 *
	 * @var string|null
	 */
	private static ?string $strategy = null;

	/**
	 * Counts the grapheme clusters in valid UTF-8 text.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  UTF-8 text.
	 *
	 * @throws RuntimeException When the text can't be measured.
	 *
	 * @return int The count.
	 */
	public static function count( string $text ): int
	{
		self::$strategy ??= self::detect();

		if ( 'intl' === self::$strategy ) {
			$count = grapheme_strlen( $text );

			if ( is_int( $count ) ) {
				return $count;
			}

			throw new RuntimeException( 'Text could not be measured in graphemes.' );
		}

		return self::countWith( 'corrected' === self::$strategy ? self::CORRECTED_PATTERN : self::PATTERN, $text );
	}

	/**
	 * Counts the matches of a grapheme pattern.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $pattern  The pattern.
	 * @param  string  $text     UTF-8 text.
	 *
	 * @throws RuntimeException When PCRE fails, rather than reporting a length of zero.
	 *
	 * @return int The count.
	 */
	public static function countWith( string $pattern, string $text ): int
	{
		$count = preg_match_all( $pattern, $text );

		if ( false === $count ) {
			throw new RuntimeException( sprintf( 'Text could not be measured in graphemes: %s.', preg_last_error_msg() ) );
		}

		return $count;
	}

	/**
	 * Gets the strategy in use on this runtime.
	 *
	 * @since 1.0.0
	 *
	 * @return string `pcre`, `corrected` or `intl`.
	 */
	public static function strategy(): string
	{
		return self::$strategy ??= self::detect();
	}

	/**
	 * Finds the first strategy that counts two adjacent pictographs as two.
	 *
	 * @since 1.0.0
	 *
	 * @return string The strategy.
	 */
	private static function detect(): string
	{
		$probe = "\u{1F44D}\u{1F44D}";

		if ( 2 === @preg_match_all( self::PATTERN, $probe ) ) {
			return 'pcre';
		}

		if ( 2 === @preg_match_all( self::CORRECTED_PATTERN, $probe ) ) {
			return 'corrected';
		}

		return function_exists( 'grapheme_strlen' ) ? 'intl' : 'pcre';
	}
}
