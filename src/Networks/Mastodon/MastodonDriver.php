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
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use InvalidArgumentException;

/**
 * The Mastodon network driver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MastodonDriver implements NetworkDriver, RevokesAuth
{
	/**
	 * Creates the driver.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonApi            $api       The API.
	 * @param  MastodonMediaUploader  $uploader  The media uploader.
	 * @param  MastodonAuth           $auth      The auth helpers, for revokeAuth().
	 */
	public function __construct(
		protected MastodonApi $api,
		protected MastodonMediaUploader $uploader,
		protected MastodonAuth $auth,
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

	/**
	 * Revokes the account's access token with the app credentials stored in its payload.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws RejectedException When the instance refuses the revoke, can't be reached, or the payload's instance URL is unusable.
	 *
	 * @return bool True when the token was revoked, false when the account has no token.
	 */
	public function revokeAuth( SocialAccount $account ): bool
	{
		$auth = $account->auth;

		if ( ! $auth instanceof MastodonAuthPayload || '' === $auth->accessToken ) {
			return false;
		}

		try {
			$registration = $this->auth->registrationFor( $auth );
		} catch ( InvalidArgumentException $exception ) {
			throw new RejectedException( $exception->getMessage(), Network::MASTODON, 'revoke', previous: $exception );
		}

		$this->auth->revoke( $registration, $auth->accessToken );

		return true;
	}
}
