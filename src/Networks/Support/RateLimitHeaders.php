<?php

/**
 * Rate-limit header parser.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Normalizes each network's rate-limit headers into seconds to wait.
 *
 * Headers are read in this order, and the first usable one wins:
 *
 * 1. `Retry-After`: delta seconds or an HTTP date
 * 2. `X-RateLimit-Reset`: an ISO 8601 time (Mastodon)
 * 3. `ratelimit-reset`: epoch seconds (Bluesky)
 *
 * The two reset headers accept either form, and a small number in them is
 * read as delta seconds, since other servers send them that way. Dates must
 * be an HTTP date or ISO 8601 with an explicit offset. Every wait is capped at
 * MAX_RETRY_AFTER.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class RateLimitHeaders
{
	/**
	 * The longest wait the parser reports, in seconds (one day).
	 *
	 * A broken or hostile server can send any value. Capping it keeps a job
	 * from being parked indefinitely, and rejecting non-finite numbers keeps
	 * an overflow from turning into an immediate retry.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_RETRY_AFTER = 86400;

	/**
	 * Numbers at or above this in a reset header are epoch seconds (September 2001).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	private const EPOCH_THRESHOLD = 1000000000;

	/**
	 * Gets the seconds to wait before retrying.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, list<string>|string>  $headers  Response headers, such as `Response::headers()`. Names are case-insensitive.
	 * @param  CarbonInterface|null                $now      The current time. Defaults to now.
	 *
	 * @return int|null Seconds to wait, never negative, or null when no header is usable.
	 */
	public static function retryAfter( array $headers, ?CarbonInterface $now = null ): ?int
	{
		$now     = ( $now ?? CarbonImmutable::now() )->toImmutable();
		$headers = self::normalize( $headers );

		foreach ( [ 'retry-after', 'x-ratelimit-reset', 'ratelimit-reset' ] as $name ) {
			if ( ! isset( $headers[ $name ] ) ) {
				continue;
			}

			$seconds = self::parse( $headers[ $name ], $now, 'retry-after' !== $name );

			if ( null !== $seconds ) {
				return $seconds;
			}
		}

		return null;
	}

	/**
	 * Lower-cases header names and keeps the first value of each.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, list<string>|string>  $headers  The raw headers.
	 *
	 * @return array<string, string> The normalized headers.
	 */
	private static function normalize( array $headers ): array
	{
		$normalized = [];

		foreach ( $headers as $name => $value ) {
			$first = is_array( $value ) ? reset( $value ) : $value;

			if ( is_scalar( $first ) ) {
				$normalized[ strtolower( (string) $name ) ] = trim( (string) $first );
			}
		}

		return $normalized;
	}

	/**
	 * Parses one header value into seconds from now.
	 *
	 * @since 1.0.0
	 *
	 * @param  string           $value       The header value.
	 * @param  CarbonImmutable  $now         The current time.
	 * @param  bool             $allowEpoch  Whether large numbers are epoch seconds.
	 *
	 * @return int|null Seconds to wait, or null when the value is unusable.
	 */
	private static function parse( string $value, CarbonImmutable $now, bool $allowEpoch ): ?int
	{
		if ( '' === $value ) {
			return null;
		}

		if ( is_numeric( $value ) ) {
			$number = (float) $value;

			if ( ! is_finite( $number ) ) {
				return null;
			}

			if ( $allowEpoch && $number >= self::EPOCH_THRESHOLD ) {
				$number -= $now->getTimestamp() + ( (int) $now->format( 'u' ) / 1000000 );
			}

			return self::clamp( $number );
		}

		$at = self::parseDate( $value );

		return null === $at ? null : self::clamp( $now->diffInSeconds( $at ) );
	}

	/**
	 * Parses an HTTP date or an ISO 8601 time with a valid explicit offset, and nothing else.
	 *
	 * Lenient parsing would accept relative phrases such as `tomorrow`, read
	 * against the real clock, so only these exact shapes are allowed. The
	 * weekday of an HTTP date is ignored, because PHP would otherwise move the
	 * date to match it.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $value  The header value.
	 *
	 * @return DateTimeImmutable|null The time, or null when the value isn't a supported date.
	 */
	private static function parseDate( string $value ): ?DateTimeImmutable
	{
		if ( 1 === preg_match( '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) \d{4} \d{2}:\d{2}:\d{2}) GMT$/', $value, $matches ) ) {
			$parsed = DateTimeImmutable::createFromFormat( '!d M Y H:i:s', $matches[1], new DateTimeZone( 'UTC' ) );
		} elseif ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/', $value, $matches ) ) {
			$format = isset( $matches[1] ) && '' !== $matches[1] ? '!Y-m-d\\TH:i:s.uP' : '!Y-m-d\\TH:i:sP';
			$parsed = DateTimeImmutable::createFromFormat( $format, $value );
		} else {
			return null;
		}

		if ( false === $parsed || false !== DateTimeImmutable::getLastErrors() ) {
			return null;
		}

		return $parsed;
	}

	/**
	 * Rounds a wait, computed with microsecond precision, up to whole seconds and keeps it between 0 and MAX_RETRY_AFTER.
	 *
	 * @since 1.0.0
	 *
	 * @param  float|int  $seconds  The raw wait.
	 *
	 * @return int The clamped wait.
	 */
	private static function clamp( float|int $seconds ): int
	{
		return (int) min( self::MAX_RETRY_AFTER, max( 0, ceil( $seconds ) ) );
	}
}
