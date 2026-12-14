<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

beforeEach( function (): void {
	$this->first = CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' );
} );

it( 'never covers a retry with none()', function ( int $offset ): void {
	expect( IdempotencyGuarantee::none()->covers( $this->first, $this->first->addSeconds( $offset ) ) )->toBeFalse();
} )->with( [ 'before (clock skew)' => -10, 'at once' => 0, 'later' => 60 ] );

it( 'always covers a retry with permanent()', function ( int $offset ): void {
	expect( IdempotencyGuarantee::permanent()->covers( $this->first, $this->first->addSeconds( $offset ) ) )->toBeTrue();
} )->with( [ 'before (clock skew)' => -10, 'at once' => 0, 'a year later' => 31536000 ] );

it( 'covers a retry inside a half-open window with forSeconds()', function ( int $offset, bool $covered ): void {
	expect( IdempotencyGuarantee::forSeconds( 3600 )->covers( $this->first, $this->first->addSeconds( $offset ) ) )->toBe( $covered );
} )->with( [
	'at once'           => [ 0, true ],
	'one second before' => [ 3599, true ],
	'at the boundary'   => [ 3600, false ],
	'after'             => [ 3601, false ],
	'clock skew'        => [ -5, true ],
] );

it( 'treats a zero window like none()', function (): void {
	expect( IdempotencyGuarantee::forSeconds( 0 )->covers( $this->first, $this->first->subSecond() ) )->toBeFalse();
} );

it( 'rejects a negative window', function (): void {
	IdempotencyGuarantee::forSeconds( -1 );
} )->throws( InvalidArgumentException::class );

it( 'exposes the window length', function (): void {
	expect( IdempotencyGuarantee::none()->seconds )->toBe( 0 )
		->and( IdempotencyGuarantee::forSeconds( 3600 )->seconds )->toBe( 3600 )
		->and( IdempotencyGuarantee::permanent()->seconds )->toBeNull();
} );

it( 'does not mutate a mutable first-attempt time', function (): void {
	$first = Carbon::parse( '2026-12-14 12:00:00', 'UTC' );

	IdempotencyGuarantee::forSeconds( 3600 )->covers( $first, $first->copy()->addMinute() );

	expect( $first->toDateTimeString() )->toBe( '2026-12-14 12:00:00' );
} );

it( 'compares instants across timezones', function (): void {
	$first = CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' );
	$now   = CarbonImmutable::parse( '2026-12-14 06:30:00', 'America/Chicago' );

	expect( IdempotencyGuarantee::forSeconds( 3600 )->covers( $first, $now ) )->toBeTrue()
		->and( IdempotencyGuarantee::forSeconds( 1800 )->covers( $first, $now ) )->toBeFalse();
} );

it( 'covers a retry under a very large window without overflowing', function (): void {
	expect( IdempotencyGuarantee::forSeconds( PHP_INT_MAX )->covers( $this->first, $this->first->addYears( 100 ) ) )->toBeTrue();
} );

it( 'compares elapsed time with microsecond precision', function (): void {
	$first = CarbonImmutable::parse( '2026-12-14T00:00:00.900000Z' );

	expect( IdempotencyGuarantee::forSeconds( 1 )->covers( $first, CarbonImmutable::parse( '2026-12-14T00:00:01.100000Z' ) ) )->toBeTrue()
		->and( IdempotencyGuarantee::forSeconds( 1 )->covers( $first, CarbonImmutable::parse( '2026-12-14T00:00:01.900000Z' ) ) )->toBeFalse();
} );
