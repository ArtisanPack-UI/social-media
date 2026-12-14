<?php

/**
 * Network driver registry.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks;

use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves network drivers by key.
 *
 * Drivers come from `config( 'social-media.networks' )`, a map of key to driver
 * class, and from runtime registrations through extend(). A runtime
 * registration replaces a configured driver with the same key. Models, jobs and
 * the publisher only ever reach a network through driver().
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class NetworkRegistry
{
	/**
	 * Driver factories registered at runtime, keyed by network.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, Closure(Container): NetworkDriver>
	 */
	protected array $factories = [];

	/**
	 * Drivers already resolved, keyed by network.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, NetworkDriver>
	 */
	protected array $resolved = [];

	/**
	 * Creates the registry.
	 *
	 * @since 1.0.0
	 *
	 * @param  Container  $container  The container drivers are built with.
	 */
	public function __construct( protected Container $container )
	{
	}

	/**
	 * Gets the driver for a network key.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The network key, as stored on an account.
	 *
	 * @throws UnknownNetworkException       When no driver is registered for the key.
	 * @throws InvalidNetworkDriverException When the registered driver is invalid.
	 *
	 * @return NetworkDriver The driver.
	 */
	public function driver( string $key ): NetworkDriver
	{
		return $this->resolved[ $key ] ??= $this->resolve( $key );
	}

	/**
	 * Registers a driver factory at runtime.
	 *
	 * The factory receives the container and must return a NetworkDriver whose
	 * key() is `$key`. It replaces any configured driver for the same key.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                            $key      The network key.
	 * @param  Closure(Container): NetworkDriver  $factory  Builds the driver.
	 *
	 * @return static The registry.
	 */
	public function extend( string $key, Closure $factory ): static
	{
		$this->factories[ $key ] = $factory;

		unset( $this->resolved[ $key ] );

		return $this;
	}

	/**
	 * Checks whether a driver is registered for a network key.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The network key.
	 *
	 * @throws InvalidNetworkDriverException When the networks config is malformed.
	 *
	 * @return bool Whether the key is registered.
	 */
	public function has( string $key ): bool
	{
		return isset( $this->factories[ $key ] ) || array_key_exists( $key, $this->configured() );
	}

	/**
	 * Gets every registered network key, configured ones first.
	 *
	 * @since 1.0.0
	 *
	 * @throws InvalidNetworkDriverException When the networks config is malformed.
	 *
	 * @return list<string> The network keys.
	 */
	public function keys(): array
	{
		return array_values( array_unique( [
			...array_keys( $this->configured() ),
			...array_map( 'strval', array_keys( $this->factories ) ),
		] ) );
	}

	/**
	 * Builds the driver for a key and checks it.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $key  The network key.
	 *
	 * @throws UnknownNetworkException       When no driver is registered for the key.
	 * @throws InvalidNetworkDriverException When the registered driver is invalid.
	 *
	 * @return NetworkDriver The driver.
	 */
	protected function resolve( string $key ): NetworkDriver
	{
		if ( isset( $this->factories[ $key ] ) ) {
			$driver = ( $this->factories[ $key ] )( $this->container );
		} else {
			$configured = $this->configured();

			if ( ! array_key_exists( $key, $configured ) ) {
				throw new UnknownNetworkException( $key );
			}

			$class = $configured[ $key ];

			if ( ! is_string( $class ) || ! is_subclass_of( $class, NetworkDriver::class ) ) {
				throw InvalidNetworkDriverException::notADriver( $key, is_string( $class ) ? $class : get_debug_type( $class ) );
			}

			$driver = $this->container->make( $class );
		}

		if ( ! $driver instanceof NetworkDriver ) {
			throw InvalidNetworkDriverException::notADriver( $key, get_debug_type( $driver ) );
		}

		if ( $driver->key() !== $key ) {
			throw InvalidNetworkDriverException::keyMismatch( $key, $driver->key() );
		}

		return $driver;
	}

	/**
	 * Gets the configured key => driver class map.
	 *
	 * @since 1.0.0
	 *
	 * @throws InvalidNetworkDriverException When the config isn't a key => driver class map.
	 *
	 * @return array<string, mixed> The configured drivers.
	 */
	protected function configured(): array
	{
		$configured = $this->container->make( 'config' )->get( 'social-media.networks' ) ?? [];

		if ( ! is_array( $configured ) ) {
			throw InvalidNetworkDriverException::invalidConfig();
		}

		foreach ( array_keys( $configured ) as $key ) {
			if ( ! is_string( $key ) ) {
				throw InvalidNetworkDriverException::invalidConfig();
			}
		}

		return $configured;
	}
}
