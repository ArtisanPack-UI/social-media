<?php

/**
 * SystemTxtResolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

/**
 * Looks up TXT records with the system resolver.
 *
 * PHP can't put a timeout on the lookup, so a resolver that hangs holds up the
 * caller until the system gives up.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class SystemTxtResolver implements TxtResolver
{
	/**
	 * Gets a name's TXT records.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The DNS name.
	 *
	 * @return list<string> The records' text, with split strings joined.
	 */
	public function lookup( string $name ): array
	{
		$records = @dns_get_record( $name, DNS_TXT );

		if ( ! is_array( $records ) ) {
			return [];
		}

		$texts = [];

		foreach ( $records as $record ) {
			if ( isset( $record['entries'] ) && is_array( $record['entries'] ) ) {
				$texts[] = implode( '', array_filter( $record['entries'], 'is_string' ) );
			} elseif ( is_string( $record['txt'] ?? null ) ) {
				$texts[] = $record['txt'];
			}
		}

		return $texts;
	}
}
