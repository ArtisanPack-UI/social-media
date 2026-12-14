<?php

/**
 * Network key constants.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks;

/**
 * Keys of the networks the package ships with.
 *
 * Network keys are plain strings, not an enum, so a new network only needs a
 * driver and a registry entry. Nothing in the package switches on these.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class Network
{
	/**
	 * Mastodon.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MASTODON = 'mastodon';

	/**
	 * Bluesky.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const BLUESKY = 'bluesky';

	/**
	 * Tumblr.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TUMBLR = 'tumblr';
}
