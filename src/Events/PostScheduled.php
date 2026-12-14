<?php

/**
 * PostScheduled event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

/**
 * Fired when a post becomes `scheduled` through schedule() or publishNow(), and on every reschedule of a `scheduled` post.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PostScheduled extends PostEvent
{
}
