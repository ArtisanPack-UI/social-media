<?php

/**
 * PostPartiallyPublished event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

/**
 * Fired when a post finished with some segments published and some targets failed or skipped.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PostPartiallyPublished extends PostEvent
{
}
