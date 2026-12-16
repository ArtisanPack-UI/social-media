<?php

/**
 * UTC date-time cast.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Casts;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Stores a date-time in UTC and reads it back as a UTC CarbonImmutable.
 *
 * Eloquent normally writes date-times in `app.timezone`, which a host may set
 * to a site timezone. Through this cast, changing that setting never moves a
 * stored value. A string without an offset is read as UTC.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @implements CastsAttributes<CarbonImmutable, DateTimeInterface|int|string>
 *
 * @internal
 */
class UtcDateTime implements CastsAttributes
{
	/**
	 * Re-read the stored value on every access, so a value set in another
	 * timezone is never handed back unconverted.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public bool $withoutObjectCaching = true;

	/**
	 * Converts the stored value to a UTC CarbonImmutable.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The model.
	 * @param  string                $key         The attribute name.
	 * @param  mixed                 $value       The stored value.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @return CarbonImmutable|null The value in UTC, or null.
	 */
	public function get( Model $model, string $key, mixed $value, array $attributes ): ?CarbonImmutable
	{
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( $value instanceof DateTimeInterface ) {
			return CarbonImmutable::instance( $value )->utc();
		}

		$value = (string) $value;

		try {
			$parsed = CarbonImmutable::createFromFormat( $model->getDateFormat(), $value, 'UTC' );
		} catch ( InvalidFormatException ) {
			$parsed = null;
		}

		return $parsed instanceof CarbonImmutable ? $parsed : CarbonImmutable::parse( $value, 'UTC' )->utc();
	}

	/**
	 * Converts a value to a UTC string in the connection's date format.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The model.
	 * @param  string                $key         The attribute name.
	 * @param  mixed                 $value       A DateTimeInterface, a date string or a Unix timestamp.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @throws InvalidArgumentException When the value isn't a date.
	 *
	 * @return string|null The UTC value to store, or null.
	 */
	public function set( Model $model, string $key, mixed $value, array $attributes ): ?string
	{
		if ( null === $value || '' === $value ) {
			return null;
		}

		$date = match ( true ) {
			$value instanceof DateTimeInterface => CarbonImmutable::instance( $value ),
			is_int( $value )                    => CarbonImmutable::createFromTimestamp( $value, 'UTC' ),
			is_string( $value )                 => CarbonImmutable::parse( $value, 'UTC' ),
			default                             => throw new InvalidArgumentException(
				sprintf( 'The [%s] attribute must be a date, a date string or a Unix timestamp; %s given.', $key, get_debug_type( $value ) ),
			),
		};

		return $date->utc()->format( $model->getDateFormat() );
	}
}
