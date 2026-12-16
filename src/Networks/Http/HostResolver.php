<?php

/**
 * Host resolver contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

/**
 * Looks up the addresses a host name points at, for SafeHttp to check.
 *
 * Bound to SystemHostResolver. Tests bind their own to avoid real DNS.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
interface HostResolver
{
	/**
	 * Resolves a host name.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The ASCII host name, lowercase, without a trailing dot.
	 *
	 * @return list<string> Its IPv4 and IPv6 addresses, IPv4 first. Empty when it doesn't resolve.
	 */
	public function resolve( string $host ): array;
}
