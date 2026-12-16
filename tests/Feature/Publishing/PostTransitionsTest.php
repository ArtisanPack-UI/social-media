<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\PostCanceled;
use ArtisanPackUI\SocialMedia\Events\PostCreated;
use ArtisanPackUI\SocialMedia\Events\PostFailed;
use ArtisanPackUI\SocialMedia\Events\PostHeld;
use ArtisanPackUI\SocialMedia\Events\PostMissed;
use ArtisanPackUI\SocialMedia\Events\PostReleased;
use ArtisanPackUI\SocialMedia\Events\PostScheduled;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Publishing\Reaper;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );
	Bus::fake();
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * The status each user action moves a post to, from each status it's allowed from.
 *
 * @var array<string, array<string, PostStatus>>
 */
const POST_ACTIONS = [
	'publishNow' => [ 'draft' => PostStatus::Scheduled, 'scheduled' => PostStatus::Scheduled, 'missed' => PostStatus::Scheduled ],
	'schedule'   => [ 'draft' => PostStatus::Scheduled, 'scheduled' => PostStatus::Scheduled, 'missed' => PostStatus::Scheduled ],
	'reschedule' => [ 'draft' => PostStatus::Draft, 'scheduled' => PostStatus::Scheduled, 'missed' => PostStatus::Scheduled ],
	'hold'       => [ 'draft' => PostStatus::Held ],
	'release'    => [ 'held' => PostStatus::Scheduled ],
	'cancel'     => [ 'draft' => PostStatus::Canceled, 'scheduled' => PostStatus::Canceled, 'held' => PostStatus::Canceled, 'missed' => PostStatus::Canceled ],
];

dataset( 'post transition matrix', function (): Generator {
	foreach ( POST_ACTIONS as $action => $allowed ) {
		foreach ( PostStatus::cases() as $from ) {
			yield "{$action} from {$from->value}" => [ $action, $from, $allowed[ $from->value ] ?? null ];
		}
	}
} );

/**
 * Runs a user action on a post.
 *
 * @param  string      $action  The publisher method.
 * @param  SocialPost  $post    The post.
 *
 * @return SocialPost The post.
 */
function runPostAction( string $action, SocialPost $post ): SocialPost
{
	$publisher = app( SocialPublisher::class );

	return in_array( $action, [ 'schedule', 'reschedule' ], true )
		? $publisher->{$action}( $post, CarbonImmutable::now( 'UTC' )->addDay() )
		: $publisher->{$action}( $post );
}

it( 'follows the post transition matrix', function ( string $action, PostStatus $from, ?PostStatus $to ): void {
	$post = postWithTarget( $from );

	if ( null === $to ) {
		expect( fn () => runPostAction( $action, $post ) )->toThrow( IllegalTransitionException::class );
		expect( $post->fresh()->status )->toBe( $from );

		return;
	}

	runPostAction( $action, $post );

	expect( $post->status )->toBe( $to )
		->and( $post->fresh()->status )->toBe( $to );
} )->with( 'post transition matrix' );

