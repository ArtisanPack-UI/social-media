<?php

/**
 * Base exception for network failures.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Every client and auth helper failure is a NetworkException.
 *
 * Each subclass answers one question for the caller: could this have posted?
 * RejectedException means it definitely didn't; AmbiguousException means a
 * write may have taken effect. `context` is for logs, so it must never hold a
 * token, secret or password.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
abstract class NetworkException extends RuntimeException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $message     Message ready to display.
	 * @param  string                $network     The network key.
	 * @param  string                $operation   The client or helper method that failed, such as `publish`.
	 * @param  int|null              $httpStatus  The HTTP status, when a response arrived.
	 * @param  array<string, mixed>  $context     Non-secret details for logging.
	 * @param  Throwable|null        $previous    The underlying exception.
	 */
	public function __construct(
		string $message,
		public readonly string $network,
		public readonly string $operation,
		public readonly ?int $httpStatus = null,
		public readonly array $context = [],
		?Throwable $previous = null,
	) {
		parent::__construct( $message, 0, $previous );
	}
}
