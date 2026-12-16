<?php

/**
 * MetricsJob base class.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;

/**
 * A metrics sync for one account, which never lets one account's failure stop the others.
 *
 * `social-media:sync-metrics` queues one of each subclass per connected
 * account. A closed publishing gate skips the sync. When the network can't
 * answer, the job is released and tried again, up to `$tries` times, and a
 * rate limit is waited out when it lifts within MAX_RATE_LIMIT_WAIT. Past
 * that, or on a `sync` queue, the job gives up until the next hourly run. Refused credentials move
 * the account to `reconnect_required` without failing the job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
abstract class MetricsJob implements ShouldBeUnique, ShouldQueue
{
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;
	use SerializesModels;

	/**
	 * The delays before the second and later tries, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	public const RETRY_DELAYS = [ 60, 300 ];

	/**
	 * The longest a rate limit may defer the sync, in seconds. A longer wait gives up until the next run.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_RATE_LIMIT_WAIT = 1800;

	/**
	 * How many times the sync runs before it gives up until the next run.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public int $tries = 3;

	/**
	 * Whether a job whose account was deleted before it ran is dropped instead of failing.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public bool $deleteWhenMissingModels = true;

	/**
	 * How long a queued sync blocks another of the same kind for the same account, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public int $uniqueFor = 3600;

	/**
	 * Creates the job on the package's queue.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account to sync.
	 */
	public function __construct( public SocialAccount $account )
	{
		$this->onConnection( config( 'social-media.queue.connection' ) );
		$this->onQueue( config( 'social-media.queue.name' ) );
	}

	/**
	 * Gets the id that keeps one sync of this kind per account in the queue.
	 *
	 * @since 1.0.0
	 *
	 * @return string The id.
	 */
	public function uniqueId(): string
	{
		return (string) $this->account->getKey();
	}

	/**
	 * Gets the cache store that holds the uniqueness lock.
	 *
	 * @since 1.0.0
	 *
	 * @return Repository The package's cache store.
	 */
	public function uniqueVia(): Repository
	{
		return PublishingStatus::cache();
	}

	/**
	 * Syncs the account.
	 *
	 * @since 1.0.0
	 *
	 * @param  MetricsSync  $metrics  The metrics sync.
	 *
	 * @return void
	 */
	public function handle( MetricsSync $metrics ): void
	{
		try {
			$this->sync( $metrics );
		} catch ( PublishingGateClosedException|AuthenticationException ) {
			return;
		} catch ( UnknownNetworkException|InvalidNetworkDriverException $exception ) {
			report( $exception );
		} catch ( RateLimitedException $exception ) {
			$delay = max( 1, (int) ceil( CarbonImmutable::now( 'UTC' )->diffInSeconds( $exception->retryAt, false ) ) );

			if ( $delay <= static::MAX_RATE_LIMIT_WAIT ) {
				$this->retryLater( $delay );
			}
		} catch ( RejectedException $exception ) {
			if ( $exception->retryable ) {
				$this->retryLater( static::RETRY_DELAYS[ min( max( $this->attempts(), 1 ), count( static::RETRY_DELAYS ) ) - 1 ] );
			}
		}
	}

	/**
	 * Runs this job's sync.
	 *
	 * @since 1.0.0
	 *
	 * @param  MetricsSync  $metrics  The metrics sync.
	 *
	 * @return void
	 */
	abstract protected function sync( MetricsSync $metrics ): void;

	/**
	 * Releases the job for another try, unless it has run out of tries or runs on a `sync` queue.
	 *
	 * A `sync` queue can't run a released job later, and a released job keeps
	 * its uniqueness lock until `uniqueFor` runs out, which would block the
	 * next sync of the account. There the job ends instead, and the next run
	 * tries again.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $delay  Seconds to wait.
	 *
	 * @return void
	 */
	protected function retryLater( int $delay ): void
	{
		if ( null === $this->job || $this->job instanceof SyncJob || $this->attempts() >= $this->tries ) {
			return;
		}

		$this->release( $delay );
	}
}
