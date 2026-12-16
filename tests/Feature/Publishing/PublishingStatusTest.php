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

describe( 'retry_after', function (): void {
	beforeEach( function (): void {
		config( [
			'queue.default'          => 'redis',
			'queue.connections'      => [
				'redis'    => [ 'driver' => 'redis', 'retry_after' => 90 ],
				'database' => [ 'driver' => 'database', 'retry_after' => 960 ],
				'sqs'      => [ 'driver' => 'sqs' ],
				'sync'     => [ 'driver' => 'sync' ],
				'bare'     => [ 'driver' => 'database' ],
				'forever'  => [ 'driver' => 'redis', 'retry_after' => null ],
			],
			'social-media.queue.connection' => null,
		] );
	} );

	it( 'reads the default connection when the package sets none', function (): void {
		expect( SocialMedia::status()->queueRetryAfter() )->toBe( 90 )
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBeTrue();
	} );

	it( 'reads the package connection over the default', function (): void {
		config( [ 'social-media.queue.connection' => 'database' ] );

		expect( SocialMedia::status()->queueRetryAfter() )->toBe( 960 )
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBeFalse();
	} );

	it( 'needs retry_after to outlast a send by the margin', function ( int $staleMinutes, int $retryAfter, bool $tooShort ): void {
		config( [
			'social-media.publishing.stale_minutes'  => $staleMinutes,
			'queue.connections.redis.retry_after'    => $retryAfter,
		] );

		expect( SocialMedia::status()->minimumRetryAfter() )->toBe( $staleMinutes * 60 - 60 + PublishingStatus::RETRY_AFTER_MARGIN_SECONDS )
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBe( $tooShort );
	} )->with( [
		'default settings, one second short' => [ 15, 869, true ],
		'default settings, exactly enough'   => [ 15, 870, false ],
		'shorter stale window'               => [ 5, 300, false ],
	] );

	it( 'uses the driver default when retry_after is missing', function (): void {
		config( [ 'social-media.queue.connection' => 'bare' ] );

		expect( SocialMedia::status()->queueRetryAfter() )->toBe( 60 )
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBeTrue();
	} );

	it( 'reads a null retry_after as the driver default, as Laravel does', function (): void {
		config( [ 'social-media.queue.connection' => 'forever' ] );

		expect( SocialMedia::status()->queueRetryAfter() )->toBe( 60 )
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBeTrue();
	} );

	it( 'skips connections whose driver does not hand jobs on after retry_after', function ( ?string $connection ): void {
		config( [ 'social-media.queue.connection' => $connection ] );

		expect( SocialMedia::status()->queueRetryAfter() )->toBeNull()
			->and( SocialMedia::status()->retryAfterIsTooShort() )->toBeFalse();
	} )->with( [ 'sqs', 'sync', 'missing' ] );
} );
