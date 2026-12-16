<?php

/**
 * BlueskyRecordKey.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use InvalidArgumentException;

/**
 * Derives a post's record key (a TID) from its segment's UUIDv7 idempotency key.
 *
 * A TID is a 64-bit integer, a 53-bit microsecond timestamp followed by a
 * 10-bit clock id, written as 13 characters of base32-sortable. The
 * derivation (0001) is:
 *
 * - timestamp: the UUID's milliseconds × 1000 + (`rand_a` mod 1000)
 * - clock id: the low 10 bits of `rand_b`
 *
 * The same segment always gets the same key, so a retried `createRecord` can't
 * create a second post, and keys stay in time order. Two UUIDs made in the
 * same millisecond can still derive the same key, so callers walk a short,
 * fixed sequence of keys (`$probe` 0, 1, 2…, each a microsecond later) and
 * check whose record holds each one.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class BlueskyRecordKey
{
	/**
	 * The base32-sortable alphabet TIDs are written in.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ALPHABET = '234567abcdefghijklmnopqrstuvwxyz';

	/**
	 * A valid TID, as the atproto spec defines it.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PATTERN = '/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/';

	/**
	 * Derives the record key for an idempotency key.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $idempotencyKey  The segment's UUIDv7 idempotency key.
	 * @param  int     $probe           Which key in the sequence: 0 for the derived key, then each a microsecond later.
	 *
	 * @throws InvalidArgumentException When the key isn't a UUIDv7, or the probe is negative.
	 *
	 * @return string The TID.
	 */
	public static function fromIdempotencyKey( string $idempotencyKey, int $probe = 0 ): string
	{
		$hex = strtolower( str_replace( '-', '', $idempotencyKey ) );

		if ( 1 !== preg_match( '/^[0-9a-f]{12}7[0-9a-f]{3}[89ab][0-9a-f]{15}$/', $hex ) || 1 !== preg_match( '/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', $idempotencyKey ) ) {
			throw new InvalidArgumentException( 'A Bluesky record key needs a UUIDv7 idempotency key.' );
		}

		if ( $probe < 0 ) {
			throw new InvalidArgumentException( 'A record key probe cannot be negative.' );
		}

		$milliseconds = (int) hexdec( substr( $hex, 0, 12 ) );
		$randA        = (int) hexdec( substr( $hex, 13, 3 ) );
		$clockId      = (int) hexdec( substr( $hex, -3 ) ) & 0x3FF;

		return self::encode( $milliseconds * 1000 + $randA % 1000 + $probe, $clockId );
	}

	/**
	 * Writes a timestamp and clock id as a TID.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $microseconds  The timestamp, in microseconds since the Unix epoch. At most 53 bits.
	 * @param  int  $clockId       The clock id, 0 to 1023.
	 *
	 * @throws InvalidArgumentException When either is out of range.
	 *
	 * @return string The 13-character TID.
	 */
	public static function encode( int $microseconds, int $clockId ): string
	{
		if ( $microseconds < 0 || $microseconds >= 2 ** 53 || $clockId < 0 || $clockId > 0x3FF ) {
			throw new InvalidArgumentException( 'A TID timestamp must fit in 53 bits and its clock id in 10.' );
		}

		$value = ( $microseconds << 10 ) | $clockId;
		$tid   = '';

		for ( $i = 0; $i < 13; $i++ ) {
			$tid     = self::ALPHABET[ $value & 31 ] . $tid;
			$value >>= 5;
		}

		return $tid;
	}

	/**
	 * Checks whether a string is a valid TID.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $value  The string.
	 *
	 * @return bool Whether it's a TID.
	 */
	public static function isValid( string $value ): bool
	{
		return 1 === preg_match( self::PATTERN, $value );
	}
}
