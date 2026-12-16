<?php

/**
 * BlueskyDriver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * The Bluesky network driver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyDriver implements NetworkDriver, RevokesAuth
{
	/**
	 * Creates the driver.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyApi               $api        The API.
	 * @param  BlueskyAuth              $auth       The session helpers.
	 * @param  BlueskyIdentityResolver  $resolver   Resolves handles and DIDs.
	 * @param  BlueskyMediaUploader     $uploader   The image uploader.
	 * @param  BlueskyLinkCards         $linkCards  The link-card builder.
	 */
	public function __construct(
		protected BlueskyApi $api,
		protected BlueskyAuth $auth,
		protected BlueskyIdentityResolver $resolver,
		protected BlueskyMediaUploader $uploader,
		protected BlueskyLinkCards $linkCards,
	) {
	}

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string `bluesky`.
	 */
	public function key(): string
	{
		return Network::BLUESKY;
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
		return 'Bluesky';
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
		return new BlueskyClient( $account, $this->api, $this->auth, $this->resolver, $this->uploader, $this->linkCards, new BlueskyRichText() );
	}

	/**
	 * Gets Bluesky's capabilities, the same for every account.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  Unused.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		return BlueskyCapabilities::make();
	}

	/**
	 * Gets the auth payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<BlueskyAuthPayload> The class.
	 */
	public function authPayloadClass(): string
	{
		return BlueskyAuthPayload::class;
	}

	/**
	 * Ends the account's stored session with `deleteSession`.
	 *
	 * The app password stays valid: only the user can delete it, in their
	 * Bluesky settings. A session the PDS refuses to authenticate isn't
	 * confirmed ended, so it's reported as nothing revoked.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws RejectedException When the PDS refuses the call or can't be reached.
	 *
	 * @return bool True when the PDS ended the session, false when there was none or its credentials were refused.
	 */
	public function revokeAuth( SocialAccount $account ): bool
	{
		$auth = $account->auth;

		if ( ! $auth instanceof BlueskyAuthPayload ) {
			return false;
		}

		return $this->auth->deleteSession( $auth );
	}
}