it( 'publishes now by stamping the current time and queueing, never sending synchronously', function (): void {
	Event::fake( [ PostScheduled::class ] );
	$post = postWithTarget();

	SocialMedia::publisher()->publishNow( $post );

	expect( $post->fresh()->scheduled_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' );
	Bus::assertDispatched( PublishSocialPost::class, fn ( PublishSocialPost $job ): bool => $job->post->is( $post ) );
	Bus::assertDispatchedTimes( PublishSocialPost::class, 1 );
	Event::assertDispatched( PostScheduled::class, fn ( PostScheduled $event ): bool => $event->post->is( $post ) );
} );

it( 'queues publish jobs on the configured connection and queue', function (): void {
	config()->set( 'social-media.queue.connection', 'social-connection' );
	config()->set( 'social-media.queue.name', 'social-queue' );

	app( SocialPublisher::class )->publishNow( postWithTarget() );

	Bus::assertDispatched( PublishSocialPost::class, fn ( PublishSocialPost $job ): bool => 'social-connection' === $job->connection && 'social-queue' === $job->queue );
} );

it( 'stores times in UTC whatever the app timezone is', function (): void {
	config()->set( 'app.timezone', 'America/New_York' );
	date_default_timezone_set( 'America/New_York' );

	try {
		$post = postWithTarget();
		app( SocialPublisher::class )->schedule( $post, CarbonImmutable::parse( '2026-12-15 09:00:00', 'America/New_York' ) );

		expect( DB::table( 'social_media_posts' )->where( 'id', $post->id )->value( 'scheduled_at' ) )->toBe( '2026-12-15 14:00:00' );
	} finally {
		date_default_timezone_set( 'UTC' );
	}
} );

it( 'refuses to publish a held post now', function (): void {
	$post = postWithTarget( PostStatus::Held );

	try {
		app( SocialPublisher::class )->publishNow( $post );
		$this->fail( 'publishNow() should have thrown.' );
	} catch ( IllegalTransitionException $exception ) {
		expect( $exception->model->is( $post ) )->toBeTrue()
			->and( $exception->currentStatus )->toBe( PostStatus::Held )
			->and( $exception->action )->toBe( 'publishNow' )
			->and( $exception->getMessage() )->toContain( 'publishNow SocialPost #' . $post->id )->toContain( '[held]' );
	}

	Bus::assertNothingDispatched();
} );

it( 'refuses to cancel a post that is publishing', function (): void {
	app( SocialPublisher::class )->cancel( postWithTarget( PostStatus::Publishing ) );
} )->throws( IllegalTransitionException::class, '[publishing]' );

it( 'needs at least one target to make a post due or hold it', function ( string $action ): void {
	$post = SocialPost::factory()->create();

	expect( fn () => runPostAction( $action, $post ) )->toThrow( IllegalTransitionException::class, 'the post has no targets' );
	expect( $post->fresh()->status )->toBe( PostStatus::Draft );
} )->with( [ 'publishNow', 'schedule', 'hold' ] );

it( 'only schedules for a time in the future', function ( string $action, PostStatus $from ): void {
	$post = postWithTarget( $from );

	app( SocialPublisher::class )->{$action}( $post, CarbonImmutable::now( 'UTC' ) );
} )->with( [
	[ 'schedule', PostStatus::Draft ],
	[ 'reschedule', PostStatus::Scheduled ],
	[ 'reschedule', PostStatus::Missed ],
] )->throws( InvalidArgumentException::class, 'in the future' );

it( 'moves a draft\'s planned date without making it due or announcing it', function (): void {
	Event::fake( [ PostScheduled::class ] );
	$post = postWithTarget();

	app( SocialPublisher::class )->reschedule( $post, CarbonImmutable::now( 'UTC' )->subDay() );

	expect( $post->fresh()->status )->toBe( PostStatus::Draft )
		->and( $post->fresh()->scheduled_at->toIso8601String() )->toBe( '2026-12-13T12:00:00+00:00' );
	Event::assertNotDispatched( PostScheduled::class );
} );

it( 'announces every schedule and reschedule of a due post', function (): void {
	Event::fake( [ PostScheduled::class ] );
	$post      = postWithTarget();
	$publisher = app( SocialPublisher::class );

	$publisher->schedule( $post, CarbonImmutable::now( 'UTC' )->addHour() );
	$publisher->reschedule( $post, CarbonImmutable::now( 'UTC' )->addHours( 2 ) );
	$publisher->schedule( $post, CarbonImmutable::now( 'UTC' )->addHours( 3 ) );

	Event::assertDispatchedTimes( PostScheduled::class, 3 );
	expect( $post->fresh()->scheduled_at->toIso8601String() )->toBe( '2026-12-14T15:00:00+00:00' );
	Bus::assertNothingDispatched();
} );

it( 'holds a draft without a due time', function (): void {
	Event::fake( [ PostHeld::class ] );
	$post = postWithTarget();
	app( SocialPublisher::class )->reschedule( $post, CarbonImmutable::now( 'UTC' )->addDay() );

	app( SocialPublisher::class )->hold( $post );

	expect( $post->fresh()->status )->toBe( PostStatus::Held )
		->and( $post->fresh()->scheduled_at )->toBeNull();
	Event::assertDispatched( PostHeld::class );
} );

it( 'releases a held post by making it due now and queueing it', function (): void {
	Event::fake( [ PostReleased::class, PostScheduled::class ] );
	$post = postWithTarget( PostStatus::Held );

	app( SocialPublisher::class )->release( $post );

	expect( $post->fresh()->status )->toBe( PostStatus::Scheduled )
		->and( $post->fresh()->scheduled_at->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' );
	Event::assertDispatched( PostReleased::class );
	Event::assertNotDispatched( PostScheduled::class );
	Bus::assertDispatched( PublishSocialPost::class );
} );

it( 'cancels a post and leaves its targets pending', function (): void {
	Event::fake( [ PostCanceled::class ] );
	$post = postWithTarget( PostStatus::Scheduled );

	app( SocialPublisher::class )->cancel( $post );

	expect( $post->fresh()->status )->toBe( PostStatus::Canceled )
		->and( $post->targets()->first()->status )->toBe( TargetStatus::Pending );
	Event::assertDispatched( PostCanceled::class );
} );

it( 'fires PostCreated for every new post', function (): void {
	Event::fake( [ PostCreated::class ] );

	$post = SocialPost::factory()->create();

	Event::assertDispatched( PostCreated::class, fn ( PostCreated $event ): bool => $event->post->is( $post ) );
} );

it( 'fires events only after the transaction commits', function (): void {
	$fired = [];
	Event::listen( PostCanceled::class, function () use ( &$fired ): void {
		$fired[] = 'canceled';
	} );

	$post = postWithTarget();

	DB::transaction( function () use ( $post, &$fired ): void {
		app( SocialPublisher::class )->cancel( $post );

		expect( $fired )->toBe( [] );
	} );

	expect( $fired )->toBe( [ 'canceled' ] );
} );

it( 'fires no event and queues nothing when the transaction rolls back', function (): void {
	Bus::swap( Bus::getFacadeRoot()->dispatcher );
	config()->set( 'queue.default', 'sync' );

	$fired = [];
	Event::listen( PostScheduled::class, function () use ( &$fired ): void {
		$fired[] = 'scheduled';
	} );

	$post = postWithTarget();

	try {
		DB::transaction( function () use ( $post ): void {
			app( SocialPublisher::class )->publishNow( $post );

			throw new RuntimeException( 'Roll back.' );
		} );
	} catch ( RuntimeException ) {
	}

	// A job that ran on the sync queue would have thrown a LogicException from its handler.
	expect( $fired )->toBe( [] )
		->and( $post->fresh()->status )->toBe( PostStatus::Draft );
} );

it( 're-reads a stale status instead of overwriting it', function (): void {
	$post  = postWithTarget( PostStatus::Scheduled );
	$stale = SocialPost::query()->findOrFail( $post->id );

	app( SocialPublisher::class )->cancel( $post );

	expect( fn () => app( SocialPublisher::class )->publishNow( $stale ) )
		->toThrow( IllegalTransitionException::class, '[canceled]' );
	expect( $stale->status )->toBe( PostStatus::Canceled )
		->and( $post->fresh()->status )->toBe( PostStatus::Canceled );
	Bus::assertNothingDispatched();
} );

it( 'applies an action from a stale copy when the new status still allows it', function (): void {
	$post  = postWithTarget();
	$stale = SocialPost::query()->findOrFail( $post->id );

	app( SocialPublisher::class )->schedule( $post, CarbonImmutable::now( 'UTC' )->addDay() );
	app( SocialPublisher::class )->cancel( $stale );

	expect( $post->fresh()->status )->toBe( PostStatus::Canceled );
} );

it( 'moves a late scheduled post to missed', function (): void {
	Event::fake( [ PostMissed::class ] );
	$post = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 61 ) ] );

	expect( app( SocialPublisher::class )->markMissedIfLate( $post ) )->toBeTrue()
		->and( $post->fresh()->status )->toBe( PostStatus::Missed );
	Event::assertDispatched( PostMissed::class );
} );

