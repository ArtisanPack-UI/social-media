<?php

/**
 * Unsafe request exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

use RuntimeException;

/**
 * Thrown when SafeHttp refuses a URL, a redirect or a response.
 *
 * SafeHttp knows nothing about networks, so network clients catch this and
 * rethrow it as their own exception, usually a non-retryable
 * RejectedException. The message is safe to show an admin: it names the host,
 * never the path or query.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class UnsafeRequestException extends RuntimeException
{
	/**
	 * The URL isn't an https URL SafeHttp can use.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const INVALID_URL = 'invalid_url';

	/**
	 * The host name doesn't resolve.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const UNRESOLVABLE_HOST = 'unresolvable_host';

	/**
	 * The host is, or resolves to, a private, loopback, link-local or reserved address.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PRIVATE_ADDRESS = 'private_address';

	/**
	 * The host had to be resolved, but the connection can't be pinned to the checked address.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PIN_UNAVAILABLE = 'pin_unavailable';

	/**
	 * The response redirected more times than allowed.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TOO_MANY_REDIRECTS = 'too_many_redirects';

	/**
	 * The response body is larger than allowed.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const RESPONSE_TOO_LARGE = 'response_too_large';

	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $message  An admin-safe message.
	 * @param  string       $reason   One of the reason constants.
	 * @param  string|null  $host     The host the request was for, when known.
	 */
	public function __construct( string $message, public readonly string $reason, public readonly ?string $host = null )
	{
		parent::__construct( $message );
	}

	/**
	 * Creates the exception for a URL SafeHttp can't use.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $why   Why, as an admin-safe sentence.
	 * @param  string|null  $host  The host, when one was found.
	 *
	 * @return self The exception.
	 */
	public static function invalidUrl( string $why, ?string $host = null ): self
	{
		return new self( $why, self::INVALID_URL, $host );
	}

	/**
	 * Creates the exception for a host that doesn't resolve.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return self The exception.
	 */
	public static function unresolvable( string $host ): self
	{
		return new self( __( 'The host :host could not be found.', [ 'host' => $host ] ), self::UNRESOLVABLE_HOST, $host );
	}

	/**
	 * Creates the exception for a host on a private or reserved address.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return self The exception.
	 */
	public static function privateAddress( string $host ): self
	{
		return new self( __( 'The host :host is on a private or reserved network address, so it can\'t be contacted.', [ 'host' => $host ] ), self::PRIVATE_ADDRESS, $host );
	}

	/**
	 * Creates the exception for a host that can't be contacted without an address pin.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return self The exception.
	 */
	public static function pinUnavailable( string $host ): self
	{
		return new self( __( 'The host :host can\'t be contacted safely because the PHP curl extension is not installed.', [ 'host' => $host ] ), self::PIN_UNAVAILABLE, $host );
	}

	/**
	 * Creates the exception for a pinned request whose transport connected somewhere else, or can't say where.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return self The exception.
	 */
	public static function pinUnverified( string $host ): self
	{
		return new self( __( 'The host :host can\'t be contacted safely because the HTTP transport didn\'t connect to the checked address.', [ 'host' => $host ] ), self::PIN_UNAVAILABLE, $host );
	}

	/**
	 * Creates the exception for too many redirects.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host that sent the last redirect.
	 * @param  int     $max   The redirect limit.
	 *
	 * @return self The exception.
	 */
	public static function tooManyRedirects( string $host, int $max ): self
	{
		return new self(
			trans_choice( 'The request to :host redirected more than :max time.|The request to :host redirected more than :max times.', $max, [ 'host' => $host, 'max' => $max ] ),
			self::TOO_MANY_REDIRECTS,
			$host,
		);
	}

	/**
	 * Creates the exception for a response body over the limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host      The host that sent the response.
	 * @param  int     $maxBytes  The limit, in bytes.
	 *
	 * @return self The exception.
	 */
	public static function tooLarge( string $host, int $maxBytes ): self
	{
		return new self(
			__( 'The response from :host is larger than the :limit byte limit.', [ 'host' => $host, 'limit' => number_format( $maxBytes ) ] ),
			self::RESPONSE_TOO_LARGE,
			$host,
		);
	}
}
