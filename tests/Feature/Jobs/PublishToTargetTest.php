<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired;
use ArtisanPackUI\SocialMedia\Events\SegmentPublished;
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use ArtisanPackUI\SocialMedia\Events\TargetSkipped;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakePost;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	config( [ 'queue.default' => 'database' ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$this->fake = SocialMedia::fake();
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Runs PublishToTarget for a target, as a queue worker would.
 *
 * A target waiting on a delayed retry runs when the retry is due: the clock
 * moves to its `retry_at` first.
 *
 * @param  SocialPostTarget  $target        The target.
 * @param  bool              $countAttempt  Whether the attempt counts.
 *
 * @return SocialPostTarget The target, re-read.
 */
function runTarget( SocialPostTarget $target, bool $countAttempt = true ): SocialPostTarget
{
	$retryAt = $target->fresh()?->retry_at;

	if ( null !== $retryAt && $retryAt->greaterThan( CarbonImmutable::now( 'UTC' ) ) ) {
		CarbonImmutable::setTestNow( $retryAt );
	}

	( new PublishToTarget( $target, $countAttempt ) )->handle( app( TargetSender::class ) );

	return $target->fresh();
}

/**
 * Gets a target's segment statuses in position order.
 *
 * @param  SocialPostTarget  $target  The target.
 *
 * @return list<SegmentStatus> The statuses.
 */
function segmentStatuses( SocialPostTarget $target ): array
{
	return $target->segments()->get()->pluck( 'status' )->all();
}

it( 'publishes a single post and rolls the post up', function (): void {
	$target = runTarget( publishingTarget( 'Hello world' ) );

	expect( $target )
		->status->toBe( TargetStatus::Published )
		->attempts->toBe( 1 )
		->publishing_started_at->toBeNull();

	$segment = $target->segments()->firstOrFail();

	expect( $segment )
		->status->toBe( SegmentStatus::Published )
		->external_post_id->toBe( 'fake-1' )
		->external_url->toBe( 'https://fake.test/posts/1' )
		->first_attempted_at->not->toBeNull();

	expect( $target->post->status )->toBe( PostStatus::Published );

	$this->fake->assertPosted( 'Hello world', 1 );
} );

it( 'publishes a thread in order, each segment replying to the one before', function (): void {
	$target = runTarget( publishingTarget( [ 'One', 'Two', 'Three' ] ) );

	expect( $target->status )->toBe( TargetStatus::Published );

	$this->fake->assertThreadPosted( [ 'One', 'Two', 'Three' ] );

	$posts = $this->fake->posts();

	expect( $posts[0]->replyTo )->toBeNull()
		->and( $posts[1]->replyTo->root->id )->toBe( 'fake-1' )
		->and( $posts[1]->replyTo->parent->id )->toBe( 'fake-1' )
		->and( $posts[2]->replyTo->root->id )->toBe( 'fake-1' )
		->and( $posts[2]->replyTo->parent->id )->toBe( 'fake-2' );

	expect( $target->segments()->pluck( 'external_post_id' )->all() )->toBe( [ 'fake-1', 'fake-2', 'fake-3' ] )
		->and( $target->segments()->pluck( 'external_url' )->all() )->toBe( [
			'https://fake.test/posts/1',
			'https://fake.test/posts/2',
			'https://fake.test/posts/3',
		] );
} );

it( 'sends the link card with the first segment only', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	whileEditable( $target, fn () => $target->forceFill( [
		'link'         => 'https://example.com/article',
		'link_preview' => [ 'title' => 'An article', 'description' => 'About things', 'image_media_id' => '7' ],
	] )->save() );

	runTarget( $target );

	$posts = $this->fake->posts();

	expect( $posts[0]->request->link )
		->url->toBe( 'https://example.com/article' )
		->title->toBe( 'An article' )
		->description->toBe( 'About things' )
		->and( $posts[1]->request->link )->toBeNull()
		->and( $posts[0]->request->position )->toBe( 0 )
		->and( $posts[1]->request->position )->toBe( 1 );
} );

it( 'sends each segment with its own idempotency key and its body unchanged', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$keys   = $target->segments()->pluck( 'idempotency_key' )->all();

	runTarget( $target );

	expect( array_map( static fn ( $post ): string => $post->request->idempotencyKey, $this->fake->posts() ) )->toBe( $keys )
		->and( array_map( static fn ( $post ): string => $post->request->body, $this->fake->posts() ) )->toBe( [ 'One', 'Two' ] );
} );

