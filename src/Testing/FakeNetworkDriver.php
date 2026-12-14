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

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use LogicException;

/**
 * A driver for the `fake` network, whose accounts store a FakeAuthPayload.
 *
 * The account factory registers it, so factory-made accounts can be saved and
 * read back without a real network. It makes no network calls: client() and
 * capabilities() throw until the testing utilities (#8) provide a fake client.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class FakeNetworkDriver implements NetworkDriver
{
	/**
	 * The network key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = 'fake';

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

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function key(): string
	{
		return self::KEY;
	}

	/**
	 * Gets the network's display name.
	 *
	 * @since 1.0.0
	 *
	 * @return string The label.
	 */
	public function label(): string
	{
		return 'Fake';
	}

	/**
	 * Not available yet.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws LogicException Always.
	 *
	 * @return NetworkClient Never returns.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		throw new LogicException( 'The fake network has no client yet.' );
	}

	/**
	 * Not available yet.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account.
	 *
	 * @throws LogicException Always.
	 *
	 * @return NetworkCapabilities Never returns.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		throw new LogicException( 'The fake network has no capabilities yet.' );
	}

	/**
	 * Gets the payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<FakeAuthPayload> The payload class.
	 */
	public function authPayloadClass(): string
	{
		return FakeAuthPayload::class;
	}
}
