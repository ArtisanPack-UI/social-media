<?php

/**
 * Reaper service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Publishing;

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Recovers sends that a dead worker left behind, as described under "Reaper" in decision record 0003.
 *
 * Stuck targets are `publishing` targets claimed more than `stale_minutes`
 * ago. Whether one goes back to `pending` or to `failed` is decided by the
 * re-send rule: the network's idempotency guarantee must cover the segment
 * that was in flight, and attempts must remain.
 *
 * Stuck posts are `publishing` posts that haven't changed for
 * `stale_minutes` and have no target in `publishing`: their fan-out or their
 * roll-up died. Targets waiting out a backoff or a rate limit aren't stuck,
 * and are left alone until their `retry_at` is `stale_minutes` past.
 *
 * Every change is a compare-and-set through the publisher, so concurrent runs
 * and a slow worker that is still alive resolve without double dispatch.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class Reaper
{
	/**
	 * Creates the reaper.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher  $publisher  The publisher, which owns every status change.
	 * @param  NetworkRegistry  $networks   The network drivers, for each network's idempotency guarantee.
	 */
	public function __construct(
		protected SocialPublisher $publisher,
		protected NetworkRegistry $networks,
	) {
	}

	/**
	 * Reaps stuck targets, then stuck posts.
	 *
	 * A target or post that throws is reported and skipped, so one bad row
	 * can't stop the rest.
	 *
	 * @since 1.0.0
	 *
	 * @return array{requeued: int, failed: int, redispatched: int, rolled_up: int} What was done.
	 */
	public function reap(): array
	{
		$result = [ 'requeued' => 0, 'failed' => 0, 'redispatched' => 0, 'rolled_up' => 0 ];
		$cutoff = $this->now()->subMinutes( $this->publisher->settings()->staleMinutes() );

		$this->stuckTargets( $cutoff )->each( function ( SocialPostTarget $target ) use ( $cutoff, &$result ): void {
			try {
				$outcome = $this->reapTarget( $target, $cutoff );
			} catch ( Throwable $exception ) {
				report( $exception );

				return;
			}

			if ( null !== $outcome ) {
				$result[ $outcome ]++;
			}
		} );

		$this->stuckPosts( $cutoff )->each( function ( SocialPost $post ) use ( $cutoff, &$result ): void {
			try {
				[ $key, $count ] = $this->reapPost( $post, $cutoff );
			} catch ( Throwable $exception ) {
				report( $exception );

				return;
			}

			if ( null !== $key ) {
				$result[ $key ] += $count;
			}
		} );

		return $result;
	}

	/**
	 * Returns a stuck target to `pending` and re-dispatches it, or fails it.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 * @param  CarbonImmutable   $cutoff  The stale cutoff.
	 *
	 * @return 'failed'|'requeued'|null What happened, or null when another worker got there first.
	 */
	protected function reapTarget( SocialPostTarget $target, CarbonImmutable $cutoff ): ?string
	{
		$inFlight     = $target->segments()->where( 'status', SegmentStatus::Publishing->value )->orderBy( 'position' )->first();
		$attemptsLeft = $target->attempts < $this->publisher->settings()->maxAttempts();

		if ( $attemptsLeft && ( null === $inFlight || $this->covered( $target, $inFlight ) ) ) {
			if ( ! $this->publisher->reapTarget( $target, $cutoff ) ) {
				return null;
			}

			Bus::dispatch( ( new PublishToTarget( $target ) )->afterCommit() );

			return 'requeued';
		}

		$failed = null === $inFlight
			? $this->publisher->failStuckTarget(
				$target,
				$cutoff,
				TargetErrorKind::Rejected,
				__( 'Sending was interrupted, and no attempts remain.' ),
				$target->segments()->where( 'status', SegmentStatus::Pending->value )->orderBy( 'position' )->first(),
			)
			: $this->publisher->failStuckTarget( $target, $cutoff, TargetErrorKind::Ambiguous, TargetSender::mayHavePostedMessage(), $inFlight );

		return $failed ? 'failed' : null;
	}

	/**
	 * Re-dispatches a stuck post's pending targets, or rolls it up when every target is finished.
	 *
	 * A re-dispatched target counts its next attempt, even when the lost job
	 * was a rate-limit wait: the reaper can't tell which kind of retry it was,
	 * and erring towards fewer attempts can't double-post.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost       $post    The post.
	 * @param  CarbonImmutable  $cutoff  The stale cutoff.
	 *
	 * @return array{0: 'redispatched'|'rolled_up'|null, 1: int} What happened, and to how many targets or posts.
	 */
	protected function reapPost( SocialPost $post, CarbonImmutable $cutoff ): array
	{
		$pending = $post->targets()->where( 'status', TargetStatus::Pending->value )->orderBy( 'id' )->get();

		if ( $pending->isEmpty() ) {
			return null === $this->publisher->rollUp( $post ) ? [ null, 0 ] : [ 'rolled_up', 1 ];
		}

		$ready = $pending->filter(
			static fn ( SocialPostTarget $target ): bool => null === $target->retry_at || $target->retry_at->lessThan( $cutoff ),
		);

		if ( $ready->isEmpty() || ! $this->publisher->touchStuckPost( $post, $cutoff ) ) {
			return [ null, 0 ];
		}

		$ready->each( static function ( SocialPostTarget $target ): void {
			Bus::dispatch( ( new PublishToTarget( $target ) )->afterCommit() );
		} );

		return [ 'redispatched', $ready->count() ];
	}

	/**
	 * Checks whether the network's idempotency guarantee still covers re-sending a segment that was in flight.
	 *
	 * A network that can't be resolved covers nothing. Coverage is checked at
	 * the end of a send window from now, as TargetSender does, so a requeued
	 * target can't be re-sent after its key expired.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target   The target.
	 * @param  SocialPostSegment  $segment  The segment in `publishing`.
	 *
	 * @return bool Whether a re-send is safe.
	 */
	protected function covered( SocialPostTarget $target, SocialPostSegment $segment ): bool
	{
		if ( null === $segment->first_attempted_at ) {
			return false;
		}

		$account = $target->account;

		try {
			$client = $this->networks->driver( $account->network )->client( $account );
		} catch ( Throwable $exception ) {
			report( $exception );

			return false;
		}

		return $client->idempotency()->covers(
			$segment->first_attempted_at,
			$this->now()->addSeconds( $this->publisher->settings()->sendTimeoutSeconds() ),
		);
	}

	/**
	 * Queries the `publishing` targets claimed before the cutoff, through `sm_targets_status_started_index`.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $cutoff  The stale cutoff.
	 *
	 * @return iterable<int, SocialPostTarget> The targets, read in chunks.
	 */
	protected function stuckTargets( CarbonImmutable $cutoff ): iterable
	{
		return SocialPostTarget::query()
			->where( 'status', TargetStatus::Publishing->value )
			->where( 'publishing_started_at', '<', $this->stored( new SocialPostTarget(), $cutoff ) )
			->with( 'account' )
			->lazyById( 100 );
	}

	/**
	 * Queries the `publishing` posts unchanged since the cutoff that have no target in `publishing`.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $cutoff  The stale cutoff.
	 *
	 * @return iterable<int, SocialPost> The posts, read in chunks.
	 */
	protected function stuckPosts( CarbonImmutable $cutoff ): iterable
	{
		$post = new SocialPost();

		return SocialPost::query()
			->where( 'status', PostStatus::Publishing->value )
			->where( $post->getUpdatedAtColumn(), '<', $this->stored( $post, $cutoff ) )
			->whereDoesntHave( 'targets', static fn ( Builder $query ) => $query->where( 'status', TargetStatus::Publishing->value ) )
			->lazyById( 100 );
	}

	/**
	 * Formats a time the way the model's UTC date columns store it, for use in a query.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost|SocialPostTarget  $model  The model.
	 * @param  CarbonImmutable              $time   The time.
	 *
	 * @return string The stored value.
	 */
	protected function stored( SocialPost|SocialPostTarget $model, CarbonImmutable $time ): string
	{
		return $time->utc()->format( $model->getDateFormat() );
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
