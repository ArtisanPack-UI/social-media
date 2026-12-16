<?php

/**
 * Scripted fake network failure.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A failure a FakeSocialNetwork throws instead of answering a call.
 *
 * Each failure becomes the real exception class a network client throws, so
 * code under test handles it exactly as it would a real network's.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class FakeFailure
{
	/**
	 * A definite rejection: RejectedException.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const REJECTED = 'rejected';

	/**
	 * A rate limit: RateLimitedException.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const RATE_LIMITED = 'rate_limited';

	/**
	 * Invalid or revoked credentials: AuthenticationException.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const AUTHENTICATION = 'authentication';

	/**
	 * A write that may have taken effect: AmbiguousException.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const AMBIGUOUS = 'ambiguous';

	/**
	 * Creates the failure. Use the named constructors.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $kind        One of the kind constants.
	 * @param  string                $message     The exception message.
	 * @param  bool                  $retryable   Whether a rejection may be retried.
	 * @param  int|null              $httpStatus  The HTTP status the exception reports.
	 * @param  int|null              $retryAfter  Seconds to wait out a rate limit.
	 * @param  CarbonImmutable|null  $retryAt     When a rate limit resets.
	 * @param  bool                  $landed      Whether an ambiguous publish took effect anyway.
	 */
	private function __construct(
		public string $kind,
		public string $message,
		public bool $retryable = false,
		public ?int $httpStatus = null,
		public ?int $retryAfter = null,
		public ?CarbonImmutable $retryAt = null,
		public bool $landed = false,
	) {
	}

	/**
	 * A request the network refused, such as a validation error.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $message     The exception message.
	 * @param  bool      $retryable   Whether the caller may retry, as after a transport failure.
	 * @param  int|null  $httpStatus  The HTTP status.
	 *
	 * @return self The failure.
	 */
	public static function rejected( string $message = 'The network rejected the request.', bool $retryable = false, ?int $httpStatus = 422 ): self
	{
		return new self( self::REJECTED, $message, retryable: $retryable, httpStatus: $httpStatus );
	}

	/**
	 * A rate limit. Give the wait in seconds, the reset time, or neither for the default wait.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null              $retryAfter  Seconds until the limit resets.
	 * @param  CarbonInterface|null  $retryAt     When the limit resets, such as a daily cap.
	 * @param  string                $message     The exception message.
	 *
	 * @return self The failure.
	 */
	public static function rateLimited( ?int $retryAfter = null, ?CarbonInterface $retryAt = null, string $message = 'The network rate limit was reached.' ): self
	{
		return new self(
			self::RATE_LIMITED,
			$message,
			retryable: true,
			httpStatus: 429,
			retryAfter: $retryAfter,
			retryAt: $retryAt?->toImmutable()->utc(),
		);
	}

	/**
	 * Credentials the network no longer accepts.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $message     The exception message.
	 * @param  int|null  $httpStatus  The HTTP status.
	 *
	 * @return self The failure.
	 */
	public static function authentication( string $message = 'The account\'s credentials were rejected.', ?int $httpStatus = 401 ): self
	{
		return new self( self::AUTHENTICATION, $message, httpStatus: $httpStatus );
	}

	/**
	 * A publish whose outcome is unknown, such as a timeout after sending.
	 *
	 * Only publish and publishReply can fail this way. With `$landed`, the post is
	 * created on the fake network before the exception is thrown, so a retry
	 * exercises the network's idempotency guarantee.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool      $landed      Whether the post was created despite the failure.
	 * @param  string    $message     The exception message.
	 * @param  int|null  $httpStatus  The HTTP status, such as 503, or null for a timeout.
	 *
	 * @return self The failure.
	 */
	public static function ambiguous( bool $landed = false, string $message = 'The network did not confirm the post.', ?int $httpStatus = null ): self
	{
		return new self( self::AMBIGUOUS, $message, httpStatus: $httpStatus, landed: $landed );
	}

	/**
	 * Checks whether this is an ambiguous failure.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the failure is ambiguous.
	 */
	public function isAmbiguous(): bool
	{
		return self::AMBIGUOUS === $this->kind;
	}

	/**
	 * Builds the exception to throw.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network    The network key.
	 * @param  string  $operation  The client method that failed.
	 *
	 * @return NetworkException The exception.
	 */
	public function toException( string $network, string $operation ): NetworkException
	{
		return match ( $this->kind ) {
			self::RATE_LIMITED   => new RateLimitedException( $this->message, $network, $operation, $this->retryAfter, $this->retryAt, $this->httpStatus ),
			self::AUTHENTICATION => new AuthenticationException( $this->message, $network, $operation, $this->httpStatus ),
			self::AMBIGUOUS      => new AmbiguousException( $this->message, $network, $operation, $this->httpStatus ),
			default              => new RejectedException( $this->message, $network, $operation, $this->retryable, $this->httpStatus ),
		};
	}
}
