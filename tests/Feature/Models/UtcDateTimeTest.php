<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

uses( RefreshDatabase::class );

/**
 * Switches both the configured and the PHP default timezone, as booting with it would.
 */
function useTimezone( string $timezone ): void
{
	config()->set( 'app.timezone', $timezone );
	date_default_timezone_set( $timezone );
}

beforeEach( function (): void {
	$this->originalTimezone = date_default_timezone_get();
} );

afterEach( function (): void {
	Carbon::setTestNow();
	useTimezone( $this->originalTimezone );
} );

it( 'stores every time column in UTC, whatever app.timezone is', function (): void {
	useTimezone( 'America/New_York' );
	Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 12:00:00', 'UTC' ) );

	$post = SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-06-02 09:00:00', 'America/New_York' ) )->create();
	$raw  = DB::table( Tables::POSTS )->where( 'id', $post->getKey() )->first();

	expect( $raw->scheduled_at )->toBe( '2026-06-02 13:00:00' )
		->and( $raw->created_at )->toBe( '2026-06-01 12:00:00' )
		->and( $raw->updated_at )->toBe( '2026-06-01 12:00:00' );
} );

it( 'reads the same instants back after app.timezone changes', function (): void {
	useTimezone( 'America/New_York' );
	Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 12:00:00', 'UTC' ) );

	$post = SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-06-02 13:00:00', 'UTC' ) )->create();

	useTimezone( 'Asia/Tokyo' );

	$fresh = SocialPost::query()->find( $post->getKey() );

	expect( $fresh->scheduled_at )->toBeInstanceOf( CarbonImmutable::class )
		->and( $fresh->scheduled_at->getTimezone()->getName() )->toBe( 'UTC' )
		->and( $fresh->scheduled_at->toIso8601String() )->toBe( '2026-06-02T13:00:00+00:00' )
		->and( $fresh->created_at->toIso8601String() )->toBe( '2026-06-01T12:00:00+00:00' );

	Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 15:30:00', 'UTC' ) );
	$fresh->touch();

	$raw = DB::table( Tables::POSTS )->where( 'id', $post->getKey() )->first();

	expect( $raw->scheduled_at )->toBe( '2026-06-02 13:00:00' )
		->and( $raw->updated_at )->toBe( '2026-06-01 15:30:00' );
} );

it( 'stamps query-builder updates in UTC', function (): void {
	useTimezone( 'Australia/Sydney' );
	Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 12:00:00', 'UTC' ) );

	$post = SocialPost::factory()->create();

	Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 12:05:00', 'UTC' ) );
	SocialPost::query()->whereKey( $post->getKey() )->update( [ 'source_id' => '7' ] );

	expect( DB::table( Tables::POSTS )->where( 'id', $post->getKey() )->value( 'updated_at' ) )->toBe( '2026-06-01 12:05:00' );
} );

it( 'returns the UTC value, not the object it was given', function (): void {
	$post = SocialPost::factory()->make();

	$post->scheduled_at = CarbonImmutable::parse( '2026-06-02 09:00:00', 'Europe/Paris' );

	expect( $post->scheduled_at->getTimezone()->getName() )->toBe( 'UTC' )
		->and( $post->scheduled_at->format( 'Y-m-d H:i:s' ) )->toBe( '2026-06-02 07:00:00' );
} );

it( 'reads a string without an offset as UTC', function (): void {
	useTimezone( 'America/New_York' );

	$post = SocialPost::factory()->make();

	$post->scheduled_at = '2026-06-02 09:00:00';

	expect( $post->getAttributes()['scheduled_at'] )->toBe( '2026-06-02 09:00:00' );

	$post->scheduled_at = '2026-06-02T09:00:00+02:00';

	expect( $post->getAttributes()['scheduled_at'] )->toBe( '2026-06-02 07:00:00' );

	$post->scheduled_at = 1780390800;

	expect( $post->scheduled_at->toIso8601String() )->toBe( '2026-06-02T09:00:00+00:00' );
} );

it( 'stores null as null', function (): void {
	$post = SocialPost::factory()->create( [ 'scheduled_at' => null ] );

	expect( $post->fresh()->scheduled_at )->toBeNull();
} );

it( 'refuses a value that isn\'t a date', function (): void {
	SocialPost::factory()->make()->scheduled_at = [ 'tomorrow' ];
} )->throws( InvalidArgumentException::class );

it( 'serializes times as UTC ISO strings', function (): void {
	$post = SocialPost::factory()->make( [ 'scheduled_at' => CarbonImmutable::parse( '2026-06-02 13:00:00', 'UTC' ) ] );

	expect( $post->toArray()['scheduled_at'] )->toBe( '2026-06-02T13:00:00.000000Z' );
} );

it( 'reads stored values in other formats, such as with fractional seconds', function (): void {
	$post = SocialPost::factory()->create();

	DB::table( Tables::POSTS )->where( 'id', $post->getKey() )->update( [ 'scheduled_at' => '2026-06-02 13:00:00.250' ] );

	expect( $post->fresh()->scheduled_at->format( 'Y-m-d H:i:s.v e' ) )->toBe( '2026-06-02 13:00:00.250 UTC' );
} )->skip( fn (): bool => 'sqlite' !== DB::connection()->getDriverName(), 'Only SQLite keeps a value the column type would truncate.' );

it( 'saves when the host makes Date return immutable instances', function (): void {
	Date::use( CarbonImmutable::class );

	try {
		Carbon::setTestNow( CarbonImmutable::parse( '2026-06-01 12:00:00', 'UTC' ) );

		$post = SocialPost::factory()->create();

		expect( $post->fresh()->created_at->toIso8601String() )->toBe( '2026-06-01T12:00:00+00:00' );
	} finally {
		Date::useDefault();
	}
} );
