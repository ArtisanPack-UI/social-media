<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Console\Commands\SyncMetricsCommand;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\MetricsJob;
use ArtisanPackUI\SocialMedia\Jobs\SyncAccountMetrics;
use ArtisanPackUI\SocialMedia\Jobs\SyncTargetMetrics;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->fake    = SocialMedia::fake();
	$this->account = SocialAccount::factory()->create();
	$this->run     = function ( string $class, int $attempts = 1 ): MetricsJob {
		$job                = ( new $class( $this->account ) )->withFakeQueueInteractions();
		$job->job->attempts = $attempts;

		$job->handle( app( MetricsSync::class ) );

		return $job;
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

dataset( 'jobs', [
	'account metrics' => [ SyncAccountMetrics::class, FakeSocialNetwork::FETCH_ACCOUNT_METRICS ],
	'target metrics'  => [ SyncTargetMetrics::class, FakeSocialNetwork::FETCH_POST_METRICS ],
] );

describe( 'jobs', function (): void {
	beforeEach( function (): void {
		SocialPostTarget::factory()->published()->create( [ 'social_account_id' => $this->account->id ] );
	} );

	it( 'syncs the account', function ( string $class, string $operation ): void {
		( $this->run )( $class )->assertNotReleased()->assertNotFailed();

		expect( $this->fake->calls( $operation ) )->toHaveCount( 1 );
	} )->with( 'jobs' );

	it( 'tries again later when the network fails for a passing reason', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ) );

		( $this->run )( $class )->assertReleased( MetricsJob::RETRY_DELAYS[0] );
		( $this->run )( $class, 2 )->assertNotReleased();
	} )->with( 'jobs' );

	it( 'gives up until the next run on its last try', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ) );

		( $this->run )( $class, 3 )->assertNotReleased()->assertNotFailed();
	} )->with( 'jobs' );

	it( 'gives up on a rejection that won\'t pass', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::rejected( 'Forbidden.', httpStatus: 403 ) );

		( $this->run )( $class )->assertNotReleased()->assertNotFailed();
	} )->with( 'jobs' );

	it( 'waits out a short rate limit', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::rateLimited( retryAfter: 120 ) );

		( $this->run )( $class )->assertReleased( 120 );
	} )->with( 'jobs' );

	it( 'leaves a long rate limit for the next run', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::rateLimited( retryAfter: MetricsJob::MAX_RATE_LIMIT_WAIT + 60 ) );

		( $this->run )( $class )->assertNotReleased()->assertNotFailed();
	} )->with( 'jobs' );

	it( 'moves an account the network refuses to reconnect_required without failing the job', function ( string $class, string $operation ): void {
		$this->fake->failOn( $operation, FakeFailure::authentication(), times: 2 );

		( $this->run )( $class )->assertNotReleased()->assertNotFailed();

		expect( $this->account->fresh()->status )->toBe( AccountStatus::ReconnectRequired );
	} )->with( 'jobs' );

	it( 'skips the sync while the publishing gate is closed', function ( string $class ): void {
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

		( $this->run )( $class )->assertNotReleased()->assertNotFailed();

		expect( $this->fake->calls() )->toBeEmpty();
	} )->with( 'jobs' );

	it( 'is unique per account and kind on the package queue', function ( string $class ): void {
		config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

		$job = new $class( $this->account );

		expect( $job->uniqueId() )->toBe( (string) $this->account->getKey() )
			->and( $job->connection )->toBe( 'redis' )
			->and( $job->queue )->toBe( 'social' );
	} )->with( 'jobs' );
} );

