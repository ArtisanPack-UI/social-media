<?php

/**
 * Rejected network request exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

use Throwable;

/**
 * The request definitely did not take effect.
 *
 * Retryable: a 429, or a transport failure before the request was sent.
 * Not retryable: validation (400, 422), permission or suspension (403), a
 * missing reply parent (404) and authentication failures.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RejectedException extends NetworkException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $message     Message ready to display.
	 * @param  string                $network     The network key.
	 * @param  string                $operation   The client or helper method that failed.
	 * @param  bool                  $retryable   Whether the same request may succeed later.
	 * @param  int|null              $httpStatus  The HTTP status, when a response arrived.
	 * @param  array<string, mixed>  $context     Non-secret details for logging.
	 * @param  Throwable|null        $previous    The underlying exception.
	 */
	public function __construct(
		string $message,
		string $network,
		string $operation,
		public readonly bool $retryable = false,
		?int $httpStatus = null,
		array $context = [],
		?Throwable $previous = null,
	) {
		parent::__construct( $message, $network, $operation, $httpStatus, $context, $previous );
	}
}
