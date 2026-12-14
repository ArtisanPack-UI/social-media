<?php

/**
 * Authentication failure exception.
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
 * The stored credentials are invalid or revoked. Never retryable as-is: the
 * caller attempts one refresh and then marks the account as needing reconnection.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AuthenticationException extends RejectedException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $message     Message ready to display.
	 * @param  string                $network     The network key.
	 * @param  string                $operation   The client or helper method that failed.
	 * @param  int|null              $httpStatus  The HTTP status, when a response arrived.
	 * @param  array<string, mixed>  $context     Non-secret details for logging.
	 * @param  Throwable|null        $previous    The underlying exception.
	 */
	public function __construct(
		string $message,
		string $network,
		string $operation,
		?int $httpStatus = 401,
		array $context = [],
		?Throwable $previous = null,
	) {
		parent::__construct( $message, $network, $operation, false, $httpStatus, $context, $previous );
	}
}
