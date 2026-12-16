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
use ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Event;
use LogicException;
use RuntimeException;

/**
 * Refreshes an account's stored credentials and flags accounts that need reconnecting.
 *
 * Callers refresh on demand: before a call when the access credential
 * expires within REFRESH_WINDOW_SECONDS (client() and needsRefresh()), and
 * once after an authentication failure. A refresh is refused while the
 * publishing gate is closed, because a cloned database holds production's
 * rotating refresh tokens.
 *
 * Refreshes are serialized by a cache lock on the credential key, not the
 * account: accounts that share a grant (Tumblr blogs from one login) share
 * one single-use refresh token, so they must share the lock too.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountCredentials
{
	/**
	 * How close to its expiry an access credential is refreshed before a call, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const REFRESH_WINDOW_SECONDS = 300;

	/**
	 * How long the refresh lock is held at most, in seconds. Longer than any refresh's requests take.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const LOCK_SECONDS = 120;

	/**
	 * How long a refresh waits for another process's refresh of the same grant, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const LOCK_WAIT_SECONDS = 30;

	/**
	 * Creates the service.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate   $gate      The host's publishing gate.
	 * @param  NetworkRegistry  $networks  The network drivers.
	 */
	public function __construct(
		protected PublishingGate $gate,
		protected NetworkRegistry $networks,
	) {
	}

	/**
	 * Gets a client bound to an account, refreshing its credentials first when they're about to expire.
	 *
	 * Credentials that can't be decrypted move the account to
	 * `reconnect_required`, and a refused refresh moves every account on the
	 * grant there (see refresh()).
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws InvalidNetworkDriverException|UnknownNetworkException When the account's network can't be used.
	 * @throws PublishingGateClosedException                         When a refresh is due and the publishing gate is closed.
	 * @throws AuthenticationException                               When the credentials can't be read, or the refresh is refused.
	 * @throws RateLimitedException|RejectedException                When the network can't refresh them right now.
	 *
	 * @return NetworkClient A client bound to the account's current credentials.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		if ( ! $account->hasCredentials() ) {
			$this->markUnreadable( $account );

			throw new AuthenticationException( static::unreadableMessage(), $account->network, 'refreshAuth' );
		}

		$driver = $this->networks->driver( $account->network );
		$client = $driver->client( $account );

		if ( ! $this->needsRefresh( $account ) ) {
			return $client;
		}

		$this->refresh( $account, $client );

		return $driver->client( $account );
	}

	/**
	 * Checks whether an account's access credential expires within REFRESH_WINDOW_SECONDS.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return bool Whether it should be refreshed before the next call. `false` for credentials that don't expire or can't be read.
	 */
	public function needsRefresh( SocialAccount $account ): bool
	{
		$expiresAt = $account->auth?->expiresAt();

		if ( null === $expiresAt ) {
			return false;
		}

		return $expiresAt->lessThanOrEqualTo( CarbonImmutable::now( 'UTC' )->addSeconds( static::REFRESH_WINDOW_SECONDS ) );
	}

	/**
	 * Exchanges an account's credentials for fresh ones and stores them.
	 *
	 * The gate is checked first: while it's closed, the network isn't called
	 * and nothing is stored. Then the refresh takes a cache lock on the
	 * credential key, so only one process refreshes a grant at a time.
	 *
	 * Inside the lock, the stored payload is read again. When another process
	 * or a sibling account has already refreshed the grant, the account takes
	 * those credentials and the network isn't called, since the in-memory
	 * refresh token may be spent. It's read once more when the network refuses
	 * the refresh, in case a sibling refreshed in the meantime. Otherwise a
	 * refused refresh moves every account on the grant to `reconnect_required`.
	 *
	 * The new payload is written to every account that shares the credential
	 * key, because they share one grant: a rotated refresh token left on a
	 * sibling account would be spent. The caller builds a new client from the
	 * returned account either way.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  NetworkClient  $client   A client bound to the account.
	 *
	 * @throws PublishingGateClosedException          When the publishing gate is closed.
	 * @throws AuthenticationException                When the network refuses the refresh. The grant's accounts now need reconnecting.
	 * @throws RateLimitedException|RejectedException When the network can't refresh right now, or another process holds the lock too long (retryable).
	 * @throws RuntimeException                       When an account's save is refused. Nothing is stored.
	 * @throws LogicException                         When the package's cache store can't lock.
	 *
	 * @return SocialAccount The account, with its new credentials.
	 */
	public function refresh( SocialAccount $account, NetworkClient $client ): SocialAccount
	{
		$this->gate->check()->ensureOpen();

		$known = $account->auth;
		$store = PublishingStatus::cache()->getStore();

		if ( ! $store instanceof LockProvider ) {
			throw new LogicException( 'The social-media.cache_store must support atomic locks to refresh credentials.' );
		}

		$lock = $store->lock( $this->lockKey( $account ), static::LOCK_SECONDS );

		try {
			return $lock->block( static::LOCK_WAIT_SECONDS, fn (): SocialAccount => $this->refreshLocked( $account, $client, $known ) );
		} catch ( LockTimeoutException $exception ) {
			throw new RejectedException(
				__( 'Another process is refreshing this account\'s credentials. Try again shortly.' ),
				$account->network,
				'refreshAuth',
				true,
				null,
				[],
				$exception,
			);
		}
	}

	/**
	 * Moves a connected account to `reconnect_required`, with a message ready to display.
	 *
	 * Fires AccountReconnectRequired when the account changed.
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

		if ( 1 !== $updated ) {
			return false;
		}

		Event::dispatch( new AccountReconnectRequired( $account, $message ) );

		return true;
	}

	/**
	 * Moves an account whose stored credentials can't be decrypted to `reconnect_required`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return bool Whether the account changed. `false` when it wasn't `connected`.
	 */
	public function markUnreadable( SocialAccount $account ): bool
	{
		return $this->markReconnectRequired( $account, static::unreadableMessage() );
	}

	/**
	 * Gets the message for credentials that can't be decrypted.
	 *
	 * @since 1.0.0
	 *
	 * @return string The message, ready to display.
	 */
	public static function unreadableMessage(): string
	{
		return __( 'The account\'s stored credentials can\'t be read, usually because the app key changed. Reconnect the account.' );
	}

	/**
	 * Refreshes an account's credentials while holding the grant's lock.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount     $account  The account.
	 * @param  NetworkClient     $client   A client bound to the account.
	 * @param  AuthPayload|null  $known    The credentials the caller held.
	 *
	 * @throws AuthenticationException|RateLimitedException|RejectedException When the network refuses or can't refresh.
	 * @throws RuntimeException                                               When an account's save is refused.
	 *
	 * @return SocialAccount The account, with its new credentials.
	 */
	protected function refreshLocked( SocialAccount $account, NetworkClient $client, ?AuthPayload $known ): SocialAccount
	{
		if ( $this->reloadIfChanged( $account, $known ) ) {
			return $account;
		}

		try {
			$payload = $client->refreshAuth();
		} catch ( AuthenticationException $exception ) {
			if ( $this->reloadIfChanged( $account, $known ) ) {
				return $account;
			}

			$this->markGrantReconnectRequired( $account, $exception->getMessage() );

			throw $exception;
		}

		$key = $account->getAttribute( 'credential_key' );

		$account->getConnection()->transaction( function () use ( $account, $payload, $key ): void {
			$this->store( $account, $payload );

			if ( null === $key ) {
				return;
			}

			foreach ( $this->siblings( $account, $key ) as $sibling ) {
				$this->store( $sibling, $payload );
			}
		} );

		return $account;
	}

	/**
	 * Moves an account and every connected sibling on its grant to `reconnect_required`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account whose refresh was refused.
	 * @param  string         $message  Why they need reconnecting.
	 *
	 * @return void
	 */
	protected function markGrantReconnectRequired( SocialAccount $account, string $message ): void
	{
		$this->markReconnectRequired( $account, $message );

		$key = $account->getAttribute( 'credential_key' );

		if ( null === $key ) {
			return;
		}

		foreach ( $this->siblings( $account, $key ) as $sibling ) {
			$this->markReconnectRequired( $sibling, $message );
		}
	}

	/**
	 * Gets the other accounts that share an account's grant.
	 *
	 * Disconnected accounts are left out, so a refresh never puts credentials
	 * back on an account disconnect() cleared.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  string         $key      Its credential key.
	 *
	 * @return iterable<int, SocialAccount> The siblings.
	 */
	protected function siblings( SocialAccount $account, string $key ): iterable
	{
		return SocialAccount::query()
			->where( 'credential_key', $key )
			->whereKeyNot( $account->getKey() )
			->where( 'status', '!=', AccountStatus::Disconnected->value )
			->get();
	}

	/**
	 * Gets the name of the lock that serializes refreshes of an account's grant.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return string The lock name.
	 */
	protected function lockKey( SocialAccount $account ): string
	{
		$key = $account->getAttribute( 'credential_key' );

		return 'social-media:refresh:' . ( is_string( $key ) && '' !== $key ? $key : 'account:' . $account->getKey() );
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
