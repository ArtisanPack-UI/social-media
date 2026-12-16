<?php

/**
 * AccountRevoker service.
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
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Support\Translations;
use Throwable;

/**
 * Revokes stored accounts' credentials, best effort: every account for teardown, or one account as it's disconnected.
 *
 * Nothing is revoked while the publishing gate is closed: a cloned database
 * holds production's credentials, and revoking them would cut production off
 * (decision record 0001). The gate is checked before starting and again
 * before each network call.
 *
 * Accounts that share a credential key (Tumblr blogs from one login) share
 * one revoke. An account whose credentials can't be decrypted, or were
 * cleared by disconnect(), doesn't speak for its key: a sibling that still
 * holds them gets the revoke. Each driver that implements RevokesAuth revokes with the app
 * credentials stored in the account's payload, never host settings. A
 * failure, network or otherwise, is recorded and the next account is tried.
 * Accounts are never changed.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountRevoker
{
	/**
	 * Outcome: the credentials were revoked.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const REVOKED = 'revoked';

	/**
	 * Outcome: the revoke failed.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const FAILED = 'failed';

	/**
	 * Outcome: there was nothing to revoke.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const SKIPPED = 'skipped';

	/**
	 * Outcome: the publishing gate closed before the network call.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const GATE_CLOSED = 'gate_closed';

	/**
	 * Creates the revoker.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkRegistry  $networks  The network registry.
	 * @param  PublishingGate   $gate      The publishing gate.
	 */
	public function __construct(
		protected NetworkRegistry $networks,
		protected PublishingGate $gate,
	) {
	}

	/**
	 * Revokes every account's credentials, once per credential key.
	 *
	 * @since 1.0.0
	 *
	 * @return RevocationReport What happened to each account.
	 */
	public function revokeAll(): RevocationReport
	{
		$decision = $this->gate->check();

		if ( ! $decision->isOpen() ) {
			return new RevocationReport( gateClosedReason: (string) $decision->reason() );
		}

		$revoked  = [];
		$failed   = [];
		$skipped  = [];
		$networks = [];
		$byKey    = [];
		$gateNote = null;

		foreach ( SocialAccount::query()->lazyById( 100 ) as $account ) {
			$key = (string) $account->credential_key;

			[ $outcome, $detail ] = '' !== $key && isset( $byKey[ $key ] ) ? $byKey[ $key ] : $this->revoke( $account );

			if ( self::GATE_CLOSED === $outcome ) {
				$gateNote = $detail;

				break;
			}

			if ( '' !== $key && null !== $account->getRawOriginal( 'auth' ) && ! ( self::SKIPPED === $outcome && RevocationReport::SKIPPED_UNREADABLE === $detail ) ) {
				$byKey[ $key ] = [ $outcome, $detail ];
			}

			$id              = $account->getKey();
			$networks[ $id ] = (string) $account->network;

			if ( self::REVOKED === $outcome ) {
				$revoked[] = $id;
			} elseif ( self::FAILED === $outcome ) {
				$failed[ $id ] = $detail;
			} else {
				$skipped[ $id ] = $detail;
			}
		}

		return new RevocationReport( $revoked, $failed, $skipped, $gateNote, $networks );
	}

	/**
	 * Revokes one account's credentials, as it's disconnected.
	 *
	 * Skipped when another account that isn't disconnected shares the
	 * credential key, since revoking would cut that account off too. The gate
	 * is checked first, as in revokeAll().
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return RevocationReport What happened to the account.
	 */
	public function revokeAccount( SocialAccount $account ): RevocationReport
	{
		$decision = $this->gate->check();

		if ( ! $decision->isOpen() ) {
			return new RevocationReport( gateClosedReason: (string) $decision->reason() );
		}

		$id       = $account->getKey();
		$networks = [ $id => (string) $account->network ];
		$shared   = SocialAccount::query()
			->where( 'credential_key', $account->credential_key )
			->whereKeyNot( $id )
			->where( 'status', '!=', AccountStatus::Disconnected->value )
			->exists();

		if ( $shared ) {
			return new RevocationReport( skipped: [ $id => RevocationReport::SKIPPED_SHARED_CREDENTIALS ], networks: $networks );
		}

		[ $outcome, $detail ] = $this->revoke( $account );

		return match ( $outcome ) {
			self::REVOKED     => new RevocationReport( revoked: [ $id ], networks: $networks ),
			self::FAILED      => new RevocationReport( failed: [ $id => $detail ], networks: $networks ),
			self::GATE_CLOSED => new RevocationReport( gateClosedReason: $detail, networks: $networks ),
			default           => new RevocationReport( skipped: [ $id => $detail ], networks: $networks ),
		};
	}

	/**
	 * Revokes one account's credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return array{0: string, 1: string} The outcome, and a failure message, skip reason or gate reason.
	 */
	protected function revoke( SocialAccount $account ): array
	{
		try {
			$driver = $this->networks->driver( (string) $account->network );
		} catch ( UnknownNetworkException ) {
			return [ self::SKIPPED, RevocationReport::SKIPPED_UNKNOWN_NETWORK ];
		} catch ( Throwable $exception ) {
			return $this->unexpected( $exception );
		}

		if ( ! $driver instanceof RevokesAuth ) {
			return [ self::SKIPPED, RevocationReport::SKIPPED_NOTHING_TO_REVOKE ];
		}

		if ( null === $account->getRawOriginal( 'auth' ) ) {
			return [ self::SKIPPED, RevocationReport::SKIPPED_NOTHING_TO_REVOKE ];
		}

		if ( ! $account->hasCredentials() ) {
			return [ self::SKIPPED, RevocationReport::SKIPPED_UNREADABLE ];
		}

		$decision = $this->gate->check();

		if ( ! $decision->isOpen() ) {
			return [ self::GATE_CLOSED, (string) $decision->reason() ];
		}

		try {
			return $driver->revokeAuth( $account )
				? [ self::REVOKED, '' ]
				: [ self::SKIPPED, RevocationReport::SKIPPED_NOTHING_TO_REVOKE ];
		} catch ( NetworkException $exception ) {
			return [ self::FAILED, $exception->getMessage() ];
		} catch ( Throwable $exception ) {
			return $this->unexpected( $exception );
		}
	}

	/**
	 * Reports an unexpected exception and records it without its message.
	 *
	 * Only network failures keep their message: their text is built to be
	 * shown. Anything else could carry a URL or credential, so it goes only
	 * to the exception handler.
	 *
	 * @since 1.0.0
	 *
	 * @param  Throwable  $exception  The exception.
	 *
	 * @return array{0: string, 1: string} The failed outcome.
	 */
	protected function unexpected( Throwable $exception ): array
	{
		report( $exception );

		return [ self::FAILED, Translations::line( 'Unexpected :exception; see the application log.', [ 'exception' => $exception::class ] ) ];
	}
}