it( 'never lets one target\'s failure block its siblings', function (): void {
	$post    = postWithTarget( PostStatus::Publishing, 'Hello world' );
	$failing = $post->targets()->firstOrFail();
	$sibling = whileEditable( $post, fn () => $post->addTarget( SocialAccount::factory()->create(), 'Hello world' ) );

	$this->fake->failSegment( 0, FakeFailure::rejected( 'The text was refused.' ), account: $failing->social_account_id );

	expect( runTarget( $failing ) )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'The text was refused.' );

	expect( $post->fresh()->status )->toBe( PostStatus::Publishing );

	expect( runTarget( $sibling )->status )->toBe( TargetStatus::Published )
		->and( $post->fresh()->status )->toBe( PostStatus::Partial );
} );

it( 'fails a target at once on a rejection that is not retryable', function (): void {
	Event::fake( [ TargetFailed::class ] );

	$target = publishingTarget( [ 'One', 'Two', 'Three' ] );
	$this->fake->failSegment( 1, FakeFailure::rejected( 'Not allowed.' ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->attempts->toBe( 1 );

	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Failed, SegmentStatus::Pending ] );
	expect( $target->post->status )->toBe( PostStatus::Partial );

	Bus::assertNotDispatched( PublishToTarget::class );
	Event::assertDispatched( TargetFailed::class, static fn ( TargetFailed $event ): bool => 1 === $event->segmentsPublished && 3 === $event->segmentsTotal );
} );

it( 'retries a retryable rejection with backoff, then fails after the last attempt', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Try again.', retryable: true, httpStatus: null ), times: null );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Pending )
		->attempts->toBe( 1 )
		->publishing_started_at->toBeNull()
		->and( $target->retry_at->toIso8601String() )->toBe( '2026-12-14T12:01:00+00:00' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Pending ] );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => 60 === $job->delay && $job->countAttempt );

	expect( runTarget( $target ) )->status->toBe( TargetStatus::Pending )->attempts->toBe( 2 );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => 300 === $job->delay );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'Try again.' )
		->attempts->toBe( 3 );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed ] );

	Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
} );

it( 'honors the configured attempt limit and backoff', function (): void {
	config( [ 'social-media.publishing.max_attempts' => 2, 'social-media.publishing.backoff_seconds' => [ 15 ] ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Try again.', retryable: true ), times: null );

	runTarget( $target );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => 15 === $job->delay );

	expect( runTarget( $target ) )->status->toBe( TargetStatus::Failed )->attempts->toBe( 2 );
} );

it( 'waits out a rate limit until its retry time without counting the attempt', function (): void {
	$retryAt = CarbonImmutable::now( 'UTC' )->addMinutes( 10 );
	$target  = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rateLimited( retryAt: $retryAt ) );

	$target = runTarget( $target );

	expect( $target )->status->toBe( TargetStatus::Pending )->attempts->toBe( 1 )
		->and( $target->retry_at->equalTo( $retryAt ) )->toBeTrue();
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Pending ] );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => ! $job->countAttempt && $retryAt->equalTo( $job->delay ) );

	expect( runTarget( $target, countAttempt: false ) )
		->status->toBe( TargetStatus::Published )
		->attempts->toBe( 1 )
		->retry_at->toBeNull();
} );

it( 'never exhausts a target through rate limits alone', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rateLimited( retryAfter: 30 ), times: 5 );

	$target = runTarget( $target );

	for ( $round = 0; $round < 5; $round++ ) {
		$target = runTarget( $target, countAttempt: false );
	}

	expect( $target )->status->toBe( TargetStatus::Published )->attempts->toBe( 1 );
} );

it( 'fails a target whose rate limit lasts longer than the wait cap', function (): void {
	config( [ 'social-media.publishing.max_rate_limit_wait_minutes' => 60 ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rateLimited( retryAt: CarbonImmutable::now( 'UTC' )->addMinutes( 61 ), message: 'Daily cap reached.' ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::RateLimited )
		->error->toBe( 'Daily cap reached.' );

	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'retries an ambiguous failure on a deduplicating network without posting twice', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$this->fake->failSegment( 1, FakeFailure::ambiguous( landed: true ) );

	$target = runTarget( $target );

	expect( $target )->status->toBe( TargetStatus::Pending )->attempts->toBe( 1 );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Publishing ] );

	$firstAttempt = $target->segments()->get()[1]->first_attempted_at;

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinute() );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $target->segments()->get()[1]->first_attempted_at->equalTo( $firstAttempt ) )->toBeTrue();

	$this->fake->assertNotDoublePosted();
	$this->fake->assertPosted( 'Two', 1 );

	expect( $this->fake->attempts( $target->segments()->get()[1]->idempotency_key ) )->toBe( 2 );
} );

