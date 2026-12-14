<?php

/**
 * Fake network driver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;

/**
 * The FakeSocialNetwork for the `fake` network, whose accounts store a FakeAuthPayload.
 *
 * The account factory registers it, so factory-made accounts can be saved and
 * read back without a real network. To assert on what those accounts' clients
 * did, swap in a fake you hold with FakeSocialNetwork::swap() or SocialMedia::fake().
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class FakeNetworkDriver extends FakeSocialNetwork
{
	/**
	 * The network key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = self::DEFAULT_NETWORK;

	/**
	 * Creates the driver for the `fake` key.
	 *
	 * @since 1.0.0
	 */
	public function __construct()
	{
		parent::__construct( self::KEY );
	}

	/**
	 * Registers the driver under its key, unless a driver for the key exists.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkRegistry  $registry  The registry.
	 *
	 * @return void
	 */
	public static function register( NetworkRegistry $registry ): void
	{
		if ( ! $registry->has( self::KEY ) ) {
			$registry->extend( self::KEY, static fn (): self => new self() );
		}
	}
}
