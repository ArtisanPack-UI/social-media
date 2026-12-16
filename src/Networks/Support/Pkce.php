<?php

/**
 * PKCE helper.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Support;

use SensitiveParameter;

/**
 * Generates OAuth PKCE pairs (RFC 7636) with the S256 method.
 *
 * The host keeps the verifier with its OAuth state and sends the challenge on
 * the authorization request.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class Pkce
{
	/**
	 * Generates a verifier and its S256 challenge.
	 *
	 * The verifier is 64 characters from the unreserved URL-safe alphabet,
	 * inside RFC 7636's 43 to 128 character range.
	 *
	 * @since 1.0.0
	 *
	 * @return array{verifier: string, challenge: string} The pair.
	 */
	public static function generate(): array
	{
		$verifier = self::base64Url( random_bytes( 48 ) );

		return [
			'verifier'  => $verifier,
			'challenge' => self::challenge( $verifier ),
		];
	}

	/**
	 * Computes the S256 challenge for a verifier.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $verifier  The code verifier.
	 *
	 * @return string The base64url-encoded SHA-256 of the verifier, without padding.
	 */
	public static function challenge( #[SensitiveParameter] string $verifier ): string
	{
		return self::base64Url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Encodes bytes as base64url without padding.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $bytes  The raw bytes.
	 *
	 * @return string The encoded string.
	 */
	private static function base64Url( string $bytes ): string
	{
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
