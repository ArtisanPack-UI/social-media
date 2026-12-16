<?php

/**
 * UnitCounter.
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
 * The plain counting rule: the text is sent unchanged and counted in the limits' unit.
 *
 * Used for any counter key the package doesn't ship a rule for, such as a
 * third-party network whose limits are a plain count.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class UnitCounter implements TextCounter
{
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
	 * Counts the text in the limits' unit.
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
}
