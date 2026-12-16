<?php

/**
 * UtcDate cast.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Stores a UTC calendar day as `Y-m-d`, whatever `app.timezone` is.
 *
 * A date or date-time is converted to UTC first, so an instant late in the
 * evening in a western timezone is stored as the next UTC day. A `Y-m-d`
 * string is stored as that day. Values read back as UTC midnight.
 *
 * Eloquent's own `date` cast writes `Y-m-d H:i:s`, which SQLite stores as
 * written, so the same day could be stored two ways and slip past the unique
 * index an upsert relies on.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @implements CastsAttributes<CarbonImmutable|null, DateTimeInterface|string|null>
 *
 * @internal
 */
class UtcDate implements CastsAttributes
{
	/**
	 * The stored format.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const FORMAT = 'Y-m-d';

	/**
	 * Whether the cast value is cached on the model. Not: CarbonImmutable can't be changed in place.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public bool $withoutObjectCaching = true;

	/**
	 * Reads the stored day as UTC midnight.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The model.
	 * @param  string                $key         The attribute.
	 * @param  mixed                 $value       The stored value.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @return CarbonImmutable|null The day, or null when none is stored.
	 */
	public function get( Model $model, string $key, mixed $value, array $attributes ): ?CarbonImmutable
	{
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( $value instanceof DateTimeInterface ) {
			return CarbonImmutable::instance( $value )->utc()->startOfDay();
		}

		return CarbonImmutable::createFromFormat( '!' . static::FORMAT, substr( (string) $value, 0, 10 ), 'UTC' );
	}

	/**
	 * Converts a value to the UTC day it falls on.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model                 $model       The model.
	 * @param  string                $key         The attribute.
	 * @param  mixed                 $value       A date, a date-time, or a date string.
	 * @param  array<string, mixed>  $attributes  The model's raw attributes.
	 *
	 * @throws InvalidArgumentException When the value isn't a date.
	 *
	 * @return string|null The day as `Y-m-d`, or null.
	 */
	public function set( Model $model, string $key, mixed $value, array $attributes ): ?string
	{
		if ( null === $value || '' === $value ) {
			return null;
		}

		return static::day( $value, $key );
	}

	/**
	 * Converts a value to the UTC day it falls on.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed   $value  A date, a date-time, or a date string.
	 * @param  string  $key    The attribute, for the error message.
	 *
	 * @throws InvalidArgumentException When the value isn't a date.
	 *
	 * @return string The day as `Y-m-d`.
	 */
	public static function day( mixed $value, string $key = 'date' ): string
	{
		$date = match ( true ) {
			$value instanceof DateTimeInterface => CarbonImmutable::instance( $value ),
			is_string( $value )                 => CarbonImmutable::parse( $value, 'UTC' ),
			default                             => throw new InvalidArgumentException(
				sprintf( 'The [%s] attribute must be a date or a date string; %s given.', $key, get_debug_type( $value ) ),
			),
		};

		return $date->utc()->format( static::FORMAT );
	}
}
