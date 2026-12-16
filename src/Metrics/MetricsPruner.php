<?php

/**
 * MetricsPruner.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Casts\UtcDate;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes metrics older than the `social-media.metrics` retention settings.
 *
 * Follower snapshots are pruned by `date` and post totals by `synced_at`,
 * each through its pruning index. Rows go in chunks of `prune_chunk_size`,
 * one statement per chunk, so no lock is held for long and an interrupted
 * run loses nothing: the next run carries on. A post's totals are only
 * deleted when they haven't been synced since the cutoff, so a sync that
 * lands mid-prune keeps its row.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MetricsPruner
{
	/**
	 * Creates the pruner.
	 *
	 * @since 1.0.0
	 *
	 * @param  MetricsSettings  $settings  The metrics config.
	 */
	public function __construct( protected MetricsSettings $settings )
	{
	}

	/**
	 * Deletes follower snapshots for days before the retention window.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|null  $now  The time to count back from. Defaults to now.
	 *
	 * @return int The snapshots deleted.
	 */
	public function pruneAccountMetrics( ?CarbonInterface $now = null ): int
	{
		$cutoff = $this->accountCutoff( $now );

		if ( null === $cutoff ) {
			return 0;
		}

		return $this->deleteInChunks(
			fn (): Builder => SocialAccountMetric::query()->where( 'date', '<', UtcDate::day( $cutoff ) ),
			'date',
		);
	}

	/**
	 * Deletes post totals last synced before the retention window.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|null  $now  The time to count back from. Defaults to now.
	 *
	 * @return int The rows deleted.
	 */
	public function pruneTargetMetrics( ?CarbonInterface $now = null ): int
	{
		$cutoff = $this->targetCutoff( $now );

		if ( null === $cutoff ) {
			return 0;
		}

		$syncedBefore = ( new SocialTargetMetric() )->fromDateTime( $cutoff );

		return $this->deleteInChunks(
			fn (): Builder => SocialTargetMetric::query()->where( 'synced_at', '<', $syncedBefore ),
			'synced_at',
		);
	}

	/**
	 * Gets the first day of follower snapshots that is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|null  $now  The time to count back from. Defaults to now.
	 *
	 * @return CarbonImmutable|null The day, at UTC midnight, or null when snapshots are kept forever.
	 */
	public function accountCutoff( ?CarbonInterface $now = null ): ?CarbonImmutable
	{
		$days = $this->settings->accountRetentionDays();

		if ( null === $days ) {
			return null;
		}

		return $this->now( $now )->startOfDay()->subDays( $days );
	}

	/**
	 * Gets the earliest last-sync time whose post totals are kept.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|null  $now  The time to count back from. Defaults to now.
	 *
	 * @return CarbonImmutable|null The time, in UTC, or null when post totals are kept forever.
	 */
	public function targetCutoff( ?CarbonInterface $now = null ): ?CarbonImmutable
	{
		$days = $this->settings->targetRetentionDays();

		if ( null === $days ) {
			return null;
		}

		return $this->now( $now )->subDays( $days );
	}

	/**
	 * Deletes the matching rows a chunk at a time, oldest first.
	 *
	 * Each chunk is one `DELETE … LIMIT` (a row-id subquery on SQLite and
	 * PostgreSQL), ordered by the pruned column and id so it walks the
	 * pruning index.
	 *
	 * @since 1.0.0
	 *
	 * @param  callable(): Builder  $query   Builds the query for the rows to delete.
	 * @param  string               $column  The pruned column.
	 *
	 * @return int The rows deleted.
	 */
	protected function deleteInChunks( callable $query, string $column ): int
	{
		$chunkSize = $this->settings->pruneChunkSize();
		$total     = 0;

		do {
			$deleted = $query()
				->orderBy( $column )
				->orderBy( 'id' )
				->limit( $chunkSize )
				->delete();

			$total += $deleted;
		} while ( $deleted >= $chunkSize );

		return $total;
	}

	/**
	 * Gets the time to count back from, in UTC.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|null  $now  The given time, if any.
	 *
	 * @return CarbonImmutable The time.
	 */
	protected function now( ?CarbonInterface $now ): CarbonImmutable
	{
		return CarbonImmutable::instance( $now ?? CarbonImmutable::now() )->utc();
	}
}
