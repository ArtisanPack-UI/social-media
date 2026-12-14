<?php

/**
 * AccountConnected event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Fired when an account is connected, or connected again, through SocialAccount::connect().
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountConnected implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account      The connected account.
	 * @param  bool           $reconnected  Whether the account already existed.
	 */
	public function __construct(
		public SocialAccount $account,
		public bool $reconnected,
	) {
	}
}
