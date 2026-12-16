<?php

/**
 * SocialPublisher service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Publishing;

use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostCanceled;
use ArtisanPackUI\SocialMedia\Events\PostFailed;
use ArtisanPackUI\SocialMedia\Events\PostHeld;
use ArtisanPackUI\SocialMedia\Events\PostMissed;
use ArtisanPackUI\SocialMedia\Events\PostPartiallyPublished;
use ArtisanPackUI\SocialMedia\Events\PostPublished;
use ArtisanPackUI\SocialMedia\Events\PostReleased;
use ArtisanPackUI\SocialMedia\Events\PostScheduled;
use ArtisanPackUI\SocialMedia\Events\SegmentPublished;
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use ArtisanPackUI\SocialMedia\Events\TargetPublished;
use ArtisanPackUI\SocialMedia\Events\TargetSkipped;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Throwable;

/**
 * The single owner of post, target and segment status transitions.
 *
 * Implements the state machines in decision record 0003. Every transition is
 * a compare-and-set on the current status, so concurrent workers never
 * overwrite each other: the loser re-reads the status, and an action that is
 * no longer allowed throws IllegalTransitionException. Events implement
 * ShouldDispatchAfterCommit, and jobs are dispatched after commit, so nothing
 * is announced or queued for a change that was rolled back.
 *
 * The first group of methods is for hosts: publishNow(), schedule(),
 * reschedule(), hold(), release(), cancel(), retryTarget() and duplicate().
 * The second group is for the package's jobs and reaper. Claims return
 * `false` when another worker got there first, because that race is expected.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SocialPublisher
{
	/**
	 * How many times a transition re-reads a status that changed under it before giving up.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const MAX_COMPARE_AND_SET_TRIES = 5;

	/**
	 * Creates the publisher.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingSettings  $settings  The publishing settings.
	 */
	public function __construct( protected PublishingSettings $settings )
	{
	}

	/**
	 * Gets the publishing settings.
	 *
	 * @since 1.0.0
	 *
	 * @return PublishingSettings The settings.
	 */
	public function settings(): PublishingSettings
	{
		return $this->settings;
	}

	/**
	 * Makes a post due now and queues it. Nothing is sent synchronously.
	 *
	 * Allowed from `draft`, `scheduled` and `missed`. A `held` post waits for
	 * release() instead.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @throws IllegalTransitionException When the post can't be published from its status, or has no targets.
	 *
	 * @return SocialPost The post, now `scheduled`.
	 */
	public function publishNow( SocialPost $post ): SocialPost
	{
		$this->transition( $post, 'publishNow', function ( PostStatus $status ) use ( $post ): array {
			$this->allow( $post, $status, 'publishNow', [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Missed ] );
			$this->requireTargets( $post, $status, 'publishNow' );

			return [ 'status' => PostStatus::Scheduled, 'scheduled_at' => $this->now() ];
		} );

		Event::dispatch( new PostScheduled( $post ) );
		$this->queue( new PublishSocialPost( $post ) );

		return $post;
	}

	/**
	 * Schedules a post for a time in the future.
	 *
	 * Allowed from `draft`, `scheduled` and `missed`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost         $post  The post.
	 * @param  DateTimeInterface  $at    When to publish it.
	 *
	 * @throws InvalidArgumentException   When the time isn't in the future.
	 * @throws IllegalTransitionException When the post can't be scheduled from its status, or has no targets.
	 *
	 * @return SocialPost The post, now `scheduled`.
	 */
	public function schedule( SocialPost $post, DateTimeInterface $at ): SocialPost
	{
		$at = $this->future( $at );

		$this->transition( $post, 'schedule', function ( PostStatus $status ) use ( $post, $at ): array {
			$this->allow( $post, $status, 'schedule', [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Missed ] );
			$this->requireTargets( $post, $status, 'schedule' );

			return [ 'status' => PostStatus::Scheduled, 'scheduled_at' => $at ];
		} );

		Event::dispatch( new PostScheduled( $post ) );

		return $post;
	}

	/**
	 * Moves a post's date.
	 *
	 * On a `draft` it moves the planned date on the calendar, which may be any
	 * time, and the post stays a draft. On a `scheduled` or `missed` post it
	 * moves the due time, which must be in the future, and the post becomes
	 * `scheduled`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost         $post  The post.
	 * @param  DateTimeInterface  $at    The new date.
	 *
	 * @throws InvalidArgumentException   When a due time isn't in the future.
	 * @throws IllegalTransitionException When the post can't be rescheduled from its status.
	 *
	 * @return SocialPost The post.
	 */
	public function reschedule( SocialPost $post, DateTimeInterface $at ): SocialPost
	{
		$at = CarbonImmutable::instance( $at )->utc();

		$from = $this->transition( $post, 'reschedule', function ( PostStatus $status ) use ( $post, $at ): array {
			$this->allow( $post, $status, 'reschedule', [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Missed ] );

			if ( PostStatus::Draft === $status ) {
				return [ 'scheduled_at' => $at ];
			}

			$this->requireTargets( $post, $status, 'reschedule' );

			return [ 'status' => PostStatus::Scheduled, 'scheduled_at' => $this->future( $at ) ];
		} );

		if ( PostStatus::Draft !== $from ) {
			Event::dispatch( new PostScheduled( $post ) );
		}

		return $post;
	}

	/**
	 * Holds a draft until the host releases it, typically when its content goes live.
	 *
	 * A held post has no due time, so it never becomes `missed` on its own.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @throws IllegalTransitionException When the post isn't a draft, or has no targets.
	 *
	 * @return SocialPost The post, now `held`.
	 */
	public function hold( SocialPost $post ): SocialPost
	{
		$this->transition( $post, 'hold', function ( PostStatus $status ) use ( $post ): array {
			$this->allow( $post, $status, 'hold', [ PostStatus::Draft ] );
			$this->requireTargets( $post, $status, 'hold' );

			return [ 'status' => PostStatus::Held, 'scheduled_at' => null ];
		} );

		Event::dispatch( new PostHeld( $post ) );

		return $post;
	}

	/**
	 * Releases a held post: it becomes due now and is queued.
	 *
	 * The hold is always consumed, even while the publishing gate is closed.
	 * The gate is enforced when the post is claimed, and a post that stays
	 * blocked past the grace window becomes `missed`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @throws IllegalTransitionException When the post isn't `held`, or has no targets.
	 *
	 * @return SocialPost The post, now `scheduled`.
	 */
	public function release( SocialPost $post ): SocialPost
	{
		$this->transition( $post, 'release', function ( PostStatus $status ) use ( $post ): array {
			$this->allow( $post, $status, 'release', [ PostStatus::Held ] );
			$this->requireTargets( $post, $status, 'release' );

			return [ 'status' => PostStatus::Scheduled, 'scheduled_at' => $this->now() ];
		} );

		Event::dispatch( new PostReleased( $post ) );
		$this->queue( new PublishSocialPost( $post ) );

		return $post;
	}

	/**
	 * Cancels a post that hasn't started sending. Its targets stay `pending`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @throws IllegalTransitionException When the post is sending or finished.
	 *
	 * @return SocialPost The post, now `canceled`.
	 */
	public function cancel( SocialPost $post ): SocialPost
	{
		$this->transition( $post, 'cancel', function ( PostStatus $status ) use ( $post ): array {
			$this->allow( $post, $status, 'cancel', [ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Held, PostStatus::Missed ] );

			return [ 'status' => PostStatus::Canceled ];
		} );

		Event::dispatch( new PostCanceled( $post ) );

		return $post;
	}

	/**
	 * Retries a `failed` or `skipped` target of a `partial` or `failed` post, and queues it.
	 *
	 * The post may also be `publishing` already, because another of its
	 * targets is being retried: it stays `publishing`, and rolls up once no
	 * target is `pending` or `publishing`.
	 *
	 * The target's attempts and error are reset. Its `failed` and `publishing`
	 * segments go back to `pending` and its `published` segments are kept, so
	 * a thread resumes where it stopped. Resetting a `publishing` segment
	 * overrides the re-send rule on purpose: the user was told the earlier
	 * attempt may have posted, and retrying is their decision.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 *
	 * @throws IllegalTransitionException When the target or its post can't be retried from its status.
	 *
	 * @return SocialPostTarget The target, now `pending`.
	 */
	public function retryTarget( SocialPostTarget $target ): SocialPostTarget
	{
		$post = $target->post;

		$this->atomically( [ $target, $post ], function () use ( $target, $post ): void {
			$this->transition( $target, 'retryTarget', function ( TargetStatus $status ) use ( $target ): array {
				$this->allow( $target, $status, 'retryTarget', [ TargetStatus::Failed, TargetStatus::Skipped ] );

				return [
					'status'                => TargetStatus::Pending,
					'attempts'              => 0,
					'error'                 => null,
					'error_kind'            => null,
					'publishing_started_at' => null,
					'retry_at'              => null,
				];
			} );

			$this->transition( $post, 'retryTarget', function ( PostStatus $status ) use ( $post ): array {
				$this->allow( $post, $status, 'retryTarget', [ PostStatus::Partial, PostStatus::Failed, PostStatus::Publishing ] );

				return PostStatus::Publishing === $status ? [] : [ 'status' => PostStatus::Publishing ];
			} );

			$target->segments()
				->whereIn( 'status', [ SegmentStatus::Failed->value, SegmentStatus::Publishing->value ] )
				->update( [ 'status' => SegmentStatus::Pending->value ] );

			$target->unsetRelation( 'segments' );
		} );

		$this->queue( new PublishToTarget( $target ) );

		return $target;
	}

	/**
	 * Copies a post, in any status, as a new draft.
	 *
	 * The copy keeps the source record, the author, the language, the targets (including
	 * ones on accounts that are no longer connected) and their content. It has
	 * no date, every target is `pending` with no attempts, and every segment
	 * gets a new idempotency key, so the networks treat it as a new post.
	 * Fires PostCreated.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post to copy.
	 *
	 * @return SocialPost The new draft, with its targets and segments loaded.
	 */
	public function duplicate( SocialPost $post ): SocialPost
	{
		return $post->getConnection()->transaction( function () use ( $post ): SocialPost {
			$copy = SocialPost::query()->create( [
				'source_type'        => $post->source_type,
				'source_id'          => $post->source_id,
				'created_by_user_id' => $post->created_by_user_id,
				'language'           => $post->language,
			] );

			$targets = $post->targets()->with( 'segments' )->orderBy( 'id' )->get();

			foreach ( $targets as $target ) {
				$copy->targets()->create( [
					'social_account_id' => $target->social_account_id,
					'link'              => $target->link,
					'link_preview'      => $target->link_preview,
				] )->setSegments(
					$target->segments->map( static fn ( SocialPostSegment $segment ): array => [
						'body'  => $segment->body,
						'media' => $segment->media,
					] )->all(),
				);
			}

			return $copy->load( [ 'targets' => static fn ( $query ) => $query->orderBy( 'id' ), 'targets.segments' ] );
		} );
	}

	/**
	 * Checks whether a scheduled post is past its grace window.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @return bool Whether `scheduled_at` plus the grace window is earlier than now, to the second, as markMissedIfLate() compares it.
	 */
	public function isLate( SocialPost $post ): bool
	{
		if ( null === $post->scheduled_at ) {
			return false;
		}

		return $post->scheduled_at->addMinutes( $this->settings->graceMinutes() )->lessThan( $this->now()->startOfSecond() );
	}

	/**
	 * Moves a `scheduled` post that is past its grace window to `missed`, and fires PostMissed.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @return bool Whether the post became `missed`. `false` when it isn't late, or isn't `scheduled` any more.
	 */
	public function markMissedIfLate( SocialPost $post ): bool
	{
		if ( PostStatus::Scheduled !== $post->status || ! $this->isLate( $post ) ) {
			return false;
		}

		$cutoff = $this->storedTime( $post, $this->now()->subMinutes( $this->settings->graceMinutes() ) );

		$missed = $this->compareAndSet(
			$post,
			[ PostStatus::Scheduled ],
			[ 'status' => PostStatus::Missed ],
			static fn ( $query ) => $query->where( 'scheduled_at', '<', $cutoff ),
		);

		if ( ! $missed ) {
			return false;
		}

		Event::dispatch( new PostMissed( $post ) );

		return true;
	}

	/**
	 * Claims a `scheduled` post for sending: `scheduled` → `publishing`.
	 *
	 * The caller checks lateness and the publishing gate first. Of several
	 * duplicate dispatches, only one wins the claim. A post that was moved to
	 * a later time since the caller loaded it isn't claimed.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @return bool Whether this caller claimed it.
	 */
	public function claim( SocialPost $post ): bool
	{
		$now = $this->storedTime( $post, $this->now() );

		return $this->compareAndSet(
			$post,
			[ PostStatus::Scheduled ],
			[ 'status' => PostStatus::Publishing ],
			static fn ( $query ) => $query->where( 'scheduled_at', '<=', $now ),
		);
	}

	/**
	 * Claims a `pending` target for sending: `pending` → `publishing`.
	 *
	 * Stamps `publishing_started_at`, clears `retry_at` and counts the
	 * attempt, unless the previous attempt was rate-limited (rate limits don't
	 * count as attempts). A target whose `retry_at` is still ahead isn't
	 * claimed: a duplicate job can't jump a backoff or a rate-limit wait, and
	 * the delayed retry claims it when it's due.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target        The target.
	 * @param  bool              $countAttempt  Whether this attempt counts towards `max_attempts`.
	 *
	 * @return bool Whether this caller claimed it. False when another worker got there first, or a retry isn't due yet.
	 */
	public function claimTarget( SocialPostTarget $target, bool $countAttempt = true ): bool
	{
		$claimed = false;

		$now = $this->now();
		$due = $this->storedTime( $target, $now );

		$this->atomically( [ $target ], function () use ( $target, $countAttempt, $now, $due, &$claimed ): void {
			$claimed = $this->compareAndSet(
				$target,
				[ TargetStatus::Pending ],
				[
					'status'                => TargetStatus::Publishing,
					'publishing_started_at' => $now,
					'retry_at'              => null,
				],
				static fn ( $query ) => $query->where(
					static fn ( $retry ) => $retry->whereNull( 'retry_at' )->orWhere( 'retry_at', '<=', $due ),
				),
			);

			if ( $claimed && $countAttempt ) {
				$target->newQuery()->whereKey( $target->getKey() )->toBase()->increment( 'attempts' );
				$this->reloadColumns( $target, [ 'attempts' ] );
			}
		} );

		return $claimed;
	}

	/**
	 * Renews a worker's claim on a `publishing` target before it sends the next segment.
	 *
	 * A compare-and-set on the status and on the `publishing_started_at` the
	 * worker holds, which it moves to now. A long thread therefore never looks
	 * stale to the reaper while its worker is alive, and a worker whose target
	 * the reaper took back learns so before it sends anything more. Within
	 * the second the claim was stamped there is nothing to move, and MySQL
	 * reports an update that changes nothing as no rows, so the claim is
	 * only checked.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target, as this worker claimed it.
	 *
	 * @return bool Whether the worker still holds the claim.
	 */
	public function renewClaim( SocialPostTarget $target ): bool
	{
		$held = $target->getAttributes()['publishing_started_at'] ?? null;

		if ( null === $held ) {
			return false;
		}

		if ( $held === $this->storedTime( $target, $this->now() ) ) {
			return $target->newQuery()
				->whereKey( $target->getKey() )
				->where( 'status', TargetStatus::Publishing->value )
				->where( 'publishing_started_at', $held )
				->exists();
		}

		return $this->compareAndSet(
			$target,
			[ TargetStatus::Publishing ],
			[ 'publishing_started_at' => $this->now() ],
			static fn ( $query ) => $query->where( 'publishing_started_at', $held ),
		);
	}

	/**
	 * Skips a `pending` target that failed send-time validation, and fires TargetSkipped.
	 *
	 * The error kind is `rejected`, unless the caller knows a segment's earlier
	 * send may have landed and reports it as `ambiguous`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 * @param  string            $error   Why it was skipped, ready to display.
	 * @param  TargetErrorKind   $kind    The error kind to record.
	 *
	 * @throws IllegalTransitionException When the target isn't `pending`.
	 *
	 * @return SocialPostTarget The target, now `skipped`.
	 */
	public function skipTarget( SocialPostTarget $target, string $error, TargetErrorKind $kind = TargetErrorKind::Rejected ): SocialPostTarget
	{
		$this->transition( $target, 'skipTarget', function ( TargetStatus $status ) use ( $target, $error, $kind ): array {
			$this->allow( $target, $status, 'skipTarget', [ TargetStatus::Pending ] );

			return [
				'status'     => TargetStatus::Skipped,
				'error'      => $error,
				'error_kind' => $kind,
				'retry_at'   => null,
			];
		} );

		Event::dispatch( new TargetSkipped( $target ) );
		$this->rollUp( $target->post );

		return $target;
	}

	/**
	 * Returns a `publishing` target to `pending` after a retryable failure. Fires no event.
	 *
	 * The retry's due time is stored in `retry_at`, so the stuck-post reaper
	 * leaves the target alone while it waits out a backoff or a rate limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget        $target   The target.
	 * @param  DateTimeInterface|null  $retryAt  When the delayed retry is due, or null for now.
	 *
	 * @throws IllegalTransitionException When the target isn't `publishing`.
	 *
	 * @return SocialPostTarget The target, now `pending`.
	 */
	public function requeueTarget( SocialPostTarget $target, ?DateTimeInterface $retryAt = null ): SocialPostTarget
	{
		$retryAt = null === $retryAt ? $this->now() : CarbonImmutable::instance( $retryAt )->utc();

		$this->transition( $target, 'requeueTarget', function ( TargetStatus $status ) use ( $target, $retryAt ): array {
			$this->allow( $target, $status, 'requeueTarget', [ TargetStatus::Publishing ] );

			return [ 'status' => TargetStatus::Pending, 'publishing_started_at' => null, 'retry_at' => $retryAt ];
		} );

		return $target;
	}

	/**
	 * Returns a stuck `publishing` target to `pending` for the reaper. Fires no event.
	 *
	 * A compare-and-set on the status and on `publishing_started_at`, so a
	 * target that a new worker claimed since the reaper read it is left alone.
	 * `retry_at` is set to now, so the stuck-post reaper doesn't dispatch it
	 * again while the reaper's own job waits in the queue.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target         The target.
	 * @param  DateTimeInterface  $startedBefore  The stale cutoff: the claim must be older than this.
	 *
	 * @return bool Whether this caller reset it.
	 */
	public function reapTarget( SocialPostTarget $target, DateTimeInterface $startedBefore ): bool
	{
		return $this->compareAndSet(
			$target,
			[ TargetStatus::Publishing ],
			[ 'status' => TargetStatus::Pending, 'publishing_started_at' => null, 'retry_at' => $this->now() ],
			$this->startedBefore( $target, $startedBefore ),
		);
	}

	/**
	 * Fails a `publishing` target, and fires TargetFailed.
	 *
	 * Only the segment being sent becomes `failed`. Later segments stay
	 * `pending`, so the UI can say "2 of 5 sent".
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget        $target   The target.
	 * @param  TargetErrorKind         $kind     Why it failed.
	 * @param  string                  $error    The message, ready to display.
	 * @param  SocialPostSegment|null  $segment  The segment being sent, if any.
	 *
	 * @throws IllegalTransitionException When the target isn't `publishing`, or the segment isn't `pending` or `publishing`.
	 * @throws InvalidArgumentException   When the segment belongs to another target.
	 *
	 * @return SocialPostTarget The target, now `failed`.
	 */
	public function failTarget( SocialPostTarget $target, TargetErrorKind $kind, string $error, ?SocialPostSegment $segment = null ): SocialPostTarget
	{
		$this->requireOwnSegment( $target, $segment );

		$this->atomically( array_values( array_filter( [ $target, $segment ] ) ), function () use ( $target, $kind, $error, $segment ): void {
			$this->transition( $target, 'failTarget', function ( TargetStatus $status ) use ( $target, $kind, $error ): array {
				$this->allow( $target, $status, 'failTarget', [ TargetStatus::Publishing ] );

				return $this->failedTargetChanges( $kind, $error );
			} );

			$this->failSegment( $segment );
		} );

		$this->announceFailure( $target, $kind );

		return $target;
	}

	/**
	 * Fails a stuck `publishing` target for the reaper, and fires TargetFailed.
	 *
	 * Like failTarget(), but a compare-and-set on `publishing_started_at` as
	 * well, so a target that a new worker claimed since the reaper read it is
	 * left alone.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget        $target         The target.
	 * @param  DateTimeInterface       $startedBefore  The stale cutoff: the claim must be older than this.
	 * @param  TargetErrorKind         $kind           Why it failed.
	 * @param  string                  $error          The message, ready to display.
	 * @param  SocialPostSegment|null  $segment        The segment that was being sent, if any.
	 *
	 * @throws IllegalTransitionException When the segment isn't `pending` or `publishing`.
	 * @throws InvalidArgumentException   When the segment belongs to another target.
	 *
	 * @return bool Whether this caller failed it.
	 */
	public function failStuckTarget( SocialPostTarget $target, DateTimeInterface $startedBefore, TargetErrorKind $kind, string $error, ?SocialPostSegment $segment = null ): bool
	{
		$this->requireOwnSegment( $target, $segment );

		$failed = false;

		$this->atomically( array_values( array_filter( [ $target, $segment ] ) ), function () use ( $target, $startedBefore, $kind, $error, $segment, &$failed ): void {
			$failed = $this->compareAndSet(
				$target,
				[ TargetStatus::Publishing ],
				$this->failedTargetChanges( $kind, $error ),
				$this->startedBefore( $target, $startedBefore ),
			);

			if ( $failed ) {
				$this->failSegment( $segment );
			}
		} );

		if ( $failed ) {
			$this->announceFailure( $target, $kind );
		}

		return $failed;
	}

	/**
	 * Marks a `pending` segment as being sent: `pending` → `publishing`.
	 *
	 * Sets `first_attempted_at` on the first attempt only; it never changes
	 * after that. Re-sending a segment that is still `publishing` from an
	 * ambiguous attempt needs no transition.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment  The segment.
	 *
	 * @throws IllegalTransitionException When the segment isn't `pending`.
	 *
	 * @return SocialPostSegment The segment, now `publishing`.
	 */
	public function startSegment( SocialPostSegment $segment ): SocialPostSegment
	{
		$this->atomically( [ $segment ], function () use ( $segment ): void {
			$this->transition( $segment, 'startSegment', function ( SegmentStatus $status ) use ( $segment ): array {
				$this->allow( $segment, $status, 'startSegment', [ SegmentStatus::Pending ] );

				return [ 'status' => SegmentStatus::Publishing ];
			} );

			$segment->newQuery()
				->whereKey( $segment->getKey() )
				->whereNull( 'first_attempted_at' )
				->toBase()
				->update( [ 'first_attempted_at' => $this->storedTime( $segment, $this->now() ) ] );

			$this->reloadColumns( $segment, [ 'first_attempted_at' ] );
		} );

		return $segment;
	}

	/**
	 * Records that a `publishing` segment exists on its network, and fires SegmentPublished.
	 *
	 * When it was the target's last unpublished segment, the target becomes
	 * `published` (firing TargetPublished) and the post is rolled up. That
	 * includes a target the reaper returned to `pending` while this send was
	 * still running.
	 *
	 * The network's URL is stored only when it's an absolute http(s) URL, so
	 * a driver can never hand a `javascript:` link to a host's "View post"
	 * button.
	 *
	 * Idempotent: a segment that is already `published`, as when a send the
	 * reaper gave up on and its de-duplicated re-send both land, is returned
	 * as stored, and nothing fires again. The target row is locked before the
	 * segment's, the same order as failTarget() and failStuckTarget(), so the
	 * two can't deadlock.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment    The segment.
	 * @param  PublishedPost      $published  What the network returned.
	 *
	 * @throws IllegalTransitionException When the segment isn't `publishing` or `published`.
	 *
	 * @return SocialPostSegment The segment, now `published`.
	 */
	public function segmentPublished( SocialPostSegment $segment, PublishedPost $published ): SocialPostSegment
	{
		$target    = $segment->target;
		$completed = false;
		$already   = false;

		$this->atomically( [ $segment, $target ], function () use ( $segment, $published, $target, &$completed, &$already ): void {
			$target->newQuery()->whereKey( $target->getKey() )->lockForUpdate()->toBase()->first( [ $target->getKeyName() ] );

			try {
				$this->transition( $segment, 'segmentPublished', function ( SegmentStatus $status ) use ( $segment, $published ): array {
					$this->allow( $segment, $status, 'segmentPublished', [ SegmentStatus::Publishing ] );

					return [
						'status'           => SegmentStatus::Published,
						'external_post_id' => $published->reference->id,
						'external_url'     => SocialAccount::webUrl( $published->reference->url ),
						'external_meta'    => [] === $published->reference->meta ? null : $published->reference->meta,
						'published_at'     => $published->publishedAt,
					];
				} );
			} catch ( IllegalTransitionException $exception ) {
				if ( SegmentStatus::Published !== $segment->status ) {
					throw $exception;
				}

				$this->reloadColumns( $segment, [ 'external_post_id', 'external_url', 'external_meta', 'published_at' ] );
				$already = true;

				return;
			}

			$unpublished = $target->segments()->where( 'status', '!=', SegmentStatus::Published->value )->exists();

			$completed = ! $unpublished && $this->compareAndSet( $target, [ TargetStatus::Publishing, TargetStatus::Pending ], $this->publishedTargetChanges() );
		} );

		if ( $already ) {
			return $segment;
		}

		$target->unsetRelation( 'segments' );
		Event::dispatch( new SegmentPublished( $segment ) );

		if ( $completed ) {
			Event::dispatch( new TargetPublished( $target ) );
			$this->rollUp( $target->post );
		}

		return $segment;
	}

	/**
	 * Returns a `publishing` segment to `pending` after the network definitely refused it.
	 *
	 * Used for rejections, including rate limits. An ambiguous failure leaves
	 * the segment `publishing` instead, because the post may exist.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment  The segment.
	 *
	 * @throws IllegalTransitionException When the segment isn't `publishing`.
	 *
	 * @return SocialPostSegment The segment, now `pending`.
	 */
	public function segmentRejected( SocialPostSegment $segment ): SocialPostSegment
	{
		$this->transition( $segment, 'segmentRejected', function ( SegmentStatus $status ) use ( $segment ): array {
			$this->allow( $segment, $status, 'segmentRejected', [ SegmentStatus::Publishing ] );

			return [ 'status' => SegmentStatus::Pending ];
		} );

		return $segment;
	}

	/**
	 * Completes a target whose segments are all `published`, and fires TargetPublished.
	 *
	 * For a claimed retry that finds every segment already published, as
	 * happens when a send the reaper gave up on landed after all. Works from
	 * `publishing` or `pending`, and rolls up the post.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 *
	 * @return bool Whether this caller completed it. False when a segment isn't published, or the target is already finished.
	 */
	public function completeTarget( SocialPostTarget $target ): bool
	{
		if ( $target->segments()->where( 'status', '!=', SegmentStatus::Published->value )->exists() ) {
			return false;
		}

		if ( ! $this->compareAndSet( $target, [ TargetStatus::Publishing, TargetStatus::Pending ], $this->publishedTargetChanges() ) ) {
			return false;
		}

		$target->unsetRelation( 'segments' );
		Event::dispatch( new TargetPublished( $target ) );
		$this->rollUp( $target->post );

		return true;
	}

	/**
	 * Rolls a `publishing` post up to its outcome once no target is `pending` or `publishing`.
	 *
	 * Every target `published` gives `published`. No segment published on any
	 * target gives `failed`, and so does a post with no targets left, so the
	 * reaper can always settle it. Anything else, such as a half-sent thread,
	 * gives `partial`. Fires PostPublished, PostFailed or PostPartiallyPublished.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 *
	 * @return PostStatus|null The post's new status, or null when it isn't ready or another worker rolled it up.
	 */
	public function rollUp( SocialPost $post ): ?PostStatus
	{
		$this->reloadColumns( $post, [ 'status' ] );

		if ( PostStatus::Publishing !== $post->status ) {
			return null;
		}

		$counts = $post->targets()
			->toBase()
			->selectRaw( 'status, count(*) as aggregate' )
			->groupBy( 'status' )
			->pluck( 'aggregate', 'status' )
			->map( static fn ( mixed $count ): int => (int) $count );

		if ( $counts->has( TargetStatus::Pending->value ) || $counts->has( TargetStatus::Publishing->value ) ) {
			return null;
		}

		$segments = $post->segments();

		$outcome = match ( true ) {
			$counts->isEmpty()                                                                                  => PostStatus::Failed,
			[ TargetStatus::Published->value ] === $counts->keys()->all()                                       => PostStatus::Published,
			$segments->where( $segments->qualifyColumn( 'status' ), SegmentStatus::Published->value )->exists() => PostStatus::Partial,
			default                                                                                             => PostStatus::Failed,
		};

		if ( ! $this->compareAndSet( $post, [ PostStatus::Publishing ], [ 'status' => $outcome ] ) ) {
			return null;
		}

		Event::dispatch( match ( $outcome ) {
			PostStatus::Published => new PostPublished( $post ),
			PostStatus::Partial   => new PostPartiallyPublished( $post ),
			default               => new PostFailed( $post ),
		} );

		return $outcome;
	}

	/**
	 * Marks a stuck `publishing` post as handled by the reaper, by moving its `updated_at` to now.
	 *
	 * A compare-and-set on the status and on `updated_at`, so of several
	 * concurrent reaper runs only one acts on the post, and the next run waits
	 * another `stale_minutes` before it looks again.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost         $post           The post.
	 * @param  DateTimeInterface  $updatedBefore  The stale cutoff: `updated_at` must be older than this.
	 *
	 * @return bool Whether this caller won.
	 */
	public function touchStuckPost( SocialPost $post, DateTimeInterface $updatedBefore ): bool
	{
		$cutoff = $this->storedTime( $post, CarbonImmutable::instance( $updatedBefore )->utc() );

		return $this->compareAndSet(
			$post,
			[ PostStatus::Publishing ],
			[],
			static fn ( $query ) => $query->where( $post->getUpdatedAtColumn(), '<', $cutoff ),
		);
	}

	/**
	 * Builds the changes that move a target to `published`.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The changes.
	 */
	protected function publishedTargetChanges(): array
	{
		return [
			'status'                => TargetStatus::Published,
			'published_at'          => $this->now(),
			'publishing_started_at' => null,
			'retry_at'              => null,
		];
	}

	/**
	 * Builds the changes that move a target to `failed`.
	 *
	 * @since 1.0.0
	 *
	 * @param  TargetErrorKind  $kind   Why it failed.
	 * @param  string           $error  The message, ready to display.
	 *
	 * @return array<string, mixed> The changes.
	 */
	protected function failedTargetChanges( TargetErrorKind $kind, string $error ): array
	{
		return [
			'status'                => TargetStatus::Failed,
			'error'                 => $error,
			'error_kind'            => $kind,
			'publishing_started_at' => null,
			'retry_at'              => null,
		];
	}

	/**
	 * Fails the segment that was being sent when its target failed, if any.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment|null  $segment  The segment.
	 *
	 * @throws IllegalTransitionException When the segment isn't `pending` or `publishing`.
	 *
	 * @return void
	 */
	protected function failSegment( ?SocialPostSegment $segment ): void
	{
		if ( null === $segment ) {
			return;
		}

		$this->transition( $segment, 'failTarget', function ( SegmentStatus $status ) use ( $segment ): array {
			$this->allow( $segment, $status, 'failTarget', [ SegmentStatus::Pending, SegmentStatus::Publishing ] );

			return [ 'status' => SegmentStatus::Failed ];
		} );
	}

	/**
	 * Fires TargetFailed for a target that just failed, and rolls up its post.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target, now `failed`.
	 * @param  TargetErrorKind   $kind    Why it failed.
	 *
	 * @return void
	 */
	protected function announceFailure( SocialPostTarget $target, TargetErrorKind $kind ): void
	{
		$target->unsetRelation( 'segments' );

		$total     = $target->segments()->count();
		$published = $target->segments()->where( 'status', SegmentStatus::Published->value )->count();

		Event::dispatch( new TargetFailed( $target, $kind, $published, $total ) );
		$this->rollUp( $target->post );
	}

	/**
	 * Throws unless the segment, when given, belongs to the target.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget        $target   The target.
	 * @param  SocialPostSegment|null  $segment  The segment.
	 *
	 * @throws InvalidArgumentException When it belongs to another target.
	 *
	 * @return void
	 */
	protected function requireOwnSegment( SocialPostTarget $target, ?SocialPostSegment $segment ): void
	{
		if ( null !== $segment && (int) $segment->social_post_target_id !== (int) $target->getKey() ) {
			throw new InvalidArgumentException( 'The segment belongs to another target.' );
		}
	}

	/**
	 * Builds the query constraint that a target's claim is older than a cutoff.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target  The target.
	 * @param  DateTimeInterface  $cutoff  The cutoff.
	 *
	 * @return Closure The constraint, given the query.
	 */
	protected function startedBefore( SocialPostTarget $target, DateTimeInterface $cutoff ): Closure
	{
		$cutoff = $this->storedTime( $target, CarbonImmutable::instance( $cutoff )->utc() );

		return static fn ( $query ) => $query->where( 'publishing_started_at', '<', $cutoff );
	}

	/**
	 * Applies a transition with compare-and-set, re-reading the status when it changed underneath.
	 *
	 * The plan callback receives the current status and returns the attribute
	 * changes, or throws IllegalTransitionException when the action isn't
	 * allowed from that status. A refusal from the model's in-memory status
	 * is checked against the row first: when the stored status differs, the
	 * plan runs again with it, so a stale copy never refuses a legal action.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost|SocialPostSegment|SocialPostTarget  $model   The model.
	 * @param  string                                         $action  The action's name.
	 * @param  Closure(BackedEnum): array<string, mixed>     $plan    Builds the changes for a status.
	 *
	 * @throws IllegalTransitionException When the action isn't allowed, or the status keeps changing.
	 *
	 * @return BackedEnum The status the model moved from.
	 */
	protected function transition( Model $model, string $action, Closure $plan ): BackedEnum
	{
		for ( $try = 1; ; $try++ ) {
			/** @var BackedEnum $status */
			$status = $model->getAttribute( 'status' );

			try {
				$changes = $plan( $status );
			} catch ( IllegalTransitionException $exception ) {
				$this->reloadColumns( $model, [ 'status' ] );

				if ( $model->getAttribute( 'status' ) === $status || $try >= static::MAX_COMPARE_AND_SET_TRIES ) {
					throw $exception;
				}

				continue;
			}

			if ( $this->compareAndSet( $model, [ $status ], $changes ) ) {
				return $status;
			}

			$this->reloadColumns( $model, [ 'status' ] );

			if ( $try >= static::MAX_COMPARE_AND_SET_TRIES ) {
				throw new IllegalTransitionException( $model, $model->getAttribute( 'status' ), $action, 'its status kept changing' );
			}
		}
	}

	/**
	 * Updates a model only while its status is still one of the expected values.
	 *
	 * On success, the model's attributes match the row. On failure, the model
	 * is left as it was.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The model.
	 * @param  list<BackedEnum>      $from        The statuses the row must have.
	 * @param  array<string, mixed>  $changes     The attributes to set.
	 * @param  Closure|null          $constraint  Adds more conditions the row must meet, given the query.
	 *
	 * @return bool Whether the row was updated.
	 */
	protected function compareAndSet( Model $model, array $from, array $changes, ?Closure $constraint = null ): bool
	{
		$before = $model->getAttributes();

		$model->forceFill( $changes );

		if ( $model->usesTimestamps() ) {
			$model->setUpdatedAt( $model->freshTimestamp() );
			$changes[ $model->getUpdatedAtColumn() ] = true;
		}

		$values = array_intersect_key( $model->getAttributes(), $changes );

		$guarded = static fn (): Builder => $model->newQuery()
			->whereKey( $model->getKey() )
			->whereIn( 'status', array_map( static fn ( BackedEnum $status ): int|string => $status->value, $from ) )
			->when( null !== $constraint, $constraint );

		$updated = $guarded()->toBase()->update( $values );

		if ( 1 !== $updated && ! $this->alreadyHolds( $guarded(), $values ) ) {
			$model->setRawAttributes( $before );

			return false;
		}

		$model->syncOriginalAttributes( array_keys( $values ) );

		return true;
	}

	/**
	 * Checks whether a row that meets an update's conditions already holds its values.
	 *
	 * MySQL reports the rows an update changed, not the rows it matched, so
	 * an update that writes the values a row already has reports zero. When
	 * the row still meets the conditions and holds every value, the update
	 * did what it was asked to, and isn't a lost race.
	 *
	 * @since 1.0.0
	 *
	 * @param  Builder<Model>        $query   The update's conditions.
	 * @param  array<string, mixed>  $values  The values the update wrote.
	 *
	 * @return bool Whether the row meets the conditions and holds every value.
	 */
	protected function alreadyHolds( Builder $query, array $values ): bool
	{
		foreach ( $values as $column => $value ) {
			null === $value ? $query->whereNull( $column ) : $query->where( $column, $value );
		}

		return $query->exists();
	}

	/**
	 * Re-reads some columns from the database into the model.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model         $model    The model.
	 * @param  list<string>  $columns  The columns.
	 *
	 * @throws ModelNotFoundException When the row no longer exists.
	 *
	 * @return void
	 */
	protected function reloadColumns( Model $model, array $columns ): void
	{
		$row = $model->newQuery()->whereKey( $model->getKey() )->toBase()->first( $columns );

		if ( null === $row ) {
			throw ( new ModelNotFoundException() )->setModel( $model::class, [ $model->getKey() ] );
		}

		$model->setRawAttributes( array_merge( $model->getAttributes(), (array) $row ) );
		$model->syncOriginalAttributes( $columns );
	}

	/**
	 * Runs several transitions in one transaction, and restores the models if it rolls back.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<Model>  $models    The models the callback changes.
	 * @param  Closure      $callback  The transitions.
	 *
	 * @throws Throwable Whatever the callback throws, after the models are restored.
	 *
	 * @return void
	 */
	protected function atomically( array $models, Closure $callback ): void
	{
		$snapshots = array_map(
			static fn ( Model $model ): array => [ $model->getAttributes(), $model->getRawOriginal() ],
			$models,
		);

		try {
			$models[0]->getConnection()->transaction( $callback );
		} catch ( Throwable $exception ) {
			foreach ( $models as $index => $model ) {
				$model->setRawAttributes( $snapshots[ $index ][1], true );
				$model->setRawAttributes( $snapshots[ $index ][0] );
			}

			throw $exception;
		}
	}

	/**
	 * Throws unless the action is allowed from the current status.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model             $model    The model.
	 * @param  BackedEnum        $status   Its current status.
	 * @param  string            $action   The action's name.
	 * @param  list<BackedEnum>  $allowed  The statuses the action is allowed from.
	 *
	 * @throws IllegalTransitionException When it isn't allowed.
	 *
	 * @return void
	 */
	protected function allow( Model $model, BackedEnum $status, string $action, array $allowed ): void
	{
		if ( ! in_array( $status, $allowed, true ) ) {
			throw new IllegalTransitionException( $model, $status, $action );
		}
	}

	/**
	 * Throws unless the post has at least one target.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post    The post.
	 * @param  PostStatus  $status  Its current status.
	 * @param  string      $action  The action's name.
	 *
	 * @throws IllegalTransitionException When it has none.
	 *
	 * @return void
	 */
	protected function requireTargets( SocialPost $post, PostStatus $status, string $action ): void
	{
		if ( ! $post->targets()->exists() ) {
			throw new IllegalTransitionException( $post, $status, $action, 'the post has no targets' );
		}
	}

	/**
	 * Converts a time to UTC and checks that it's in the future.
	 *
	 * @since 1.0.0
	 *
	 * @param  DateTimeInterface  $at  The time.
	 *
	 * @throws InvalidArgumentException When it isn't in the future.
	 *
	 * @return CarbonImmutable The time in UTC.
	 */
	protected function future( DateTimeInterface $at ): CarbonImmutable
	{
		$at = CarbonImmutable::instance( $at )->utc();

		if ( ! $at->greaterThan( $this->now() ) ) {
			throw new InvalidArgumentException( 'A post can only be scheduled for a time in the future.' );
		}

		return $at;
	}

	/**
	 * Queues a job once the surrounding transaction commits.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishSocialPost|PublishToTarget  $job  The job.
	 *
	 * @return void
	 */
	protected function queue( PublishSocialPost|PublishToTarget $job ): void
	{
		Bus::dispatch( $job->afterCommit() );
	}

	/**
	 * Formats a time the way a model's UTC date columns store it, for use in a query.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model            $model  The model.
	 * @param  CarbonImmutable  $time   The time.
	 *
	 * @return string The stored value.
	 */
	protected function storedTime( Model $model, CarbonImmutable $time): string
	{
		return (string) ( new UtcDateTime() )->set( $model, 'scheduled_at', $time, [] );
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
