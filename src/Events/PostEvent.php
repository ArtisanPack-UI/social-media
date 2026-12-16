<?php

/**
 * PostEvent base class.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Base for the events fired when a post changes status.
 *
 * Every post event is dispatched after the surrounding transaction commits, so
 * a listener never sees a state that was rolled back.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
abstract class PostEvent implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post, in its new status.
	 */
	public function __construct( public SocialPost $post )
	{
	}
}
