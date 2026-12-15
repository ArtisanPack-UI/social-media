<?php

/**
 * TumblrApi.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Sends requests to the Tumblr API and classifies their failures.
 *
 * Tumblr has no idempotency support, so an ambiguous post fails its target
 * for good (0001). The classification therefore works hard to tell "never
 * sent" from "may have posted":
 *
 * - A connection that was never made (DNS, connect or TLS failure, or a connect timeout) is a retryable RejectedException, even for a post.
 * - Any other connection failure or timeout is an AmbiguousException for a post, and a retryable RejectedException otherwise.
 * - 429, and 403 with subcode 8023 (daily posts) or 8004 (daily images), are a RateLimitedException. The daily caps are timed to Tumblr's next midnight.
 * - 401, and an OAuth `invalid_grant` or `invalid_client`, are an AuthenticationException.
 * - 503 means posting is switched off, so it's retryable and never ambiguous.
 * - 408 and other 5xx responses are ambiguous for a post, and retryable otherwise.
 * - Any other status is a non-retryable RejectedException carrying Tumblr's error text.
 *
 * Requests go through SafeHttp for its timeouts, response cap and credential
 * hygiene, although api.tumblr.com is a fixed host.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TumblrApi
{
	/**
	 * The API's base URL.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const BASE_URL = 'https://api.tumblr.com';

	/**
	 * Where users are sent to authorize an app.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const AUTHORIZE_URL = 'https://www.tumblr.com/oauth2/authorize';

	/**
	 * The User-Agent sent with every request. Tumblr requires one, and the same one every time.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const USER_AGENT = 'ArtisanPackUI-SocialMedia/1.0';

	/**
	 * The error subcodes for Tumblr's daily caps: 8023 for posts, 8004 for uploaded images.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	public const DAILY_LIMIT_CODES = [ 8023, 8004 ];

	/**
	 * The time zone Tumblr's daily limits reset in, at midnight.
	 *
	 * The docs say the limits are "per calendar day" on Tumblr's clocks; the
	 * `reset_at` in their `/v2/user/limits` example is midnight US Eastern.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DAILY_RESET_TIMEZONE = 'America/New_York';

	/**
	 * The longest error text from Tumblr kept in a message.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_ERROR_LENGTH = 300;

	/**
	 * The curl error numbers that mean the request never left: resolve, connect, TLS handshake and proxy failures.
	 *
	 * The same set Guzzle 8 throws a ConnectException for.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	protected const UNSENT_CURL_ERRORS = [ 5, 6, 7, 35, 51, 60, 83, 90, 91, 96, 97, 98, 101 ];

	/**
	 * curl's timeout error number, shared by connect and read timeouts.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const CURL_TIMEOUT = 28;

	/**
	 * Phrases in curl's message that mark a timeout as a connect timeout, before anything was sent.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected const CONNECT_TIMEOUT_PHRASES = [ 'connection timed out', 'connection timeout', 'connection time-out', 'resolving timed out', 'name lookup timed out', 'ssl connection timeout' ];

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
	 * Gets when Tumblr's daily limits next reset.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable|null  $now  The current time. Defaults to now.
	 *
	 * @return CarbonImmutable The next midnight in DAILY_RESET_TIMEZONE, in UTC.
	 */
	public static function nextDailyReset( ?CarbonImmutable $now = null ): CarbonImmutable
	{
		return ( $now ?? CarbonImmutable::now() )
			->setTimezone( self::DAILY_RESET_TIMEZONE )
			->addDay()
			->startOfDay()
			->utc();
	}

	/**
	 * Sends a request and returns its successful response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $method     The HTTP method.
	 * @param  string                $path       The path, starting with `/`, and any query.
	 * @param  string                $operation  The operation, for the exception.
	 * @param  array<string, mixed>  $options    SafeHttp options, such as `json`, `form_params`, `multipart`, `query` and `headers`.
	 * @param  string|null           $token      The access token, when the call needs one.
	 * @param  bool                  $posting    Whether the request may create a post, so a lost response is ambiguous.
	 *
	 * @throws AmbiguousException When a post may have been created.
	 * @throws RejectedException  When the request definitely failed.
	 *
	 * @return Response The 2xx response.
	 */
	public function send( string $method, string $path, string $operation, array $options = [], ?string $token = null, bool $posting = false ): Response
	{
		$headers = [ 'Accept' => 'application/json', 'User-Agent' => self::USER_AGENT ];

		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$options['headers'] = array_merge( $headers, is_array( $options['headers'] ?? null ) ? $options['headers'] : [] );

		try {
			$response = $this->http->send( $method, self::BASE_URL . $path, $options );
		} catch ( UnsafeRequestException $exception ) {
			throw $this->refused( $exception, $operation, $posting );
		} catch ( ConnectionException $exception ) {
			$message = __( 'The connection to Tumblr failed or timed out.' );

			if ( $posting && ! static::neverSent( $exception ) ) {
				throw new AmbiguousException( $message, Network::TUMBLR, $operation, null, [], $exception );
			}

			throw new RejectedException( $message, Network::TUMBLR, $operation, true, null, [], $exception );
		}

		if ( $response->successful() ) {
			return $response;
		}

		throw $this->failure( $response, $operation, $posting );
	}

	/**
	 * Decodes a successful response's JSON body.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The response.
	 * @param  string    $operation  The operation, for the exception.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @throws AmbiguousException When a post may have been created but the body can't be read.
	 * @throws RejectedException  When the body isn't a JSON object or array.
	 *
	 * @return array<array-key, mixed> The decoded body.
	 */
	public function json( Response $response, string $operation, bool $posting = false ): array
	{
		$data = json_decode( $response->body(), true );

		if ( is_array( $data ) ) {
			return $data;
		}

		throw $this->unreadable( $response, $operation, $posting );
	}

	/**
	 * Decodes a successful response and returns its `response` object, unwrapping Tumblr's `{meta, response}` envelope.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The response.
	 * @param  string    $operation  The operation, for the exception.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @throws AmbiguousException When a post may have been created but the body can't be read.
	 * @throws RejectedException  When the body has no `response` object.
	 *
	 * @return array<array-key, mixed> The `response` object.
	 */
	public function envelope( Response $response, string $operation, bool $posting = false ): array
	{
		$data = $this->json( $response, $operation, $posting );

		if ( is_array( $data['response'] ?? null ) ) {
			return $data['response'];
		}

		throw $this->unreadable( $response, $operation, $posting );
	}

	/**
	 * Checks whether a connection failure happened before the request left.
	 *
	 * SafeHttp raises RequestNotSentException when its deadline runs out
	 * before dispatch. Otherwise Laravel wraps the Guzzle exception. Guzzle 7 puts curl's error number in
	 * its handler context; Guzzle 8 has none, so the `cURL error N:` prefix of
	 * the message is read instead. A connect timeout shares curl's timeout
	 * number with a read timeout, so it's told apart by Guzzle 8's
	 * ConnectTimeoutException or curl's message. When the cause can't be
	 * read, the request is assumed to have been sent.
	 *
	 * @since 1.0.0
	 *
	 * @param  ConnectionException  $exception  The failure.
	 *
	 * @return bool Whether the server can't have received the request.
	 */
	protected static function neverSent( ConnectionException $exception ): bool
	{
		if ( $exception instanceof RequestNotSentException ) {
			return true;
		}

		$previous = $exception->getPrevious();

		if ( ! $previous instanceof TransferException ) {
			return false;
		}

		if ( is_a( $previous, 'GuzzleHttp\\Exception\\ConnectTimeoutException' ) ) {
			return true;
		}

		$errno = method_exists( $previous, 'getHandlerContext' ) ? ( $previous->getHandlerContext()['errno'] ?? null ) : null;

		if ( ! is_int( $errno ) && 1 === preg_match( '/^cURL error (\\d+):/', $previous->getMessage(), $matches ) ) {
			$errno = (int) $matches[1];
		}

		if ( in_array( $errno, self::UNSENT_CURL_ERRORS, true ) ) {
			return true;
		}

		return self::CURL_TIMEOUT === $errno && Str::contains( $previous->getMessage(), self::CONNECT_TIMEOUT_PHRASES, true );
	}

	/**
	 * Classifies a SafeHttp refusal.
	 *
	 * @since 1.0.0
	 *
	 * @param  UnsafeRequestException  $exception  The refusal.
	 * @param  string                  $operation  The operation.
	 * @param  bool                    $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function refused( UnsafeRequestException $exception, string $operation, bool $posting ): NetworkException
	{
		$context = [ 'reason' => $exception->reason ];

		if ( $posting && UnsafeRequestException::RESPONSE_TOO_LARGE === $exception->reason ) {
			return new AmbiguousException( $exception->getMessage(), Network::TUMBLR, $operation, null, $context, $exception );
		}

		$retryable = UnsafeRequestException::UNRESOLVABLE_HOST === $exception->reason;

		return new RejectedException( $exception->getMessage(), Network::TUMBLR, $operation, $retryable, null, $context, $exception );
	}

	/**
	 * Classifies an error response.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The non-2xx response.
	 * @param  string    $operation  The operation.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function failure( Response $response, string $operation, bool $posting ): NetworkException
	{
		$status = $response->status();
		$body   = json_decode( $response->body(), true );
		$body   = is_array( $body ) ? $body : [];
		$codes  = $this->errorCodes( $body );
		$error  = $this->errorText( $body );

		$context = array_filter(
			[ 'error' => $error, 'code' => [] === $codes ? null : $codes[0] ],
			static fn ( mixed $value ): bool => null !== $value,
		);

		$message = null === $error
			? __( 'Tumblr refused the request (HTTP :status).', [ 'status' => $status ] )
			: __( 'Tumblr refused the request (HTTP :status): :error', [ 'status' => $status, 'error' => $error ] );

		if ( [] !== array_intersect( $codes, self::DAILY_LIMIT_CODES ) && in_array( $status, [ 403, 429 ], true ) ) {
			return new RateLimitedException(
				in_array( 8004, $codes, true )
					? __( 'The Tumblr account has reached its daily image upload limit.' )
					: __( 'The Tumblr blog has reached its daily posting limit.' ),
				Network::TUMBLR,
				$operation,
				null,
				static::nextDailyReset(),
				$status,
				$context,
			);
		}

		if ( 429 === $status ) {
			return new RateLimitedException(
				__( 'Tumblr is rate limiting requests.' ),
				Network::TUMBLR,
				$operation,
				RateLimitHeaders::retryAfter( $response->headers() ),
				null,
				$status,
				$context,
			);
		}

		if ( 401 === $status || in_array( $body['error'] ?? null, [ 'invalid_grant', 'invalid_client' ], true ) ) {
			return new AuthenticationException( $message, Network::TUMBLR, $operation, $status, $context );
		}

		if ( 503 === $status ) {
			return new RejectedException( $message, Network::TUMBLR, $operation, true, $status, $context );
		}

		if ( 408 === $status || $status >= 500 ) {
			return $posting
				? new AmbiguousException( $message, Network::TUMBLR, $operation, $status, $context )
				: new RejectedException( $message, Network::TUMBLR, $operation, true, $status, $context );
		}

		return new RejectedException( $message, Network::TUMBLR, $operation, false, $status, $context );
	}

	/**
	 * Reads the error subcodes from an error body's `errors` list.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $body  The decoded body.
	 *
	 * @return list<int> The codes, in order.
	 */
	protected function errorCodes( array $body ): array
	{
		$codes = [];

		foreach ( is_array( $body['errors'] ?? null ) ? $body['errors'] : [] as $error ) {
			$code = is_array( $error ) ? ( $error['code'] ?? null ) : null;

			if ( is_int( $code ) || ( is_string( $code ) && ctype_digit( $code ) ) ) {
				$codes[] = (int) $code;
			}
		}

		return $codes;
	}

	/**
	 * Reads Tumblr's error text from an error body.
	 *
	 * Uses the first entry of `errors` (its `detail`, else its `title`), then an
	 * OAuth `error_description` or `error`, then `meta.msg`.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $body  The decoded body.
	 *
	 * @return string|null The text, on one line without control characters, cut to MAX_ERROR_LENGTH.
	 */
	protected function errorText( array $body ): ?string
	{
		$first = is_array( $body['errors'] ?? null ) && is_array( reset( $body['errors'] ) ) ? reset( $body['errors'] ) : [];

		foreach ( [ $first['detail'] ?? null, $first['title'] ?? null, $body['error_description'] ?? null, $body['error'] ?? null, data_get( $body, 'meta.msg' ) ] as $candidate ) {
			$text = is_string( $candidate ) ? trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', $candidate ) ) : '';

			if ( '' !== $text ) {
				return Str::limit( $text, self::MAX_ERROR_LENGTH );
			}
		}

		return null;
	}

	/**
	 * Builds the failure for a successful response whose body can't be read.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The response.
	 * @param  string    $operation  The operation.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function unreadable( Response $response, string $operation, bool $posting ): NetworkException
	{
		$message = __( 'Tumblr sent a response that could not be read.' );

		if ( $posting ) {
			return new AmbiguousException( $message, Network::TUMBLR, $operation, $response->status() );
		}

		return new RejectedException( $message, Network::TUMBLR, $operation, true, $response->status() );
	}
}
