<?php

/**
 * NetworkDriver contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Contracts;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * Describes one network and builds its clients.
 *
 * Drivers are registered with the NetworkRegistry under their key. Adding a
 * network takes a driver and a registry entry, with no change to models, jobs
 * or the state machine.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface NetworkDriver
{
	/**
	 * Gets the stable key stored on an account's `network` column, such as `mastodon`.
	 *
	 * @since 1.0.0
	 *
	 * @return string The network key.
	 */
	public function key(): string;

	/**
	 * Gets the network's display name.
	 *
	 * @since 1.0.0
	 *
	 * @return string The label.
	 */
	public function label(): string;

	/**
	 * Builds a client bound to one account.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The connected account.
	 *
	 * @return NetworkClient The client.
	 */
	public function client( SocialAccount $account ): NetworkClient;

	/**
	 * Gets the network's limits. Account-aware, because Mastodon limits are per instance.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account, when the limits depend on it.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities;

	/**
	 * Gets the class the account's encrypted auth payload hydrates into.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<AuthPayload> The payload class.
	 */
	public function authPayloadClass(): string;
}
