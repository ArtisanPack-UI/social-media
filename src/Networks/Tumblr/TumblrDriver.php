<?php

/**
 * TumblrDriver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * The Tumblr network driver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TumblrDriver implements NetworkDriver
{
	/**
	 * Creates the driver.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrApi   $api         The API.
	 * @param  TumblrAuth  $tumblrAuth  The auth helpers.
	 */
	public function __construct(
		protected TumblrApi $api,
		protected TumblrAuth $tumblrAuth,
	) {
	}

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string `tumblr`.
	 */
	public function key(): string
	{
		return Network::TUMBLR;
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
		return 'Tumblr';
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
		return new TumblrClient( $account, $this->api, $this->tumblrAuth );
	}

	/**
	 * Gets the capabilities, which are the same for every account.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  Unused.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		return TumblrCapabilities::make();
	}

	/**
	 * Gets the auth payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<TumblrAuthPayload> The class.
	 */
	public function authPayloadClass(): string
	{
		return TumblrAuthPayload::class;
	}
}
