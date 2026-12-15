<?php

/**
 * SyncAccountMetrics job.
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
 * Syncs one account's daily follower snapshot.
 *
 * Stores the account's follower, following and post counts as today's UTC
 * snapshot. See MetricsJob for how failures are handled.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SyncAccountMetrics extends MetricsJob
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
		$metrics->syncAccount( $this->account );
	}
}
