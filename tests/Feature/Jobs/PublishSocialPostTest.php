<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostMissed;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$this->fake = SocialMedia::fake();
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Creates a `scheduled` post that is due, with the given number of targets.
 *
 * @param  int                   $targets      How many targets.
 * @param  CarbonImmutable|null  $scheduledAt  When it's due, or null for now.
 *
 * @return SocialPost The post.
 */
function duePost( int $targets = 1, ?CarbonImmutable $scheduledAt = null ): SocialPost
{
	$post = SocialPost::factory()->create();

	for ( $index = 0; $index < $targets; $index++ ) {
		$post->addTarget( SocialAccount::factory()->create(), 'Hello world' );
	}

	return forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => $scheduledAt ?? CarbonImmutable::now( 'UTC' ) ] );
}

/**
 * Runs PublishSocialPost for a post, as a queue worker would.
 *
 * @param  SocialPost  $post  The post.
 *
 * @return SocialPost The post, re-read.
 */
function runPost( SocialPost $post ): SocialPost
{
	app()->call( [ new PublishSocialPost( $post ), 'handle' ] );

	return $post->fresh();
}

it( 'claims a due post and queues one job per pending target', function (): void {
	$post = duePost( 3 );
	forceStatus( $post->targets()->orderBy( 'id' )->firstOrFail(), TargetStatus::Skipped );

	expect( runPost( $post )->status )->toBe( PostStatus::Publishing );

	Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => $job->countAttempt );
} );

it( 'fans out only once when the post is dispatched twice', function (): void {
	$post  = duePost( 2 );
	$stale = SocialPost::query()->findOrFail( $post->getKey() );

	runPost( $post );
	app()->call( [ new PublishSocialPost( $stale ), 'handle' ] );

	Bus::assertDispatchedTimes( PublishToTarget::class, 2 );
} );

it( 'marks a post past its grace window as missed instead of sending it', function (): void {
	Event::fake( [ PostMissed::class ] );

	$post = duePost( scheduledAt: CarbonImmutable::now( 'UTC' )->subMinutes( 61 ) );

	expect( runPost( $post )->status )->toBe( PostStatus::Missed );

	Event::assertDispatched( PostMissed::class );
	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'still sends a post that is late but within its grace window', function (): void {
	$post = duePost( scheduledAt: CarbonImmutable::now( 'UTC' )->subMinutes( 59 ) );

	expect( runPost( $post )->status )->toBe( PostStatus::Publishing );

	Bus::assertDispatchedTimes( PublishToTarget::class, 1 );
} );

it( 'leaves a due post scheduled while the gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$post = duePost();

	expect( runPost( $post )->status )->toBe( PostStatus::Scheduled );

	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'checks lateness before the gate, so a blocked post ages into missed', function (): void {
	app()->instance( PublishingGate::class, $gate = new SwitchablePublishingGate( openChecks: 0 ) );

	$post = duePost( scheduledAt: CarbonImmutable::now( 'UTC' )->subHours( 2 ) );

	expect( runPost( $post )->status )->toBe( PostStatus::Missed )
		->and( $gate->checks )->toBe( 0 );
} );

it( 'releases a held post that waits while the gate is closed and is missed after the grace window', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$post = postWithTarget( PostStatus::Held );

	app( SocialPublisher::class )->release( $post );

	expect( runPost( $post )->status )->toBe( PostStatus::Scheduled );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 61 ) );

	expect( runPost( $post )->status )->toBe( PostStatus::Missed );

	Bus::assertNotDispatched( PublishToTarget::class );
	$this->fake->assertNothingPosted();
} );

it( 'does not claim a post that was moved to a later time', function (): void {
	$post = duePost( scheduledAt: CarbonImmutable::now( 'UTC' )->addHour() );

	expect( runPost( $post )->status )->toBe( PostStatus::Scheduled );

	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'does nothing for a post that isn\'t scheduled', function ( PostStatus $status ): void {
	$post = postWithTarget( $status );

	expect( runPost( $post )->status )->toBe( $status );

	Bus::assertNotDispatched( PublishToTarget::class );
} )->with( [
	'draft'      => PostStatus::Draft,
	'held'       => PostStatus::Held,
	'publishing' => PostStatus::Publishing,
	'canceled'   => PostStatus::Canceled,
	'published'  => PostStatus::Published,
] );

it( 'rolls up a claimed post that has no pending target left', function (): void {
	$post = duePost();
	forceStatus( $post->targets()->firstOrFail(), TargetStatus::Skipped );

	expect( runPost( $post )->status )->toBe( PostStatus::Failed );

	Bus::assertNotDispatched( PublishToTarget::class );
} );

it( 'runs on the configured queue connection and name', function (): void {
	config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

	$job = new PublishSocialPost( duePost() );

	expect( $job->connection )->toBe( 'redis' )
		->and( $job->queue )->toBe( 'social' );
} );

it( 'fans the targets out on the configured queue', function (): void {
	config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

	runPost( duePost() );

	Bus::assertDispatched( PublishToTarget::class, static fn ( PublishToTarget $job ): bool => 'redis' === $job->connection && 'social' === $job->queue );
} );

it( 'claims a post published now with a grace window of 0 when its job runs a second later', function (): void {
	config( [ 'social-media.publishing.grace_minutes' => 0 ] );
	$post = duePost();

	SocialMedia::publisher()->publishNow( $post );
	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addSecond() );

	expect( runPost( $post )->status )->toBe( PostStatus::Publishing );
	Bus::assertDispatched( PublishToTarget::class );
} );

it( 'agrees with markMissedIfLate() within the second a post becomes late', function (): void {
	$post = duePost( 1, CarbonImmutable::parse( '2026-12-14 10:59:59', 'UTC' ) );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 11:59:59.500', 'UTC' ) );

	expect( SocialMedia::publisher()->isLate( $post ) )->toBeFalse();
	expect( runPost( $post )->status )->toBe( PostStatus::Publishing );
} );
