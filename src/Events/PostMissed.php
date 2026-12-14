<?php

/**
 * PostMissed event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

/**
 * Fired when a scheduled post wasn't sent within the grace window and becomes `missed`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PostMissed extends PostEvent
{
}
