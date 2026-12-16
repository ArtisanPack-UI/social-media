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
 * Bound to SystemTxtResolver, which gives up after
 * `social-media.bluesky.dns_timeout` seconds. Bind another implementation to
 * use a different resolver. A lookup should return quickly, because a slow one
 * holds up connect forms, health checks and refresh jobs.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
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
