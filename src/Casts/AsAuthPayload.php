<?php

/**
 * Encrypted auth payload cast.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Casts;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use JsonException;

/**
 * Stores an account's AuthPayload encrypted and hydrates the driver's payload class.
 *
 * The payload class comes from the NetworkRegistry, using the row's `network`.
 * Setting a payload also sets `credential_key` to the SHA-256 of its
 * credentialKey(), so the two columns never disagree.
 *
 * A payload that can't be decrypted or decoded, typically after an `APP_KEY`
 * rotation without `APP_PREVIOUS_KEYS`, reads as null: the account has no
 * usable credentials, and the next health check or send asks for a reconnect.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @implements CastsAttributes<AuthPayload, AuthPayload>
 *
 * @internal
 */
class AsAuthPayload implements CastsAttributes
{
	/**
	 * Decrypts the stored payload and hydrates the driver's payload class.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The account.
	 * @param  string                $key         The attribute name.
	 * @param  mixed                 $value       The encrypted payload.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @return AuthPayload|null The payload, or null when there's none or it can't be read.
	 */
	public function get( Model $model, string $key, mixed $value, array $attributes ): ?AuthPayload
	{
		if ( null === $value || '' === $value ) {
			return null;
		}

		try {
			$data = json_decode( Crypt::decryptString( (string) $value ), true, 512, JSON_THROW_ON_ERROR );
		} catch ( DecryptException|JsonException ) {
			return null;
		}

		if ( ! is_array( $data ) ) {
			return null;
		}

		$class = app( NetworkRegistry::class )->driver( (string) ( $attributes['network'] ?? '' ) )->authPayloadClass();

		return $class::fromArray( $data );
	}

	/**
	 * Encrypts the payload and derives the credential key.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The account.
	 * @param  string                $key         The attribute name.
	 * @param  mixed                 $value       The payload.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @throws InvalidArgumentException When the value isn't an AuthPayload.
	 *
	 * @return array<string, string|null> The encrypted payload and the credential key.
	 */
	public function set( Model $model, string $key, mixed $value, array $attributes ): array
	{
		if ( null === $value ) {
			return [ $key => null ];
		}

		if ( ! $value instanceof AuthPayload ) {
			throw new InvalidArgumentException(
				sprintf( 'The [%s] attribute must be an %s; %s given.', $key, AuthPayload::class, get_debug_type( $value ) ),
			);
		}

		$data = [ ...$value->toArray(), 'v' => $value->version() ];

		return [
			$key             => Crypt::encryptString( json_encode( $data, JSON_THROW_ON_ERROR ) ),
			'credential_key' => hash( 'sha256', $value->credentialKey() ),
		];
	}
}
