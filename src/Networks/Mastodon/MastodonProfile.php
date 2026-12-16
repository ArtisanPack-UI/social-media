<?php

/**
 * MastodonProfile.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;

/**
 * The profile fields read from a Mastodon `Account` entity.
 *
 * The external id is `{account id}@{instance host}`, because Mastodon account
 * ids are only unique per instance (0002).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final readonly class MastodonProfile
{
	/**
	 * Creates the profile.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $accountId    The account id on the instance.
	 * @param  string       $externalId   `{account id}@{instance host}`.
	 * @param  string|null  $handle       `@username@instance host`.
	 * @param  string|null  $displayName  The display name.
	 * @param  string|null  $avatarUrl    The avatar URL.
	 * @param  string|null  $profileUrl   The profile URL.
	 */
	public function __construct(
		public string $accountId,
		public string $externalId,
		public ?string $handle,
		public ?string $displayName,
		public ?string $avatarUrl,
		public ?string $profileUrl,
	) {
	}

	/**
	 * Reads a `verify_credentials` response.
	 *
	 * @since 1.0.0
	 *
	 * The external id stays on the API host, which identifies the account in
	 * the package. The handle uses the account domain, which differs on an
	 * instance that serves its API from another host.
	 *
	 * @param  array<array-key, mixed>  $account        The decoded account.
	 * @param  string                   $instanceUrl    The instance URL.
	 * @param  string                   $operation      The operation, for the exception.
	 * @param  string|null              $accountDomain  The domain accounts are named under, from MastodonApi::accountDomain(). Null uses the API host.
	 *
	 * @throws RejectedException When the account has no id.
	 *
	 * @return self The profile.
	 */
	public static function fromAccount( array $account, string $instanceUrl, string $operation, ?string $accountDomain = null ): self
	{
		$host = MastodonApi::hostOf( $instanceUrl );
		$id   = $account['id'] ?? null;

		if ( ! ( is_string( $id ) && '' !== $id ) && ! is_int( $id ) ) {
			throw new RejectedException(
				__( ':host did not return the account\'s id.', [ 'host' => $host ] ),
				Network::MASTODON,
				$operation,
				true,
				null,
				[ 'host' => $host ],
			);
		}

		$username = self::string( $account, 'username' ) ?? self::string( $account, 'acct' );

		return new self(
			accountId: (string) $id,
			externalId: $id . '@' . $host,
			handle: null === $username ? null : '@' . $username . '@' . ( $accountDomain ?? $host ),
			displayName: self::string( $account, 'display_name' ) ?? $username,
			avatarUrl: self::string( $account, 'avatar' ),
			profileUrl: self::string( $account, 'url' ),
		);
	}

	/**
	 * Reads a non-empty string field.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The entity.
	 * @param  string                   $key   The field.
	 *
	 * @return string|null The value, or null.
	 */
	private static function string( array $data, string $key ): ?string
	{
		$value = $data[ $key ] ?? null;

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
