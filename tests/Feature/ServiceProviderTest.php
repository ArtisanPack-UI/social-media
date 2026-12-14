<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia as SocialMediaFacade;
use ArtisanPackUI\SocialMedia\SocialMedia;
use ArtisanPackUI\SocialMedia\SocialMediaServiceProvider;
use Illuminate\Support\ServiceProvider;

it( 'merges the package configuration', function (): void {
	expect( config( 'social-media.queue' ) )->toBe( [
		'connection' => null,
		'name'       => null,
	] );
} );

it( 'reads the queue settings from the environment', function (): void {
	putenv( 'SOCIAL_QUEUE_CONNECTION=redis' );
	putenv( 'SOCIAL_QUEUE=social' );

	try {
		$config = require dirname( __DIR__, 2 ) . '/config/social-media.php';

		expect( $config['queue'] )->toBe( [
			'connection' => 'redis',
			'name'       => 'social',
		] );
	} finally {
		putenv( 'SOCIAL_QUEUE_CONNECTION' );
		putenv( 'SOCIAL_QUEUE' );
	}
} );

it( 'binds the SocialMedia class as a singleton behind the facade', function (): void {
	$instance = app( 'social-media' );

	expect( $instance )->toBeInstanceOf( SocialMedia::class )
		->and( app( SocialMedia::class ) )->toBe( $instance )
		->and( SocialMediaFacade::getFacadeRoot() )->toBe( $instance );
} );

it( 'registers the package migrations directory', function (): void {
	expect( app( 'migrator' )->paths() )->toContain( dirname( __DIR__, 2 ) . '/database/migrations' );
} );

it( 'publishes the config file under the social-media-config tag', function (): void {
	$published = ServiceProvider::pathsToPublish( SocialMediaServiceProvider::class, 'social-media-config' );

	expect( array_values( $published ) )->toBe( [ config_path( 'social-media.php' ) ] );
} );

it( 'publishes the migrations under the social-media-migrations tag', function (): void {
	$published = ServiceProvider::pathsToPublish( SocialMediaServiceProvider::class, 'social-media-migrations' );

	expect( array_values( $published ) )->toBe( [ database_path( 'migrations' ) ] );
} );
