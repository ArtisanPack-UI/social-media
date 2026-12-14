<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use Closure;

/**
 * A driver with real capabilities and a stub client, for capability and validation tests.
 *
 * @since 1.0.0
 */
class CapableNetworkDriver implements NetworkDriver
{
	/**
	 * Creates the driver.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                                            $key           The network key.
	 * @param  Closure(SocialAccount|null): NetworkCapabilities  $capabilities  Builds the capabilities.
	 * @param  bool                                              $threads       Whether the client supports threads.
	 */
	public function __construct(
		protected string $key,
		protected Closure $capabilities,
		protected bool $threads,
	) {
	}

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function key(): string
	{
		return $this->key;
	}

	/**
	 * Gets the network label.
	 *
	 * @since 1.0.0
	 *
	 * @return string The label.
	 */
	public function label(): string
	{
		return ucfirst( $this->key );
	}

	/**
	 * Builds a stub client, threaded or not.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return NetworkClient The client.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		return $this->threads ? new StubThreadedNetworkClient() : new StubNetworkClient();
	}

	/**
	 * Gets the capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		return ( $this->capabilities )( $account );
	}

	/**
	 * Gets the payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<FakeAuthPayload> The payload class.
	 */
	public function authPayloadClass(): string
	{
		return FakeAuthPayload::class;
	}
}