it( 'leaves a post within the grace window scheduled', function (): void {
	Event::fake( [ PostMissed::class ] );
	$post = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 60 ) ] );

	expect( app( SocialPublisher::class )->markMissedIfLate( $post ) )->toBeFalse()
		->and( $post->fresh()->status )->toBe( PostStatus::Scheduled );
	Event::assertNotDispatched( PostMissed::class );
} );

it( 'reads the grace window from the config', function (): void {
	config()->set( 'social-media.publishing.grace_minutes', 5 );
	$post = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinutes( 6 ) ] );

	expect( app( SocialPublisher::class )->markMissedIfLate( $post ) )->toBeTrue();
} );

it( 'never ages a held post into missed', function (): void {
	$post = postWithTarget( PostStatus::Held );

	expect( app( SocialPublisher::class )->markMissedIfLate( $post ) )->toBeFalse()
		->and( $post->fresh()->status )->toBe( PostStatus::Held );
} );

it( 'lets only one of several workers claim a post', function (): void {
	$post  = forceStatus( postWithTarget(), PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' ) ] );
	$other = SocialPost::query()->findOrFail( $post->id );

	expect( app( SocialPublisher::class )->claim( $post ) )->toBeTrue()
		->and( app( SocialPublisher::class )->claim( $other ) )->toBeFalse()
		->and( $other->status )->toBe( PostStatus::Scheduled )
		->and( $post->fresh()->status )->toBe( PostStatus::Publishing );
} );

it( 'doesn\'t claim a post that isn\'t scheduled', function ( PostStatus $status ): void {
	expect( app( SocialPublisher::class )->claim( postWithTarget( $status ) ) )->toBeFalse();
} )->with( [ PostStatus::Draft, PostStatus::Held, PostStatus::Canceled, PostStatus::Missed ] );

it( 'doesn\'t claim a post that was moved to a later time since it was loaded', function (): void {
	$post  = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinute() ] );
	$stale = SocialPost::query()->findOrFail( $post->id );

	app( SocialPublisher::class )->reschedule( $post, CarbonImmutable::now( 'UTC' )->addDay() );

	expect( app( SocialPublisher::class )->claim( $stale ) )->toBeFalse()
		->and( $post->fresh()->status )->toBe( PostStatus::Scheduled );
} );

