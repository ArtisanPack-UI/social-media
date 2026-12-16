<?php

/**
 * RecordWorkerHeartbeat job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Stamps "worker seen" when a queue worker picks it up.
 *
 * `social-media:publish-due` queues one every minute on the package's queue,
 * so the stamp shows that a worker is processing that queue. The job is
 * unique: while no worker runs, at most one waits in the queue per
 * `$uniqueFor` seconds instead of one per minute. The lock is short, so a
 * heartbeat lost from the queue hides a running worker for minutes, not hours.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RecordWorkerHeartbeat implements ShouldBeUnique, ShouldQueue
{
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;

	/**
	 * How long a queued heartbeat blocks the next one, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public int $uniqueFor = 600;

	/**
	 * Creates the job on the package's queue.
	 *
	 * @since 1.0.0
	 */
	public function __construct()
	{
		$this->onConnection( config( 'social-media.queue.connection' ) );
		$this->onQueue( config( 'social-media.queue.name' ) );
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
	 * Stamps "worker seen".
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingStatus  $status  The status store.
	 *
	 * @return void
	 */
	public function handle( PublishingStatus $status ): void
	{
		$status->markWorkerSeen();
	}
}
