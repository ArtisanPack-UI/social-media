<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyRecordKey;

/*
 * Vectors computed independently of the PHP code (Python's arbitrary-precision
 * ints), from the 0001 derivation: microseconds = unix_ts_ms × 1000 +
 * (rand_a mod 1000), clock id = rand_b & 0x3FF.
 */
it( 'derives the record key from a UUIDv7', function ( string $uuid, string $tid ): void {
	expect( BlueskyRecordKey::fromIdempotencyKey( $uuid ) )->toBe( $tid )
		->and( BlueskyRecordKey::isValid( $tid ) )->toBeTrue();
} )->with( [
	'typical'                   => [ '019b2353-4c80-7abc-8def-0123456789ab', '3ma2byq7prghf' ],
	'epoch zero'                => [ '00000000-0000-7000-8000-000000000000', '2222222222222' ],
	'rand_a and rand_b all set' => [ '019b2353-4c80-7fff-bfff-ffffffffffff', '3ma2byq7p4zzz' ],
	'rand_a mod 1000 = 999'     => [ '0193e0b5-7a00-73e7-9c41-5a2b3c4d5e6f', '3ldor4id6zbnj' ],
	'upper case, no dashes'     => [ '019B23534C807ABC8DEF0123456789AB', '3ma2byq7prghf' ],
] );

it( 'gives the same key every time and keeps keys in time order', function (): void {
	$earlier = BlueskyRecordKey::fromIdempotencyKey( '019b2353-4c80-7abc-8def-0123456789ab' );
	$later   = BlueskyRecordKey::fromIdempotencyKey( '019b2353-4c81-7000-8000-000000000000' );

	expect( BlueskyRecordKey::fromIdempotencyKey( '019b2353-4c80-7abc-8def-0123456789ab' ) )->toBe( $earlier )
		->and( strcmp( $earlier, $later ) )->toBeLessThan( 0 );
} );

it( 'refuses keys that are not UUIDv7', function ( string $key ): void {
	BlueskyRecordKey::fromIdempotencyKey( $key );
} )->throws( InvalidArgumentException::class )->with( [
	'UUIDv4'      => [ '9b2c1f0e-8a3d-4c5b-9e6f-0a1b2c3d4e5f' ],
	'bad variant' => [ '019b2353-4c80-7abc-cdef-0123456789ab' ],
	'too short'   => [ '019b2353-4c80-7abc-8def' ],
	'not hex'     => [ '019b2353-4c80-7abc-8def-0123456789zz' ],
	'key-1'       => [ 'key-1' ],
] );

it( 'encodes the timestamp in the top bits and the clock id in the low 10', function (): void {
	expect( BlueskyRecordKey::encode( 0, 1 ) )->toBe( '2222222222223' )
		->and( BlueskyRecordKey::encode( 1, 0 ) )->toBe( '2222222222322' )
		->and( BlueskyRecordKey::encode( 2 ** 53 - 1, 1023 ) )->toBe( 'bzzzzzzzzzzzz' );
} );

it( 'refuses an out-of-range timestamp or clock id', function ( int $microseconds, int $clockId ): void {
	BlueskyRecordKey::encode( $microseconds, $clockId );
} )->throws( InvalidArgumentException::class )->with( [
	'negative time'   => [ -1, 0 ],
	'time too large'  => [ 2 ** 53, 0 ],
	'clock too large' => [ 0, 1024 ],
] );
