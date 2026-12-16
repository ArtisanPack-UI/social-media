<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;

/**
 * A host resolver backed by a static map, so tests never touch real DNS.
 *
 * @since 1.0.0
 */
class StaticHostResolver implements HostResolver
{
	/**
	 * The hosts looked up, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public array $lookups = [];

	/**
	 * Creates the resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, list<string>>  $hosts  Addresses by host. Unlisted hosts don't resolve.
	 */
	public function __construct( public array $hosts = [] )
	{
	}

	/**
	 * Resolves a host from the map.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return list<string> Its addresses.
	 */
	public function resolve( string $host ): array
	{
		$this->lookups[] = $host;

		return $this->hosts[ $host ] ?? [];
	}
}