it( 'fails an ambiguous send at once on a network without idempotency', function (): void {
	$this->fake->withIdempotency( IdempotencyGuarantee::none() );

	$target = publishingTarget( [ 'One', 'Two' ] );
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->error->toBe( TargetSender::mayHavePostedMessage() );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed, SegmentStatus::Pending ] );

	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'refuses to re-send an ambiguous segment once the idempotency window has passed', function (): void {
	$this->fake->withIdempotency( IdempotencyGuarantee::forSeconds( 3600 ) );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );

	expect( runTarget( $target )->status )->toBe( TargetStatus::Pending );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 61 ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous );

	expect( $this->fake->attempts( $target->segments()->firstOrFail()->idempotency_key ) )->toBe( 1 );
} );

it( 'keeps a re-sent ambiguous segment unsafe when the re-send is refused', function ( FakeFailure $refusal ): void {
	$this->fake->withIdempotency( IdempotencyGuarantee::forSeconds( 3600 ) );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
	$this->fake->failSegment( 0, $refusal );

	runTarget( $target );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 5 ) );

	$target = runTarget( $target, countAttempt: false );

	expect( $target->status )->toBe( TargetStatus::Pending );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Publishing ] );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addHours( 3 ) );

	$target = runTarget( $target, countAttempt: false );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous );

	expect( $this->fake->attempts( $target->segments()->firstOrFail()->idempotency_key ) )->toBe( 2 );
	$this->fake->assertNotDoublePosted();
} )->with( [
	'rate limited'        => fn (): FakeFailure => FakeFailure::rateLimited( retryAfter: 3 * 3600 - 60 ),
	'retryable rejection' => fn (): FakeFailure => FakeFailure::rejected( 'Busy.', retryable: true, httpStatus: null ),
] );

it( 'keeps the may-have-posted warning when a re-sent ambiguous segment is refused outright', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Refused.' ) );

	runTarget( $target );
	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->error->toBe( TargetSender::mayHavePostedMessage() . ' Refused.' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed, SegmentStatus::Pending ] );
} );

it( 'keeps the may-have-posted warning when the gate closes before a re-send', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );

	runTarget( $target );

	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0, reason: 'Staging.' ) );

	expect( runTarget( $target ) )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->error->toBe( TargetSender::mayHavePostedMessage() . ' Publishing is paused: Staging.' );
} );

it( 'keeps the may-have-posted warning when a target in doubt is skipped', function (): void {
	Event::fake( [ TargetSkipped::class ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );

	expect( runTarget( $target )->status )->toBe( TargetStatus::Pending );

	forceStatus( $target->account, AccountStatus::Disconnected );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Skipped )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->error->toBe( TargetSender::mayHavePostedMessage() . ' The account is disconnected.' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Publishing ] );
	Event::assertDispatched( TargetSkipped::class );
} );

it( 'checks a re-send\'s idempotency coverage at the end of the send window', function (): void {
	$this->fake->withIdempotency( IdempotencyGuarantee::forSeconds( 3600 ) );
	$timeout = SocialMedia::publisher()->settings()->sendTimeoutSeconds();

	$late = publishingTarget( 'Late' );
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
	runTarget( $late );

	$firstAttempt = $late->segments()->firstOrFail()->first_attempted_at;
	CarbonImmutable::setTestNow( $firstAttempt->addSeconds( 3600 - $timeout + 1 ) );
	forceStatus( $late->fresh(), TargetStatus::Pending, [ 'retry_at' => null ] );

	expect( runTarget( $late ) )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous );
	expect( $this->fake->attempts( $late->segments()->firstOrFail()->idempotency_key ) )->toBe( 1 );

	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$early = publishingTarget( 'Early' );
	$this->fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
	runTarget( $early );

	CarbonImmutable::setTestNow( $early->segments()->firstOrFail()->first_attempted_at->addSeconds( 60 ) );
	forceStatus( $early->fresh(), TargetStatus::Pending, [ 'retry_at' => null ] );

	expect( runTarget( $early )->status )->toBe( TargetStatus::Published );
	expect( $this->fake->attempts( $early->segments()->firstOrFail()->idempotency_key ) )->toBe( 2 );
	$this->fake->assertNotDoublePosted();
} );

