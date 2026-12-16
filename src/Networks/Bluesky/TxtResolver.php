<?php

/**
 * TxtResolver contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

/**
 * Looks up DNS TXT records, for `_atproto` handle resolution.
 *
 * Bound to SystemTxtResolver. Tests bind a fake.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
interface TxtResolver
{
	/**
	 * Gets a name's TXT records.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The DNS name, such as `_atproto.alice.example.com`.
	 *
	 * @return list<string> The records' text. Empty when there are none or the lookup fails.
	 */
	public function lookup( string $name ): array;
}
