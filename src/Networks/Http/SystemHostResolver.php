<?php

/**
 * System host resolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

/**
 * Resolves host names with the system resolver.
 *
 * IPv4 comes from `gethostbynamel()`, which reads the hosts file as well as
 * DNS, so a hosts-file entry can't sneak a private address past the check.
 * IPv6 comes from AAAA records.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class SystemHostResolver implements HostResolver
{
	/**
	 * Resolves a host name.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The ASCII host name.
	 *
	 * @return list<string> Its addresses, IPv4 first.
	 */
	public function resolve( string $host ): array
	{
		$addresses = @gethostbynamel( $host );
		$addresses = is_array( $addresses ) ? $addresses : [];

		$records = @dns_get_record( $host, DNS_AAAA );

		foreach ( is_array( $records ) ? $records : [] as $record ) {
			if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}

		return array_values( array_unique( $addresses ) );
	}
}
