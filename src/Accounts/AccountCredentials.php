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

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use RuntimeException;

/**
 * Refreshes an account's stored credentials and flags accounts that need reconnecting.
 *
 * The publish jobs use it for their one refresh after an authentication
 * failure. A refresh is refused while the publishing gate is closed, because a
 * cloned database holds production's rotating refresh tokens. Locking on the
 * credential key and the AccountReconnectRequired event arrive with token
 * refresh (#18).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountCredentials
{
	/**
	 * Creates the service.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate  $gate  The host's publishing gate.
	 */
	public function __construct( protected PublishingGate $gate )
	{
	}

	/**
	 * Exchanges an account's credentials for fresh ones and stores them.
	 *
	 * The new payload is written to every account that shares the credential
	 * key, because they share one grant: a rotated refresh token left on a
	 * sibling account would be spent. The gate is checked first: while it's
	 * closed, the network isn't called and nothing is stored.
	 *
	 * The stored payload is read again first. When a sibling account has
	 * already refreshed the shared grant, the account takes those credentials
	 * and the network isn't called, since the in-memory refresh token may be
	 * spent. It's read once more when the network refuses the refresh, in
	 * case a sibling refreshed in the meantime. The caller builds a new client
	 * from the returned account either way.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  NetworkClient  $client   A client bound to the account.
	 *
	 * @throws PublishingGateClosedException             When the publishing gate is closed.
	 * @throws AuthenticationException|RejectedException When the network refuses the refresh.
	 * @throws RuntimeException                          When an account's save is refused. Nothing is stored.
	 *
	 * @return SocialAccount The account, with its new credentials.
	 */
	public function refresh( SocialAccount $account, NetworkClient $client ): SocialAccount
	{
		$this->gate->check()->ensureOpen();

		$known = $account->auth;

		if ( $this->reloadIfChanged( $account, $known ) ) {
			return $account;
		}

		try {
			$payload = $client->refreshAuth();
		} catch ( AuthenticationException $exception ) {
			if ( $this->reloadIfChanged( $account, $known ) ) {
				return $account;
			}

			throw $exception;
		}

		$key = $account->getAttribute( 'credential_key' );

		$account->getConnection()->transaction( function () use ( $account, $payload, $key ): void {
			$this->store( $account, $payload );

			if ( null === $key ) {
				return;
			}

			$siblings = SocialAccount::query()
				->where( 'credential_key', $key )
				->whereKeyNot( $account->getKey() )
				->get();

			foreach ( $siblings as $sibling ) {
				$this->store( $sibling, $payload );
			}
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

	/**
	 * Reloads an account when its stored credentials no longer match the ones the caller held.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount     $account  The account.
	 * @param  AuthPayload|null  $known    The credentials the caller held.
	 *
	 * @return bool Whether the stored credentials differ, in which case the account now holds them.
	 */
	protected function reloadIfChanged( SocialAccount $account, ?AuthPayload $known ): bool
	{
		$stored = $account->newQuery()->whereKey( $account->getKey() )->first();

		if ( null === $stored || ! $stored->auth instanceof AuthPayload ) {
			return false;
		}

		if ( null !== $known && $stored->auth->toArray() === $known->toArray() ) {
			return false;
		}

		// Synced in a second step: syncing inside setRawAttributes() would merge the stale cached payload back in.
		$account->setRawAttributes( $stored->getAttributes() )->syncOriginal();

		return true;
	}

	/**
	 * Saves new credentials on one account.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  AuthPayload    $payload  The credentials.
	 *
	 * @throws RuntimeException When a model listener refuses the save.
	 *
	 * @return void
	 */
	protected function store( SocialAccount $account, AuthPayload $payload ): void
	{
		if ( false === $account->forceFill( [ 'auth' => $payload ] )->save() ) {
			throw new RuntimeException( sprintf( 'Saving the refreshed credentials of social account [%s] was refused.', $account->getKey() ) );
		}
	}
}
