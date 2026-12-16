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
 * the unattended retry_after warning) must not stop because a published
 * catalogue holds a non-string value. This helper returns the English line,
 * with its placeholders replaced, when the translator throws or gives back
 * anything but a string. Keys passed here are literal, like `__()` keys, so
 * the catalogue extraction finds them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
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