it( 'doesn\'t mark a post missed when it was moved to a later time since it was loaded', function (): void {
	Event::fake( [ PostMissed::class ] );
	$post  = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' )->subHours( 2 ) ] );
	$stale = SocialPost::query()->findOrFail( $post->id );

	app( SocialPublisher::class )->reschedule( $post, CarbonImmutable::now( 'UTC' )->addDay() );

	expect( app( SocialPublisher::class )->markMissedIfLate( $stale ) )->toBeFalse()
		->and( $post->fresh()->status )->toBe( PostStatus::Scheduled );
	Event::assertNotDispatched( PostMissed::class );
} );

it( 'claims a post that is due', function (): void {
	$post = postWithTarget( PostStatus::Scheduled );
	forceStatus( $post, PostStatus::Scheduled, [ 'scheduled_at' => CarbonImmutable::now( 'UTC' ) ] );

	expect( app( SocialPublisher::class )->claim( $post ) )->toBeTrue();
} );

it( 'refuses to delete the only target of a post that is due, held or missed', function ( PostStatus $status ): void {
	$post = postWithTarget( $status );

	expect( fn () => $post->targets()->firstOrFail()->delete() )
		->toThrow( IllegalTransitionException::class, 'needs at least one target' );
	expect( $post->targets()->count() )->toBe( 1 );
} )->with( [ PostStatus::Scheduled, PostStatus::Held, PostStatus::Missed ] );

it( 'still deletes a target of a due post when another is left, and the last target of a draft', function (): void {
	$post = postWithTarget( PostStatus::Draft );
	$post->addTarget( SocialAccount::factory()->create(), 'Second' );
	forceStatus( $post, PostStatus::Scheduled );

	$post->targets()->orderBy( 'id' )->firstOrFail()->delete();

	forceStatus( $post, PostStatus::Draft );
	$post->targets()->firstOrFail()->delete();

	expect( $post->targets()->count() )->toBe( 0 );
} );

it( 'refuses to release a held post with no targets', function (): void {
	$post = forceStatus( SocialPost::factory()->create(), PostStatus::Held );

	expect( fn () => app( SocialPublisher::class )->release( $post ) )
		->toThrow( IllegalTransitionException::class, 'the post has no targets' );
	expect( $post->fresh()->status )->toBe( PostStatus::Held );
	Bus::assertNothingDispatched();
} );

it( 'fails a publishing post with no targets, so the reaper can settle it', function (): void {
	Event::fake( [ PostFailed::class ] );
	$post = forceStatus( SocialPost::factory()->create(), PostStatus::Publishing );

	expect( app( SocialPublisher::class )->rollUp( $post ) )->toBe( PostStatus::Failed )
		->and( $post->fresh()->status )->toBe( PostStatus::Failed );
	Event::assertDispatched( PostFailed::class );

	$stuck = forceStatus( SocialPost::factory()->create(), PostStatus::Publishing );
	SocialPost::query()->whereKey( $stuck->id )->toBase()->update( [ 'updated_at' => '2026-12-14 11:00:00' ] );

	expect( app( Reaper::class )->reap() )->toMatchArray( [ 'rolled_up' => 1 ] )
		->and( $stuck->fresh()->status )->toBe( PostStatus::Failed );
} );

it( 're-reads the row when the in-memory status refuses an action the stored status allows', function (): void {
	$post = postWithTarget();
	$post->setRawAttributes( [ 'status' => PostStatus::Publishing->value ] + $post->getAttributes() );

	app( SocialPublisher::class )->cancel( $post );

	expect( $post->status )->toBe( PostStatus::Canceled )
		->and( $post->fresh()->status )->toBe( PostStatus::Canceled );
} );
