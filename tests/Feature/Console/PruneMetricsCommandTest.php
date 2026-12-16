<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$account = SocialAccount::factory()->create();

	foreach ( [ '2023-06-01', '2024-06-01', '2026-12-14' ] as $date ) {
		SocialAccountMetric::factory()->create( [ 'social_account_id' => $account->id, 'date' => CarbonImmutable::parse( $date, 'UTC' ) ] );
	}

	foreach ( [ '2025-01-01 00:00:00', '2026-12-15 11:00:00' ] as $syncedAt ) {
		SocialTargetMetric::factory()->create( [
			'social_post_target_id' => SocialPostTarget::factory()->published()->create( [ 'social_account_id' => $account->id ] )->id,
			'synced_at'             => CarbonImmutable::parse( $syncedAt, 'UTC' ),
		] );
	}
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'deletes metrics past their retention and reports the counts', function (): void {
	Http::preventStrayRequests();

	$this->artisan( 'social-media:prune-metrics' )
		->expectsOutputToContain( 'Deleted 2 follower snapshots. Deleted 1 post metric.' )
		->assertSuccessful();

	expect( SocialAccountMetric::query()->count() )->toBe( 1 )
		->and( SocialTargetMetric::query()->count() )->toBe( 1 );
} );

it( 'deletes nothing more when run again the same day', function (): void {
	$this->artisan( 'social-media:prune-metrics' )->assertSuccessful();

	$this->artisan( 'social-media:prune-metrics' )
		->expectsOutputToContain( 'Deleted 0 follower snapshots. Deleted 0 post metrics.' )
		->assertSuccessful();
} );

it( 'prunes while the publishing gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$this->artisan( 'social-media:prune-metrics' )
		->expectsOutputToContain( 'Deleted 2 follower snapshots. Deleted 1 post metric.' )
		->assertSuccessful();
} );

it( 'keeps everything when both retentions are null', function (): void {
	config( [
		'social-media.metrics.account_retention_days' => null,
		'social-media.metrics.target_retention_days'  => null,
	] );

	$this->artisan( 'social-media:prune-metrics' )
		->expectsOutputToContain( 'Deleted 0 follower snapshots. Deleted 0 post metrics.' )
		->assertSuccessful();

	expect( SocialAccountMetric::query()->count() )->toBe( 3 )
		->and( SocialTargetMetric::query()->count() )->toBe( 2 );
} );
