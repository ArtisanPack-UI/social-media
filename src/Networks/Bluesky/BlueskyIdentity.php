<?php

/**
 * BlueskyIdentity.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

/**
 * A resolved atproto identity: the DID, its verified handle and its PDS.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class BlueskyIdentity
{
	/**
	 * Creates the identity.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $did     The DID, `did:plc:…` or `did:web:…`.
	 * @param  string|null  $handle  The handle, lowercased, when it's verified both ways. Null when it isn't.
	 * @param  string       $pdsUrl  The PDS URL from the DID document, `https://host`, without a trailing slash.
	 */
	public function __construct(
		public string $did,
		public ?string $handle,
		public string $pdsUrl,
	) {
	}
}
