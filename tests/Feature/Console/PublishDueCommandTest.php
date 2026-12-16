<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostMissed;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Jobs\RecordWorkerHeartbeat;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	Event::fake( [ PostMissed::class ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$this->fake = SocialMedia::fake();
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Creates a `scheduled` post due some minutes from now (negative for the past).
 *
 * @param  int  $minutes  Minutes from now.
 *
 * @return SocialPost The post.
 */
function scheduledIn( int $minutes ): SocialPost
{
	return forceStatus( postWithTarget(), PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->addMinutes( $minutes ) ] );
}

/**
 * Runs the command and checks it succeeded.
 *
 * @return void
 */
function publishDue(): void
{
	test()->artisan( 'social-media:publish-due' )->assertSuccessful();
}

it( 'dispatches the scheduled posts whose time has arrived', function (): void {
	$due     = scheduledIn( 0 );
	$overdue = scheduledIn( -30 );
	$future  = scheduledIn( 1 );
	$draft   = forceStatus( postWithTarget(), PostStatus::Draft, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinute() ] );

	publishDue();

	Bus::assertDispatchedTimes( PublishSocialPost::class, 2 );
	Bus::assertDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $due ) );
	Bus::assertDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $overdue ) );
	Bus::assertNotDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $future ) || $job->post->is( $draft ) );
} );

it( 'compares due times in UTC whatever the app timezone', function (): void {
	config( [ 'app.timezone' => 'America/Chicago' ] );
	date_default_timezone_set( 'America/Chicago' );

	try {
		scheduledIn( 1 );
		$due = scheduledIn( -1 );

		publishDue();

		Bus::assertDispatchedTimes( PublishSocialPost::class, 1 );
		Bus::assertDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $due ) );
	} finally {
		date_default_timezone_set( 'UTC' );
	}
} );

it( 'does not dispatch a due post again while its first dispatch is pending', function (): void {
	scheduledIn( -1 );

	publishDue();
	publishDue();

	Bus::assertDispatchedTimes( PublishSocialPost::class, 1 );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 16 ) );
	publishDue();

	Bus::assertDispatchedTimes( PublishSocialPost::class, 2 );
} );

it( 'dispatches a rescheduled post again for its new time', function (): void {
	$post = scheduledIn( -1 );

	publishDue();

	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' ) ] );
	publishDue();

	Bus::assertDispatchedTimes( PublishSocialPost::class, 2 );
} );

it( 'publishes a due post once end to end, even when two runs dispatch it', function (): void {
	$post = scheduledIn( -1 );

	publishDue();
	test()->artisan( 'cache:clear' );
	publishDue();

	Bus::assertDispatchedTimes( PublishSocialPost::class, 2 );

	Bus::dispatched( PublishSocialPost::class )->each( static fn ( PublishSocialPost $job ) => app()->call( [ $job, 'handle' ] ) );

	Bus::assertDispatchedTimes( PublishToTarget::class, 1 );
	expect( $post->fresh()->status )->toBe( PostStatus::Publishing );
} );

it( 'moves posts past the grace window to missed instead of sending them', function (): void {
	$late   = scheduledIn( -61 );
	$inside = scheduledIn( -60 );

	publishDue();

	expect( $late->fresh()->status )->toBe( PostStatus::Missed )
		->and( $inside->fresh()->status )->toBe( PostStatus::Scheduled );

	Event::assertDispatchedTimes( PostMissed::class, 1 );
	Event::assertDispatched( PostMissed::class, static fn ( PostMissed $event ): bool => $event->post->is( $late ) );
	Bus::assertNotDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $late ) );
	Bus::assertDispatched( PublishSocialPost::class, static fn ( PublishSocialPost $job ): bool => $job->post->is( $inside ) );
} );

it( 'honors a configured grace window', function (): void {
	config( [ 'social-media.publishing.grace_minutes' => 10 ] );

	$late = scheduledIn( -11 );

	publishDue();

	expect( $late->fresh()->status )->toBe( PostStatus::Missed );
	Bus::assertNotDispatched( PublishSocialPost::class );
} );

it( 'dispatches nothing while the publishing gate is closed, but still marks late posts missed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$due  = scheduledIn( -1 );
	$late = scheduledIn( -90 );

	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'Publishing is paused: This is a staging copy.' )
		->assertSuccessful();

	Bus::assertNotDispatched( PublishSocialPost::class );
	expect( $due->fresh()->status )->toBe( PostStatus::Scheduled )
		->and( $late->fresh()->status )->toBe( PostStatus::Missed );
} );

