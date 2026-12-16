<?php

/**
 * BlueskyJwt.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use SensitiveParameter;

/**
 * Reads claims from a session JWT, without verifying it.
 *
 * The PDS verifies its own tokens. The package only reads the expiry, to
 * refresh in time, and the scope, to tell an app password from an account
 * password.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class BlueskyJwt
{
	/**
	 * The scope of a session created with the account's main password.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ACCOUNT_PASSWORD_SCOPE = 'com.atproto.access';

	/**
	 * Reads a JWT's claims.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $jwt  The JWT.
	 *
	 * @return array<array-key, mixed> The claims, or an empty array when the token can't be read.
	 */
	public static function claims( #[SensitiveParameter] string $jwt ): array
	{
		$parts = explode( '.', $jwt );

		if ( 3 !== count( $parts ) ) {
			return [];
		}

		$json   = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
		$claims = false === $json ? null : json_decode( $json, true );

		return is_array( $claims ) ? $claims : [];
	}

	/**
	 * Reads a JWT's `exp` claim.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $jwt  The JWT.
	 *
	 * @return int|null The expiry, as a Unix timestamp, or null when there's none.
	 */
	public static function expiry( #[SensitiveParameter] string $jwt ): ?int
	{
		$exp = self::claims( $jwt )['exp'] ?? null;

		return is_int( $exp ) && $exp > 0 ? $exp : null;
	}

	/**
	 * Reads a JWT's `scope` claim.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $jwt  The JWT.
	 *
	 * @return string|null The scope, such as `com.atproto.appPass`.
	 */
	public static function scope( #[SensitiveParameter] string $jwt ): ?string
	{
		$scope = self::claims( $jwt )['scope'] ?? null;

		return is_string( $scope ) ? $scope : null;
	}
}
