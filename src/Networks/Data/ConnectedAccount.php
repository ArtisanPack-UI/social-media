<?php

/**
 * ConnectedAccount value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;

/**
 * The result of a successful connect, ready to persist as an account.
 *
 * `externalId` is unique within the network: the Mastodon
 * `{account id}@{instance host}`, the Bluesky DID or the Tumblr blog UUID.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class ConnectedAccount
{
	/**
	 * Creates the connected account.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $network      The network key.
	 * @param  string                $externalId   The account's id, unique within the network.
	 * @param  AuthPayload           $auth         The credentials, stored encrypted.
	 * @param  string|null           $handle       The account handle.
	 * @param  string|null           $displayName  The display name.
	 * @param  string|null           $avatarUrl    The avatar URL.
	 * @param  string|null           $profileUrl   The public profile URL.
	 * @param  string|null           $instanceUrl  The normalized instance URL (Mastodon only).
	 * @param  array<string, mixed>  $metadata     Non-secret facts: instance limits, DID, PDS URL.
	 */
	public function __construct(
		public string $network,
		public string $externalId,
		public AuthPayload $auth,
		public ?string $handle = null,
		public ?string $displayName = null,
		public ?string $avatarUrl = null,
		public ?string $profileUrl = null,
		public ?string $instanceUrl = null,
		public array $metadata = [],
	) {
	}
}
