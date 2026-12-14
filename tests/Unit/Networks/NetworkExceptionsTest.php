<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use Carbon\CarbonImmutable;

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'follows the could-this-have-posted hierarchy', function (): void {
	expect( is_subclass_of( RejectedException::class, NetworkException::class ) )->toBeTrue()
		->and( is_subclass_of( AmbiguousException::class, NetworkException::class ) )->toBeTrue()
		->and( is_subclass_of( RateLimitedException::class, RejectedException::class ) )->toBeTrue()
		->and( is_subclass_of( AuthenticationException::class, RejectedException::class ) )->toBeTrue()
		->and( is_subclass_of( AmbiguousException::class, RejectedException::class ) )->toBeFalse()
		->and( ( new ReflectionClass( NetworkException::class ) )->isAbstract() )->toBeTrue();
} );

it( 'carries the network, operation, status, context and previous exception', function (): void {
	$previous  = new RuntimeException( 'timeout' );
	$exception = new AmbiguousException(
		message: 'The request timed out after it was sent.',
		network: 'mastodon',
		operation: 'publish',
		httpStatus: 504,
		context: [ 'segment' => 3 ],
		previous: $previous,
	);

	expect( $exception->getMessage() )->toBe( 'The request timed out after it was sent.' )
		->and( $exception->network )->toBe( 'mastodon' )
		->and( $exception->operation )->toBe( 'publish' )
		->and( $exception->httpStatus )->toBe( 504 )
		->and( $exception->context )->toBe( [ 'segment' => 3 ] )
		->and( $exception->getPrevious() )->toBe( $previous );
} );

it( 'defaults a rejection to not retryable', function (): void {
	expect( ( new RejectedException( 'Too long.', 'bluesky', 'publish', httpStatus: 400 ) )->retryable )->toBeFalse()
		->and( ( new RejectedException( 'DNS failure.', 'bluesky', 'publish', retryable: true ) )->retryable )->toBeTrue();
} );

it( 'makes an authentication failure never retryable', function (): void {
	$exception = new AuthenticationException( 'Token revoked.', 'tumblr', 'verifyAuth' );

	expect( $exception->retryable )->toBeFalse()
		->and( $exception->httpStatus )->toBe( 401 );
} );

it( 'makes a rate limit always retryable', function (): void {
	expect( ( new RateLimitedException( 'Slow down.', 'bluesky', 'publish', retryAfter: 10 ) )->retryable )->toBeTrue();
} );

it( 'derives retryAt from retryAfter', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	$exception = new RateLimitedException( 'Slow down.', 'bluesky', 'publish', retryAfter: 90 );

	expect( $exception->retryAfter )->toBe( 90 )
		->and( $exception->retryAt->toIso8601String() )->toBe( '2026-12-14T12:01:30+00:00' )
		->and( $exception->httpStatus )->toBe( 429 );
} );

it( 'derives retryAfter from retryAt', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	$retryAt   = CarbonImmutable::parse( '2026-12-15 00:00:00', 'UTC' );
	$exception = new RateLimitedException( 'Daily post limit reached.', 'tumblr', 'publish', retryAt: $retryAt );

	expect( $exception->retryAfter )->toBe( 43200 )
		->and( $exception->retryAt )->toBe( $retryAt );
} );

it( 'keeps both values when the network reports both', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	$retryAt   = CarbonImmutable::parse( '2026-12-14 18:00:00', 'UTC' );
	$exception = new RateLimitedException( 'Slow down.', 'tumblr', 'publish', retryAfter: 5, retryAt: $retryAt );

	expect( $exception->retryAfter )->toBe( 5 )
		->and( $exception->retryAt )->toBe( $retryAt );
} );

it( 'falls back to the default wait when the network reports neither', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	$exception = new RateLimitedException( 'Slow down.', 'mastodon', 'publish' );

	expect( $exception->retryAfter )->toBe( RateLimitedException::DEFAULT_RETRY_AFTER )
		->and( $exception->retryAt->toIso8601String() )->toBe( '2026-12-14T12:01:00+00:00' );
} );

it( 'never reports a negative wait', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	expect( ( new RateLimitedException( 'Slow down.', 'tumblr', 'publish', retryAt: CarbonImmutable::parse( '2026-12-14 11:00:00', 'UTC' ) ) )->retryAfter )->toBe( 0 )
		->and( ( new RateLimitedException( 'Slow down.', 'tumblr', 'publish', retryAfter: -5 ) )->retryAfter )->toBe( 0 );
} );

it( 'caps the wait and keeps retryAt in the future for huge values', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00 UTC' );

	$fromSeconds = new RateLimitedException( 'Slow down.', 'bluesky', 'publish', retryAfter: PHP_INT_MAX );
	$fromTime    = new RateLimitedException( 'Slow down.', 'tumblr', 'publish', retryAt: CarbonImmutable::parse( '2099-01-01 00:00:00', 'UTC' ) );

	expect( $fromSeconds->retryAfter )->toBe( RateLimitHeaders::MAX_RETRY_AFTER )
		->and( $fromSeconds->retryAt->toIso8601String() )->toBe( '2026-12-15T12:00:00+00:00' )
		->and( $fromTime->retryAfter )->toBe( RateLimitHeaders::MAX_RETRY_AFTER )
		->and( $fromTime->retryAt->toIso8601String() )->toBe( '2026-12-15T12:00:00+00:00' );
} );

it( 'rounds a fractional remaining interval up', function (): void {
	CarbonImmutable::setTestNow( '2026-12-14 12:00:00.100000 UTC' );

	$exception = new RateLimitedException( 'Slow down.', 'tumblr', 'publish', retryAt: CarbonImmutable::parse( '2026-12-14T12:00:00.900000Z' ) );

	expect( $exception->retryAfter )->toBe( 1 );
} );
