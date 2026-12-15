<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Metrics\Period;
use Carbon\CarbonImmutable;

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'covers the UTC days of its two ends, both included', function (): void {
	$period = Period::between( '2026-12-01', CarbonImmutable::parse( '2026-12-07 18:30:00', 'UTC' ) );

	expect( $period->start->toDateTimeString() )->toBe( '2026-12-01 00:00:00' )
		->and( $period->end->toDateTimeString() )->toBe( '2026-12-07 00:00:00' )
		->and( $period->startsAt()->toDateTimeString() )->toBe( '2026-12-01 00:00:00' )
		->and( $period->endsBefore()->toDateTimeString() )->toBe( '2026-12-08 00:00:00' )
		->and( $period->days() )->toBe( 7 )
		->and( $period->start->timezoneName )->toBe( 'UTC' );
} );

it( 'converts its ends to UTC days first', function (): void {
	$period = Period::between(
		CarbonImmutable::parse( '2026-11-30 21:00:00', 'America/New_York' ),
		CarbonImmutable::parse( '2026-12-02 01:00:00', 'Asia/Tokyo' ),
	);

	expect( $period->start->toDateString() )->toBe( '2026-12-01' )
		->and( $period->end->toDateString() )->toBe( '2026-12-01' )
		->and( $period->days() )->toBe( 1 );
} );

it( 'refuses a period that ends before it starts', function (): void {
	Period::between( '2026-12-02', '2026-12-01' );
} )->throws( InvalidArgumentException::class, 'ends (2026-12-01) before it starts (2026-12-02)' );

it( 'refuses a value that isn\'t a date', function (): void {
	Period::between( 'not a date', '2026-12-01' );
} )->throws( InvalidArgumentException::class );

it( 'builds the last few days, ending today in UTC', function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 23:30:00', 'America/Los_Angeles' ) );

	$period = Period::lastDays( 30 );

	expect( $period->start->toDateString() )->toBe( '2026-11-17' )
		->and( $period->end->toDateString() )->toBe( '2026-12-16' )
		->and( $period->days() )->toBe( 30 );
} );

it( 'builds a single-day period, ending on a given day', function (): void {
	$period = Period::lastDays( 1, CarbonImmutable::parse( '2026-03-08 12:00:00', 'UTC' ) );

	expect( $period->start->toDateString() )->toBe( '2026-03-08' )
		->and( $period->end->toDateString() )->toBe( '2026-03-08' );
} );

it( 'refuses fewer than 1 day', function (): void {
	Period::lastDays( 0 );
} )->throws( InvalidArgumentException::class, 'at least 1 day; 0 given' );
