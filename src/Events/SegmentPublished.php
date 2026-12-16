<?php

/**
 * SegmentPublished event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Fired when a segment exists on its network, so a host can show a thread's progress.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SegmentPublished implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment  The published segment.
	 */
	public function __construct( public SocialPostSegment $segment )
	{
	}
}
