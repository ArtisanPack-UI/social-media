<?php

/**
 * RefreshAccountAuth job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Accounts\AccountHealth;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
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
use Illuminate\Queue\SerializesModels;

/**
 * Runs the daily health check for one account.
 *
 * `social-media:refresh-accounts` queues one per connected account. See
 * AccountHealth for what a check does. A closed publishing gate skips the
 * check. When the network can't answer, the job is released and tried again
 * later, up to `$tries` times; after that the account is left as it was until
 * the next day's run, with `last_verified_at` showing when it last passed.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RefreshAccountAuth implements ShouldBeUnique, ShouldQueue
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
	 * The longest a rate limit may defer the check, in seconds. A longer wait gives up until tomorrow.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_RATE_LIMIT_WAIT = 3600;

	/**
	 * How many times the check runs before it gives up for the day.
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
	 * How long a queued check blocks another for the same account, in seconds.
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
	 * @param  SocialAccount  $account  The account to check.
	 */
	public function __construct( public SocialAccount $account )
	{
		$this->onConnection( config( 'social-media.queue.connection' ) );
		$this->onQueue( config( 'social-media.queue.name' ) );
	}

	/**
	 * Gets the id that keeps one check per account in the queue.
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
	 * Checks the account.
	 *
	 * @since 1.0.0
	 *
	 * @param  AccountHealth  $health  The health check.
	 *
	 * @return void
	 */
	public function handle( AccountHealth $health ): void
	{
		try {
			$health->check( $this->account );
		} catch ( PublishingGateClosedException ) {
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
	 * Releases the job for another try, unless it has run out of tries.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $delay  Seconds to wait.
	 *
	 * @return void
	 */
	protected function retryLater( int $delay ): void
	{
		if ( null === $this->job || $this->attempts() >= $this->tries ) {
			return;
		}

		$this->release( $delay );
	}
}
