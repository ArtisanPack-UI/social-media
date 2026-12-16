<?php

/**
 * PruneMetricsCommand.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Console\Commands;

use ArtisanPackUI\SocialMedia\Metrics\MetricsPruner;
use Illuminate\Console\Command;

/**
 * The daily command that deletes metrics past their retention.
 *
 * Schedule it once a day in the host application:
 *
 *     Schedule::command( 'social-media:prune-metrics' )->daily();
 *
 * It deletes follower snapshots older than
 * `social-media.metrics.account_retention_days` and post totals last synced
 * more than `social-media.metrics.target_retention_days` ago, in chunks of
 * `prune_chunk_size`. It never calls a network, so it runs while the
 * publishing gate is closed too, and running it again deletes nothing more.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PruneMetricsCommand extends Command
{
	/**
	 * The command's signature.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $signature = 'social-media:prune-metrics';

	/**
	 * The command's description.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $description = 'Delete social media metrics older than the retention settings';

	/**
	 * Runs the command.
	 *
	 * @since 1.0.0
	 *
	 * @param  MetricsPruner  $pruner  The pruner.
	 *
	 * @return int The exit code.
	 */
	public function handle( MetricsPruner $pruner ): int
	{
		$accountMetrics = $pruner->pruneAccountMetrics();
		$targetMetrics  = $pruner->pruneTargetMetrics();

		$this->components->info(
			trans_choice( 'Deleted :count follower snapshot.|Deleted :count follower snapshots.', $accountMetrics )
			. ' '
			. trans_choice( 'Deleted :count post metric.|Deleted :count post metrics.', $targetMetrics ),
		);

		return self::SUCCESS;
	}
}
