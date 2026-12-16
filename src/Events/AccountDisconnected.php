<?php

/**
 * AccountDisconnected event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Fired when an account is disconnected through SocialAccount::disconnect().
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountDisconnected implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount          $account     The disconnected account, its stored credentials cleared.
	 * @param  RevocationReport|null  $revocation  What happened to its access on the network, or null when revoking wasn't asked for.
	 */
	public function __construct(
		public SocialAccount $account,
		public ?RevocationReport $revocation,
	) {
	}
}
