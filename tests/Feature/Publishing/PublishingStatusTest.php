<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\RecordWorkerHeartbeat;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'reports nothing before the scheduler or a worker has run', function (): void {
	$status = SocialMedia::status();

	expect( $status->schedulerSeenAt() )->toBeNull()
		->and( $status->workerSeenAt() )->toBeNull()
		->and( $status->schedulerIsRunning() )->toBeFalse()
		->and( $status->workerIsRunning() )->toBeFalse();
} );

it( 'stamps the worker seen time when the heartbeat job runs', function (): void {
	app()->call( [ new RecordWorkerHeartbeat(), 'handle' ] );

	expect( SocialMedia::status()->workerSeenAt()?->toIso8601String() )->toBe( '2026-12-14T12:00:00+00:00' )
		->and( SocialMedia::status()->workerIsRunning() )->toBeTrue();
} );

it( 'reports a process as stopped once its stamp is older than the limit', function (): void {
	$status = SocialMedia::status();
	$status->markSchedulerSeen();
	$status->markWorkerSeen();

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addMinutes( 5 ) );

	expect( $status->schedulerIsRunning() )->toBeTrue()
		->and( $status->workerIsRunning( 4 ) )->toBeFalse();

	CarbonImmutable::setTestNow( CarbonImmutable::now( 'UTC' )->addSecond() );

	expect( $status->schedulerIsRunning() )->toBeFalse()
		->and( $status->schedulerIsRunning( 10 ) )->toBeTrue();
} );

it( 'keeps its stamps in the configured cache store', function (): void {
	config( [ 'social-media.cache_store' => 'file' ] );

	SocialMedia::status()->markSchedulerSeen();

	expect( Cache::store( 'file' )->get( PublishingStatus::SCHEDULER_KEY ) )->toBe( CarbonImmutable::now( 'UTC' )->getTimestamp() )
		->and( Cache::store( 'array' )->get( PublishingStatus::SCHEDULER_KEY ) )->toBeNull();

	Cache::store( 'file' )->forget( PublishingStatus::SCHEDULER_KEY );
} );

it( 'ignores an unreadable stamp', function (): void {
	PublishingStatus::cache()->forever( PublishingStatus::WORKER_KEY, 'yesterday' );

	expect( SocialMedia::status()->workerSeenAt() )->toBeNull();
} );

it( 'holds the heartbeat lock in the package cache store', function (): void {
	config( [ 'social-media.cache_store' => 'file' ] );

	expect( ( new RecordWorkerHeartbeat() )->uniqueVia() )->toBe( Cache::store( 'file' ) );
} );
