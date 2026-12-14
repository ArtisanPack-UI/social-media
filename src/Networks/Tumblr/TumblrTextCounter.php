<?php

/**
 * TumblrTextCounter.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;

/**
 * The `tumblr` counting rule: code points, with a limit per line.
 *
 * The Tumblr client sends one NPF text block per line of the body, split with
 * lines(), and Tumblr limits each text block to 4096 code points. There's no
 * practical limit on the whole post, so measure() is a plain count.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TumblrTextCounter implements TextCounter
{
	/**
	 * The counter key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = 'tumblr';

	/**
	 * Splits text into the lines that become NPF text blocks. `\r\n`, `\r` and `\n` all end a line.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return list<string> The lines, in order.
	 */
	public static function lines( string $text ): array
	{
		return preg_split( '/\r\n|\r|\n/', $text ) ?: [ $text ];
	}

	/**
	 * Gets the text unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return string The text that's sent.
	 */
	public function sentText( string $text, TextLimits $limits ): string
	{
		return $text;
	}

	/**
	 * Counts the whole text in the limits' unit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return int The length.
	 */
	public function measure( string $text, TextLimits $limits ): int
	{
		return $limits->unit->measure( $text );
	}

	/**
	 * Splits the text into lines, one per NPF text block.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $sentText  The text that's sent.
	 *
	 * @return list<string> The lines.
	 */
	public function blocks( string $sentText ): array
	{
		return self::lines( $sentText );
	}
}
