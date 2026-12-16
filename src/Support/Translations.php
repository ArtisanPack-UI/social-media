<?php

/**
 * Translations helper.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Support;

use Throwable;

/**
 * Translates a line that must render even when a host's override is broken.
 *
 * Failure paths (the revoker's fallback detail, the missing-driver exception,
 * the unattended retry_after warning, the teardown report) must not stop because a published
 * catalogue holds a non-string value. This helper returns the English line,
 * with its placeholders replaced, when the translator throws or gives back
 * anything but a string. Keys passed here are literal, like `__()` keys, so
 * the catalogue extraction finds them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class Translations
{
	/**
	 * Translates `$key`, falling back to the English line.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                     $key      The English line, used as the JSON key.
	 * @param  array<string, int|string>  $replace  Placeholder values, keyed without the colon.
	 *
	 * @return string The translated line, or the English line when translation fails.
	 */
	public static function line( string $key, array $replace = [] ): string
	{
		try {
			$line = app( 'translator' )->get( $key, $replace );
		} catch ( Throwable ) {
			$line = null;
		}

		return is_string( $line ) ? $line : self::english( $key, $replace );
	}

	/**
	 * Picks the plural form of `$key` for `$count`, falling back to English.
	 *
	 * The English fallback takes the first segment for one and the last for
	 * any other count, as `trans_choice()` does for English.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                     $key      The English plural line (`one|many`), used as the JSON key.
	 * @param  int                        $count    The count that picks the form; also fills `:count`.
	 * @param  array<string, int|string>  $replace  Other placeholder values, keyed without the colon.
	 *
	 * @return string The chosen form, or the English form when translation fails.
	 */
	public static function choice( string $key, int $count, array $replace = [] ): string
	{
		$replace = [ 'count' => $count, ...$replace ];

		try {
			$line = app( 'translator' )->choice( $key, $count, $replace );
		} catch ( Throwable ) {
			$line = null;
		}

		if ( is_string( $line ) ) {
			return $line;
		}

		$segments = explode( '|', $key );

		return self::english( 1 === $count ? $segments[0] : $segments[ array_key_last( $segments ) ], $replace );
	}

	/**
	 * Replaces the placeholders in the English line.
	 *
	 * `strtr()` tries longer placeholders first, so `:count` is not cut short by `:c`.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                     $key      The English line.
	 * @param  array<string, int|string>  $replace  Placeholder values, keyed without the colon.
	 *
	 * @return string The English line with its placeholders replaced.
	 */
	private static function english( string $key, array $replace ): string
	{
		$pairs = [];

		foreach ( $replace as $name => $value ) {
			$pairs[ ':' . $name ] = (string) $value;
		}

		return strtr( $key, $pairs );
	}
}
