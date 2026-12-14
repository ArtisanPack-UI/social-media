<?php

/**
 * AccountCredentials service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Accounts;

use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;

/**
 * Refreshes an account's stored credentials and flags accounts that need reconnecting.
 *
 * The publish jobs use it for their one refresh after an authentication
 * failure. Locking on the credential key, the publishing gate check and the
 * AccountReconnectRequired event arrive with token refresh (#18).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountCredentials
{
	/**
	 * Exchanges an account's credentials for fresh ones and stores them.
	 *
	 * The new payload is written to every account that shares the credential
	 * key, because they share one grant: a rotated refresh token left on a
	 * sibling account would be spent.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  NetworkClient  $client   A client bound to the account.
	 *
	 * @throws AuthenticationException|RejectedException When the network refuses the refresh.
	 *
	 * @return SocialAccount The account, with its new credentials.
	 */
	public function refresh( SocialAccount $account, NetworkClient $client ): SocialAccount
	{
		$payload = $client->refreshAuth();
		$key     = $account->getAttribute( 'credential_key' );

		$account->getConnection()->transaction( function () use ( $account, $payload, $key ): void {
			$account->forceFill( [ 'auth' => $payload ] )->save();

			if ( null === $key ) {
				return;
			}

			SocialAccount::query()
				->where( 'credential_key', $key )
				->whereKeyNot( $account->getKey() )
				->get()
				->each( static fn ( SocialAccount $sibling ): bool => $sibling->forceFill( [ 'auth' => $payload ] )->save() );
		} );

		return $account;
	}

	/**
	 * Moves a connected account to `reconnect_required`, with a message ready to display.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  string         $message  Why it needs reconnecting.
	 *
	 * @return bool Whether the account changed. `false` when it wasn't `connected`.
	 */
	public function markReconnectRequired( SocialAccount $account, string $message ): bool
	{
		$updated = $account->newQuery()
			->whereKey( $account->getKey() )
			->where( 'status', AccountStatus::Connected->value )
			->update( [
				'status'         => AccountStatus::ReconnectRequired->value,
				'status_message' => $message,
			] );

		$account->refresh();

		return 1 === $updated;
	}
}
