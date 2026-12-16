<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Casts\UtcDate;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

describe( 'account snapshots', function (): void {
	it( 'stores one snapshot per account per UTC day, replacing it on a later sync', function (): void {
		$account = SocialAccount::factory()->create();

		SocialAccountMetric::record( $account, new AccountMetrics( followers: 10, following: 5, posts: 3 ), CarbonImmutable::parse( '2026-12-15 01:00:00', 'UTC' ) );
		$snapshot = SocialAccountMetric::record( $account, new AccountMetrics( followers: 12, following: 5, posts: 4 ), CarbonImmutable::parse( '2026-12-15 23:00:00', 'UTC' ) );

		expect( SocialAccountMetric::query()->count() )->toBe( 1 )
			->and( $snapshot )
			->followers->toBe( 12 )
			->posts->toBe( 4 )
			->and( $snapshot->date->toDateString() )->toBe( '2026-12-15' )
			->and( $snapshot->captured_at->toDateTimeString() )->toBe( '2026-12-15 23:00:00' );
	} );

	it( 'keeps the day\'s earlier count when a later sync doesn\'t report it', function (): void {
		$account = SocialAccount::factory()->create();

		SocialAccountMetric::record( $account, new AccountMetrics( followers: 50, following: 2, posts: 8 ), CarbonImmutable::parse( '2026-12-15 01:00:00', 'UTC' ) );
		$snapshot = SocialAccountMetric::record( $account, new AccountMetrics( followers: null, following: 3, posts: 9 ), CarbonImmutable::parse( '2026-12-15 02:00:00', 'UTC' ) );

		expect( SocialAccountMetric::query()->count() )->toBe( 1 )
			->and( $snapshot )
			->followers->toBe( 50 )
			->following->toBe( 3 )
			->posts->toBe( 9 )
			->and( $snapshot->captured_at->toDateTimeString() )->toBe( '2026-12-15 02:00:00' );
	} );

	it( 'uses the UTC day, whatever the time zone of the capture time', function (): void {
		config( [ 'app.timezone' => 'America/New_York' ] );
		$account = SocialAccount::factory()->create();

		$snapshot = SocialAccountMetric::record( $account, new AccountMetrics( followers: 1 ), CarbonImmutable::parse( '2026-12-15 21:00:00', 'America/New_York' ) );

		expect( $snapshot->date->toDateString() )->toBe( '2026-12-16' )
			->and( $snapshot->getRawOriginal( 'date' ) )->toStartWith( '2026-12-16' );
	} );

	it( 'starts a new row on the next UTC day', function (): void {
		$account = SocialAccount::factory()->create();

		SocialAccountMetric::record( $account, new AccountMetrics( followers: 10 ), CarbonImmutable::parse( '2026-12-15 23:59:59', 'UTC' ) );
		SocialAccountMetric::record( $account, new AccountMetrics( followers: 11 ), CarbonImmutable::parse( '2026-12-16 00:00:00', 'UTC' ) );

		expect( $account->metrics()->pluck( 'followers' )->all() )->toBe( [ 10, 11 ] );
	} );

	it( 'keeps counts the network doesn\'t report as null, never 0', function (): void {
		$snapshot = SocialAccountMetric::record( SocialAccount::factory()->create(), new AccountMetrics( followers: 7 ), CarbonImmutable::now( 'UTC' ) );

		expect( $snapshot )
			->followers->toBe( 7 )
			->following->toBeNull()
			->posts->toBeNull();
	} );

	it( 'treats a negative count as not reported', function (): void {
		$snapshot = SocialAccountMetric::record( SocialAccount::factory()->create(), new AccountMetrics( followers: -1, posts: 0 ), CarbonImmutable::now( 'UTC' ) );

		expect( $snapshot )->followers->toBeNull()->posts->toBe( 0 );
	} );

	it( 'is deleted with its account', function (): void {
		$snapshot = SocialAccountMetric::factory()->create();

		$snapshot->account->delete();

		expect( SocialAccountMetric::query()->count() )->toBe( 0 );
	} );
} );

describe( 'target totals', function (): void {
	it( 'stores one row per target with the latest totals', function (): void {
		$target = SocialPostTarget::factory()->published()->create();

		SocialTargetMetric::recordMany( [ $target->id => new PostMetrics( likes: 1, reposts: 0, replies: 0, quotes: 0 ) ], CarbonImmutable::now( 'UTC' )->subHour() );
		SocialTargetMetric::recordMany( [ $target->id => new PostMetrics( likes: 5, reposts: 2, replies: 1, quotes: 0 ) ], CarbonImmutable::now( 'UTC' ) );

		expect( SocialTargetMetric::query()->count() )->toBe( 1 )
			->and( $target->metric )
			->likes->toBe( 5 )
			->reposts->toBe( 2 )
			->engagement->toBe( 8 )
			->and( $target->metric->synced_at->toDateTimeString() )->toBe( '2026-12-15 12:00:00' );
	} );

	it( 'sums only the values the network reports into engagement', function (): void {
		$target = SocialPostTarget::factory()->published()->create();

		SocialTargetMetric::recordMany( [ $target->id => new PostMetrics( notes: 42 ) ], CarbonImmutable::now( 'UTC' ) );

		expect( $target->metric )
			->likes->toBeNull()
			->reposts->toBeNull()
			->replies->toBeNull()
			->quotes->toBeNull()
			->notes->toBe( 42 )
			->engagement->toBe( 42 );
	} );

	it( 'writes no row for an empty batch', function (): void {
		expect( SocialTargetMetric::recordMany( [], CarbonImmutable::now( 'UTC' ) ) )->toBe( 0 )
			->and( SocialTargetMetric::query()->count() )->toBe( 0 );
	} );

	it( 'treats a negative value as not reported', function (): void {
		expect( SocialTargetMetric::engagementOf( new PostMetrics( likes: -5, reposts: 3 ) ) )->toBe( 3 );
	} );

	it( 'builds rows whose engagement matches their values', function (): void {
		$metric = SocialTargetMetric::factory()->create( [ 'likes' => 3, 'reposts' => 2, 'replies' => null, 'quotes' => 1 ] );
		$tumblr = SocialTargetMetric::factory()->tumblr()->create( [ 'notes' => 9 ] );

		expect( $metric->engagement )->toBe( 6 )
			->and( $tumblr->engagement )->toBe( 9 )
			->and( $tumblr->likes )->toBeNull();
	} );

	it( 'is deleted with its target', function (): void {
		$metric = SocialTargetMetric::factory()->create();

		$metric->target->post->delete();

		expect( SocialTargetMetric::query()->count() )->toBe( 0 );
	} );
} );

describe( 'UtcDate cast', function (): void {
	it( 'stores the UTC day of a date-time', function ( mixed $value, string $expected ): void {
		expect( UtcDate::day( $value ) )->toBe( $expected );
	} )->with( [
		'UTC date-time'      => [ CarbonImmutable::parse( '2026-12-15 23:30:00', 'UTC' ), '2026-12-15' ],
		'western date-time'  => [ CarbonImmutable::parse( '2026-12-15 20:00:00', 'America/Los_Angeles' ), '2026-12-16' ],
		'eastern date-time'  => [ CarbonImmutable::parse( '2026-12-16 08:00:00', 'Asia/Tokyo' ), '2026-12-15' ],
		'date string'        => [ '2026-12-15', '2026-12-15' ],
	] );

	it( 'refuses a value that isn\'t a date', function (): void {
		expect( fn () => UtcDate::day( 123 ) )->toThrow( InvalidArgumentException::class );
	} );
} );
