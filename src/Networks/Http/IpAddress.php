<?php

/**
 * IP address classifier.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

/**
 * Tells public, routable addresses from private, loopback, link-local and reserved ones.
 *
 * The ranges are listed here rather than left to `FILTER_FLAG_GLOBAL_RANGE`,
 * whose coverage has changed between PHP releases and which lets multicast
 * through. IPv6 must be global unicast (2000::/3), less the special ranges
 * inside it. Well-known NAT64 addresses (64:ff9b::/96), which DNS64 gives
 * IPv4-only hosts on IPv6-only networks, are judged by the IPv4 address in
 * their last 32 bits. The local-use prefix 64:ff9b:1::/48 places that
 * address elsewhere, depending on the translator, so it's refused.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class IpAddress
{
	/**
	 * IPv4 ranges that are never public (RFC 6890 and friends).
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private const BLOCKED_IPV4 = [
		'0.0.0.0/8',       // "This network".
		'10.0.0.0/8',      // Private.
		'100.64.0.0/10',   // Carrier-grade NAT.
		'127.0.0.0/8',     // Loopback.
		'169.254.0.0/16',  // Link-local, including cloud metadata services.
		'172.16.0.0/12',   // Private.
		'192.0.0.0/24',    // IETF protocol assignments.
		'192.0.2.0/24',    // Documentation.
		'192.88.99.0/24',  // 6to4 relay anycast (deprecated).
		'192.168.0.0/16',  // Private.
		'198.18.0.0/15',   // Benchmarking.
		'198.51.100.0/24', // Documentation.
		'203.0.113.0/24',  // Documentation.
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved, including broadcast.
	];

	/**
	 * Ranges inside 2000::/3 that are never public.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private const BLOCKED_IPV6 = [
		'2001::/23',     // IETF protocol assignments, including Teredo.
		'2001:db8::/32', // Documentation.
		'2002::/16',     // 6to4, which carries an arbitrary IPv4 address.
		'3fff::/20',     // Documentation.
	];

	/**
	 * The well-known NAT64 prefix, judged by the IPv4 address in its last 32 bits.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const NAT64 = '64:ff9b::/96';

	/**
	 * Checks whether an address is public and routable.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $address  An IPv4 or IPv6 address, without brackets.
	 *
	 * @return bool False for anything that isn't a public address, including invalid input.
	 */
	public static function isPublic( string $address ): bool
	{
		$packed = @inet_pton( $address );

		if ( false === $packed ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			return ! self::inAny( $packed, self::BLOCKED_IPV4 );
		}

		if ( self::inRange( $packed, self::NAT64 ) ) {
			return self::isPublic( (string) inet_ntop( substr( $packed, 12 ) ) );
		}

		return self::inRange( $packed, '2000::/3' ) && ! self::inAny( $packed, self::BLOCKED_IPV6 );
	}

	/**
	 * Checks whether a string is an IP address literal.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $value  The value, without brackets.
	 *
	 * @return bool Whether it's a valid IPv4 or IPv6 address.
	 */
	public static function isIp( string $value ): bool
	{
		return false !== filter_var( $value, FILTER_VALIDATE_IP );
	}

	/**
	 * Checks a packed address against a list of ranges of the same family.
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $packed  The packed address.
	 * @param  list<string>  $ranges  CIDR ranges.
	 *
	 * @return bool Whether any range contains it.
	 */
	private static function inAny( string $packed, array $ranges ): bool
	{
		foreach ( $ranges as $range ) {
			if ( self::inRange( $packed, $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether a packed address is inside a CIDR range.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $packed  The packed address.
	 * @param  string  $range   The range, such as `10.0.0.0/8`.
	 *
	 * @return bool Whether the range contains it. Always false across families.
	 */
	private static function inRange( string $packed, string $range ): bool
	{
		[ $network, $bits ] = explode( '/', $range );

		$network = (string) inet_pton( $network );
		$bits    = (int) $bits;

		if ( strlen( $network ) !== strlen( $packed ) ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );

		if ( 0 !== strncmp( $packed, $network, $bytes ) ) {
			return false;
		}

		$remainder = $bits % 8;

		if ( 0 === $remainder ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $remainder ) ) & 0xFF;

		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}
}