it( 'runs the reaper before dispatching due posts', function (): void {
	$this->fake->withIdempotency( IdempotencyGuarantee::none() );

	$target = publishingTarget();
	forceStatus( $target, TargetStatus::Publishing, [ 'publishing_started_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 20 ), 'attempts' => 1 ] );
	forceStatus( $target->segments()->firstOrFail(), SegmentStatus::Publishing, [ 'first_attempted_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 20 ) ] );

	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'reaper requeued 0, failed 1' )
		->assertSuccessful();

	expect( $target->fresh()->status )->toBe( TargetStatus::Failed );
} );

it( 'stamps scheduler seen and queues the worker heartbeat', function (): void {
	expect( SocialMedia::status()->schedulerSeenAt() )->toBeNull();

	publishDue();

	expect( SocialMedia::status()->schedulerSeenAt()?->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
		->and( SocialMedia::status()->schedulerIsRunning() )->toBeTrue();

	Bus::assertDispatched( RecordWorkerHeartbeat::class );
} );

it( 'queues one heartbeat at a time while no worker picks them up', function (): void {
	publishDue();
	publishDue();

	Bus::assertDispatchedTimes( RecordWorkerHeartbeat::class, 1 );
} );

it( 'queues the heartbeat on the package queue', function (): void {
	config( [ 'social-media.queue.connection' => 'database', 'social-media.queue.name' => 'social' ] );

	publishDue();

	Bus::assertDispatched( RecordWorkerHeartbeat::class, static fn ( RecordWorkerHeartbeat $job ): bool => 'database' === $job->connection && 'social' === $job->queue );
} );

it( 'releases a due post\'s marker when its dispatch throws, so the next run tries again', function (): void {
	$post = scheduledIn( -1 );
	$key  = sprintf( 'social-media:dispatched:%d:%d', $post->getKey(), $post->scheduled_at->getTimestamp() );

	Bus::shouldReceive( 'dispatch' )->once()->andThrow( new RuntimeException( 'Queue is down.' ) );
	Bus::shouldReceive( 'dispatch' )->andReturnNull();

	publishDue();

	expect( PublishingStatus::cache()->has( $key ) )->toBeFalse();
} );

it( 'warns about a retry_after shorter than a send, logging at most once an hour', function (): void {
	config( [
		'social-media.queue.connection'        => 'short',
		'queue.connections.short'              => [ 'driver' => 'database', 'table' => 'jobs', 'retry_after' => 90 ],
	] );
	Log::spy();

	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'retry_after (90 seconds)' )
		->assertSuccessful();
	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'at least 870 seconds' )
		->assertSuccessful();

	Log::shouldHaveReceived( 'warning' )->once()->with( Mockery::on( fn ( string $message ): bool => str_contains( $message, 'at least 870 seconds' ) ) );

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 61 ) );

	$this->artisan( 'social-media:publish-due' )->assertSuccessful();

	Log::shouldHaveReceived( 'warning' )->twice();
} );

it( 'logs the retry_after warning in English whatever the console locale', function (): void {
	config( [
		'social-media.queue.connection'        => 'short',
		'queue.connections.short'              => [ 'driver' => 'database', 'table' => 'jobs', 'retry_after' => 90 ],
	] );
	app()->setLocale( 'es' );
	Log::spy();

	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'retry_after' )
		->doesntExpectOutputToContain( 'is shorter than a social media send can take' )
		->assertSuccessful();

	Log::shouldHaveReceived( 'warning' )->once()->with( 'The queue connection\'s retry_after (90 seconds) is shorter than a social media send can take. Set it to at least 870 seconds in config/queue.php, or a long send is handed to a second worker and wastes an attempt.' );
} );

it( 'does not warn when retry_after outlasts a send', function (): void {
	config( [
		'social-media.queue.connection'        => 'long',
		'queue.connections.long'               => [ 'driver' => 'database', 'table' => 'jobs', 'retry_after' => 960 ],
	] );
	Log::spy();

	$this->artisan( 'social-media:publish-due' )
		->doesntExpectOutputToContain( 'retry_after' )
		->assertSuccessful();

	Log::shouldNotHaveReceived( 'warning' );
} );

