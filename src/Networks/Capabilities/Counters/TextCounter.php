<?php

/**
 * TextCounter contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;

/**
 * A network's counting rule: the text that's actually sent, and how it's measured.
 *
 * A host's JavaScript mirrors the rule, not just the limit. The shipped test
 * vectors pin each counter's behavior.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface TextCounter
{
	/**
	 * Gets the text the client sends, such as Bluesky's text with shortened links.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return string The text that's sent.
	 */
	public function sentText( string $text, TextLimits $limits ): string;

	/**
	 * Measures the text the way the network does, in the limits' unit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return int The length.
	 */
	public function measure( string $text, TextLimits $limits ): int;

	/**
	 * Splits the sent text into the blocks `maxBlockLength` applies to.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $sentText  The text that's sent.
	 *
	 * @return list<string> The blocks, in order.
	 */
	public function blocks( string $sentText ): array;
}
