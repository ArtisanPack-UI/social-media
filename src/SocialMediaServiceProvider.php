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

use ArtisanPackUI\SocialMedia\Console\Commands\PruneMetricsCommand;
use ArtisanPackUI\SocialMedia\Console\Commands\PublishDueCommand;
use ArtisanPackUI\SocialMedia\Console\Commands\RefreshAccountsCommand;
use ArtisanPackUI\SocialMedia\Console\Commands\SyncMetricsCommand;
use ArtisanPackUI\SocialMedia\Console\Commands\TeardownCommand;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Media\MediaResolvers;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSettings;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\SystemTxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\SystemHostResolver;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Publishing\PublishingSettings;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use ArtisanPackUI\SocialMedia\Rendering\PostRenderer;
use ArtisanPackUI\SocialMedia\Support\OpenPublishingGate;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registers the package's configuration, migrations, commands and container bindings.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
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
		$this->app->singleton( PublishingStatus::class );
		$this->app->singleton( SocialPublisher::class );
		$this->app->singleton( SocialMedia::class );
		$this->app->singleton( MediaResolvers::class );
		$this->app->singleton( MetricsSettings::class );
		$this->app->singleton( PostRenderer::class );
		$this->app->bind( HostResolver::class, SystemHostResolver::class );
		$this->app->bind( TxtResolver::class, SystemTxtResolver::class );
		$this->app->bind( PublishingGate::class, fn ( Application $app ): PublishingGate => $this->makeGate( $app ) );
		$this->app->alias( SocialMedia::class, 'social-media' );

		$this->registerTranslations();
	}

	/**
	 * Loads the package migrations, and registers the console commands and publishable files.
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
			$this->commands( [
				PruneMetricsCommand::class,
				PublishDueCommand::class,
				RefreshAccountsCommand::class,
				SyncMetricsCommand::class,
				TeardownCommand::class,
			] );

			$this->publishes( [
				$this->packagePath( 'config/social-media.php' ) => config_path( 'social-media.php' ),
			], 'social-media-config' );

			$this->publishesMigrations( [
				$this->packagePath( 'database/migrations' ) => database_path( 'migrations' ),
			], 'social-media-migrations' );

			$this->publishes( [
				$this->packagePath( 'lang' ) => $this->app->langPath( 'vendor/social-media' ),
			], 'social-media-lang' );
		}
	}

	/**
	 * Loads the JSON translation catalogues.
	 *
	 * Published catalogues in `lang/vendor/social-media` load after the
	 * package's own, so a host can override single strings.
	 *
	 * Runs from register(), not boot(): the translator reads a locale's JSON
	 * lines once and caches them, so a provider that calls `__()` while it
	 * boots ahead of this one would cache the locale without these strings.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	protected function registerTranslations(): void
	{
		$this->loadJsonTranslationsFrom( $this->packagePath( 'lang' ) );
		$this->loadJsonTranslationsFrom( $this->app->langPath( 'vendor/social-media' ) );
	}

	/**
	 * Builds the publishing gate named by `social-media.publishing_gate`.
	 *
	 * @since 1.0.0
	 *
	 * @param  Application  $app  The application.
	 *
	 * @throws InvalidArgumentException When the configured class doesn't implement PublishingGate.
	 *
	 * @return PublishingGate The gate.
	 */
	protected function makeGate( Application $app ): PublishingGate
	{
		$class = config( 'social-media.publishing_gate' ) ?? OpenPublishingGate::class;
		$gate  = is_string( $class ) && '' !== $class ? $app->make( $class ) : null;

		if ( ! $gate instanceof PublishingGate ) {
			throw new InvalidArgumentException( sprintf(
				'The social-media.publishing_gate config must name a class that implements %s.',
				PublishingGate::class,
			) );
		}

		return $gate;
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
