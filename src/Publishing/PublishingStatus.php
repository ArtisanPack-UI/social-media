<?php

/**
 * PublishingStatus service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Publishing;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Records and reports whether the scheduler and a queue worker are running.
 *
 * `social-media:publish-due` stamps "scheduler seen" on every run and queues
 * a heartbeat job that stamps "worker seen" when a worker picks it up. A host
 * reads both to warn that scheduled posts won't go out, for example "the
 * scheduler hasn't run for 10 minutes". The stamps live in the cache store
 * named by `social-media.cache_store`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishingStatus
{
	/**
	 * The cache key for the scheduler's last run.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const SCHEDULER_KEY = 'social-media:status:scheduler-seen-at';

	/**
	 * The cache key for the last heartbeat a worker ran.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const WORKER_KEY = 'social-media:status:worker-seen-at';

	/**
	 * How recent a stamp must be, in minutes, for its process to count as running when no limit is given.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DEFAULT_RUNNING_WITHIN_MINUTES = 5;

	/**
	 * Gets the cache store the package keeps its bookkeeping in.
	 *
	 * @since 1.0.0
	 *
	 * @return Repository The store.
	 */
	public static function cache(): Repository
	{
		$store = config( 'social-media.cache_store' );

		return Cache::store( is_string( $store ) && '' !== $store ? $store : null );
	}

	/**
	 * Records that the scheduler ran `publish-due` now.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function markSchedulerSeen(): void
	{
		$this->stamp( static::SCHEDULER_KEY );
	}

	/**
	 * Records that a queue worker ran the heartbeat job now.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function markWorkerSeen(): void
	{
		$this->stamp( static::WORKER_KEY );
	}

	/**
	 * Gets when the scheduler last ran `publish-due`.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null The time in UTC, or null when it never has, or the cache was cleared.
	 */
	public function schedulerSeenAt(): ?CarbonImmutable
	{
		return $this->read( static::SCHEDULER_KEY );
	}

	/**
	 * Gets when a queue worker last ran the heartbeat job.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null The time in UTC, or null when none has, or the cache was cleared.
	 */
	public function workerSeenAt(): ?CarbonImmutable
	{
		return $this->read( static::WORKER_KEY );
	}

	/**
	 * Checks whether the scheduler has run `publish-due` recently.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $withinMinutes  How recent the last run must be.
	 *
	 * @return bool Whether it ran within that time.
	 */
	public function schedulerIsRunning( int $withinMinutes = self::DEFAULT_RUNNING_WITHIN_MINUTES ): bool
	{
		return $this->recent( $this->schedulerSeenAt(), $withinMinutes );
	}

	/**
	 * Checks whether a queue worker has run the heartbeat job recently.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $withinMinutes  How recent the last heartbeat must be.
	 *
	 * @return bool Whether one ran within that time.
	 */
	public function workerIsRunning( int $withinMinutes = self::DEFAULT_RUNNING_WITHIN_MINUTES ): bool
	{
		return $this->recent( $this->workerSeenAt(), $withinMinutes );
	}

	/**
	 * Stores the current time under a key, with no expiry.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The cache key.
	 *
	 * @return void
	 */
	protected function stamp( string $key ): void
	{
		static::cache()->forever( $key, CarbonImmutable::now( 'UTC' )->getTimestamp() );
	}

	/**
	 * Reads a stamp.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The cache key.
	 *
	 * @return CarbonImmutable|null The time in UTC, or null when it's missing or unreadable.
	 */
	protected function read( string $key ): ?CarbonImmutable
	{
		$value = static::cache()->get( $key );

		return is_int( $value ) ? CarbonImmutable::createFromTimestamp( $value, 'UTC' ) : null;
	}

	/**
	 * Checks whether a stamp is no older than the given minutes.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable|null  $seenAt         The stamp.
	 * @param  int                   $withinMinutes  The limit.
	 *
	 * @return bool Whether it's recent.
	 */
	protected function recent( ?CarbonImmutable $seenAt, int $withinMinutes ): bool
	{
		return null !== $seenAt && $seenAt->greaterThanOrEqualTo( CarbonImmutable::now( 'UTC' )->subMinutes( max( 0, $withinMinutes ) ) );
	}
}
