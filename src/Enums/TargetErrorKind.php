<?php

/**
 * TargetErrorKind enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Enums;

/**
 * Why a target failed, so the UI can tell "may have posted" apart without parsing the message.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum TargetErrorKind: string
{
	/**
	 * The network refused the request. Nothing was posted.
	 *
	 * @since 1.0.0
	 */
	case Rejected = 'rejected';

	/**
	 * The request may have taken effect. The post may exist.
	 *
	 * @since 1.0.0
	 */
	case Ambiguous = 'ambiguous';

	/**
	 * The network's rate limit would have held the target too long.
	 *
	 * @since 1.0.0
	 */
	case RateLimited = 'rate_limited';

	/**
	 * The account's credentials are invalid or revoked.
	 *
	 * @since 1.0.0
	 */
	case Authentication = 'authentication';
}
