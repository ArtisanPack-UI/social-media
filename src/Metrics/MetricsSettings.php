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
