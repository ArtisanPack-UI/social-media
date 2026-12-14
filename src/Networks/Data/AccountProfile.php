<?php

/**
 * AccountProfile value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * An account's current profile, as returned by a credentials check.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class AccountProfile
{
	/**
	 * Creates the account profile.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $externalId   The account's id on the network.
	 * @param  string|null           $handle       The account handle.
	 * @param  string|null           $displayName  The display name.
	 * @param  string|null           $avatarUrl    The avatar URL.
	 * @param  string|null           $profileUrl   The public profile URL.
	 * @param  array<string, mixed>  $metadata     Refreshed non-secret facts, such as Mastodon instance limits.
	 */
	public function __construct(
		public string $externalId,
		public ?string $handle = null,
		public ?string $displayName = null,
		public ?string $avatarUrl = null,
		public ?string $profileUrl = null,
		public array $metadata = [],
	) {
	}
}
