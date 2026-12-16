<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyDriver;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonDriver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrDriver;
use Illuminate\Contracts\Container\Container;
use Tests\Fixtures\ExampleNetworkDriver;

it( 'ships with the Mastodon, Bluesky and Tumblr drivers registered', function (): void {
	expect( config( 'social-media.networks' ) )->toBe( [ Network::MASTODON => MastodonDriver::class, Network::BLUESKY => BlueskyDriver::class, Network::TUMBLR => TumblrDriver::class ] )
		->and( app( NetworkRegistry::class )->keys() )->toBe( [ Network::MASTODON, Network::BLUESKY, Network::TUMBLR ] )
		->and( app( NetworkRegistry::class )->driver( Network::MASTODON ) )->toBeInstanceOf( MastodonDriver::class )
		->and( app( NetworkRegistry::class )->driver( Network::BLUESKY ) )->toBeInstanceOf( BlueskyDriver::class )
		->and( app( NetworkRegistry::class )->driver( Network::TUMBLR ) )->toBeInstanceOf( TumblrDriver::class );
} );

it( 'is a singleton reachable through the facade', function (): void {
	expect( app( NetworkRegistry::class ) )->toBe( app( NetworkRegistry::class ) )
		->and( SocialMedia::networks() )->toBe( app( NetworkRegistry::class ) );
} );

it( 'resolves a configured driver class through the container', function (): void {
	config()->set( 'social-media.networks', [ 'example' => ExampleNetworkDriver::class ] );

	$registry = app( NetworkRegistry::class );
	$driver   = $registry->driver( 'example' );

	expect( $driver )->toBeInstanceOf( ExampleNetworkDriver::class )
		->and( $registry->driver( 'example' ) )->toBe( $driver )
		->and( $registry->has( 'example' ) )->toBeTrue()
		->and( $registry->keys() )->toBe( [ 'example' ] );
} );

it( 'reads the networks config when asked, so a swapped config is seen (Octane)', function (): void {
	$registry = app( NetworkRegistry::class );

	app()->instance( 'config', clone config() );
	config()->set( 'social-media.networks', [ 'example' => ExampleNetworkDriver::class ] );

	expect( $registry->keys() )->toBe( [ 'example' ] )
		->and( $registry->driver( 'example' ) )->toBeInstanceOf( ExampleNetworkDriver::class );
} );

it( 'throws a typed exception for an unknown key', function (): void {
	$registry = app( NetworkRegistry::class );

	expect( $registry->has( 'myspace' ) )->toBeFalse();

	try {
		$registry->driver( 'myspace' );
		$this->fail( 'Expected an UnknownNetworkException.' );
	} catch ( UnknownNetworkException $exception ) {
		expect( $exception->network )->toBe( 'myspace' )
			->and( $exception->getMessage() )->toContain( '[myspace]' );
	}
} );

it( 'registers a driver at runtime with extend()', function (): void {
	$registry = app( NetworkRegistry::class );
	$received = null;

	$returned = $registry->extend( 'example', function ( Container $container ) use ( &$received ): NetworkDriver {
		$received = $container;

		return new ExampleNetworkDriver();
	} );

	expect( $returned )->toBe( $registry )
		->and( $registry->driver( 'example' ) )->toBeInstanceOf( ExampleNetworkDriver::class )
		->and( $received )->toBe( app() )
		->and( $registry->has( 'example' ) )->toBeTrue()
		->and( $registry->keys() )->toBe( [ Network::MASTODON, Network::BLUESKY, Network::TUMBLR, 'example' ] );
} );

it( 'lets a runtime registration replace a configured or already resolved driver', function (): void {
	config()->set( 'social-media.networks', [ 'example' => ExampleNetworkDriver::class ] );

	$registry    = app( NetworkRegistry::class );
	$configured  = $registry->driver( 'example' );
	$replacement = new ExampleNetworkDriver();

	$registry->extend( 'example', fn (): NetworkDriver => $replacement );

	expect( $registry->driver( 'example' ) )->toBe( $replacement )->not->toBe( $configured )
		->and( $registry->keys() )->toBe( [ 'example' ] );
} );

it( 'lists configured keys before runtime ones', function (): void {
	config()->set( 'social-media.networks', [ 'example' => ExampleNetworkDriver::class ] );

	$registry = app( NetworkRegistry::class );
	$registry->extend( 'another', fn (): NetworkDriver => new ExampleNetworkDriver() );

	expect( $registry->keys() )->toBe( [ 'example', 'another' ] );
} );

it( 'rejects a configured class that is not a driver', function ( mixed $class, string $reported ): void {
	config()->set( 'social-media.networks', [ 'example' => $class ] );

	expect( fn () => app( NetworkRegistry::class )->driver( 'example' ) )
		->toThrow( InvalidNetworkDriverException::class, $reported );
} )->with( [
	'missing class'   => [ 'App\\Networks\\MissingDriver', 'App\\Networks\\MissingDriver' ],
	'not a driver'    => [ stdClass::class, 'stdClass' ],
	'not a string'    => [ 42, 'int' ],
] );

it( 'rejects a factory that returns something other than a driver', function (): void {
	$registry = app( NetworkRegistry::class );
	$registry->extend( 'example', fn (): stdClass => new stdClass() );

	expect( fn () => $registry->driver( 'example' ) )
		->toThrow( InvalidNetworkDriverException::class, 'stdClass' );
} );

it( 'rejects a driver registered under a key it does not report', function (): void {
	config()->set( 'social-media.networks', [ 'other' => ExampleNetworkDriver::class ] );

	expect( fn () => app( NetworkRegistry::class )->driver( 'other' ) )
		->toThrow( InvalidNetworkDriverException::class, 'The driver registered for [other] reports the key [example].' );
} );

it( 'rejects a networks config that is not a key => class map', function ( mixed $networks ): void {
	config()->set( 'social-media.networks', $networks );

	$registry = app( NetworkRegistry::class );

	expect( fn () => $registry->keys() )->toThrow( InvalidNetworkDriverException::class, 'must map each network key to a driver class' )
		->and( fn () => $registry->has( 'example' ) )->toThrow( InvalidNetworkDriverException::class )
		->and( fn () => $registry->driver( 'example' ) )->toThrow( InvalidNetworkDriverException::class );
} )->with( [
	'a string'   => [ 'mastodon' ],
	'a list'     => [ [ ExampleNetworkDriver::class ] ],
	'mixed keys' => [ [ 'example' => ExampleNetworkDriver::class, ExampleNetworkDriver::class ] ],
] );

it( 'treats a null networks config as empty', function (): void {
	config()->set( 'social-media.networks', null );

	expect( app( NetworkRegistry::class )->keys() )->toBe( [] );
} );

it( 'does not instantiate a configured class that is not a driver', function (): void {
	$constructed = false;

	app()->bind( stdClass::class, function () use ( &$constructed ): stdClass {
		$constructed = true;

		return new stdClass();
	} );

	config()->set( 'social-media.networks', [ 'example' => stdClass::class ] );

	expect( fn () => app( NetworkRegistry::class )->driver( 'example' ) )->toThrow( InvalidNetworkDriverException::class )
		->and( $constructed )->toBeFalse();
} );
