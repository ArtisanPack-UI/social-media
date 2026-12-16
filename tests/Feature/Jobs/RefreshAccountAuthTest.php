<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountHealth;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\RefreshAccountAuth;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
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
	$this->account = SocialAccount::factory()->create( [ 'last_verified_at' => null ] );
	$this->run     = function ( int $attempts = 1 ): RefreshAccountAuth {
		$job                = ( new RefreshAccountAuth( $this->account ) )->withFakeQueueInteractions();
		$job->job->attempts = $attempts;

		$job->handle( app( AccountHealth::class ) );

		return $job;
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

describe( 'job', function (): void {
	it( 'checks the account', function (): void {
		( $this->run )()->assertNotReleased();

		expect( $this->account->fresh()->last_verified_at )->not->toBeNull()
			->and( $this->fake->calls( FakeSocialNetwork::VERIFY_AUTH ) )->toHaveCount( 1 );
	} );

	it( 'moves an account the network refuses to reconnect_required without failing the job', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::authentication(), times: 2 );

		( $this->run )()->assertNotReleased()->assertNotFailed();

		expect( $this->account->fresh()->status )->toBe( AccountStatus::ReconnectRequired );
	} );

	it( 'tries again later when the network fails for a passing reason', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ) );

		( $this->run )()->assertReleased( RefreshAccountAuth::RETRY_DELAYS[0] );

		expect( $this->account->fresh()->status )->toBe( AccountStatus::Connected );
	} );

	it( 'gives up until the next run on its last try', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ) );

		( $this->run )( 3 )->assertNotReleased()->assertNotFailed();

		expect( $this->account->fresh() )
			->status->toBe( AccountStatus::Connected )
			->last_verified_at->toBeNull();
	} );

	it( 'gives up on a rejection that won\'t pass', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::rejected( 'Suspended.', httpStatus: 403 ) );

		( $this->run )()->assertNotReleased()->assertNotFailed();

		expect( $this->account->fresh()->status )->toBe( AccountStatus::Connected );
	} );

	it( 'waits out a short rate limit', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::rateLimited( retryAfter: 120 ) );

		( $this->run )()->assertReleased( 120 );
	} );

	it( 'leaves a long rate limit for the next run', function (): void {
		$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::rateLimited( retryAfter: RefreshAccountAuth::MAX_RATE_LIMIT_WAIT + 60 ) );

		( $this->run )()->assertNotReleased();
	} );

	it( 'skips the check while the publishing gate is closed', function (): void {
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

		( $this->run )()->assertNotReleased()->assertNotFailed();

		expect( $this->fake->calls() )->toBeEmpty();
	} );

	it( 'is unique per account on the package queue', function (): void {
		config( [ 'social-media.queue.connection' => 'redis', 'social-media.queue.name' => 'social' ] );

		$job = new RefreshAccountAuth( $this->account );

		expect( $job->uniqueId() )->toBe( (string) $this->account->getKey() )
			->and( $job->connection )->toBe( 'redis' )
			->and( $job->queue )->toBe( 'social' );
	} );
} );

describe( 'command', function (): void {
	it( 'queues a check for every connected account', function (): void {
		Bus::fake();

		$other        = SocialAccount::factory()->create();
		$reconnect    = forceStatus( SocialAccount::factory()->create(), AccountStatus::ReconnectRequired );
		$disconnected = forceStatus( SocialAccount::factory()->create(), AccountStatus::Disconnected );

		$this->artisan( 'social-media:refresh-accounts' )
			->expectsOutputToContain( 'Queued 2 account checks.' )
			->assertSuccessful();

		Bus::assertDispatchedTimes( RefreshAccountAuth::class, 2 );
		Bus::assertDispatched( RefreshAccountAuth::class, fn ( RefreshAccountAuth $job ): bool => $job->account->is( $this->account ) );
		Bus::assertDispatched( RefreshAccountAuth::class, fn ( RefreshAccountAuth $job ): bool => $job->account->is( $other ) );
		Bus::assertNotDispatched( RefreshAccountAuth::class, fn ( RefreshAccountAuth $job ): bool => $job->account->is( $reconnect ) || $job->account->is( $disconnected ) );
	} );

	it( 'queues nothing while the publishing gate is closed', function (): void {
		Bus::fake();
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0, reason: 'This is a staging copy.' ) );

		$this->artisan( 'social-media:refresh-accounts' )
			->expectsOutputToContain( 'This is a staging copy.' )
			->assertSuccessful();

		Bus::assertNotDispatched( RefreshAccountAuth::class );
	} );

	it( 'checks the accounts end to end on a sync queue', function (): void {
		config( [ 'queue.default' => 'sync' ] );

		$this->artisan( 'social-media:refresh-accounts' )->assertSuccessful();

		expect( $this->account->fresh()->last_verified_at )->not->toBeNull();
	} );
} );