it( 'reports a fresh refusal as rejected', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Refused.' ) );

	expect( runTarget( $target ) )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'Refused.' );
} );

it( 'fails an ambiguous send once its attempts run out', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::ambiguous(), times: null );

	runTarget( $target );
	runTarget( $target );
	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Ambiguous )
		->attempts->toBe( 3 );
} );

it( 'resumes a thread at the first unpublished segment and replies to the last published one', function (): void {
	$target = publishingTarget( [ 'One', 'Two', 'Three' ] );
	$this->fake->failSegment( 2, FakeFailure::rejected( 'Busy.', retryable: true ) );

	$target = runTarget( $target );

	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Published, SegmentStatus::Pending ] );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published );

	$posts = $this->fake->posts();

	expect( $posts )->toHaveCount( 3 )
		->and( $posts[2]->request->body )->toBe( 'Three' )
		->and( $posts[2]->replyTo->root->id )->toBe( 'fake-1' )
		->and( $posts[2]->replyTo->parent->id )->toBe( 'fake-2' );

	$this->fake->assertNotDoublePosted();
} );

it( 'resumes a retried thread from its stored segments', function (): void {
	$target = publishingTarget( [ 'One', 'Two', 'Three' ] );
	$this->fake->failSegment( 1, FakeFailure::rejected( 'Refused.' ) );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Failed );

	SocialMedia::publisher()->retryTarget( $target );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $target->post->status )->toBe( PostStatus::Published );

	$posts = $this->fake->posts();

	expect( array_map( static fn ( $post ): string => $post->request->body, $posts ) )->toBe( [ 'One', 'Two', 'Three' ] )
		->and( $posts[1]->replyTo->parent->id )->toBe( 'fake-1' )
		->and( $posts[2]->replyTo->parent->id )->toBe( 'fake-2' );
} );

it( 'refreshes the credentials once after an authentication failure and sends again', function (): void {
	$target  = publishingTarget();
	$account = $target->account;
	$before  = $account->auth->accessToken;

	$this->fake->failSegment( 0, FakeFailure::authentication() );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $account->fresh()->auth->accessToken )->not->toBe( $before )
		->and( $account->fresh()->status )->toBe( AccountStatus::Connected );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 );
} );

it( 'fails the target and asks for a reconnect when authentication fails again after the refresh', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$this->fake->failSegment( 0, FakeFailure::authentication( 'The token was revoked.' ), times: 2 );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Authentication )
		->error->toBe( 'The token was revoked.' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed, SegmentStatus::Pending ] );

	expect( $target->account )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( 'The token was revoked.' );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 );
	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'fails the target without refreshing when the gate closes before the refresh', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 1, reason: 'This is a staging copy.' ) );

	$target  = publishingTarget( [ 'One', 'Two' ] );
	$account = $target->account;
	$before  = $account->auth->accessToken;
	$this->fake->failSegment( 0, FakeFailure::authentication() );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'Publishing is paused: This is a staging copy.' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed, SegmentStatus::Pending ] );

	expect( $account->fresh() )
		->status->toBe( AccountStatus::Connected )
		->and( $account->fresh()->auth->accessToken )->toBe( $before );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();
	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'asks for a reconnect when the refresh itself is refused', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::authentication() );
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::authentication( 'The grant has expired.' ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Authentication )
		->error->toBe( 'The grant has expired.' );

	expect( $target->account->status )->toBe( AccountStatus::ReconnectRequired );
} );

it( 'retries when the refresh fails for a passing reason', function (): void {
	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::authentication() );
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::rejected( 'Connection refused.', retryable: true, httpStatus: null ) );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->account->status )->toBe( AccountStatus::Connected );

	Bus::assertDispatched( PublishToTarget::class );
} );

it( 'waits out a rate-limited refresh without counting the attempt', function (): void {
	$retryAt = CarbonImmutable::now( 'UTC' )->addMinutes( 5 );
	$target  = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::authentication() );
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::rateLimited( retryAt: $retryAt ) );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->account->status )->toBe( AccountStatus::Connected );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => ! $job->countAttempt && $retryAt->equalTo( $job->delay ) );
} );

it( 'refreshes credentials about to expire before it sends', function (): void {
	$target = publishingTarget();
	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->addMinutes( 3 ) ) ] )->save();

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published )
		->and( $target->account->auth->accessToken )->not->toBe( 'old-access' )
		->and( array_column( $this->fake->calls(), 'operation' ) )->toBe( [ FakeSocialNetwork::REFRESH_AUTH, FakeSocialNetwork::PUBLISH ] );
} );

