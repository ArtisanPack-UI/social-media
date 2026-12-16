<?php

/**
 * LinkBehavior enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

/**
 * How a network shows a target's link.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum LinkBehavior: string
{
	/**
	 * The network builds its own preview from the URL in the text. The package sends nothing extra.
	 *
	 * @since 1.0.0
	 */
	case Unfurled = 'unfurled';

	/**
	 * The package builds the card from the target's `link_preview`.
	 *
	 * @since 1.0.0
	 */
	case Card = 'card';

	/**
	 * The link is sent as a native link block.
	 *
	 * @since 1.0.0
	 */
	case Block = 'block';
}
