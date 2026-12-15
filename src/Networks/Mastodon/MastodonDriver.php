<?php

/**
 * MastodonDriver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * The Mastodon network driver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MastodonDriver implements NetworkDriver
{
	/**
	 * Creates the driver.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonApi            $api       The API.
	 * @param  MastodonMediaUploader  $uploader  The media uploader.
	 */
	public function __construct(
		protected MastodonApi $api,
		protected MastodonMediaUploader $uploader,
	) {
	}

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string `mastodon`.
	 */
	public function key(): string
	{
		return Network::MASTODON;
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
		return 'Mastodon';
	}

	/**
	 * Builds a client for an account.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return NetworkClient The client.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		return new MastodonClient( $account, $this->api, $this->uploader );
	}

	/**
	 * Gets an account's capabilities, from its instance's cached limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account, or null for the stock values.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		return MastodonCapabilities::forAccount( $account );
	}

	/**
	 * Gets the auth payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<MastodonAuthPayload> The class.
	 */
	public function authPayloadClass(): string
	{
		return MastodonAuthPayload::class;
	}
}