it( 'fails the target and asks for a reconnect when the refresh before a send is refused', function (): void {
	Event::fake( [ AccountReconnectRequired::class ] );

	$target = publishingTarget();
	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->subMinute() ) ] )->save();
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::authentication( 'The grant has expired.' ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Authentication )
		->error->toBe( 'The grant has expired.' );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Failed ] );
	expect( $target->account )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( 'The grant has expired.' );

	$this->fake->assertNothingPosted();
	Event::assertDispatchedTimes( AccountReconnectRequired::class, 1 );
	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'fails the target without a reconnect when the refresh before a send is rejected for good', function (): void {
	$target = publishingTarget();
	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->subMinute() ) ] )->save();
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::rejected( 'The app was suspended.' ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'The app was suspended.' );
	expect( $target->account->status )->toBe( AccountStatus::Connected );

	$this->fake->assertNothingPosted();
} );

it( 'retries later when the refresh before a send fails for a passing reason', function (): void {
	$target = publishingTarget();
	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->subMinute() ) ] )->save();
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::rejected( 'Connection refused.', retryable: true, httpStatus: null ) );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Pending ] )
		->and( $target->account->status )->toBe( AccountStatus::Connected );

	$this->fake->assertNothingPosted();
	Bus::assertDispatched( PublishToTarget::class );
} );

it( 'writes refreshed credentials to every account that shares the grant', function (): void {
	$grant  = (string) Str::uuid();
	$target = publishingTarget();

	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', $grant ) ] )->save();
	$sibling = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', $grant ) ] );
	$other   = SocialAccount::factory()->create();

	$this->fake->failSegment( 0, FakeFailure::authentication() );

	runTarget( $target );

	$refreshed = $target->account->fresh()->auth;

	expect( $refreshed->accessToken )->not->toBe( 'old-access' )
		->and( $sibling->fresh()->auth->accessToken )->toBe( $refreshed->accessToken )
		->and( $sibling->fresh()->auth->refreshToken )->toBe( $refreshed->refreshToken )
		->and( $other->fresh()->auth->accessToken )->not->toBe( $refreshed->accessToken );
} );

it( 'leaves every account unchanged when a save of the refreshed credentials is refused', function (): void {
	$grant  = (string) Str::uuid();
	$target = publishingTarget();

	$target->account->forceFill( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', $grant ) ] )->save();
	$sibling = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', $grant ) ] );

	SocialAccount::saving( static fn ( SocialAccount $account ): bool => $account->getKey() !== $sibling->getKey() );

	$this->fake->failSegment( 0, FakeFailure::authentication() );

	expect( fn () => runTarget( $target ) )->toThrow( RuntimeException::class, 'was refused' );

	expect( $target->account->fresh()->auth->accessToken )->toBe( 'old-access' )
		->and( $sibling->fresh()->auth->accessToken )->toBe( 'old-access' );

	$this->fake->assertNothingPosted();
} );

it( 'fails the target when its account needs reconnecting', function (): void {
	$target = publishingTarget();
	forceStatus( $target->account, AccountStatus::ReconnectRequired, [ 'status_message' => 'Sign in again.' ] );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Authentication )
		->error->toBe( 'Sign in again.' );

	$this->fake->assertNothingPosted();
} );

it( 'asks for a reconnect when the stored credentials can\'t be read', function (): void {
	$target = publishingTarget();
	SocialAccount::query()->whereKey( $target->social_account_id )->toBase()->update( [ 'auth' => 'not-encrypted' ] );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Authentication );

	expect( $target->account->status )->toBe( AccountStatus::ReconnectRequired );

	$this->fake->assertNothingPosted();
} );

it( 'skips a target whose account is disconnected', function (): void {
	Event::fake( [ TargetSkipped::class ] );

	$target = publishingTarget();
	forceStatus( $target->account, AccountStatus::Disconnected );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Skipped )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'The account is disconnected.' )
		->attempts->toBe( 0 );

	expect( $target->post->status )->toBe( PostStatus::Failed );

	$this->fake->assertNothingPosted();
	Event::assertDispatched( TargetSkipped::class );
} );

it( 'skips a target that no longer fits its network instead of truncating it', function (): void {
	$target = runTarget( publishingTarget( str_repeat( 'a', 501 ) ) );

	expect( $target )
		->status->toBe( TargetStatus::Skipped )
		->error->toContain( '501' );

	$this->fake->assertNothingPosted();
} );

