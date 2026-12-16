<?php

/**
 * TextCounters resolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters;

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrTextCounter;
use ReflectionClass;

/**
 * Resolves a `TextLimits::$counter` key to its counting rule.
 *
 * The key is a shipped rule's key (`mastodon`, `bluesky` or `tumblr`), or the
 * class name of a concrete TextCounter with no required constructor arguments, which
 * is how a network the package doesn't ship brings its own rule. Any other key
 * falls back to UnitCounter, which sends the text unchanged and counts it in
 * the limits' unit.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class TextCounters
{
	/**
	 * The shipped counters, keyed by counter key.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, class-string<TextCounter>>
	 */
	private const COUNTERS = [
		MastodonTextCounter::KEY => MastodonTextCounter::class,
		BlueskyTextCounter::KEY  => BlueskyTextCounter::class,
		TumblrTextCounter::KEY   => TumblrTextCounter::class,
	];

	/**
	 * Counters already built. They hold no state, so one of each is enough.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, TextCounter>
	 */
	private static array $instances = [];

	/**
	 * Gets the counter for a key.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The counter key, or a TextCounter class name.
	 *
	 * @return TextCounter The counter.
	 */
	public static function for( string $key ): TextCounter
	{
		$class = self::COUNTERS[ $key ] ?? ( is_subclass_of( $key, TextCounter::class ) && ( new ReflectionClass( $key ) )->isInstantiable() ? $key : UnitCounter::class );

		return self::$instances[ $class ] ??= new $class();
	}
}
