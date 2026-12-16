<?php

/**
 * Rate limited network request exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The network refused the request because of a rate limit. Always retryable.
 *
 * Give whichever of `retryAfter` and `retryAt` the network reported; the
 * other is derived from it, rounding any fraction of a second up. With neither, the retry waits DEFAULT_RETRY_AFTER
 * seconds. Tumblr's daily post cap sets `retryAt` to the cap's reset time.
 * The wait is capped at RateLimitHeaders::MAX_RETRY_AFTER, and a `retryAt`
 * beyond the cap is moved back to it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RateLimitedException extends RejectedException
{
	/**
	 * Seconds to wait when the network reports no reset time.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DEFAULT_RETRY_AFTER = 60;

	/**
	 * Seconds until the request may be retried.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public readonly int $retryAfter;

	/**
	 * When the request may be retried.
	 *
	 * @since 1.0.0
	 *
	 * @var CarbonImmutable
	 */
	public readonly CarbonImmutable $retryAt;

	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $message     Message ready to display.
	 * @param  string                $network     The network key.
	 * @param  string                $operation   The client or helper method that failed.
	 * @param  int|null              $retryAfter  Seconds until a retry is allowed.
	 * @param  CarbonImmutable|null  $retryAt     When a retry is allowed.
	 * @param  int|null              $httpStatus  The HTTP status, when a response arrived.
	 * @param  array<string, mixed>  $context     Non-secret details for logging.
	 * @param  Throwable|null        $previous    The underlying exception.
	 */
	public function __construct(
		string $message,
		string $network,
		string $operation,
		?int $retryAfter = null,
		?CarbonImmutable $retryAt = null,
		?int $httpStatus = 429,
		array $context = [],
		?Throwable $previous = null,
	) {
		parent::__construct( $message, $network, $operation, true, $httpStatus, $context, $previous );

		$now = CarbonImmutable::now( 'UTC' );

		if ( null === $retryAfter ) {
			$retryAfter = null === $retryAt
				? self::DEFAULT_RETRY_AFTER
				: (int) min( RateLimitHeaders::MAX_RETRY_AFTER, max( 0, ceil( $now->diffInSeconds( $retryAt ) ) ) );
		}

		$this->retryAfter = min( RateLimitHeaders::MAX_RETRY_AFTER, max( 0, $retryAfter ) );
		$latest           = $now->addSeconds( RateLimitHeaders::MAX_RETRY_AFTER );

		$this->retryAt = null === $retryAt || $retryAt->greaterThan( $latest )
			? $now->addSeconds( $this->retryAfter )
			: $retryAt;
	}
}
