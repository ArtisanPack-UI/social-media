<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Metrics\MetricsPruner;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSettings;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->account  = SocialAccount::factory()->create();
	$this->pruner   = fn (): MetricsPruner => app( MetricsPruner::class );
	$this->snapshot = fn ( string $date ): SocialAccountMetric => SocialAccountMetric::factory()->create( [
		'social_account_id' => $this->account->id,
		'date'              => CarbonImmutable::parse( $date, 'UTC' ),
		'captured_at'       => CarbonImmutable::parse( $date, 'UTC' ),
	] );
	$this->totals = fn ( string $syncedAt ): SocialTargetMetric => SocialTargetMetric::factory()->create( [
		'social_post_target_id' => SocialPostTarget::factory()->published()->create( [ 'social_account_id' => $this->account->id ] )->id,
		'synced_at'             => CarbonImmutable::parse( $syncedAt, 'UTC' ),
	] );
	$this->history = function ( int $days ): void {
		foreach ( range( 0, $days - 1 ) as $day ) {
			SocialAccountMetric::factory()->create( [
				'social_account_id' => $this->account->id,
				'date'              => CarbonImmutable::parse( '2020-01-01', 'UTC' )->addDays( $day ),
			] );
		}
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

describe( 'settings', function (): void {
	it( 'keeps follower snapshots for two years and post totals for one by default', function (): void {
		$settings = app( MetricsSettings::class );

		expect( $settings->accountRetentionDays() )->toBe( 730 )
			->and( $settings->targetRetentionDays() )->toBe( 365 )
			->and( $settings->pruneChunkSize() )->toBe( 1000 );
	} );

	it( 'uses the configured retention', function (): void {
		config( [
			'social-media.metrics.account_retention_days' => '90',
			'social-media.metrics.target_retention_days'  => 30,
			'social-media.metrics.prune_chunk_size'       => 250,
		] );

		$settings = app( MetricsSettings::class );

		expect( $settings->accountRetentionDays() )->toBe( 90 )
			->and( $settings->targetRetentionDays() )->toBe( 30 )
			->and( $settings->pruneChunkSize() )->toBe( 250 );
	} );

	it( 'keeps metrics forever when the retention is null', function (): void {
		config( [
			'social-media.metrics.account_retention_days' => null,
			'social-media.metrics.target_retention_days'  => null,
		] );

		$settings = app( MetricsSettings::class );

		expect( $settings->accountRetentionDays() )->toBeNull()
			->and( $settings->targetRetentionDays() )->toBeNull();
	} );

	it( 'falls back to the default for a retention that isn\'t a whole number of days', function ( mixed $value ): void {
		config( [
			'social-media.metrics.account_retention_days' => $value,
			'social-media.metrics.target_retention_days'  => $value,
		] );

		$settings = app( MetricsSettings::class );

		expect( $settings->accountRetentionDays() )->toBe( 730 )
			->and( $settings->targetRetentionDays() )->toBe( 365 );
	} )->with( [
		'zero'      => 0,
		'negative'  => -5,
		'fraction'  => 1.5,
		'text'      => 'two years',
		'empty'     => '',
		'true'      => true,
		'false'     => false,
		'an array'  => [ [ 30 ] ],
	] );

	it( 'caps the retention at a hundred years', function (): void {
		config( [ 'social-media.metrics.account_retention_days' => 1000000000 ] );
		( $this->snapshot )( '2001-01-01' );

		expect( app( MetricsSettings::class )->accountRetentionDays() )->toBe( MetricsSettings::MAX_RETENTION_DAYS )
			->and( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 0 )
			->and( SocialAccountMetric::query()->count() )->toBe( 1 );
	} );

	it( 'keeps the chunk size between 1 and the maximum', function ( mixed $value, int $expected ): void {
		config( [ 'social-media.metrics.prune_chunk_size' => $value ] );

		expect( app( MetricsSettings::class )->pruneChunkSize() )->toBe( $expected );
	} )->with( [
		'zero'      => [ 0, 1 ],
		'too large' => [ 1000000, MetricsSettings::MAX_PRUNE_CHUNK_SIZE ],
		'invalid'   => [ 'lots', 1000 ],
	] );
} );

describe( 'follower snapshots', function (): void {
	it( 'deletes snapshots for days before the last two years', function (): void {
		$expired  = ( $this->snapshot )( '2024-12-14' );
		$boundary = ( $this->snapshot )( '2024-12-15' );
		$today    = ( $this->snapshot )( '2026-12-15' );

		expect( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 1 )
			->and( SocialAccountMetric::query()->pluck( 'id' )->sort()->values()->all() )->toBe( [ $boundary->id, $today->id ] )
			->and( SocialAccountMetric::query()->whereKey( $expired->id )->exists() )->toBeFalse();
	} );

	it( 'counts back whole UTC days whatever the time and zone', function (): void {
		$pruner = ( $this->pruner )();

		expect( $pruner->accountCutoff( CarbonImmutable::parse( '2026-12-15 23:59:59', 'UTC' ) )->toDateTimeString() )->toBe( '2024-12-15 00:00:00' )
			->and( $pruner->accountCutoff( CarbonImmutable::parse( '2026-12-15 20:00:00', 'America/New_York' ) )->toDateTimeString() )->toBe( '2024-12-16 00:00:00' );
	} );

	it( 'uses the configured retention', function (): void {
		config( [ 'social-media.metrics.account_retention_days' => 7 ] );

		( $this->snapshot )( '2026-12-07' );
		$kept = ( $this->snapshot )( '2026-12-08' );

		expect( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 1 )
			->and( SocialAccountMetric::query()->pluck( 'id' )->all() )->toBe( [ $kept->id ] );
	} );

	it( 'keeps every snapshot when the retention is null', function (): void {
		config( [ 'social-media.metrics.account_retention_days' => null ] );

		( $this->snapshot )( '2001-01-01' );

		expect( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 0 )
			->and( ( $this->pruner )()->accountCutoff() )->toBeNull()
			->and( SocialAccountMetric::query()->count() )->toBe( 1 );
	} );

	it( 'leaves the accounts alone', function (): void {
		( $this->history )( 3 );

		( $this->pruner )()->pruneAccountMetrics();

		expect( SocialAccountMetric::query()->count() )->toBe( 0 )
			->and( $this->account->fresh() )->not->toBeNull();
	} );
} );

describe( 'post totals', function (): void {
	it( 'deletes totals last synced more than a year ago', function (): void {
		$expired  = ( $this->totals )( '2025-12-15 11:59:59' );
		$boundary = ( $this->totals )( '2025-12-15 12:00:00' );
		$recent   = ( $this->totals )( '2026-12-15 11:00:00' );

		expect( ( $this->pruner )()->pruneTargetMetrics() )->toBe( 1 )
			->and( SocialTargetMetric::query()->pluck( 'id' )->sort()->values()->all() )->toBe( [ $boundary->id, $recent->id ] )
			->and( SocialPostTarget::query()->whereKey( $expired->social_post_target_id )->exists() )->toBeTrue();
	} );

	it( 'keeps the totals of an old post that was synced recently', function (): void {
		$metric = ( $this->totals )( '2026-12-01 00:00:00' );
		$metric->target->forceFill( [ 'published_at' => CarbonImmutable::parse( '2023-01-01', 'UTC' ) ] )->save();

		expect( ( $this->pruner )()->pruneTargetMetrics() )->toBe( 0 )
			->and( $metric->fresh() )->not->toBeNull();
	} );

	it( 'uses the configured retention', function (): void {
		config( [ 'social-media.metrics.target_retention_days' => 30 ] );

		( $this->totals )( '2026-11-15 11:59:59' );
		$kept = ( $this->totals )( '2026-11-15 12:00:00' );

		expect( ( $this->pruner )()->pruneTargetMetrics() )->toBe( 1 )
			->and( SocialTargetMetric::query()->pluck( 'id' )->all() )->toBe( [ $kept->id ] );
	} );

	it( 'keeps every total when the retention is null', function (): void {
		config( [ 'social-media.metrics.target_retention_days' => null ] );

		( $this->totals )( '2001-01-01 00:00:00' );

		expect( ( $this->pruner )()->pruneTargetMetrics() )->toBe( 0 )
			->and( ( $this->pruner )()->targetCutoff() )->toBeNull()
			->and( SocialTargetMetric::query()->count() )->toBe( 1 );
	} );
} );

describe( 'chunking', function (): void {
	beforeEach( function (): void {
		$this->deletes = [];

		DB::listen( function ( $query ): void {
			if ( str_starts_with( strtolower( $query->sql ), 'delete' ) ) {
				$this->deletes[] = [ 'sql' => $query->sql, 'bindings' => $query->bindings ];
			}
		} );
	} );

	it( 'deletes in chunks of the configured size', function (): void {
		config( [ 'social-media.metrics.prune_chunk_size' => 2 ] );
		( $this->history )( 5 );

		expect( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 5 )
			->and( $this->deletes )->toHaveCount( 3 )
			->and( SocialAccountMetric::query()->count() )->toBe( 0 );
	} );

	it( 'stops after a full last chunk with one statement that deletes nothing', function (): void {
		config( [ 'social-media.metrics.prune_chunk_size' => 2 ] );
		( $this->history )( 4 );

		expect( ( $this->pruner )()->pruneAccountMetrics() )->toBe( 4 )
			->and( $this->deletes )->toHaveCount( 3 );
	} );

	it( 'deletes nothing more when run again', function (): void {
		( $this->history )( 3 );
		( $this->totals )( '2020-01-01 00:00:00' );
		$pruner = ( $this->pruner )();

		expect( [ $pruner->pruneAccountMetrics(), $pruner->pruneTargetMetrics() ] )->toBe( [ 3, 1 ] )
			->and( [ $pruner->pruneAccountMetrics(), $pruner->pruneTargetMetrics() ] )->toBe( [ 0, 0 ] );
	} );

	it( 'walks the pruning indexes', function (): void {
		if ( 'sqlite' !== DB::connection()->getDriverName() ) {
			$this->markTestSkipped( 'Reads SQLite query plans.' );
		}

		( $this->history )( 2 );
		( $this->totals )( '2020-01-01 00:00:00' );

		( $this->pruner )()->pruneAccountMetrics();
		( $this->pruner )()->pruneTargetMetrics();

		$plans = collect( $this->deletes )->map(
			fn ( array $query ): string => collect( DB::select( 'EXPLAIN QUERY PLAN ' . $query['sql'], $query['bindings'] ) )->pluck( 'detail' )->implode( "\n" ),
		)->implode( "\n" );

		expect( $plans )
			->toContain( 'sm_account_metrics_date_index' )
			->toContain( 'sm_target_metrics_synced_index' )
			->not->toMatch( '/^SCAN social_media_(account|target)_metrics$/m' )
			->not->toContain( 'TEMP B-TREE' );
	} );
} );
