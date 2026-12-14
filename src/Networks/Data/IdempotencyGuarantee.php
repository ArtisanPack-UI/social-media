<?php

/**
 * IdempotencyGuarantee value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * How long a network honors a repeated publish with the same idempotency key.
 *
 * An ambiguous publish may be retried while covers() holds for the segment's
 * first attempt. Mastodon keeps keys for about an hour, Bluesky's record keys
 * make retries safe forever, and Tumblr offers no guarantee.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class IdempotencyGuarantee
{
	/**
	 * Creates the guarantee. Use the named constructors.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null  $seconds  The window in seconds, or null when it never ends.
	 */
	private function __construct( public ?int $seconds )
	{
	}

	/**
	 * A network that doesn't deduplicate: an ambiguous publish is never safe to retry.
	 *
	 * @since 1.0.0
	 *
	 * @return self The guarantee.
	 */
	public static function none(): self
	{
		return new self( 0 );
	}

	/**
	 * A network that deduplicates for a limited time after the first attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $seconds  The window in seconds.
	 *
	 * @throws InvalidArgumentException When the window is negative.
	 *
	 * @return self The guarantee.
	 */
	public static function forSeconds( int $seconds ): self
	{
		if ( $seconds < 0 ) {
			throw new InvalidArgumentException( 'An idempotency window cannot be negative.' );
		}

		return new self( $seconds );
	}

	/**
	 * A network where a repeated publish is always safe.
	 *
	 * @since 1.0.0
	 *
	 * @return self The guarantee.
	 */
	public static function permanent(): self
	{
		return new self( null );
	}

	/**
	 * Checks whether a retry at `$now` is still deduplicated.
	 *
	 * Elapsed time is compared with microsecond precision, and the window is
	 * half-open: a retry exactly `$seconds` after the first attempt is no
	 * longer covered. A zero window covers nothing, even when
	 * clock skew puts `$now` before the first attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface  $firstAttemptAt  When the segment was first sent.
	 * @param  CarbonInterface  $now             The time of the retry.
	 *
	 * @return bool Whether the retry is safe.
	 */
	public function covers( CarbonInterface $firstAttemptAt, CarbonInterface $now ): bool
	{
		if ( null === $this->seconds ) {
			return true;
		}

		if ( 0 === $this->seconds ) {
			return false;
		}

		return $firstAttemptAt->diffInSeconds( $now ) < $this->seconds;
	}
}
