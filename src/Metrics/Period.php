<?php

/**
 * Period value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Casts\UtcDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A run of whole UTC days, both ends included, that the metrics rollups read.
 *
 * Account snapshots are stored per UTC day, so periods are UTC days too. The
 * host converts them to the site's timezone for display.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class Period
{
	/**
	 * Creates the period.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $start  The first day, at UTC midnight.
	 * @param  CarbonImmutable  $end    The last day, at UTC midnight.
	 */
	private function __construct(
		public CarbonImmutable $start,
		public CarbonImmutable $end,
	) {
	}

	/**
	 * Creates a period from the UTC day of one date to the UTC day of another.
	 *
	 * @since 1.0.0
	 *
	 * @param  DateTimeInterface|string  $from  A date, a date-time, or a date string in the first day.
	 * @param  DateTimeInterface|string  $to    A date, a date-time, or a date string in the last day.
	 *
	 * @throws InvalidArgumentException When the last day is before the first.
	 *
	 * @return self The period.
	 */
	public static function between( DateTimeInterface|string $from, DateTimeInterface|string $to ): self
	{
		$start = static::day( $from, 'from' );
		$end   = static::day( $to, 'to' );

		if ( $end->lessThan( $start ) ) {
			throw new InvalidArgumentException( sprintf( 'The period ends (%s) before it starts (%s).', $end->toDateString(), $start->toDateString() ) );
		}

		return new self( $start, $end );
	}

	/**
	 * Creates the period of the last few UTC days, ending today.
	 *
	 * @since 1.0.0
	 *
	 * @param  int                     $days   How many days, at least 1. Today counts as one.
	 * @param  DateTimeInterface|null  $today  The last day. Defaults to today in UTC.
	 *
	 * @throws InvalidArgumentException When fewer than 1 day is asked for.
	 *
	 * @return self The period.
	 */
	public static function lastDays( int $days, ?DateTimeInterface $today = null ): self
	{
		if ( $days < 1 ) {
			throw new InvalidArgumentException( sprintf( 'A period must cover at least 1 day; %d given.', $days ) );
		}

		$end = static::day( $today ?? CarbonImmutable::now( 'UTC' ), 'today' );

		return new self( $end->subDays( $days - 1 ), $end );
	}

	/**
	 * Gets the first instant of the period.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable The first day at UTC midnight.
	 */
	public function startsAt(): CarbonImmutable
	{
		return $this->start;
	}

	/**
	 * Gets the first instant after the period, for a half-open `>= startsAt() AND < endsBefore()` range.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable The day after the last, at UTC midnight.
	 */
	public function endsBefore(): CarbonImmutable
	{
		return $this->end->addDay();
	}

	/**
	 * Gets how many days the period covers.
	 *
	 * @since 1.0.0
	 *
	 * @return int The number of days, at least 1.
	 */
	public function days(): int
	{
		return (int) $this->start->diffInDays( $this->end ) + 1;
	}

	/**
	 * Converts a value to the UTC day it falls on.
	 *
	 * @since 1.0.0
	 *
	 * @param  DateTimeInterface|string  $value  The value.
	 * @param  string                    $name   The argument, for the error message.
	 *
	 * @throws InvalidArgumentException When the value isn't a date.
	 *
	 * @return CarbonImmutable The day at UTC midnight.
	 */
	private static function day( DateTimeInterface|string $value, string $name ): CarbonImmutable
	{
		return CarbonImmutable::createFromFormat( '!' . UtcDate::FORMAT, UtcDate::day( $value, $name ), 'UTC' );
	}
}
