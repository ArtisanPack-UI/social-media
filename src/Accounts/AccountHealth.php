<?php

/**
 * AccountHealth service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Accounts;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use Carbon\CarbonImmutable;

/**
 * Checks that a connected account's credentials still work.
 *
 * The daily RefreshAccountAuth job runs it for every connected account. A
 * check refreshes credentials that are about to expire, which also keeps
 * long-lived refresh tokens in use: Bluesky and Tumblr access tokens last
 * hours at most, so a daily check always rotates their refresh tokens before
 * those lapse. It then proves the credentials with verifyAuth().
 *
 * A success stamps `last_verified_at` and stores the refreshed profile and
 * metadata, such as Mastodon instance limits. Credentials the network refuses,
 * even after one refresh, move the account to `reconnect_required`, as do
 * credentials that can't be decrypted or that now belong to another account.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountHealth
{
	/**
	 * Creates the service.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate      $gate         The host's publishing gate.
	 * @param  AccountCredentials  $credentials  Refreshes credentials and flags accounts that need reconnecting.
	 */
	public function __construct(
		protected PublishingGate $gate,
		protected AccountCredentials $credentials,
	) {
	}

	/**
	 * Checks an account's credentials.
	 *
	 * Does nothing to an account that isn't `connected`. Nothing is called
	 * while the publishing gate is closed.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws PublishingGateClosedException                         When the publishing gate is closed.
	 * @throws InvalidNetworkDriverException|UnknownNetworkException When the account's network can't be used.
	 * @throws RateLimitedException|RejectedException                When the network can't answer right now. The account is left as it was.
	 *
	 * @return bool Whether the account is `connected` and its credentials were verified.
	 */
	public function check( SocialAccount $account ): bool
	{
		$this->gate->check()->ensureOpen();

		$account->refresh();

		if ( AccountStatus::Connected !== $account->status ) {
			return false;
		}

		$client = null;

		try {
			$client  = $this->credentials->client( $account );
			$profile = $client->verifyAuth();
		} catch ( AuthenticationException $exception ) {
			if ( null === $client || AccountStatus::Connected !== $account->status ) {
				return $this->failed( $account, $exception->getMessage() );
			}

			try {
				$this->credentials->refresh( $account, $client );
				$profile = $this->credentials->client( $account )->verifyAuth();
			} catch ( AuthenticationException $retryFailure ) {
				return $this->failed( $account, $retryFailure->getMessage() );
			}
		}

		if ( (string) $profile->externalId !== (string) $account->external_id ) {
			return $this->failed( $account, __( 'The stored credentials now belong to a different account. Reconnect the account.' ) );
		}

		$this->recordVerified( $account, $profile );

		return true;
	}

	/**
	 * Moves the account to `reconnect_required`, unless that has already happened.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  string         $message  Why it needs reconnecting.
	 *
	 * @return false Always: the account wasn't verified.
	 */
	protected function failed( SocialAccount $account, string $message ): bool
	{
		$this->credentials->markReconnectRequired( $account, $message );

		return false;
	}

	/**
	 * Stamps `last_verified_at` and stores the profile the network returned.
	 *
	 * Profile columns the network left empty, or filled with a URL that isn't
	 * http(s), keep their values. The metadata is merged, so keys the network
	 * didn't return survive. The status isn't written, so a concurrent move to
	 * `reconnect_required` stands.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount   $account  The account.
	 * @param  AccountProfile  $profile  The verified profile.
	 *
	 * @return void
	 */
	protected function recordVerified( SocialAccount $account, AccountProfile $profile ): void
	{
		$columns = array_filter( [
			'handle'       => $profile->handle,
			'display_name' => $profile->displayName,
			'avatar_url'   => SocialAccount::webUrl( $profile->avatarUrl ),
			'profile_url'  => SocialAccount::webUrl( $profile->profileUrl ),
		], static fn ( ?string $value ): bool => null !== $value && '' !== $value );

		$metadata = is_array( $account->metadata ) ? $account->metadata : [];

		$account->forceFill( [
			...$columns,
			'metadata'         => [ ...$metadata, ...$profile->metadata ],
			'last_verified_at' => CarbonImmutable::now( 'UTC' ),
		] )->save();
	}
}
