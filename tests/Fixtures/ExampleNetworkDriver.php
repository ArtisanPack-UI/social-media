<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use LogicException;

/**
 * A minimal driver registered under the `example` key, for registry tests.
 *
 * @since 1.0.0
 */
class ExampleNetworkDriver implements NetworkDriver
{
	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function key(): string
	{
		return 'example';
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
		return 'Example';
	}

	/**
	 * Not used by the registry tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws LogicException Always.
	 *
	 * @return NetworkClient Never returns.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used by the registry tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account.
	 *
	 * @throws LogicException Always.
	 *
	 * @return NetworkCapabilities Never returns.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Gets the payload class.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<AuthPayload> The payload class.
	 */
	public function authPayloadClass(): string
	{
		return AuthPayload::class;
	}
}