it( 'skips a thread on a network without threads', function (): void {
	$this->fake->withoutThreads();

	$target = runTarget( publishingTarget( [ 'One', 'Two' ] ) );

	expect( $target->status )->toBe( TargetStatus::Skipped );

	$this->fake->assertNothingPosted();
	expect( $this->fake->calls( FakeSocialNetwork::PUBLISH_REPLY ) )->toBeEmpty();
} );

it( 'skips a target with images until a media resolver is configured', function (): void {
	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ [ 'kind' => 'image', 'media_id' => '42', 'alt_text' => null ] ] ] ] ) );

	$target = runTarget( $target );

	expect( $target )
		->status->toBe( TargetStatus::Skipped )
		->error->toContain( 'social-media.media.resolver' );

	$this->fake->assertNothingPosted();
} );

it( 'skips a target whose network has no driver', function (): void {
	$target = publishingTarget();
	SocialAccount::query()->whereKey( $target->social_account_id )->toBase()->update( [ 'network' => 'gone' ] );

	expect( runTarget( $target ) )
		->status->toBe( TargetStatus::Skipped )
		->error->toContain( 'gone' );
} );

it( 'fails the remaining target with the gate\'s reason when the gate closes mid-publish', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 1, reason: 'This is a staging copy.' ) );

	$target = runTarget( publishingTarget( [ 'One', 'Two', 'Three' ] ) );

	expect( $target )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'Publishing is paused: This is a staging copy.' );

	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Failed, SegmentStatus::Pending ] );
	expect( $target->post->status )->toBe( PostStatus::Partial );

	$this->fake->assertPosted( 'One', 1 );
	$this->fake->assertNotPosted( 'Two' );
} );

it( 'does nothing for a target that is no longer pending', function ( TargetStatus $status ): void {
	$target = publishingTarget();
	forceStatus( $target, $status );

	expect( runTarget( $target )->status )->toBe( $status );

	$this->fake->assertNothingPosted();
} )->with( [
	'publishing' => TargetStatus::Publishing,
	'published'  => TargetStatus::Published,
	'failed'     => TargetStatus::Failed,
	'skipped'    => TargetStatus::Skipped,
] );

it( 'resumes from the delivery state it finds after the claim', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$fake   = $this->fake;

	$racingWorker = static function ( SocialPostTarget $target ) use ( $fake ): void {
		$segment   = $target->segments()->firstOrFail();
		$publisher = SocialMedia::publisher();

		$publisher->startSegment( $segment );
		$publisher->segmentPublished(
			$segment,
			$fake->client( $target->account )->publish( new ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest( $segment->idempotency_key, $segment->body ) ),
		);
	};

	app()->instance( ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator::class, new class( app( ArtisanPackUI\SocialMedia\Networks\NetworkRegistry::class ), $racingWorker ) extends ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator {
		public function __construct( ArtisanPackUI\SocialMedia\Networks\NetworkRegistry $networks, private Closure $racingWorker )
		{
			parent::__construct( $networks );
		}

		public function validateTarget( SocialPostTarget $target ): array
		{
			( $this->racingWorker )( $target );

			return parent::validateTarget( $target );
		}
	} );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Published );

	$this->fake->assertPosted( 'One', 1 );
	$this->fake->assertNotDoublePosted();
	expect( $this->fake->posts()[1]->replyTo->parent->id )->toBe( 'fake-1' );
} );

