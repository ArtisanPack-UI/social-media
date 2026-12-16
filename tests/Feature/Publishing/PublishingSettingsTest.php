<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Publishing\PublishingSettings;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;

it( 'ships the defaults from the state machine design', function (): void {
	$settings = app( PublishingSettings::class );

	expect( $settings->graceMinutes() )->toBe( 60 )
		->and( $settings->staleMinutes() )->toBe( 15 )
		->and( $settings->maxAttempts() )->toBe( 3 )
		->and( $settings->backoffSeconds() )->toBe( [ 60, 300 ] )
		->and( $settings->maxRateLimitWaitMinutes() )->toBe( 360 );
} );

it( 'reads changed settings', function (): void {
	config()->set( 'social-media.publishing', [
		'grace_minutes'               => '30',
		'stale_minutes'               => 5,
		'max_attempts'                => 5,
		'backoff_seconds'             => [ 10, '20', 40 ],
		'max_rate_limit_wait_minutes' => 0,
	] );

	$settings = app( PublishingSettings::class );

	expect( $settings->graceMinutes() )->toBe( 30 )
		->and( $settings->staleMinutes() )->toBe( 5 )
		->and( $settings->maxAttempts() )->toBe( 5 )
		->and( $settings->backoffSeconds() )->toBe( [ 10, 20, 40 ] )
		->and( $settings->maxRateLimitWaitMinutes() )->toBe( 0 );
} );

it( 'falls back to the defaults for invalid settings', function (): void {
	config()->set( 'social-media.publishing', [
		'grace_minutes'               => -1,
		'stale_minutes'               => 'soon',
		'max_attempts'                => 0,
		'backoff_seconds'             => [ 'x', -5 ],
		'max_rate_limit_wait_minutes' => null,
	] );

	$settings = app( PublishingSettings::class );

	expect( $settings->graceMinutes() )->toBe( 60 )
		->and( $settings->staleMinutes() )->toBe( 15 )
		->and( $settings->maxAttempts() )->toBe( 1 )
		->and( $settings->backoffSeconds() )->toBe( [ 60, 300 ] )
		->and( $settings->maxRateLimitWaitMinutes() )->toBe( 360 );
} );

it( 'accepts a single backoff delay', function (): void {
	config()->set( 'social-media.publishing.backoff_seconds', 90 );

	expect( app( PublishingSettings::class )->backoffSeconds() )->toBe( [ 90 ] );
} );

it( 'resolves one publisher through the facade', function (): void {
	expect( SocialMedia::publisher() )->toBeInstanceOf( SocialPublisher::class )
		->and( SocialMedia::publisher() )->toBe( app( SocialPublisher::class ) )
		->and( SocialMedia::publisher()->settings() )->toBe( app( PublishingSettings::class ) );
} );

it( 'keeps stale_minutes at 2 or more, so a send always times out before the reaper takes it back', function ( int $configured, int $expected ): void {
	config( [ 'social-media.publishing.stale_minutes' => $configured ] );

	expect( app( PublishingSettings::class )->staleMinutes() )->toBe( $expected )
		->and( ( new PublishToTarget( new SocialPostTarget() ) )->timeout )
		->toBe( app( PublishingSettings::class )->sendTimeoutSeconds() )
		->toBeLessThan( $expected * 60 );
} )->with( [
	'zero' => [ 0, 2 ],
	'one'  => [ 1, 2 ],
	'two'  => [ 2, 2 ],
	'five' => [ 5, 5 ],
] );

it( 'reads a grace window of 0 as 1 minute', function (): void {
	config( [ 'social-media.publishing.grace_minutes' => 0 ] );

	expect( app( PublishingSettings::class )->graceMinutes() )->toBe( 1 );
} );
