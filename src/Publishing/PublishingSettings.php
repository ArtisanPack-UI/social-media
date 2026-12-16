<?php

/**
 * PublishingSettings.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Publishing;

/**
 * Reads the `social-media.publishing` settings, with the defaults from decision record 0003.
 *
 * Values are read on every call, so a changed config takes effect at once.
 * Negative or non-numeric values fall back to the default.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishingSettings
{
	/**
	 * The shortest stale threshold, in minutes.
	 *
	 * PublishToTarget times out a minute under the threshold and never under a
	 * minute, so anything shorter would let the reaper take back a live send.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MIN_STALE_MINUTES = 2;

	/**
	 * How late a due post may still be sent, in minutes. At least 1.
	 *
	 * A window of 0 would make every post late by the time its job runs, so
	 * nothing would ever be sent.
	 *
	 * @since 1.0.0
	 *
	 * @return int The grace window.
	 */
	public function graceMinutes(): int
	{
		return max( 1, $this->integer( 'grace_minutes', 60 ) );
	}

	/**
	 * How long a send may stay in flight before the reaper treats it as abandoned, in minutes. At least 2.
	 *
	 * @since 1.0.0
	 *
	 * @return int The stale threshold.
	 */
	public function staleMinutes(): int
	{
		return max( static::MIN_STALE_MINUTES, $this->integer( 'stale_minutes', 15 ) );
	}

	/**
	 * The most seconds one PublishToTarget run may take: a minute less than `stale_minutes`, and at least 60.
	 *
	 * It bounds a whole run, including media preparation and every segment
	 * the run sends, not a single segment.
	 *
	 * @since 1.0.0
	 *
	 * @return int The seconds.
	 */
	public function sendTimeoutSeconds(): int
	{
		return max( 60, $this->staleMinutes() * 60 - 60 );
	}

	/**
	 * Send attempts per target, per round of retries. At least 1.
	 *
	 * @since 1.0.0
	 *
	 * @return int The attempt limit.
	 */
	public function maxAttempts(): int
	{
		return max( 1, $this->integer( 'max_attempts', 3 ) );
	}

	/**
	 * The delays before attempts 2, 3 and so on, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @return list<int> The delays.
	 */
	public function backoffSeconds(): array
	{
		$value = config( 'social-media.publishing.backoff_seconds' );

		if ( is_numeric( $value ) ) {
			$value = [ $value ];
		}

		if ( ! is_array( $value ) ) {
			return [ 60, 300 ];
		}

		$delays = [];

		foreach ( $value as $delay ) {
			if ( is_numeric( $delay ) && $delay >= 0 ) {
				$delays[] = (int) $delay;
			}
		}

		return [] === $delays ? [ 60, 300 ] : $delays;
	}

	/**
	 * The longest a target will wait out a rate limit before it fails, in minutes.
	 *
	 * @since 1.0.0
	 *
	 * @return int The wait cap.
	 */
	public function maxRateLimitWaitMinutes(): int
	{
		return $this->integer( 'max_rate_limit_wait_minutes', 360 );
	}

	/**
	 * Reads a non-negative integer setting.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key      The key under `social-media.publishing`.
	 * @param  int     $default  The value to use when it's missing or invalid.
	 *
	 * @return int The value.
	 */
	protected function integer( string $key, int $default ): int
	{
		$value = config( 'social-media.publishing.' . $key );

		return is_numeric( $value ) && $value >= 0 ? (int) $value : $default;
	}
}