it( 'fails instead of retrying when the queue is sync and can\'t delay a retry', function ( FakeFailure $failure, TargetErrorKind $kind ): void {
	config( [ 'queue.default' => 'sync' ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, $failure, times: null );

	expect( runTarget( $target ) )
		->status->toBe( TargetStatus::Failed )
		->error_kind->toBe( $kind )
		->attempts->toBe( 1 );

	Bus::assertNotDispatched( PublishToTarget::class );
	expect( $this->fake->calls( FakeSocialNetwork::PUBLISH ) )->toHaveCount( 1 );
} )->with( [
	'retryable rejection' => fn (): array => [ FakeFailure::rejected( 'Busy.', retryable: true ), TargetErrorKind::Rejected ],
	'rate limit'          => fn (): array => [ FakeFailure::rateLimited( retryAfter: 30 ), TargetErrorKind::RateLimited ],
] );

it( 'uses the package queue connection to decide whether a retry can wait', function (): void {
	config( [ 'queue.default' => 'sync', 'social-media.queue.connection' => 'database' ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Busy.', retryable: true ) );

	expect( runTarget( $target )->status )->toBe( TargetStatus::Pending );

	Bus::assertDispatched( PublishToTarget::class );
} );

it( 'does nothing when the post isn\'t publishing', function (): void {
	$target = postWithTarget( PostStatus::Canceled )->targets()->firstOrFail();

	expect( runTarget( $target )->status )->toBe( TargetStatus::Pending );

	$this->fake->assertNothingPosted();
} );

it( 'runs on the configured queue connection and name', function (): void {
	config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

	$job = new PublishToTarget( publishingTarget() );

	expect( $job->connection )->toBe( 'redis' )
		->and( $job->queue )->toBe( 'social' );
} );

it( 'queues retries on the configured queue', function (): void {
	config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Busy.', retryable: true ) );

	runTarget( $target );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => 'redis' === $job->connection && 'social' === $job->queue );
} );

it( 'publishes end to end on a sync queue', function (): void {
	Bus::swap( Bus::getFacadeRoot()->dispatcher );
	config( [ 'queue.default' => 'sync' ] );

	$post = SocialPost::factory()->create();
	$post->addTarget( SocialAccount::factory()->create(), [ 'One', 'Two' ] );
	$post->addTarget( SocialAccount::factory()->create(), 'Solo' );

	SocialMedia::publisher()->publishNow( $post );

	expect( $post->fresh()->status )->toBe( PostStatus::Published );

	$this->fake->assertThreadPosted( [ 'One', 'Two' ] );
	$this->fake->assertPosted( 'Solo', 1 );
} );

it( 'renews its claim before each segment, so a long thread never looks stale', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	SocialMedia::publisher()->claimTarget( $target );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 20 ) );

	expect( SocialMedia::publisher()->renewClaim( $target ) )->toBeTrue()
		->and( $target->fresh()->publishing_started_at->toIso8601String() )->toBe( '2026-12-14T12:20:00+00:00' );
} );

it( 'stops sending once the reaper has taken its target back mid-thread', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );

	Event::listen( SegmentPublished::class, static function () use ( $target ): void {
		CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 16 ) );

		$reaped = SocialPostTarget::query()->findOrFail( $target->getKey() );
		SocialMedia::publisher()->reapTarget( $reaped, CarbonImmutable::now( 'UTC' )->subMinutes( 15 ) );
		SocialMedia::publisher()->claimTarget( $reaped );
	} );

	runTarget( $target );

	$this->fake->assertPosted( 'One', 1 )->assertNotPosted( 'Two' );
	expect( $target->fresh()->status )->toBe( TargetStatus::Publishing );
} );

it( 'gives each run a timeout a minute under stale_minutes', function (): void {
	expect( ( new PublishToTarget( publishingTarget() ) )->timeout )->toBe( 840 );

	config( [ 'social-media.publishing.stale_minutes' => 1 ] );

	expect( ( new PublishToTarget( publishingTarget() ) )->timeout )->toBe( 60 );
} );

it( 'never lets a duplicate job jump a retry that isn\'t due yet', function (): void {
	$target = publishingTarget();
	forceStatus( $target, TargetStatus::Pending, [ 'retry_at' => CarbonImmutable::now( 'UTC' )->addMinutes( 5 ) ] );

	( new PublishToTarget( $target ) )->handle( app( TargetSender::class ) );

	expect( SocialMedia::publisher()->claimTarget( $target->fresh() ) )->toBeFalse()
		->and( $target->fresh() )->status->toBe( TargetStatus::Pending )->attempts->toBe( 0 );
	$this->fake->assertNothingPosted();

	expect( runTarget( $target ) )->status->toBe( TargetStatus::Published )->attempts->toBe( 1 );
} );

it( 'completes a reaped target when the send the reaper gave up on lands after all', function (): void {
	$target  = publishingTarget();
	$segment = $target->segments()->firstOrFail();
	SocialMedia::publisher()->claimTarget( $target );
	SocialMedia::publisher()->startSegment( $segment );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 16 ) );
	SocialMedia::publisher()->reapTarget( $target->fresh(), CarbonImmutable::now( 'UTC' )->subMinutes( 15 ) );

	SocialMedia::publisher()->segmentPublished( $segment->fresh(), new PublishedPost(
		new PostReference( id: 'late-1' ),
		CarbonImmutable::now( 'UTC' ),
	) );

	expect( $target->fresh() )->status->toBe( TargetStatus::Published )->retry_at->toBeNull()
		->and( $target->post->fresh()->status )->toBe( PostStatus::Published );

	runTarget( $target );
	$this->fake->assertNothingPosted();
} );

