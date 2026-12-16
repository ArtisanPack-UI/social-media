<?php

/**
 * UnsentRequest.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells a connection failure that happened before the request left from one that may have reached the server.
 *
 * A write that never left can be retried even on a network with no
 * idempotency support, so network clients check this before reporting a
 * lost connection as ambiguous.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class UnsentRequest
{
	/**
	 * The curl error numbers that mean the request never left: resolve, connect, TLS handshake and proxy failures.
	 *
	 * The same set Guzzle 8 throws a ConnectException for.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	private const UNSENT_CURL_ERRORS = [ 5, 6, 7, 35, 51, 60, 83, 90, 91, 96, 97, 98, 101 ];

	/**
	 * curl's timeout error number, shared by connect and read timeouts.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	private const CURL_TIMEOUT = 28;

	/**
	 * Phrases in curl's message that mark a timeout as a connect timeout, before anything was sent.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private const CONNECT_TIMEOUT_PHRASES = [ 'connection timed out', 'connection timeout', 'connection time-out', 'resolving timed out', 'name lookup timed out', 'ssl connection timeout' ];

	/**
	 * Checks whether a connection failure happened before the request left.
	 *
	 * SafeHttp raises RequestNotSentException when its deadline runs out
	 * before dispatch. Otherwise Laravel wraps the Guzzle exception, and older
	 * Laravel 12 releases let it through unwrapped. Guzzle 7 puts curl's error
	 * number in its handler context; Guzzle 8 has none, so the `cURL error N:`
	 * prefix of the message is read instead. A connect timeout shares curl's
	 * timeout number with a read timeout, so it's told apart by Guzzle 8's
	 * ConnectTimeoutException or curl's message. When the cause can't be read,
	 * the request is assumed to have been sent.
	 *
	 * @since 1.0.0
	 *
	 * @param  Throwable  $exception  The failure: a ConnectionException or a Guzzle TransferException.
	 *
	 * @return bool Whether the server can't have received the request.
	 */
	public static function neverSent( Throwable $exception ): bool
	{
		if ( $exception instanceof RequestNotSentException ) {
			return true;
		}

		$transfer = $exception instanceof ConnectionException ? $exception->getPrevious() : $exception;

		if ( ! $transfer instanceof TransferException ) {
			return false;
		}

		if ( is_a( $transfer, 'GuzzleHttp\\Exception\\ConnectTimeoutException' ) ) {
			return true;
		}

		$errno = method_exists( $transfer, 'getHandlerContext' ) ? ( $transfer->getHandlerContext()['errno'] ?? null ) : null;

		if ( ! is_int( $errno ) && 1 === preg_match( '/^cURL error (\\d+):/', $transfer->getMessage(), $matches ) ) {
			$errno = (int) $matches[1];
		}

		if ( in_array( $errno, self::UNSENT_CURL_ERRORS, true ) ) {
			return true;
		}

		return self::CURL_TIMEOUT === $errno && Str::contains( $transfer->getMessage(), self::CONNECT_TIMEOUT_PHRASES, true );
	}
}
