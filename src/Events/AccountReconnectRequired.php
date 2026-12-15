<?php

/**
 * AccountReconnectRequired event.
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
 * Fired when a connected account moves to `reconnect_required`.
 *
 * It fires once per move: an account that's already `reconnect_required`
 * doesn't fire it again. Hosts use it to tell the user to connect the account
 * again.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AccountReconnectRequired implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account, now `reconnect_required`.
	 * @param  string         $message  Why it needs reconnecting, ready to display.
	 */
	public function __construct(
		public SocialAccount $account,
		public string $message,
	) {
	}
}