describe( 'command', function (): void {
	it( 'queues both syncs for every connected account, delayed by its jitter', function (): void {
		Bus::fake();

		$other        = SocialAccount::factory()->create();
		$reconnect    = forceStatus( SocialAccount::factory()->create(), AccountStatus::ReconnectRequired );
		$disconnected = forceStatus( SocialAccount::factory()->create(), AccountStatus::Disconnected );

		$this->artisan( 'social-media:sync-metrics' )
			->expectsOutputToContain( 'Queued metrics syncs for 2 accounts.' )
			->assertSuccessful();

		foreach ( [ SyncAccountMetrics::class, SyncTargetMetrics::class ] as $class ) {
			Bus::assertDispatchedTimes( $class, 2 );

			foreach ( [ $this->account, $other ] as $account ) {
				Bus::assertDispatched( $class, fn ( MetricsJob $job ): bool => $job->account->is( $account ) && SyncMetricsCommand::jitterFor( $account, 900 ) === $job->delay );
			}

			Bus::assertNotDispatched( $class, fn ( MetricsJob $job ): bool => $job->account->is( $reconnect ) || $job->account->is( $disconnected ) );
		}
	} );

	it( 'doesn\'t queue a second sync for an account while one is waiting', function (): void {
		Bus::fake();

		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();
		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();

		Bus::assertDispatchedTimes( SyncAccountMetrics::class, 1 );
		Bus::assertDispatchedTimes( SyncTargetMetrics::class, 1 );
	} );

	it( 'queues nothing while the publishing gate is closed', function (): void {
		Bus::fake();
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0, reason: 'This is a staging copy.' ) );

		$this->artisan( 'social-media:sync-metrics' )
			->expectsOutputToContain( 'This is a staging copy.' )
			->assertSuccessful();

		Bus::assertNothingDispatched();
	} );

	it( 'spreads accounts over the jitter window and keeps each account\'s delay from run to run', function (): void {
		$delays = SocialAccount::factory()->count( 20 )->create()
			->map( fn ( SocialAccount $account ): int => SyncMetricsCommand::jitterFor( $account, 900 ) );

		expect( $delays->every( fn ( int $delay ): bool => $delay >= 0 && $delay <= 900 ) )->toBeTrue()
			->and( $delays->unique()->count() )->toBeGreaterThan( 1 )
			->and( SyncMetricsCommand::jitterFor( $this->account, 900 ) )->toBe( SyncMetricsCommand::jitterFor( $this->account, 900 ) )
			->and( SyncMetricsCommand::jitterFor( $this->account, 0 ) )->toBe( 0 );
	} );

	it( 'caps the jitter below an hour', function (): void {
		Bus::fake();
		config( [ 'social-media.metrics.jitter_seconds' => 999999 ] );

		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();

		Bus::assertDispatched( SyncAccountMetrics::class, fn ( MetricsJob $job ): bool => $job->delay <= 3000 );
	} );

	it( 'ends a failed sync on a sync queue instead of releasing it, so the next run can sync', function (): void {
		config( [ 'queue.default' => 'sync' ] );
		$this->fake->failOn( FakeSocialNetwork::FETCH_ACCOUNT_METRICS, FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ) );
		$this->fake->withAccountMetrics( new AccountMetrics( followers: 8 ) );

		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();

		expect( SocialAccountMetric::query()->count() )->toBe( 0 );

		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();

		expect( SocialAccountMetric::query()->value( 'followers' ) )->toBe( 8 );
	} );

	it( 'syncs every account end to end, even when one fails', function (): void {
		config( [ 'queue.default' => 'sync' ] );

		$failing = SocialAccount::factory()->create();
		$this->fake->failOn( FakeSocialNetwork::FETCH_ACCOUNT_METRICS, FakeFailure::rejected( 'Suspended.', httpStatus: 403 ), times: null, account: $failing );
		$this->fake->withAccountMetrics( new AccountMetrics( followers: 3 ) );

		$target = SocialPostTarget::factory()->published()->create( [ 'social_account_id' => $this->account->id ] );
		$this->fake->withPostMetrics( (string) $target->segments()->value( 'external_post_id' ), new PostMetrics( likes: 4 ) );

		$this->artisan( 'social-media:sync-metrics' )->assertSuccessful();

		expect( SocialAccountMetric::query()->pluck( 'social_account_id' )->all() )->toBe( [ $this->account->id ] )
			->and( $target->metric->likes )->toBe( 4 );
	} );
} );
