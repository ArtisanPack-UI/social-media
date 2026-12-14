<?php

/**
 * PostReleased event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

/**
 * Fired when a held post is released and becomes `scheduled`. Fired instead of PostScheduled.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PostReleased extends PostEvent
{
}
