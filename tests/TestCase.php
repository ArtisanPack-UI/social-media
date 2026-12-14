<?php

declare( strict_types=1 );

namespace Tests;

use ArtisanPackUI\SocialMedia\SocialMediaServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as BaseTestCase;

/**
 * Base test case for the package's feature tests.
 *
 * @since 1.0.0
 */
abstract class TestCase extends BaseTestCase
{
	/**
	 * Gets the package service providers.
	 *
	 * @since 1.0.0
	 *
	 * @param  Application  $app  The application instance.
	 *
	 * @return array<int, class-string> Service provider class names.
	 */
	protected function getPackageProviders( $app ): array
	{
		return [
			SocialMediaServiceProvider::class,
		];
	}

	/**
	 * Defines the test environment: an app key for encryption and an in-memory SQLite database.
	 *
	 * @since 1.0.0
	 *
	 * @param  Application  $app  The application instance.
	 */
	protected function defineEnvironment( $app ): void
	{
		$app['config']->set( 'app.key', 'base64:' . base64_encode( random_bytes( 32 ) ) );
		$app['config']->set( 'database.default', 'testbench' );
		$app['config']->set( 'database.connections.testbench', [
			'driver'                  => 'sqlite',
			'database'                => ':memory:',
			'prefix'                  => '',
			'foreign_key_constraints' => true,
		] );
	}
}
