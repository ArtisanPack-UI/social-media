<?php

/**
 * PublishDueCommand.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Console\Commands;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Jobs\RecordWorkerHeartbeat;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use ArtisanPackUI\SocialMedia\Publishing\Reaper;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use ArtisanPackUI\SocialMedia\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The per-minute command that drives scheduled publishing.
 *
 * Schedule it every minute in the host application:
 *
 *     Schedule::command( 'social-media:publish-due' )->everyMinute();
 *
 * Each run, in order: stamps "scheduler seen"; runs the reaper; moves
 * `scheduled` posts past their grace window to `missed`; dispatches
 * PublishSocialPost for the due ones while the publishing gate is open; and
 * queues the worker heartbeat. Every time is compared in UTC. While the
 * queue's `retry_after` is shorter than a send can take, it also warns, in
 * its output every run and in the log at most once an hour.
 *
 * It's safe to run concurrently. Each due post is dispatched once per
 * `stale_minutes` through an atomic cache `add`, and the job's claim is a
 * compare-and-set, so even a duplicate dispatch can't send a post twice.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishDueCommand extends Command
{

	/**
	 * The cache key that limits the `retry_after` log warning to once an hour.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const RETRY_AFTER_WARNING_KEY = 'social-media:status:retry-after-warned';

	/**
	 * The command's signature.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $signature = 'social-media:publish-due';

	/**
	 * The command's description.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $description = 'Dispatch due social posts, mark late ones missed, and recover stuck sends';

	/**
	 * Runs the command.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher   $publisher  The publisher.
	 * @param  Reaper            $reaper     The reaper.
	 * @param  PublishingGate    $gate       The host's publishing gate.
	 * @param  PublishingStatus  $status     The scheduler and worker stamps.
	 *
	 * @return int The exit code.
	 */
	public function handle( SocialPublisher $publisher, Reaper $reaper, PublishingGate $gate, PublishingStatus $status ): int
	{
		$status->markSchedulerSeen();

		$reaped = $reaper->reap();
		$missed = $this->markMissed( $publisher );
		$gated  = $gate->check();

		if ( $gated->isOpen() ) {
			$dispatched = $this->dispatchDue( $publisher );
		} else {
			$dispatched = 0;

			$this->components->warn( __( 'Publishing is paused: :reason', [ 'reason' => (string) $gated->reason() ] ) );
		}

		RecordWorkerHeartbeat::dispatch();

		$this->warnAboutRetryAfter( $status );

		$this->components->info( __( 'Dispatched :dispatched due, :missed missed; reaper requeued :requeued, failed :failed, re-dispatched :redispatched and rolled up :rolled_up.', [
			'dispatched'   => $dispatched,
			'missed'       => $missed,
			'requeued'     => $reaped['requeued'],
			'failed'       => $reaped['failed'],
			'redispatched' => $reaped['redispatched'],
			'rolled_up'    => $reaped['rolled_up'],
		] ) );

		return self::SUCCESS;
	}

	/**
	 * Warns when the queue would hand a long send to a second worker.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingStatus  $status  The publishing status.
	 *
	 * @return void
	 */
	protected function warnAboutRetryAfter( PublishingStatus $status ): void
	{
		if ( ! $status->retryAfterIsTooShort() ) {
			return;
		}

		$replace = [
			'current' => (int) $status->queueRetryAfter(),
			'minimum' => $status->minimumRetryAfter(),
		];

		$this->components->warn( Translations::line( 'The queue connection\'s retry_after (:current seconds) is shorter than a social media send can take. Set it to at least :minimum seconds in config/queue.php, or a long send is handed to a second worker and wastes an attempt.', $replace ) );

		if ( PublishingStatus::cache()->add( static::RETRY_AFTER_WARNING_KEY, true, 3600 ) ) {
			Log::warning( sprintf(
				'The queue connection\'s retry_after (%d seconds) is shorter than a social media send can take. Set it to at least %d seconds in config/queue.php, or a long send is handed to a second worker and wastes an attempt.',
				$replace['current'],
				$replace['minimum'],
			) );
		}
	}

	/**
	 * Moves every `scheduled` post past its grace window to `missed`, firing PostMissed for each.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher  $publisher  The publisher.
	 *
	 * @return int How many posts became `missed`.
	 */
	protected function markMissed( SocialPublisher $publisher ): int
	{
		$cutoff = $this->now()->subMinutes( $publisher->settings()->graceMinutes() );
		$missed = 0;

		$this->scheduledBefore( $cutoff, '<' )->each( function ( SocialPost $post ) use ( $publisher, &$missed ): void {
			try {
				$missed += $publisher->markMissedIfLate( $post ) ? 1 : 0;
			} catch ( Throwable $exception ) {
				report( $exception );
			}
		} );

		return $missed;
	}

	/**
	 * Dispatches PublishSocialPost for every `scheduled` post whose time has arrived.
	 *
	 * A post is dispatched only when this run wins an atomic cache `add` on a
	 * key made of its id and due time. The key lasts `stale_minutes`, so a
	 * dispatch that never ran is retried after that, and a rescheduled post
	 * gets a new key. A dispatch that throws releases its key at once, so the
	 * next run tries again.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher  $publisher  The publisher.
	 *
	 * @return int How many posts were dispatched.
	 */
	protected function dispatchDue( SocialPublisher $publisher ): int
	{
		$cache      = PublishingStatus::cache();
		$ttl        = max( 1, $publisher->settings()->staleMinutes() ) * 60;
		$dispatched = 0;

		$this->scheduledBefore( $this->now(), '<=' )->each( function ( SocialPost $post ) use ( $cache, $ttl, &$dispatched ): void {
			$key = sprintf( 'social-media:dispatched:%d:%d', $post->getKey(), $post->scheduled_at->getTimestamp() );

			if ( ! $cache->add( $key, true, $ttl ) ) {
				return;
			}

			try {
				Bus::dispatch( new PublishSocialPost( $post ) );
			} catch ( Throwable $exception ) {
				$cache->forget( $key );
				report( $exception );

				return;
			}

			$dispatched++;
		} );

		return $dispatched;
	}

	/**
	 * Queries the `scheduled` posts due before a time, through `sm_posts_status_scheduled_index`.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $time      The time.
	 * @param  string           $operator  `<` or `<=`.
	 *
	 * @return iterable<int, SocialPost> The posts, read in chunks.
	 */
	protected function scheduledBefore( CarbonImmutable $time, string $operator ): iterable
	{
		return SocialPost::query()
			->where( 'status', PostStatus::Scheduled->value )
			->where( 'scheduled_at', $operator, $time->format( ( new SocialPost() )->getDateFormat() ) )
			->lazyById( 100 );
	}

	/**
	 * Gets the current time in UTC.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable The current time.
	 */
	protected function now(): CarbonImmutable
	{
		return CarbonImmutable::instance( now( 'UTC' ) )->utc();
	}
}
