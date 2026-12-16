<?php

/**
 * TargetSender service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Publishing;

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Media\MediaPreparationException;
use ArtisanPackUI\SocialMedia\Media\PreparedTargetMedia;
use ArtisanPackUI\SocialMedia\Media\TargetMediaPreparer;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\LinkCard;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;

/**
 * Sends one target's segments in order, applying the failure handling in decision record 0003.
 *
 * Before the claim, a target that no longer fits its network is `skipped`,
 * never truncated, and so is one whose images can't be resolved or brought
 * under the network's limits. After the claim, each segment is checked
 * against the publishing gate and the account, then sent: segment 0 as a post with the link card,
 * later ones as replies to the segment before. A retry resumes at the first
 * unpublished segment, and the prepared images' temporary files are
 * deleted once the send is over, however it ends. A segment left `publishing` by an ambiguous attempt
 * is re-sent only while the network's idempotency guarantee covers its first
 * attempt, so a retry never double-posts.
 *
 * Retryable failures return the target to `pending` and queue a delayed
 * PublishToTarget. Every other failure fails the target, and only the
 * segment being sent becomes `failed`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class TargetSender
{
	/**
	 * How many seconds before the job's timeout a run hands the rest of a thread to a fresh job.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const HANDOFF_MARGIN_SECONDS = 120;

	/**
	 * The longest delay an SQS queue accepts, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const SQS_MAX_DELAY_SECONDS = 900;

	/**
	 * Creates the sender.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher     $publisher    The publisher, which owns every status change.
	 * @param  NetworkRegistry     $networks     The network drivers.
	 * @param  ContentValidator    $validator    Checks the content against the network's capabilities.
	 * @param  PublishingGate      $gate         The host's publishing gate.
	 * @param  AccountCredentials  $credentials  Refreshes credentials and flags accounts that need reconnecting.
	 * @param  TargetMediaPreparer  $media        Resolves the segments' images and brings them under the network's limits.
	 */
	public function __construct(
		protected SocialPublisher $publisher,
		protected NetworkRegistry $networks,
		protected ContentValidator $validator,
		protected PublishingGate $gate,
		protected AccountCredentials $credentials,
		protected TargetMediaPreparer $media,
	) {
	}

	/**
	 * Validates, claims and sends a `pending` target.
	 *
	 * Does nothing when the target isn't `pending` or its post isn't
	 * `publishing`, as happens when a duplicate job arrives late. A job that
	 * arrives before the target's `retry_at`, because a worker's clock runs
	 * ahead or the queue capped the delay, queues a fresh job for when the
	 * retry is due instead of being consumed. It isn't released, because a
	 * released job counts towards the worker's `--tries`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target        The target.
	 * @param  bool              $countAttempt  Whether this attempt counts towards `max_attempts`. Not after a rate limit.
	 *
	 * @return void
	 */
	public function send( SocialPostTarget $target, bool $countAttempt = true ): void
	{
		$startedAt = CarbonImmutable::now( 'UTC' );

		$target->refresh();

		if ( TargetStatus::Pending !== $target->status || PostStatus::Publishing !== $target->post->status ) {
			return;
		}

		if ( null !== $target->retry_at && $target->retry_at->greaterThan( CarbonImmutable::now( 'UTC' ) ) ) {
			if ( $this->canDefer() ) {
				Bus::dispatch( ( new PublishToTarget( $target, $countAttempt ) )->delay( $this->queueDelay( $target->retry_at ) )->afterCommit() );
			}

			return;
		}

		$account = $target->account;

		try {
			$driver = $this->networks->driver( $account->network );
			$client = $driver->client( $account );
		} catch ( InvalidNetworkDriverException|UnknownNetworkException $exception ) {
			$this->skip( $target, $exception->getMessage() );

			return;
		}

		$segments = $target->segments()->get();
		$reason   = $this->skipReason( $target, $account, $client, $segments );

		if ( null !== $reason ) {
			$this->skip( $target, $reason );

			return;
		}

		try {
			$media = $this->prepareMedia( $target, $driver->capabilities( $account ), $segments );
		} catch ( MediaPreparationException $exception ) {
			$this->skip( $target, $segments->count() > 1 ? $exception->violation->describe() : $exception->getMessage() );

			return;
		}

		try {
			if ( ! $this->publisher->claimTarget( $target, $countAttempt ) ) {
				return;
			}

			$this->sendSegments( $target, $account, $driver, $client, $target->segments()->get(), $media, $startedAt );
		} finally {
			$media->cleanup();
		}
	}

	/**
	 * Gets the message shown when an ambiguous send can't be retried safely.
	 *
	 * @since 1.0.0
	 *
	 * @return string The message.
	 */
	public static function mayHavePostedMessage(): string
	{
		return __( 'This may have posted. Check the account before retrying.' );
	}

	/**
	 * Sends the target's unpublished segments in order, stopping at the first failure.
	 *
	 * The claim is renewed before each segment. When the reaper has taken the
	 * target back in the meantime, this worker stops and leaves it to the job
	 * the reaper dispatched. A retry that finds every segment already
	 * published completes the target.
	 *
	 * The job's timeout bounds the whole run, not one segment. Once this run
	 * has sent a segment and is within two minutes of the timeout, it hands
	 * the rest of the thread to a fresh PublishToTarget that doesn't count an
	 * attempt, so a long thread never runs into the timeout and is never
	 * failed for it. Nothing is in doubt at that point: every segment is
	 * `published` or `pending`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget                          $target    The claimed target.
	 * @param  SocialAccount                             $account   Its account.
	 * @param  NetworkDriver                             $driver    The account's network driver.
	 * @param  NetworkClient                             $client    A client bound to the account.
	 * @param  Collection<int, SocialPostSegment>        $segments  The segments, in position order.
	 * @param  PreparedTargetMedia                       $media     The unpublished segments' images and the link-card thumbnail.
	 * @param  CarbonImmutable                           $startedAt When this run started.
	 *
	 * @return void
	 */
	protected function sendSegments( SocialPostTarget $target, SocialAccount $account, NetworkDriver $driver, NetworkClient $client, Collection $segments, PreparedTargetMedia $media, CarbonImmutable $startedAt ): void
	{
		/** @var array<int, PostReference> $references */
		$references = [];
		$refreshed  = false;
		$sent       = false;
		$count      = $segments->count();

		for ( $index = 0; $index < $count; $index++ ) {
			$segment = $segments[ $index ];

			if ( SegmentStatus::Published === $segment->status ) {
				$references[ $index ] = $this->reference( $segment );

				continue;
			}

			if ( ! $this->publisher->renewClaim( $target ) ) {
				return;
			}

			if ( $sent && $this->outOfTime( $startedAt ) ) {
				$this->requeue( $target, 0, false );

				return;
			}

			$resend  = SegmentStatus::Publishing === $segment->status;
			$blocked = $this->blocked( $account );

			if ( null !== $blocked ) {
				$this->fail( $target, $segment, $blocked[0], $blocked[1], $resend );

				return;
			}

			if ( ! $refreshed && $this->credentials->needsRefresh( $account ) ) {
				$refreshed = true;
				$outcome   = $this->refreshCredentials( $target, $segment, $account, $client, $resend );

				if ( $outcome instanceof AuthenticationException ) {
					$this->credentials->markReconnectRequired( $account, $outcome->getMessage() );
					$this->fail( $target, $segment, TargetErrorKind::Authentication, $outcome->getMessage(), $resend );

					return;
				}

				if ( $outcome instanceof RejectedException ) {
					$this->fail( $target, $segment, TargetErrorKind::Rejected, $outcome->getMessage(), $resend );

					return;
				}

				if ( false === $outcome ) {
					return;
				}

				$client = $driver->client( $account );
			}

			if ( $resend ) {
				if ( ! $this->covered( $client, $segment ) ) {
					$this->publisher->failTarget( $target, TargetErrorKind::Ambiguous, static::mayHavePostedMessage(), $segment );

					return;
				}
			} else {
				$this->publisher->startSegment( $segment );
			}

			try {
				$published = $this->publish( $client, $this->request( $target, $segment, $index, $media ), $references, $account->network );
			} catch ( AuthenticationException $exception ) {
				$this->rejected( $segment, $resend );

				if ( ! $refreshed ) {
					$refreshed = true;
					$outcome   = $this->refreshCredentials( $target, $segment, $account, $client, $resend );

					if ( false === $outcome ) {
						return;
					}

					if ( true === $outcome ) {
						$client = $driver->client( $account );
						$index--;

						continue;
					}

					if ( $outcome instanceof AuthenticationException ) {
						$exception = $outcome;
					}
				}

				$this->credentials->markReconnectRequired( $account, $exception->getMessage() );
				$this->fail( $target, $segment, TargetErrorKind::Authentication, $exception->getMessage(), $resend );

				return;
			} catch ( RateLimitedException $exception ) {
				$this->rejected( $segment, $resend );
				$this->waitOrFail( $target, $segment, $exception, $resend );

				return;
			} catch ( RejectedException $exception ) {
				$this->rejected( $segment, $resend );
				$this->retryOrFail( $target, $segment, TargetErrorKind::Rejected, $exception->getMessage(), $exception->retryable, $resend );

				return;
			} catch ( AmbiguousException ) {
				$this->retryOrFail( $target, $segment, TargetErrorKind::Ambiguous, static::mayHavePostedMessage(), $this->covered( $client, $segment ), true );

				return;
			}

			$this->publisher->segmentPublished( $segment, $published );
			$references[ $index ] = $published->reference;
			$sent                 = true;
		}

		$this->publisher->completeTarget( $target );
	}

	/**
	 * Refreshes the account's credentials for a claimed target, settling the target when the refresh can't go ahead.
	 *
	 * A closed gate fails the target, and a rate limit or a retryable refusal
	 * returns it to `pending` for a later attempt. A refused refresh and a
	 * non-retryable refusal are returned for the caller to settle.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target   The claimed target.
	 * @param  SocialPostSegment  $segment  The segment about to be sent.
	 * @param  SocialAccount      $account  Its account.
	 * @param  NetworkClient      $client   A client bound to the account.
	 * @param  bool               $resend   Whether the segment's earlier send may have landed.
	 *
	 * @return AuthenticationException|bool|RejectedException `true` when refreshed, `false` when the target was settled here, or the refusal.
	 */
	protected function refreshCredentials( SocialPostTarget $target, SocialPostSegment $segment, SocialAccount $account, NetworkClient $client, bool $resend ): AuthenticationException|RejectedException|bool
	{
		try {
			$this->credentials->refresh( $account, $client );

			return true;
		} catch ( PublishingGateClosedException $closed ) {
			$this->fail( $target, $segment, TargetErrorKind::Rejected, $closed->getMessage(), $resend );
		} catch ( AuthenticationException $refused ) {
			return $refused;
		} catch ( RateLimitedException $limited ) {
			$this->waitOrFail( $target, $segment, $limited, $resend );
		} catch ( RejectedException $rejected ) {
			if ( ! $rejected->retryable ) {
				return $rejected;
			}

			$this->retryOrFail( $target, $segment, TargetErrorKind::Rejected, $rejected->getMessage(), true, $resend );
		}

		return false;
	}

	/**
	 * Records that the network definitely refused a send.
	 *
	 * A segment sent fresh goes back to `pending`. A re-send after an
	 * ambiguous failure stays `publishing`: the refusal says nothing about
	 * whether the earlier attempt landed, so the next attempt must apply the
	 * re-send rule again instead of treating the segment as safe to send.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment  The segment.
	 * @param  bool               $resend   Whether this was a re-send of a segment whose earlier send may have landed.
	 *
	 * @return void
	 */
	protected function rejected( SocialPostSegment $segment, bool $resend ): void
	{
		if ( ! $resend ) {
			$this->publisher->segmentRejected( $segment );
		}
	}

	/**
	 * Publishes a segment: the first as a post, later ones as replies within the thread.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkClient              $client      The client.
	 * @param  PublishRequest             $request     The segment.
	 * @param  array<int, PostReference>  $references  The published segments so far, by index.
	 * @param  string                     $network     The network key, for the error when the client has no threads.
	 *
	 * @throws AmbiguousException|RejectedException When the network refuses or doesn't confirm it.
	 *
	 * @return PublishedPost The published post.
	 */
	protected function publish( NetworkClient $client, PublishRequest $request, array $references, string $network ): PublishedPost
	{
		if ( 0 === $request->position ) {
			return $client->publish( $request );
		}

		if ( ! $client instanceof SupportsThreads ) {
			throw new RejectedException( Violation::make( Violation::THREAD_UNSUPPORTED )->message, $network, 'publishReply' );
		}

		return $client->publishReply( $request, new ReplyContext( $references[0], $references[ $request->position - 1 ] ) );
	}

	/**
	 * Builds the request for a segment. The link card goes with the first segment only.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget     $target   The target.
	 * @param  SocialPostSegment    $segment  The segment.
	 * @param  int                  $index    Its 0-based place in the thread.
	 * @param  PreparedTargetMedia  $media    The prepared images.
	 *
	 * @return PublishRequest The request.
	 */
	protected function request( SocialPostTarget $target, SocialPostSegment $segment, int $index, PreparedTargetMedia $media ): PublishRequest
	{
		return new PublishRequest(
			idempotencyKey: $segment->idempotency_key,
			body: $segment->body,
			media: $media->for( $segment->getKey() ),
			link: 0 === $index ? $this->linkCard( $target, $media->thumbnail() ) : null,
			position: $index,
			language: $target->post->language,
		);
	}

	/**
	 * Resolves and prepares the images of the segments still to send, and the link-card thumbnail.
	 *
	 * The thumbnail is prepared only for a network that takes a card from the
	 * package, when segment 0 is still to send, and not when the card would be
	 * dropped for the images beside it. A thumbnail that can't be used is left
	 * off the card rather than skipping the target.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget                    $target        The target.
	 * @param  NetworkCapabilities                 $capabilities  The account's capabilities.
	 * @param  Collection<int, SocialPostSegment>  $segments      The segments, in position order.
	 *
	 * @throws MediaPreparationException When an image can't be used, so the target is skipped.
	 *
	 * @return PreparedTargetMedia The prepared images.
	 */
	protected function prepareMedia( SocialPostTarget $target, NetworkCapabilities $capabilities, Collection $segments ): PreparedTargetMedia
	{
		$pending = $segments->reject( static fn ( SocialPostSegment $segment ): bool => SegmentStatus::Published === $segment->status );
		$media   = [];

		foreach ( $pending as $segment ) {
			$items = $segment->media ?? [];

			if ( [] !== $items ) {
				$media[ $segment->getKey() ] = [ 'position' => $segment->position, 'media' => array_values( $items ) ];
			}
		}

		$first = $segments->first();

		return $this->media->prepare( $capabilities, $media, null !== $first && $pending->contains( $first ) ? $this->thumbnailMediaId( $target, $capabilities, $first ) : null );
	}

	/**
	 * Gets the media id of the link card's image, when a thumbnail should be sent.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget     $target        The target.
	 * @param  NetworkCapabilities  $capabilities  The account's capabilities.
	 * @param  SocialPostSegment    $first         Segment 0, which carries the card.
	 *
	 * @return string|null The media id, or null.
	 */
	protected function thumbnailMediaId( SocialPostTarget $target, NetworkCapabilities $capabilities, SocialPostSegment $first ): ?string
	{
		if ( LinkBehavior::Card !== $capabilities->link || null === $target->link || '' === $target->link ) {
			return null;
		}

		if ( [] !== ( $first->media ?? [] ) && ! $capabilities->supports( Feature::LINK_CARD_WITH_MEDIA ) ) {
			return null;
		}

		$mediaId = ( $target->link_preview ?? [] )['image_media_id'] ?? null;

		if ( is_int( $mediaId ) ) {
			return (string) $mediaId;
		}

		return is_string( $mediaId ) && '' !== $mediaId ? $mediaId : null;
	}

	/**
	 * Builds the target's link card from its link and preview.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget    $target     The target.
	 * @param  PreparedMedia|null  $thumbnail  The prepared preview image, if any.
	 *
	 * @return LinkCard|null The card, or null when the target has no link.
	 */
	protected function linkCard( SocialPostTarget $target, ?PreparedMedia $thumbnail = null ): ?LinkCard
	{
		if ( null === $target->link || '' === $target->link ) {
			return null;
		}

		$preview     = $target->link_preview ?? [];
		$title       = $preview['title'] ?? null;
		$description = $preview['description'] ?? null;

		return new LinkCard(
			url: $target->link,
			title: is_string( $title ) ? $title : null,
			description: is_string( $description ) ? $description : null,
			thumbnail: $thumbnail,
		);
	}

	/**
	 * Gets a published segment's reference on its network.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostSegment  $segment  The published segment.
	 *
	 * @return PostReference The reference.
	 */
	protected function reference( SocialPostSegment $segment ): PostReference
	{
		return new PostReference(
			id: (string) $segment->external_post_id,
			url: $segment->external_url,
			meta: $segment->external_meta ?? [],
		);
	}

	/**
	 * Finds why a `pending` target can't be sent at all, so it can be skipped.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget                    $target    The target.
	 * @param  SocialAccount                       $account   Its account.
	 * @param  NetworkClient                       $client    A client bound to the account.
	 * @param  Collection<int, SocialPostSegment>  $segments  The segments.
	 *
	 * @return string|null The reason, ready to display, or null when it can be sent.
	 */
	protected function skipReason( SocialPostTarget $target, SocialAccount $account, NetworkClient $client, Collection $segments ): ?string
	{
		if ( AccountStatus::Disconnected === $account->status ) {
			return __( 'The account is disconnected.' );
		}

		$violations = array_filter(
			$this->validator->validateTarget( $target->setRelation( 'segments', $segments ) ),
			static fn ( Violation $violation ): bool => $violation->isBlocking(),
		);

		if ( [] !== $violations ) {
			$thread = $segments->count() > 1;

			return implode( ' ', array_unique( array_map( static fn ( Violation $violation ): string => $thread ? $violation->describe() : $violation->message, $violations ) ) );
		}

		if ( $segments->count() > 1 && ! $client instanceof SupportsThreads ) {
			return Violation::make( Violation::THREAD_UNSUPPORTED )->message;
		}

		return null;
	}

	/**
	 * Finds why a claimed target can't send its next segment right now.
	 *
	 * Checked before each segment: the publishing gate, then the account.
	 * Credentials that can't be decrypted move the account to `reconnect_required`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return array{0: TargetErrorKind, 1: string}|null The failure, or null when the segment can be sent.
	 */
	protected function blocked( SocialAccount $account ): ?array
	{
		$decision = $this->gate->check();

		if ( ! $decision->isOpen() ) {
			return [ TargetErrorKind::Rejected, ( new PublishingGateClosedException( $decision ) )->getMessage() ];
		}

		$account->refresh();

		if ( AccountStatus::Disconnected === $account->status ) {
			return [ TargetErrorKind::Rejected, __( 'The account is disconnected.' ) ];
		}

		if ( AccountStatus::ReconnectRequired === $account->status ) {
			return [ TargetErrorKind::Authentication, $account->getAttribute( 'status_message' ) ?? __( 'The account needs to be reconnected.' ) ];
		}

		if ( ! $account->hasCredentials() ) {
			$this->credentials->markUnreadable( $account );

			return [ TargetErrorKind::Authentication, AccountCredentials::unreadableMessage() ];
		}

		return null;
	}

	/**
	 * Checks whether re-sending a segment whose earlier send may have landed is deduplicated by the network.
	 *
	 * Coverage is checked at the end of the send window, `now` plus the
	 * PublishToTarget timeout, because the request reaches the network after
	 * any media uploads, and the job can't outlive its timeout.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkClient      $client   The client.
	 * @param  SocialPostSegment  $segment  The segment.
	 *
	 * @return bool Whether a re-send is safe.
	 */
	protected function covered( NetworkClient $client, SocialPostSegment $segment ): bool
	{
		if ( null === $segment->first_attempted_at ) {
			return false;
		}

		return $client->idempotency()->covers(
			$segment->first_attempted_at,
			CarbonImmutable::now( 'UTC' )->addSeconds( $this->publisher->settings()->sendTimeoutSeconds() ),
		);
	}

	/**
	 * Checks whether this run is close enough to the job's timeout to hand the rest of the thread to a fresh job.
	 *
	 * Never on a queue that can't defer, where the job has no timeout and a
	 * hand-off would only nest another run.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $startedAt  When this run started.
	 *
	 * @return bool Whether to hand off.
	 */
	protected function outOfTime( CarbonImmutable $startedAt ): bool
	{
		$budget = $this->publisher->settings()->sendTimeoutSeconds() - static::HANDOFF_MARGIN_SECONDS;

		return $this->canDefer() && $startedAt->diffInSeconds( CarbonImmutable::now( 'UTC' ), true ) > $budget;
	}

	/**
	 * Queues another attempt after the backoff delay, or fails the target once retrying isn't allowed.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target     The claimed target.
	 * @param  SocialPostSegment  $segment    The segment being sent.
	 * @param  TargetErrorKind    $kind       Why it failed.
	 * @param  string             $message    The message, ready to display.
	 * @param  bool               $retryable  Whether the same send may succeed later.
	 * @param  bool               $resend     Whether the segment's earlier send may have landed.
	 *
	 * @return void
	 */
	protected function retryOrFail( SocialPostTarget $target, SocialPostSegment $segment, TargetErrorKind $kind, string $message, bool $retryable, bool $resend ): void
	{
		if ( ! $retryable || ! $this->canDefer() || $target->attempts >= $this->publisher->settings()->maxAttempts() ) {
			$this->fail( $target, $segment, $kind, $message, $resend );

			return;
		}

		$delays = $this->publisher->settings()->backoffSeconds();
		$delay  = $delays[ min( max( 0, $target->attempts - 1 ), count( $delays ) - 1 ) ];

		$this->requeue( $target, $delay, true );
	}

	/**
	 * Waits out a rate limit, or fails the target when the wait is longer than `max_rate_limit_wait_minutes`.
	 *
	 * The retry doesn't count as an attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget      $target     The claimed target.
	 * @param  SocialPostSegment     $segment    The segment being sent.
	 * @param  RateLimitedException  $exception  The rate limit.
	 * @param  bool                  $resend     Whether the segment's earlier send may have landed.
	 *
	 * @return void
	 */
	protected function waitOrFail( SocialPostTarget $target, SocialPostSegment $segment, RateLimitedException $exception, bool $resend ): void
	{
		$latest = CarbonImmutable::now( 'UTC' )->addMinutes( $this->publisher->settings()->maxRateLimitWaitMinutes() );

		if ( ! $this->canDefer() || $exception->retryAt->greaterThan( $latest ) ) {
			$this->fail( $target, $segment, TargetErrorKind::RateLimited, $exception->getMessage(), $resend );

			return;
		}

		$this->requeue( $target, $exception->retryAt, false );
	}

	/**
	 * Fails the target, keeping the "may have posted" warning when the segment's earlier send may have landed.
	 *
	 * A refused re-send proves only that the re-send didn't happen. When the
	 * segment was still `publishing` from an ambiguous attempt, the failure is
	 * reported as `ambiguous`, with the warning ahead of the reason.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget   $target   The claimed target.
	 * @param  SocialPostSegment  $segment  The segment being sent.
	 * @param  TargetErrorKind    $kind     Why it failed.
	 * @param  string             $message  The message, ready to display.
	 * @param  bool               $resend   Whether the segment's earlier send may have landed.
	 *
	 * @return void
	 */
	protected function fail( SocialPostTarget $target, SocialPostSegment $segment, TargetErrorKind $kind, string $message, bool $resend ): void
	{
		if ( $resend && TargetErrorKind::Ambiguous !== $kind ) {
			$kind    = TargetErrorKind::Ambiguous;
			$message = static::mayHavePostedMessage() . ' ' . $message;
		}

		$this->publisher->failTarget( $target, $kind, $message, $segment );
	}

	/**
	 * Checks whether the package's queue can delay a retry.
	 *
	 * The `sync` driver runs a delayed job at once, inside the failing one, so
	 * a backoff or rate-limit wait would never happen. On it, a failure that
	 * would otherwise be retried fails the target instead.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether retries can be deferred.
	 */
	protected function canDefer(): bool
	{
		$connection = config( 'social-media.queue.connection' ) ?? config( 'queue.default' );

		return 'sync' !== config( 'queue.connections.' . $connection . '.driver' );
	}

	/**
	 * Returns the target to `pending`, records when the retry is due, and queues another attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget       $target        The claimed target.
	 * @param  DateTimeInterface|int  $delay         When to try again, or the seconds to wait.
	 * @param  bool                   $countAttempt  Whether the next attempt counts towards `max_attempts`.
	 *
	 * @return void
	 */
	protected function requeue( SocialPostTarget $target, DateTimeInterface|int $delay, bool $countAttempt ): void
	{
		$retryAt = $delay instanceof DateTimeInterface ? $delay : CarbonImmutable::now( 'UTC' )->addSeconds( $delay );

		$this->publisher->requeueTarget( $target, $retryAt );

		Bus::dispatch( ( new PublishToTarget( $target, $countAttempt ) )->delay( $this->queueDelay( $delay ) )->afterCommit() );
	}

	/**
	 * Gets the delay to queue a retry with: when it's due, capped at 15 minutes on SQS.
	 *
	 * SQS refuses a delay over 900 seconds. A job that arrives before the
	 * retry is due queues itself again (see send()), so a longer wait is
	 * covered in steps.
	 *
	 * @since 1.0.0
	 *
	 * @param  DateTimeInterface|int  $delay  When the retry is due, or the seconds to wait.
	 *
	 * @return DateTimeInterface|int The delay for the queue.
	 */
	protected function queueDelay( DateTimeInterface|int $delay ): DateTimeInterface|int
	{
		$connection = config( 'social-media.queue.connection' ) ?? config( 'queue.default' );

		if ( 'sqs' !== config( 'queue.connections.' . $connection . '.driver' ) ) {
			return $delay;
		}

		if ( is_int( $delay ) ) {
			return min( $delay, static::SQS_MAX_DELAY_SECONDS );
		}

		$latest = CarbonImmutable::now( 'UTC' )->addSeconds( static::SQS_MAX_DELAY_SECONDS );

		return $latest->lessThan( $delay ) ? $latest : $delay;
	}

	/**
	 * Skips a target that failed send-time validation. A target another worker claimed first is left alone.
	 *
	 * When a segment is still `publishing` from an ambiguous attempt, the skip
	 * is reported as `ambiguous`, with the "may have posted" warning ahead of
	 * the reason, as fail() does for re-sends.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 * @param  string            $reason  Why, ready to display.
	 *
	 * @return void
	 */
	protected function skip( SocialPostTarget $target, string $reason ): void
	{
		$kind = TargetErrorKind::Rejected;

		if ( $target->segments()->where( 'status', SegmentStatus::Publishing->value )->exists() ) {
			$kind   = TargetErrorKind::Ambiguous;
			$reason = static::mayHavePostedMessage() . ' ' . $reason;
		}

		try {
			$this->publisher->skipTarget( $target, $reason, $kind );
		} catch ( IllegalTransitionException ) {
			return;
		}
	}
}
