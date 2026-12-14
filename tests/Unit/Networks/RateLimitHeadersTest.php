<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use Carbon\CarbonImmutable;

beforeEach( function (): void {
	$this->now = CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' );
} );

it( 'reads Retry-After as delta seconds', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'Retry-After' => '120' ], $this->now ) )->toBe( 120 );
} );

it( 'reads Retry-After as an HTTP date', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'Retry-After' => 'Mon, 14 Dec 2026 12:01:30 GMT' ], $this->now ) )->toBe( 90 );
} );

it( 'reads the Mastodon ISO X-RateLimit-Reset', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => '2026-12-14T12:05:00.000Z' ], $this->now ) )->toBe( 300 );
} );

it( 'reads the Bluesky epoch ratelimit-reset', function (): void {
	$reset = (string) ( $this->now->getTimestamp() + 45 );

	expect( RateLimitHeaders::retryAfter( [ 'ratelimit-reset' => $reset ], $this->now ) )->toBe( 45 );
} );

it( 'reads a small reset value as delta seconds', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'ratelimit-reset' => '30' ], $this->now ) )->toBe( 30 )
		->and( RateLimitHeaders::retryAfter( [ 'x-ratelimit-reset' => '15' ], $this->now ) )->toBe( 15 );
} );

it( 'prefers Retry-After over the reset headers', function (): void {
	$headers = [
		'ratelimit-reset'   => (string) ( $this->now->getTimestamp() + 500 ),
		'X-RateLimit-Reset' => '2026-12-14T12:10:00Z',
		'Retry-After'       => '5',
	];

	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBe( 5 );
} );

it( 'prefers X-RateLimit-Reset over ratelimit-reset', function (): void {
	$headers = [
		'ratelimit-reset'   => (string) ( $this->now->getTimestamp() + 500 ),
		'X-RateLimit-Reset' => '2026-12-14T12:01:00Z',
	];

	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBe( 60 );
} );

it( 'falls through an unusable header to the next one', function (): void {
	$headers = [
		'Retry-After'     => 'soon',
		'ratelimit-reset' => '20',
	];

	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBe( 20 );
} );

it( 'matches header names case-insensitively and takes the first of several values', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'RETRY-AFTER' => [ '7', '99' ] ], $this->now ) )->toBe( 7 );
} );

it( 'never returns a negative wait', function ( array $headers ): void {
	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBe( 0 );
} )->with( [
	'past ISO reset'   => [ [ 'X-RateLimit-Reset' => '2026-12-14T11:00:00Z' ] ],
	'past epoch reset' => [ [ 'ratelimit-reset' => '1700000000' ] ],
	'negative delta'   => [ [ 'Retry-After' => '-3' ] ],
] );

it( 'rounds fractional seconds up', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'Retry-After' => '1.2' ], $this->now ) )->toBe( 2 );
} );

it( 'returns null when no header is usable', function ( array $headers ): void {
	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBeNull();
} )->with( [
	'no headers'        => [ [] ],
	'unrelated headers' => [ [ 'Content-Type' => 'application/json' ] ],
	'empty value'       => [ [ 'Retry-After' => '' ] ],
	'empty list'        => [ [ 'Retry-After' => [] ] ],
	'garbage'           => [ [ 'Retry-After' => 'not a date', 'ratelimit-reset' => 'nope' ] ],
	'infinite number'   => [ [ 'Retry-After' => '1e400' ] ],
	'not a number'      => [ [ 'Retry-After' => 'NAN' ] ],
] );

it( 'rejects dates that only a lenient parser would accept', function ( string $value ): void {
	expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => $value ], $this->now ) )->toBeNull()
		->and( RateLimitHeaders::retryAfter( [ 'Retry-After' => $value ], $this->now ) )->toBeNull();
} )->with( [
	'relative day'        => [ 'tomorrow' ],
	'relative offset'     => [ '+1 year' ],
	'now'                 => [ 'now' ],
	'military zone'       => [ 'a' ],
	'at-epoch'            => [ '@1800000000' ],
	'no offset'           => [ '2026-12-14T12:05:00' ],
	'space separator'     => [ '2026-12-14 12:05:00Z' ],
	'impossible date'     => [ '2026-02-30T12:00:00Z' ],
	'impossible HTTP day' => [ 'Mon, 31 Feb 2026 12:00:00 GMT' ],
	'offset minutes'      => [ '2026-12-14T12:00:00+00:99' ],
	'offset hours'        => [ '2026-12-14T12:00:00+24:00' ],
	'hour overflow'       => [ '2026-12-14T25:00:00Z' ],
] );

it( 'ignores a wrong weekday in an HTTP date', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'Retry-After' => 'Wed, 14 Dec 2026 12:01:30 GMT' ], $this->now ) )->toBe( 90 );
} );

it( 'reads ISO times with fractional seconds and offsets', function ( string $value, int $expected ): void {
	expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => $value ], $this->now ) )->toBe( $expected );
} )->with( [
	'Z'               => [ '2026-12-14T12:05:00Z', 300 ],
	'milliseconds'    => [ '2026-12-14T12:05:00.000Z', 300 ],
	'microseconds'    => [ '2026-12-14T12:05:00.123456+00:00', 301 ],
	'positive offset' => [ '2026-12-14T13:05:00+01:00', 300 ],
] );

it( 'rounds a fractional wait up instead of truncating it', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => '2026-12-14T12:00:00.500Z' ], $this->now ) )->toBe( 1 );
} );

it( 'accounts for the fraction of the current second in an epoch reset', function (): void {
	$now = CarbonImmutable::parse( '2026-12-14T12:00:00.400000Z' );

	expect( RateLimitHeaders::retryAfter( [ 'ratelimit-reset' => (string) ( $now->getTimestamp() + 10 ) ], $now ) )->toBe( 10 );
} );

it( 'falls through an invalid offset to the next header', function (): void {
	expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => '2026-12-14T12:00:00+00:99', 'ratelimit-reset' => '20' ], $this->now ) )->toBe( 20 );
} );

it( 'does not depend on the default timezone', function (): void {
	$default = date_default_timezone_get();
	date_default_timezone_set( 'America/Chicago' );

	try {
		expect( RateLimitHeaders::retryAfter( [ 'Retry-After' => 'Mon, 14 Dec 2026 12:01:30 GMT' ], $this->now ) )->toBe( 90 )
			->and( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => '2026-12-14T12:05:00Z' ], $this->now ) )->toBe( 300 );
	} finally {
		date_default_timezone_set( $default );
	}
} );

it( 'caps the wait at one day', function ( array $headers ): void {
	expect( RateLimitHeaders::retryAfter( $headers, $this->now ) )->toBe( RateLimitHeaders::MAX_RETRY_AFTER );
} )->with( [
	'huge delta'       => [ [ 'Retry-After' => '9999999999999' ] ],
	'huge float'       => [ [ 'Retry-After' => '1e30' ] ],
	'far ISO reset'    => [ [ 'X-RateLimit-Reset' => '2099-01-01T00:00:00Z' ] ],
	'far epoch reset'  => [ [ 'ratelimit-reset' => '99999999999999999999' ] ],
	'far HTTP date'    => [ [ 'Retry-After' => 'Thu, 01 Jan 2099 00:00:00 GMT' ] ],
] );

it( 'defaults to the current time', function (): void {
	CarbonImmutable::setTestNow( $this->now );

	try {
		expect( RateLimitHeaders::retryAfter( [ 'X-RateLimit-Reset' => '2026-12-14T12:00:10Z' ] ) )->toBe( 10 );
	} finally {
		CarbonImmutable::setTestNow();
	}
} );
