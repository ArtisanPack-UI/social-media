<?php

/**
 * RevokesAuth contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Contracts;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;

/**
 * Implemented by drivers whose network can revoke stored credentials.
 *
 * Teardown (AccountRevoker) calls it once per credential key before the
 * package's tables are dropped. It reads only the account's stored payload,
 * never host settings (decision record 0001), and the caller checks the
 * publishing gate first. A driver that doesn't implement it, such as
 * Tumblr's, has nothing to revoke.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface RevokesAuth
{
	/**
	 * Revokes the account's stored credentials on the network.
	 *
	 * Credentials the network already considers revoked count as revoked.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws RejectedException When the network refuses the revoke or can't be reached.
	 *
	 * @return bool True when credentials were revoked, false when the account has none the network can revoke.
	 */
	public function revokeAuth( SocialAccount $account ): bool;
}
