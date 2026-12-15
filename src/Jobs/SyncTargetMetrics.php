<?php

/**
 * SyncTargetMetrics job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;

/**
 * Syncs the totals of one account's recently published posts.
 *
 * Stores the latest likes, reposts, replies, quotes and notes of the
 * account's posts published within `social-media.metrics.window_days`. See
 * MetricsJob for how failures are handled.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SyncTargetMetrics extends MetricsJob
{
	/**
	 * Runs the sync.
	 *
	 * @since 1.0.0
	 *
	 * @param  MetricsSync  $metrics  The metrics sync.
	 *
	 * @return void
	 */
	protected function sync( MetricsSync $metrics ): void
	{
		$metrics->syncTargets( $this->account );
	}
}
