<?php

/**
 * BlueskyTextCounter.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;

/**
 * The `bluesky` counting rule: the text that's sent, after the official app's link shortening.
 *
 * Links are found the way `@atproto/api` `RichText.detectFacets()` finds them.
 * Each http(s) link is shortened with the official app's `toShortUrl` rule:
 * the scheme is dropped, and a path (with query and fragment) longer than 15
 * characters becomes its first 13 characters followed by `...`. Bare domains
 * are links too, but `toShortUrl` leaves them as written. The result is counted
 * in graphemes, and its UTF-8 bytes are checked separately.
 *
 * The work is done by BlueskyRichText, which the Bluesky client also builds
 * the sent text and facets with, so the counter and the sender can't drift apart.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyTextCounter implements TextCounter
{
	/**
	 * The counter key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = 'bluesky';

	/**
	 * The shared rich-text builder.
	 *
	 * @since 1.0.0
	 *
	 * @var BlueskyRichText|null
	 */
	protected ?BlueskyRichText $richText = null;

	/**
	 * Gets the text with its links shortened.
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
		return $this->shorten( $text );
	}

	/**
	 * Measures the shortened text in the limits' unit.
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
		return $limits->unit->measure( $this->shorten( $text ) );
	}

	/**
	 * Treats the whole text as one block.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $sentText  The text that's sent.
	 *
	 * @return list<string> The blocks.
	 */
	public function blocks( string $sentText ): array
	{
		return [ $sentText ];
	}

	/**
	 * Shortens every link in the text, the way the official app does before posting.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return string The text with shortened links: BlueskyRichText::shorten().
	 */
	public function shorten( string $text ): string
	{
		return $this->richText()->shorten( $text );
	}

	/**
	 * Shortens one URL with the official app's `toShortUrl` rule. Anything that isn't an http(s) URL is returned unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The URL.
	 *
	 * @return string The short form: BlueskyRichText::shortUrl().
	 */
	public function shortUrl( string $url ): string
	{
		return $this->richText()->shortUrl( $url );
	}

	/**
	 * Gets the rich-text builder the client also sends with.
	 *
	 * @since 1.0.0
	 *
	 * @return BlueskyRichText The builder.
	 */
	protected function richText(): BlueskyRichText
	{
		return $this->richText ??= new BlueskyRichText();
	}
}
