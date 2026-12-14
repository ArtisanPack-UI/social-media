<?php

/**
 * TargetFailed event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;

/**
 * Fired when a target gives up. `error` says why, and the counts give "n of m segments sent".
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TargetFailed extends TargetEvent
{
	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target             The failed target.
	 * @param  TargetErrorKind   $errorKind          Why it failed.
	 * @param  int               $segmentsPublished  How many of its segments published before it failed.
	 * @param  int               $segmentsTotal      How many segments it has.
	 */
	public function __construct(
		SocialPostTarget $target,
		public TargetErrorKind $errorKind,
		public int $segmentsPublished,
		public int $segmentsTotal,
	) {
		parent::__construct( $target );
	}
}