it( 'completes a claimed retry that finds every segment already published', function (): void {
	$target = publishingTarget( [ 'One', 'Two' ] );
	$target->segments()->update( [ 'status' => SegmentStatus::Published->value, 'external_post_id' => '1' ] );

	expect( runTarget( $target ) )->status->toBe( TargetStatus::Published )
		->and( $target->post->fresh()->status )->toBe( PostStatus::Published );

	$this->fake->assertNothingPosted();
} );

it( 'hands the rest of a long thread to a fresh job before the run times out, without counting an attempt', function (): void {
	config( [ 'social-media.publishing.stale_minutes' => 3 ] );
	Event::listen( SegmentPublished::class, function (): void {
		CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addSeconds( 5 ) );
	} );

	$target = runTarget( publishingTarget( [ 'One', 'Two', 'Three' ] ) );

	expect( $target )
		->status->toBe( TargetStatus::Pending )
		->attempts->toBe( 1 )
		->publishing_started_at->toBeNull();
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Pending, SegmentStatus::Pending ] );
	Bus::assertDispatchedTimes( PublishToTarget::class, 1 );
	Bus::assertDispatched( PublishToTarget::class, fn ( PublishToTarget $job ): bool => $job->target->is( $target ) && false === $job->countAttempt );

	$target = runTarget( $target, countAttempt: false );

	expect( $target->attempts )->toBe( 1 );
	expect( segmentStatuses( $target ) )->toBe( [ SegmentStatus::Published, SegmentStatus::Published, SegmentStatus::Pending ] );
	$this->fake->assertNotDoublePosted();
} );

it( 'sends a whole thread in one run while it is well inside the timeout', function (): void {
	expect( runTarget( publishingTarget( [ 'One', 'Two', 'Three' ] ) )->status )->toBe( TargetStatus::Published );
	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'queues a fresh job for when the retry is due when a delayed job arrives early', function (): void {
	$target = forceStatus( publishingTarget(), TargetStatus::Pending, [ 'retry_at' => CarbonImmutable::now( 'UTC' )->addSeconds( 30 ) ] );

	( new PublishToTarget( $target, countAttempt: false ) )->handle( app( TargetSender::class ) );

	expect( $target->fresh() )->status->toBe( TargetStatus::Pending )->attempts->toBe( 0 );
	$this->fake->assertNothingPosted();
	Bus::assertDispatched( PublishToTarget::class, fn ( PublishToTarget $job ): bool => $job->target->is( $target )
		&& false === $job->countAttempt
		&& CarbonImmutable::now( 'UTC' )->diffInSeconds( $job->delay ) >= 30 );
} );

it( 'caps a retry\'s queue delay at 15 minutes on SQS', function (): void {
	config( [
		'queue.connections.sqs'          => [ 'driver' => 'sqs' ],
		'social-media.queue.connection'  => 'sqs',
	] );

	$target = publishingTarget();
	$this->fake->failSegment( 0, FakeFailure::rateLimited( retryAfter: 40 * 60 ) );

	$target = runTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->retry_at->toIso8601String() )->toBe( '2026-12-14T12:40:00+00:00' );
	Bus::assertDispatched( PublishToTarget::class, fn ( PublishToTarget $job ): bool => CarbonImmutable::now( 'UTC' )->diffInSeconds( $job->delay ) <= 900 );
	Bus::assertNotDispatched( PublishToTarget::class, fn ( PublishToTarget $job ): bool => CarbonImmutable::now( 'UTC' )->diffInSeconds( $job->delay ) > 900 );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addSeconds( 900 ) );
	( new PublishToTarget( $target, countAttempt: false ) )->handle( app( TargetSender::class ) );

	expect( $target->fresh()->status )->toBe( TargetStatus::Pending );
	Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
	$this->fake->assertPosted( 'Hello world', 0 );
} );

it( 'sends the post\'s language with every segment', function (): void {
	$target = publishingTarget( [ 'Uno', 'Dos' ] );
	forceStatus( $target->post, PostStatus::Publishing, [ 'language' => 'es' ] );

	runTarget( $target );

	expect( array_map( fn ( FakePost $post ): ?string => $post->language(), $this->fake->posts() ) )->toBe( [ 'es', 'es' ] );
} );

it( 'sends no language when the post has none', function (): void {
	runTarget( publishingTarget() );

	$this->fake->assertPosted( fn ( FakePost $post ): bool => null === $post->language(), 1 );
} );
