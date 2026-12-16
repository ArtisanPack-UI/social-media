<?php

/**
 * MetricsSettings.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

/**
 * Reads the `social-media.metrics` config, falling back to the defaults for missing or invalid values.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MetricsSettings
{
	/**
	 * The longest jitter, in seconds: the hourly runs must not overlap.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_JITTER_SECONDS = 3000;

	/**
	 * The most posts asked about in one fetchPostMetrics() call.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_BATCH_SIZE = 500;

	/**
	 * The most rows one prune statement deletes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_PRUNE_CHUNK_SIZE = 10000;

	/**
	 * The longest retention, in days: a hundred years.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_RETENTION_DAYS = 36500;

	/**
	 * Gets how many days after publishing a target's metrics keep being synced.
	 *
	 * @since 1.0.0
	 *
	 * @return int The window, at least 1 day.
	 */
	public function windowDays(): int
	{
		return max( 1, $this->integer( 'window_days', 30 ) );
	}

	/**
	 * Gets the most an account's sync is delayed by, so the accounts don't all call their networks at once.
	 *
	 * @since 1.0.0
	 *
	 * @return int Seconds, at most MAX_JITTER_SECONDS.
	 */
	public function jitterSeconds(): int
	{
		return min( static::MAX_JITTER_SECONDS, $this->integer( 'jitter_seconds', 900 ) );
	}

	/**
	 * Gets how many posts are passed to one fetchPostMetrics() call. The client batches them further as its network needs.
	 *
	 * @since 1.0.0
	 *
	 * @return int The batch size, from 1 to MAX_BATCH_SIZE.
	 */
	public function batchSize(): int
	{
		return min( static::MAX_BATCH_SIZE, max( 1, $this->integer( 'batch_size', 100 ) ) );
	}

	/**
	 * Gets how many days of daily follower snapshots are kept.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null Days, from 1 to MAX_RETENTION_DAYS, or null to keep them forever.
	 */
	public function accountRetentionDays(): ?int
	{
		return $this->retentionDays( 'account_retention_days', 730 );
	}

	/**
	 * Gets how many days a post's totals are kept after their last sync.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null Days, from 1 to MAX_RETENTION_DAYS, or null to keep them forever.
	 */
	public function targetRetentionDays(): ?int
	{
		return $this->retentionDays( 'target_retention_days', 365 );
	}

	/**
	 * Gets the most rows one prune statement deletes.
	 *
	 * @since 1.0.0
	 *
	 * @return int The chunk size, from 1 to MAX_PRUNE_CHUNK_SIZE.
	 */
	public function pruneChunkSize(): int
	{
		return min( static::MAX_PRUNE_CHUNK_SIZE, max( 1, $this->integer( 'prune_chunk_size', 1000 ) ) );
	}

	/**
	 * Reads a retention setting.
	 *
	 * Null keeps the rows forever. Any other value that isn't a whole number
	 * of days of at least 1 falls back to the default, so an invalid value
	 * never deletes more than the default would. Longer retentions are cut
	 * to MAX_RETENTION_DAYS.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key      The key under `social-media.metrics`.
	 * @param  int     $default  The days when the value is invalid.
	 *
	 * @return int|null The days, from 1 to MAX_RETENTION_DAYS, or null to keep the rows forever.
	 */
	protected function retentionDays( string $key, int $default ): ?int
	{
		$value = config( 'social-media.metrics.' . $key, $default );

		if ( null === $value ) {
			return null;
		}

		$days = is_bool( $value ) ? false : filter_var( $value, FILTER_VALIDATE_INT );

		if ( false === $days || $days < 1 ) {
			return $default;
		}

		return min( static::MAX_RETENTION_DAYS, $days );
	}

	/**
	 * Reads a non-negative integer setting.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key      The key under `social-media.metrics`.
	 * @param  int     $default  The value when it's missing or invalid.
	 *
	 * @return int The value.
	 */
	protected function integer( string $key, int $default ): int
	{
		$value = config( 'social-media.metrics.' . $key );

		return is_numeric( $value ) && $value >= 0 ? (int) $value : $default;
	}
}
