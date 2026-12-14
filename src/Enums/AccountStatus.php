<?php

/**
 * AccountStatus enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Enums;

/**
 * The status of a connected account.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum AccountStatus: string
{
	/**
	 * The credentials work, as far as the package knows.
	 *
	 * @since 1.0.0
	 */
	case Connected = 'connected';

	/**
	 * The credentials failed and couldn't be refreshed. The user must connect again.
	 *
	 * @since 1.0.0
	 */
	case ReconnectRequired = 'reconnect_required';

	/**
	 * The user disconnected the account. Its targets keep pointing at it, so post history survives.
	 *
	 * @since 1.0.0
	 */
	case Disconnected = 'disconnected';
}
