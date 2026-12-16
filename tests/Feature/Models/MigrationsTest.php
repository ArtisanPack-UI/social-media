<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses( RefreshDatabase::class );

it( 'creates every package table', function (): void {
	foreach ( Tables::all() as $table ) {
		expect( Schema::hasTable( $table ) )->toBeTrue();
	}
} );

it( 'names every index explicitly with the sm_ prefix', function ( string $table, array $expected ): void {
	$names = collect( Schema::getIndexes( $table ) )
		->reject( fn ( array $index ): bool => $index['primary'] )
		->pluck( 'name' )
		->all();

	expect( $names )->toEqualCanonicalizing( $expected );
} )->with( [
	'accounts'        => [ Tables::ACCOUNTS, [ 'sm_accounts_network_external_unique', 'sm_accounts_credential_key_index' ] ],
	'posts'           => [ Tables::POSTS, [ 'sm_posts_status_scheduled_index', 'sm_posts_scheduled_index', 'sm_posts_source_index' ] ],
	'targets'         => [ Tables::POST_TARGETS, [ 'sm_targets_post_account_unique', 'sm_targets_status_started_index', 'sm_targets_account_published_index' ] ],
	'segments'        => [ Tables::POST_SEGMENTS, [ 'sm_segments_target_position_unique', 'sm_segments_idempotency_unique' ] ],
	'account metrics' => [ Tables::ACCOUNT_METRICS, [ 'sm_account_metrics_account_date_unique', 'sm_account_metrics_date_index' ] ],
	'target metrics'  => [ Tables::TARGET_METRICS, [ 'sm_target_metrics_target_unique', 'sm_target_metrics_synced_index' ] ],
] );

it( 'stores time columns as date-times, not timestamps', function ( string $table, array $columns ): void {
	$types = collect( Schema::getColumns( $table ) )->pluck( 'type_name', 'name' );

	foreach ( $columns as $column ) {
		expect( strtolower( (string) $types[ $column ] ) )->not->toContain( 'timestamptz' )
			->and( strtolower( (string) $types[ $column ] ) )->toBeIn( [ 'datetime', 'timestamp' ] );
	}

	if ( 'mysql' === DB::connection()->getDriverName() ) {
		foreach ( $columns as $column ) {
			expect( $types[ $column ] )->toBe( 'datetime' );
		}
	}
} )->with( [
	'accounts'        => [ Tables::ACCOUNTS, [ 'connected_at', 'last_verified_at', 'created_at', 'updated_at' ] ],
	'posts'           => [ Tables::POSTS, [ 'scheduled_at', 'created_at', 'updated_at' ] ],
	'targets'         => [ Tables::POST_TARGETS, [ 'publishing_started_at', 'retry_at', 'published_at', 'created_at', 'updated_at' ] ],
	'segments'        => [ Tables::POST_SEGMENTS, [ 'first_attempted_at', 'published_at', 'created_at', 'updated_at' ] ],
	'account metrics' => [ Tables::ACCOUNT_METRICS, [ 'captured_at' ] ],
	'target metrics'  => [ Tables::TARGET_METRICS, [ 'synced_at' ] ],
] );

it( 'cascades target deletes from posts and restricts them from accounts', function (): void {
	$keys = collect( Schema::getForeignKeys( Tables::POST_TARGETS ) )
		->mapWithKeys( fn ( array $key ): array => [ $key['columns'][0] => strtolower( (string) $key['on_delete'] ) ] );

	expect( $keys['social_post_id'] )->toBe( 'cascade' )
		->and( $keys['social_account_id'] )->toBe( 'restrict' );

	$segmentKeys = collect( Schema::getForeignKeys( Tables::POST_SEGMENTS ) )
		->mapWithKeys( fn ( array $key ): array => [ $key['columns'][0] => strtolower( (string) $key['on_delete'] ) ] );

	expect( $segmentKeys['social_post_target_id'] )->toBe( 'cascade' );

	foreach ( [ Tables::ACCOUNT_METRICS => 'social_account_id', Tables::TARGET_METRICS => 'social_post_target_id' ] as $table => $column ) {
		$metricKeys = collect( Schema::getForeignKeys( $table ) )
			->mapWithKeys( fn ( array $key ): array => [ $key['columns'][0] => strtolower( (string) $key['on_delete'] ) ] );

		expect( $metricKeys[ $column ] )->toBe( 'cascade' );
	}
} );

it( 'deletes a post\'s targets and segments with it', function (): void {
	$target = SocialPostTarget::factory()->thread( 2 )->create();

	$target->post->delete();

	expect( SocialPostTarget::query()->count() )->toBe( 0 )
		->and( SocialPostSegment::query()->count() )->toBe( 0 )
		->and( SocialAccount::query()->count() )->toBe( 1 );
} );

it( 'refuses to delete an account that has targets', function (): void {
	$target = SocialPostTarget::factory()->create();

	expect( fn () => DB::transaction( fn () => SocialAccount::query()->whereKey( $target->social_account_id )->delete() ) )
		->toThrow( QueryException::class );

	expect( SocialAccount::query()->count() )->toBe( 1 );
} );

it( 'allows one target per account per post', function (): void {
	$target = SocialPostTarget::factory()->create();

	expect( fn () => DB::transaction( fn () => SocialPostTarget::factory()->create( [
		'social_post_id'    => $target->social_post_id,
		'social_account_id' => $target->social_account_id,
	] ) ) )->toThrow( QueryException::class );
} );
