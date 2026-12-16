<?php

/**
 * RevocationReport.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Accounts;

/**
 * What AccountRevoker did for each account.
 *
 * Every account it reached is in exactly one of revoked, failed or skipped.
 * When the publishing gate was closed, gateClosedReason holds the gate's
 * reason and the accounts it hadn't reached yet are in none of them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class RevocationReport
{
	/**
	 * Nothing to revoke: the network has no revoke (as with Tumblr), the account has no credentials it can revoke, or disconnect() already cleared them.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const SKIPPED_NOTHING_TO_REVOKE = 'nothing_to_revoke';

	/**
	 * The account's credentials can't be decrypted, for example after an `APP_KEY` rotation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const SKIPPED_UNREADABLE = 'unreadable';

	/**
	 * The account's network is no longer registered.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const SKIPPED_UNKNOWN_NETWORK = 'unknown_network';

	/**
	 * Another connected account uses the same credentials, such as a second Tumblr blog from the same login, so revoking would cut it off too.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const SKIPPED_SHARED_CREDENTIALS = 'shared_credentials';

	/**
	 * Creates the report.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<int|string>             $revoked           Ids of accounts whose credentials were revoked.
	 * @param  array<int|string, string>    $failed            Failure messages, by account id.
	 * @param  array<int|string, string>    $skipped           Skip reasons (the SKIPPED_ constants), by account id.
	 * @param  string|null                  $gateClosedReason  The publishing gate's reason, when it stopped the revocation.
	 * @param  array<int|string, string>    $networks          The network key of every account reached, by account id.
	 */
	public function __construct(
		public array $revoked = [],
		public array $failed = [],
		public array $skipped = [],
		public ?string $gateClosedReason = null,
		public array $networks = [],
	) {
	}

	/**
	 * Counts the skipped accounts by reason.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, int> Counts, keyed by the SKIPPED_ constants.
	 */
	public function skippedByReason(): array
	{
		return array_count_values( $this->skipped );
	}

	/**
	 * Gets the ids of revoked accounts on a network.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network  The network key.
	 *
	 * @return list<int|string> The account ids.
	 */
	public function revokedOn( string $network ): array
	{
		return array_values( array_filter( $this->revoked, fn ( int|string $id ): bool => $network === ( $this->networks[ $id ] ?? null ) ) );
	}

	/**
	 * Checks whether the publishing gate stopped the revocation, before it started or part way.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the gate was closed.
	 */
	public function gateClosed(): bool
	{
		return null !== $this->gateClosedReason;
	}
}
