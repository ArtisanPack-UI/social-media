<?php

/**
 * AuthPayload contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Contracts;

use Carbon\CarbonImmutable;

/**
 * A network's stored credentials, encrypted at rest in the account's `auth` column.
 *
 * The payload is self-sufficient: it holds everything the package needs to
 * publish, refresh and revoke, including a copy of the app credentials that
 * issued the grant.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface AuthPayload
{
	/**
	 * Gets the payload schema version, so a later change can migrate stored rows.
	 *
	 * @since 1.0.0
	 *
	 * @return int The payload version.
	 */
	public function version(): int;

	/**
	 * Gets when the access credential expires.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null The expiry, or null when the credential doesn't expire.
	 */
	public function expiresAt(): ?CarbonImmutable;

	/**
	 * Identifies the credential grant, not the account.
	 *
	 * Accounts that share a grant share a key (Tumblr blogs from one login), so
	 * refresh locks and writes cover all of them.
	 *
	 * @since 1.0.0
	 *
	 * @return string The credential key.
	 */
	public function credentialKey(): string;

	/**
	 * Serializes the payload for encrypted storage. Includes the `v` version key.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The payload data.
	 */
	public function toArray(): array;

	/**
	 * Rebuilds a payload from the array produced by toArray().
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The stored payload data.
	 *
	 * @return static The payload.
	 */
	public static function fromArray( array $data ): static;
}
