<?php

/**
 * ArrayReader helper.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Support;

use InvalidArgumentException;

/**
 * Reads typed values out of a decoded array, such as serialized capabilities.
 *
 * Missing or mistyped keys throw, naming the key, so a malformed payload fails
 * where it's read rather than somewhere downstream.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class ArrayReader
{
	/**
	 * Reads a nested array.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The data.
	 * @param  string                   $key   The key.
	 * @param  string                   $path  The key's path, for the error message.
	 *
	 * @throws InvalidArgumentException When the value isn't an array.
	 *
	 * @return array<array-key, mixed> The value.
	 */
	public static function array( array $data, string $key, string $path ): array
	{
		$value = $data[ $key ] ?? null;

		if ( ! is_array( $value ) ) {
			throw self::invalid( $path, 'an array' );
		}

		return $value;
	}

	/**
	 * Reads a string.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The data.
	 * @param  string                   $key   The key.
	 * @param  string                   $path  The key's path, for the error message.
	 *
	 * @throws InvalidArgumentException When the value isn't a non-empty string.
	 *
	 * @return string The value.
	 */
	public static function string( array $data, string $key, string $path ): string
	{
		$value = $data[ $key ] ?? null;

		if ( ! is_string( $value ) || '' === $value ) {
			throw self::invalid( $path, 'a non-empty string' );
		}

		return $value;
	}

	/**
	 * Reads an integer of zero or more.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The data.
	 * @param  string                   $key   The key.
	 * @param  string                   $path  The key's path, for the error message.
	 *
	 * @throws InvalidArgumentException When the value isn't a non-negative integer.
	 *
	 * @return int The value.
	 */
	public static function int( array $data, string $key, string $path ): int
	{
		$value = $data[ $key ] ?? null;

		if ( ! is_int( $value ) || $value < 0 ) {
			throw self::invalid( $path, 'a non-negative integer' );
		}

		return $value;
	}

	/**
	 * Reads an integer of zero or more, or null when the key is missing or null.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The data.
	 * @param  string                   $key   The key.
	 * @param  string                   $path  The key's path, for the error message.
	 *
	 * @throws InvalidArgumentException When the value is set but isn't a non-negative integer.
	 *
	 * @return int|null The value.
	 */
	public static function nullableInt( array $data, string $key, string $path ): ?int
	{
		if ( ! isset( $data[ $key ] ) ) {
			return null;
		}

		return self::int( $data, $key, $path );
	}

	/**
	 * Reads a boolean, or a default when the key is missing.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data     The data.
	 * @param  string                   $key      The key.
	 * @param  string                   $path     The key's path, for the error message.
	 * @param  bool                     $default  The value when the key is missing.
	 *
	 * @throws InvalidArgumentException When the value is set but isn't a boolean.
	 *
	 * @return bool The value.
	 */
	public static function bool( array $data, string $key, string $path, bool $default ): bool
	{
		if ( ! isset( $data[ $key ] ) ) {
			return $default;
		}

		if ( ! is_bool( $data[ $key ] ) ) {
			throw self::invalid( $path, 'a boolean' );
		}

		return $data[ $key ];
	}

	/**
	 * Reads a list of strings, or an empty list when the key is missing.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The data.
	 * @param  string                   $key   The key.
	 * @param  string                   $path  The key's path, for the error message.
	 *
	 * @throws InvalidArgumentException When the value is set but isn't a list of strings.
	 *
	 * @return list<string> The value.
	 */
	public static function stringList( array $data, string $key, string $path ): array
	{
		if ( ! isset( $data[ $key ] ) ) {
			return [];
		}

		$value = $data[ $key ];

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw self::invalid( $path, 'a list of strings' );
		}

		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				throw self::invalid( $path, 'a list of strings' );
			}
		}

		return $value;
	}

	/**
	 * Builds the exception for an invalid value.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path      The key's path.
	 * @param  string  $expected  What the value should have been.
	 *
	 * @return InvalidArgumentException The exception.
	 */
	private static function invalid( string $path, string $expected ): InvalidArgumentException
	{
		return new InvalidArgumentException( sprintf( 'Capability value [%s] must be %s.', $path, $expected ) );
	}
}
