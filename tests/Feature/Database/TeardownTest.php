<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Database\Teardown;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\SwitchablePublishingGate;

uses( DatabaseMigrations::class );

beforeEach( function (): void {
	$this->fake       = SocialMedia::fake();
	$this->teardown   = fn (): Teardown => app( Teardown::class );
	$this->repository = fn () => tap( app( 'migration.repository' ) )->setSource( null );

	$this->packageMigrations = fn (): array => array_values( array_filter(
		( $this->repository )()->getRan(),
		fn ( string $name ): bool => in_array( preg_replace( '/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $name ), Teardown::migrationNames(), true ),
	) );
} );

it( 'knows the package\'s migrations', function (): void {
	expect( Teardown::migrationNames() )->toHaveCount( count( Tables::all() ) )
		->and( ( $this->packageMigrations )() )->toHaveCount( count( Tables::all() ) );
} );

it( 'drops every package table, children first, and forgets its migrations', function (): void {
	SocialPost::factory()->create()->addTarget( SocialAccount::factory()->create(), 'Hello' );

	$dropped = [];

	DB::listen( function ( QueryExecuted $query ) use ( &$dropped ): void {
		if ( 1 === preg_match( '/^drop table\s+(?:if exists\s+)?[`"]?(\w+)[`"]?/i', $query->sql, $matches ) ) {
			$dropped[] = $matches[1];
		}
	} );

	$report = ( $this->teardown )()->run();

	expect( $dropped )->toBe( Tables::all() )
		->and( $report->droppedTables )->toBe( Tables::all() )
		->and( $report->forgottenMigrations )->toHaveCount( count( Tables::all() ) )
		->and( ( $this->packageMigrations )() )->toBe( [] );

	foreach ( Tables::all() as $table ) {
		expect( Schema::hasTable( $table ) )->toBeFalse();
	}
} );

it( 'lets a fresh migrate recreate everything', function (): void {
	( $this->teardown )()->run();

	$this->artisan( 'migrate' )->assertSuccessful();

	foreach ( Tables::all() as $table ) {
		expect( Schema::hasTable( $table ) )->toBeTrue();
	}

	expect( ( $this->packageMigrations )() )->toHaveCount( count( Tables::all() ) );

	SocialPost::factory()->create()->addTarget( SocialAccount::factory()->create(), 'Hello again' );

	expect( SocialPost::query()->count() )->toBe( 1 );
} );

it( 'does nothing more when run again', function (): void {
	( $this->teardown )()->run();

	$report = ( $this->teardown )()->run();

	expect( $report->revocation )->toBeNull()
		->and( $report->droppedTables )->toBe( [] )
		->and( $report->forgottenMigrations )->toBe( [] );
} );

it( 'forgets published copies of the migrations and leaves the host\'s own', function (): void {
	$repository = ( $this->repository )();
	$repository->log( '2027_03_01_120000_create_social_media_posts_table', 9 );
	$repository->log( '2027_03_01_120000_create_users_table', 9 );
	$repository->log( '2027_03_01_120000_create_social_media_posts_table_backup', 9 );

	$report = ( $this->teardown )()->run();

	expect( $report->forgottenMigrations )->toContain( '2027_03_01_120000_create_social_media_posts_table' )
		->and( $repository->getRan() )->toContain( '2027_03_01_120000_create_users_table' )
		->and( $repository->getRan() )->toContain( '2027_03_01_120000_create_social_media_posts_table_backup' )
		->and( $repository->getRan() )->not->toContain( '2027_03_01_120000_create_social_media_posts_table' );
} );

it( 'lists published copies of the migrations for the host to delete', function (): void {
	$directory = sys_get_temp_dir() . '/sm-teardown-' . uniqid();
	mkdir( $directory );

	try {
		foreach ( [ '2027_03_01_120000_create_social_media_posts_table.php', '2027_03_01_120000_create_users_table.php', 'create_social_media_posts_table.txt' ] as $file ) {
			touch( $directory . '/' . $file );
		}

		expect( ( $this->teardown )()->publishedMigrations( $directory ) )
			->toBe( [ $directory . '/2027_03_01_120000_create_social_media_posts_table.php' ] );
	} finally {
		array_map( 'unlink', glob( $directory . '/*' ) );
		rmdir( $directory );
	}
} );

it( 'finds no published migrations when the host published none', function (): void {
	expect( ( $this->teardown )()->run()->publishedMigrations )->toBe( [] );
} );

it( 'revokes credentials before dropping the tables', function (): void {
	$account = SocialAccount::factory()->create();

	$report = ( $this->teardown )()->run();

	expect( $report->revocation?->revoked )->toBe( [ $account->getKey() ] );

	$this->fake->assertRevoked( $account, 1 );
} );

it( 'drops the tables without revoking when asked to', function (): void {
	SocialAccount::factory()->create();

	$report = ( $this->teardown )()->run( revoke: false );

	expect( $report->revocation )->toBeNull()
		->and( $report->droppedTables )->toBe( Tables::all() );

	$this->fake->assertNothingRevoked();
} );

it( 'skips revocation while the publishing gate is closed, and still drops the tables', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );
	SocialAccount::factory()->count( 2 )->create();

	$report = ( $this->teardown )()->run();

	expect( $report->revocation?->gateClosed() )->toBeTrue()
		->and( $report->revocation?->gateClosedReason )->toBe( 'This is a staging copy.' )
		->and( $report->droppedTables )->toBe( Tables::all() );

	$this->fake->assertNothingRevoked();
} );

it( 'hard-codes no table names', function (): void {
	$source = file_get_contents( dirname( __DIR__, 3 ) . '/src/Database/Teardown.php' );

	expect( $source )->not->toContain( 'social_media_' );
} );
