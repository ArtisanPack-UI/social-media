<?php

/**
 * BlueskyApi.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsentRequest;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Calls XRPC methods on a PDS and classifies their failures.
 *
 * Every request goes through SafeHttp, because the PDS comes from the
 * account's DID document (0001). Failures become the package's network exceptions:
 *
 * - A SafeHttp refusal is a non-retryable RejectedException, except a host that doesn't resolve (retryable, since nothing was sent) and an oversized response to a record write (ambiguous, since that request was sent).
 * - A connection that was never made (DNS, connect or TLS failure, a connect timeout, or a deadline spent before sending) is a retryable RejectedException, even for a record write.
 * - Any other connection failure or timeout (Laravel's ConnectionException, or a Guzzle transfer exception from older Laravel 12 releases) is an AmbiguousException for a record write, and a retryable RejectedException otherwise.
 * - 429 is a RateLimitedException, timed from `ratelimit-reset` (epoch seconds) or `Retry-After`.
 * - 401, and a 400 whose XRPC error is a session error such as `ExpiredToken`, is an AuthenticationException.
 * - 408 and 5xx are ambiguous for a record write, and retryable otherwise.
 * - Any other status is a non-retryable RejectedException carrying the XRPC `error` and `message`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class BlueskyApi
{
	/**
	 * The longest error text from the server kept in a message.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_ERROR_LENGTH = 300;

	/**
	 * XRPC errors that mean the session can't be used, so the account must refresh or reconnect.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const AUTH_ERRORS = [ 'ExpiredToken', 'InvalidToken', 'AuthenticationRequired', 'AuthMissing', 'AccountTakedown', 'AccountDeactivated' ];

	/**
	 * Creates the API.
	 *
	 * @since 1.0.0
	 *
	 * @param  SafeHttp  $http  The outbound guard.
	 */
	public function __construct( protected SafeHttp $http )
	{
	}

	/**
	 * Gets a URL's host, with its port when it has one.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The URL.
	 *
	 * @return string The host, or an empty string when the URL has none.
	 */
	public static function hostOf( string $url ): string
	{
		$host = parse_url( $url, PHP_URL_HOST );
		$port = parse_url( $url, PHP_URL_PORT );

		if ( ! is_string( $host ) ) {
			return '';
		}

		return is_int( $port ) ? $host . ':' . $port : $host;
	}

	/**
	 * Builds a query string, repeating the key for each value of a list, as XRPC expects.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, list<scalar>|scalar|null>  $query  The parameters. Null values are left out.
	 *
	 * @return string The query, without the `?`.
	 */
	public static function query( array $query ): string
	{
		$pairs = [];

		foreach ( $query as $key => $value ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $item ) {
				if ( null !== $item ) {
					$pairs[] = rawurlencode( $key ) . '=' . rawurlencode( is_bool( $item ) ? ( $item ? 'true' : 'false' ) : (string) $item );
				}
			}
		}

		return implode( '&', $pairs );
	}

	/**
	 * Gets the SafeHttp guard the API sends through.
	 *
	 * @since 1.0.0
	 *
	 * @return SafeHttp The guard.
	 */
	public function http(): SafeHttp
	{
		return $this->http;
	}

	/**
	 * Calls an XRPC method and returns its successful response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                                   $method      `GET` for a query, `POST` for a procedure.
	 * @param  string                                   $serviceUrl  The PDS URL, `https://host`.
	 * @param  string                                   $nsid        The method's NSID, such as `com.atproto.repo.createRecord`.
	 * @param  string                                   $operation   The operation, for the exception.
	 * @param  array<string, mixed>                     $options     SafeHttp options, such as `json`, `body`, `headers` and `timeout`.
	 * @param  string|null                              $token       The bearer token, when the call needs one.
	 * @param  bool                                     $posting     Whether the request may create a post, so a lost response is ambiguous.
	 * @param  array<string, list<scalar>|scalar|null>  $query       Query parameters.
	 *
	 * @throws AmbiguousException When a post may have been created.
	 * @throws RejectedException  When the request definitely failed.
	 *
	 * @return Response The 2xx response.
	 */
	public function call( string $method, string $serviceUrl, string $nsid, string $operation, #[SensitiveParameter] array $options = [], #[SensitiveParameter] ?string $token = null, bool $posting = false, array $query = [] ): Response
	{
		$host    = static::hostOf( $serviceUrl );
		$headers = [ 'Accept' => 'application/json' ];
		$url     = rtrim( $serviceUrl, '/' ) . '/xrpc/' . $nsid;

		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		if ( [] !== $query ) {
			$url .= '?' . static::query( $query );
		}

		$options['headers'] = array_merge( $headers, is_array( $options['headers'] ?? null ) ? $options['headers'] : [] );

		try {
			$response = $this->http->send( $method, $url, $options );
		} catch ( UnsafeRequestException $exception ) {
			throw $this->unsafe( $exception, $host, $operation, $posting );
		} catch ( ConnectionException|TransferException $exception ) {
			$message = __( 'The connection to :host failed or timed out.', [ 'host' => $host ] );
			$context = [ 'host' => $host ];

			if ( $posting && ! UnsentRequest::neverSent( $exception ) ) {
				throw new AmbiguousException( $message, Network::BLUESKY, $operation, null, $context, $exception );
			}

			throw new RejectedException( $message, Network::BLUESKY, $operation, true, null, $context, $exception );
		}

		if ( $response->successful() ) {
			return $response;
		}

		throw $this->failure( $response, $host, $operation, $posting );
	}

	/**
	 * Decodes a successful response's JSON object.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The response.
	 * @param  string    $host       The PDS host, for the message.
	 * @param  string    $operation  The operation, for the exception.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @throws AmbiguousException When a post may have been created but the body can't be read.
	 * @throws RejectedException  When the body isn't a JSON object.
	 *
	 * @return array<array-key, mixed> The decoded body.
	 */
	public function json( Response $response, string $host, string $operation, bool $posting = false ): array
	{
		$data = json_decode( $response->body(), true );

		if ( is_array( $data ) ) {
			return $data;
		}

		$message = __( ':host sent a response that could not be read.', [ 'host' => $host ] );

		if ( $posting ) {
			throw new AmbiguousException( $message, Network::BLUESKY, $operation, $response->status(), [ 'host' => $host ] );
		}

		throw new RejectedException( $message, Network::BLUESKY, $operation, true, $response->status(), [ 'host' => $host ] );
	}

	/**
	 * Reads the XRPC error name from an exception this API threw.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkException  $exception  The exception.
	 *
	 * @return string|null The `error` field, such as `RecordNotFound`.
	 */
	public static function errorName( NetworkException $exception ): ?string
	{
		$name = $exception->context['xrpc_error'] ?? null;

		return is_string( $name ) ? $name : null;
	}

	/**
	 * Builds the exception for a session the PDS reports as not active.
	 *
	 * A PDS still answers `createSession`, `refreshSession` and `getSession`
	 * for a deactivated, suspended or taken-down account, with `active: false`,
	 * but refuses every write. An account that moved to another PDS is
	 * deactivated on the old one.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $session    The decoded session response.
	 * @param  string                   $host       The PDS host.
	 * @param  string                   $operation  The operation.
	 *
	 * @return AuthenticationException The exception to throw.
	 */
	public static function inactive( array $session, string $host, string $operation ): AuthenticationException
	{
		$status  = is_string( $session['status'] ?? null ) ? $session['status'] : null;
		$message = match ( $status ) {
			'deactivated'            => __( 'The Bluesky account is deactivated on :host. Reactivate it, or reconnect it if it moved to another server.', [ 'host' => $host ] ),
			'suspended', 'takendown' => __( 'The Bluesky account is suspended or taken down on :host.', [ 'host' => $host ] ),
			default                  => __( 'The Bluesky account is not active on :host.', [ 'host' => $host ] ),
		};

		return new AuthenticationException( $message, Network::BLUESKY, $operation, null, [ 'host' => $host, 'xrpc_error' => 'AccountInactive', 'status' => $status ] );
	}

	/**
	 * Classifies a SafeHttp refusal.
	 *
	 * @since 1.0.0
	 *
	 * @param  UnsafeRequestException  $exception  The refusal.
	 * @param  string                  $host       The PDS host.
	 * @param  string                  $operation  The operation.
	 * @param  bool                    $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function unsafe( UnsafeRequestException $exception, string $host, string $operation, bool $posting ): NetworkException
	{
		$context = [ 'host' => $exception->host ?? $host, 'reason' => $exception->reason ];

		if ( $posting && UnsafeRequestException::RESPONSE_TOO_LARGE === $exception->reason ) {
			return new AmbiguousException( $exception->getMessage(), Network::BLUESKY, $operation, null, $context, $exception );
		}

		$retryable = UnsafeRequestException::UNRESOLVABLE_HOST === $exception->reason;

		return new RejectedException( $exception->getMessage(), Network::BLUESKY, $operation, $retryable, null, $context, $exception );
	}

	/**
	 * Classifies an error response.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The non-2xx response.
	 * @param  string    $host       The PDS host.
	 * @param  string    $operation  The operation.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function failure( Response $response, string $host, string $operation, bool $posting ): NetworkException
	{
		$status          = $response->status();
		[ $name, $text ] = $this->errorParts( $response );
		$context         = array_filter( [ 'host' => $host, 'xrpc_error' => $name, 'error' => $text ], static fn ( ?string $value ): bool => null !== $value );
		$message         = null === $text
			? __( ':host refused the request (HTTP :status).', [ 'host' => $host, 'status' => $status ] )
			: __( ':host refused the request (HTTP :status): :error', [ 'host' => $host, 'status' => $status, 'error' => $text ] );

		if ( 429 === $status ) {
			return new RateLimitedException(
				__( ':host is rate limiting requests.', [ 'host' => $host ] ),
				Network::BLUESKY,
				$operation,
				RateLimitHeaders::retryAfter( $response->headers() ),
				null,
				$status,
				$context,
			);
		}

		if ( 401 === $status || ( 400 === $status && in_array( $name, self::AUTH_ERRORS, true ) ) ) {
			return new AuthenticationException( $message, Network::BLUESKY, $operation, $status, $context );
		}

		if ( 408 === $status || $status >= 500 ) {
			return $posting
				? new AmbiguousException( $message, Network::BLUESKY, $operation, $status, $context )
				: new RejectedException( $message, Network::BLUESKY, $operation, true, $status, $context );
		}

		return new RejectedException( $message, Network::BLUESKY, $operation, false, $status, $context );
	}

	/**
	 * Reads the XRPC error name and text from an error response.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response  The response.
	 *
	 * @return array{0: string|null, 1: string|null} The `error` name, and the `error` and `message` joined on one line without control characters, cut to MAX_ERROR_LENGTH.
	 */
	protected function errorParts( Response $response ): array
	{
		$data = json_decode( $response->body(), true );

		if ( ! is_array( $data ) ) {
			return [ null, null ];
		}

		$parts = [];

		foreach ( [ 'error', 'message' ] as $key ) {
			$text = is_string( $data[ $key ] ?? null ) ? trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', $data[ $key ] ) ) : '';

			if ( '' !== $text && ! in_array( $text, $parts, true ) ) {
				$parts[] = $text;
			}
		}

		$name = is_string( $data['error'] ?? null ) && 1 === preg_match( '/^[A-Za-z][A-Za-z0-9]{0,63}$/', $data['error'] ) ? $data['error'] : null;

		return [ $name, [] === $parts ? null : Str::limit( implode( ': ', $parts ), self::MAX_ERROR_LENGTH ) ];
	}
}
