<?php

/**
 * TargetEvent base class.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Base for the events fired when a target reaches an outcome.
 *
 * Dispatched after the surrounding transaction commits.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
abstract class TargetEvent implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target, in its new status.
	 */
	public function __construct( public SocialPostTarget $target )
	{
	}
}
