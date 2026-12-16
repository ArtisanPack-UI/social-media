<?php

/**
 * TargetSkipped event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

/**
 * Fired when a target fails send-time validation and is never sent. `error` says why.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TargetSkipped extends TargetEvent
{
}
