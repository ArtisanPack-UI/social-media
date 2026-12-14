<?php

/**
 * Social media service provider.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @author     Jacob Martella <me@jacobmartella.com>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia;

use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Publishing\PublishingSettings;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the package's configuration, migrations and container bindings.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SocialMediaServiceProvider extends ServiceProvider
{
	/**
	 * Registers the package configuration and container bindings.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void
	{
		$this->mergeConfigFrom( $this->packagePath( 'config/social-media.php' ), 'social-media' );

		$this->app->singleton( NetworkRegistry::class );
		$this->app->singleton( PublishingSettings::class );
		$this->app->singleton( SocialPublisher::class );
		$this->app->singleton( SocialMedia::class );
		$this->app->alias( SocialMedia::class, 'social-media' );
	}

	/**
	 * Loads the package migrations and registers the publishable files.
	 *
	 * The migrations run with the host's own `php artisan migrate`; publishing
	 * them is only needed to customise them.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot(): void
	{
		$this->loadMigrationsFrom( $this->packagePath( 'database/migrations' ) );

		if ( $this->app->runningInConsole() ) {
			$this->publishes( [
				$this->packagePath( 'config/social-media.php' ) => config_path( 'social-media.php' ),
			], 'social-media-config' );

			$this->publishesMigrations( [
				$this->packagePath( 'database/migrations' ) => database_path( 'migrations' ),
			], 'social-media-migrations' );
		}
	}

	/**
	 * Builds an absolute path inside the package.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  Path relative to the package root.
	 *
	 * @return string The absolute path.
	 */
	protected function packagePath( string $path ): string
	{
		return dirname( __DIR__ ) . '/' . $path;
	}
}
