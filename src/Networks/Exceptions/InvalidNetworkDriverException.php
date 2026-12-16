<?php

/**
 * Invalid network driver exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use LogicException;

/**
 * Thrown when the networks config is malformed, or a registered driver doesn't
 * implement NetworkDriver or reports a different key.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class InvalidNetworkDriverException extends LogicException
{
	/**
	 * Creates the exception for a driver that doesn't implement the contract.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network  The network key.
	 * @param  string  $type     The class or type that was resolved.
	 *
	 * @return self The exception.
	 */
	public static function notADriver( string $network, string $type ): self
	{
		return new self( sprintf(
			'The driver registered for [%s] must implement %s; got [%s].',
			$network,
			NetworkDriver::class,
			$type,
		) );
	}

	/**
	 * Creates the exception for a driver registered under a key it doesn't report.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network   The key it was registered under.
	 * @param  string  $reported  The key the driver reports.
	 *
	 * @return self The exception.
	 */
	public static function keyMismatch( string $network, string $reported ): self
	{
		return new self( sprintf(
			'The driver registered for [%s] reports the key [%s].',
			$network,
			$reported,
		) );
	}

	/**
	 * Creates the exception for a networks config that isn't a key => driver class map.
	 *
	 * @since 1.0.0
	 *
	 * @return self The exception.
	 */
	public static function invalidConfig(): self
	{
		return new self( 'The social-media.networks config must map each network key to a driver class, such as [\'mastodon\' => MastodonDriver::class].' );
	}
}
