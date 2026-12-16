<?php

/**
 * MastodonApi.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Sends requests to a Mastodon instance and classifies their failures.
 *
 * Every request goes through SafeHttp, because the instance URL is
 * user-supplied (0001). Failures become the package's network exceptions:
 *
 * - A SafeHttp refusal is a non-retryable RejectedException whose message names only the host, except a host that doesn't resolve (retryable, since nothing was sent) and an oversized response to a status post (ambiguous, since that request was sent).
 * - A connection that was never made (DNS, connect or TLS failure, a connect timeout, or a deadline spent before sending) is a retryable RejectedException, even for a status post.
 * - Any other connection failure or timeout is an AmbiguousException for a status post, and a retryable RejectedException otherwise.
 * - 429 is a RateLimitedException, timed from `Retry-After` or `X-RateLimit-Reset`.
 * - 401 is an AuthenticationException.
 * - 408 and 5xx are ambiguous for a status post, and retryable otherwise.
 * - Any other status is a non-retryable RejectedException carrying Mastodon's `error` text.
 *
 * Mastodon-compatible servers (Pleroma, Akkoma, GoToSocial and others) go
 * through the same path: they're tolerated, not special-cased.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class MastodonApi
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
	 * Sends a request and returns its successful response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $method       The HTTP method.
	 * @param  string                $instanceUrl  The instance URL, `https://host`.
	 * @param  string                $path         The path, starting with `/`, and any query.
	 * @param  string                $operation    The operation, for the exception.
	 * @param  array<string, mixed>  $options      SafeHttp options, such as `json`, `form_params`, `multipart` and `headers`.
	 * @param  string|null           $token        The access token, when the call needs one.
	 * @param  bool                  $posting      Whether the request may create a post, so a lost response is ambiguous.
	 *
	 * @throws AmbiguousException When a post may have been created.
	 * @throws RejectedException  When the request definitely failed.
	 *
	 * @return Response The 2xx response.
	 */
	public function send( string $method, string $instanceUrl, string $path, string $operation, #[SensitiveParameter] array $options = [], #[SensitiveParameter] ?string $token = null, bool $posting = false ): Response
	{
		$host    = static::hostOf( $instanceUrl );
		$headers = [ 'Accept' => 'application/json' ];

		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$options['headers'] = array_merge( $headers, is_array( $options['headers'] ?? null ) ? $options['headers'] : [] );

		try {
			$response = $this->http->send( $method, rtrim( $instanceUrl, '/' ) . $path, $options );
		} catch ( UnsafeRequestException $exception ) {
			if ( $posting && UnsafeRequestException::RESPONSE_TOO_LARGE === $exception->reason ) {
				throw new AmbiguousException(
					$exception->getMessage(),
					Network::MASTODON,
					$operation,
					null,
					[ 'host' => $exception->host ?? $host, 'reason' => $exception->reason ],
					$exception,
				);
			}

			throw new RejectedException(
				$exception->getMessage(),
				Network::MASTODON,
				$operation,
				UnsafeRequestException::UNRESOLVABLE_HOST === $exception->reason,
				null,
				[ 'host' => $exception->host ?? $host, 'reason' => $exception->reason ],
				$exception,
			);
		} catch ( ConnectionException $exception ) {
			$message = __( 'The connection to :host failed or timed out.', [ 'host' => $host ] );
			$context = [ 'host' => $host ];

			if ( $posting && ! UnsentRequest::neverSent( $exception ) ) {
				throw new AmbiguousException( $message, Network::MASTODON, $operation, null, $context, $exception );
			}

			throw new RejectedException( $message, Network::MASTODON, $operation, true, null, $context, $exception );
		}

		if ( $response->successful() ) {
			return $response;
		}

		throw $this->failure( $response, $host, $operation, $posting );
	}

	/**
	 * Decodes a successful response's JSON body.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The response.
	 * @param  string    $host       The instance host, for the message.
	 * @param  string    $operation  The operation, for the exception.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @throws AmbiguousException When a post may have been created but the body can't be read.
	 * @throws RejectedException  When the body isn't a JSON object or array.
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
			throw new AmbiguousException( $message, Network::MASTODON, $operation, $response->status(), [ 'host' => $host ] );
		}

		throw new RejectedException( $message, Network::MASTODON, $operation, true, $response->status(), [ 'host' => $host ] );
	}

	/**
	 * Reads an instance's limits, as MastodonCapabilities caches them.
	 *
	 * Reads `GET /api/v2/instance`, falling back to `GET /api/v1/instance` on
	 * servers before Mastodon 4.0, which answer the v2 path with 404 or 410.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $instanceUrl  The instance URL.
	 * @param  string|null  $token        An access token, for instances that only describe themselves to signed-in apps.
	 *
	 * @throws RejectedException When the instance can't be read.
	 *
	 * @return array<string, mixed> The limits, keyed as in MastodonCapabilities::INSTANCE_LIMIT_KEYS. Missing or invalid values are left out.
	 */
	public function instanceLimits( string $instanceUrl, #[SensitiveParameter] ?string $token = null ): array
	{
		return static::extractLimits( $this->instance( $instanceUrl, $token ) );
	}

	/**
	 * Reads an instance's document.
	 *
	 * Reads `GET /api/v2/instance`, falling back to `GET /api/v1/instance` on
	 * servers before Mastodon 4.0, which answer the v2 path with 404 or 410.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $instanceUrl  The instance URL.
	 * @param  string|null  $token        An access token, for instances that only describe themselves to signed-in apps.
	 *
	 * @throws RejectedException When the instance can't be read.
	 *
	 * @return array<array-key, mixed> The decoded document.
	 */
	public function instance( string $instanceUrl, ?string $token = null ): array
	{
		$host = static::hostOf( $instanceUrl );

		try {
			$response = $this->send( 'GET', $instanceUrl, '/api/v2/instance', 'instance', [], $token );
		} catch ( RejectedException $exception ) {
			if ( ! in_array( $exception->httpStatus, [ 404, 410 ], true ) ) {
				throw $exception;
			}

			$response = $this->send( 'GET', $instanceUrl, '/api/v1/instance', 'instance', [], $token );
		}

		return $this->json( $response, $host, 'instance' );
	}

	/**
	 * Gets the domain an instance's accounts are named under.
	 *
	 * Mastodon can serve its API from one host (`WEB_DOMAIN`) and name its
	 * accounts under another (`LOCAL_DOMAIN`), such as `social.example.com`
	 * and `@me@example.com`. The instance document gives that domain as
	 * `domain` (v2) or `uri` (v1). It's used only when the API host is that
	 * domain or one of its subdomains, so an instance can't name its accounts
	 * under someone else's domain.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $instance     The decoded `/api/v2/instance` or `/api/v1/instance` body.
	 * @param  string                   $instanceUrl  The instance URL.
	 *
	 * @return string The account domain, or the API host when the document names none that can be trusted.
	 */
	public static function accountDomain( array $instance, string $instanceUrl ): string
	{
		$host   = strtolower( static::hostOf( $instanceUrl ) );
		$domain = $instance['domain'] ?? $instance['uri'] ?? null;

		if ( ! is_string( $domain ) ) {
			return $host;
		}

		$domain = strtolower( trim( $domain ) );
		$domain = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $domain );
		$domain = rtrim( explode( '/', $domain, 2 )[0], '.' );

		if ( '' === $domain || ! str_contains( $domain, '.' ) || false === filter_var( $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
			return $host;
		}

		return $host === $domain || str_ends_with( $host, '.' . $domain ) ? $domain : $host;
	}

	/**
	 * Picks the cached limits out of an instance document.
	 *
	 * Integers must be positive. The MIME list is filtered to `image/*`. An
	 * absent `description_limit` is left out, so capabilities assume 1500.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $instance  The decoded `/api/v2/instance` or `/api/v1/instance` body.
	 *
	 * @return array<string, mixed> The limits.
	 */
	public static function extractLimits( array $instance ): array
	{
		$limits = [];

		foreach ( MastodonCapabilities::INSTANCE_LIMIT_KEYS as $key => $path ) {
			$value = data_get( $instance, $path );

			if ( 'supported_mime_types' === $key ) {
				if ( is_array( $value ) && array_is_list( $value ) ) {
					$limits[ $key ] = array_values( array_unique( array_map(
						'strtolower',
						array_filter( $value, static fn ( mixed $type ): bool => is_string( $type ) && str_starts_with( strtolower( $type ), 'image/' ) ),
					) ) );
				}

				continue;
			}

			if ( is_int( $value ) && $value > 0 ) {
				$limits[ $key ] = $value;
			}
		}

		return $limits;
	}

	/**
	 * Classifies an error response.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response   The non-2xx response.
	 * @param  string    $host       The instance host.
	 * @param  string    $operation  The operation.
	 * @param  bool      $posting    Whether the request may have created a post.
	 *
	 * @return NetworkException The exception to throw.
	 */
	protected function failure( Response $response, string $host, string $operation, bool $posting ): NetworkException
	{
		$status  = $response->status();
		$error   = $this->errorText( $response );
		$context = array_filter( [ 'host' => $host, 'error' => $error ], static fn ( ?string $value ): bool => null !== $value );
		$message = null === $error
			? __( ':host refused the request (HTTP :status).', [ 'host' => $host, 'status' => $status ] )
			: __( ':host refused the request (HTTP :status): :error', [ 'host' => $host, 'status' => $status, 'error' => $error ] );

		if ( 429 === $status ) {
			return new RateLimitedException(
				__( ':host is rate limiting requests.', [ 'host' => $host ] ),
				Network::MASTODON,
				$operation,
				RateLimitHeaders::retryAfter( $response->headers() ),
				null,
				$status,
				$context,
			);
		}

		if ( 401 === $status ) {
			return new AuthenticationException( $message, Network::MASTODON, $operation, $status, $context );
		}

		if ( 408 === $status || $status >= 500 ) {
			return $posting
				? new AmbiguousException( $message, Network::MASTODON, $operation, $status, $context )
				: new RejectedException( $message, Network::MASTODON, $operation, true, $status, $context );
		}

		return new RejectedException( $message, Network::MASTODON, $operation, false, $status, $context );
	}

	/**
	 * Reads the server's error text from an error response.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response  The response.
	 *
	 * @return string|null The `error` field, with `error_description` when it adds something, on one line without control characters, cut to MAX_ERROR_LENGTH.
	 */
	protected function errorText( Response $response ): ?string
	{
		$data = json_decode( $response->body(), true );

		if ( ! is_array( $data ) ) {
			return null;
		}

		$parts = [];

		foreach ( [ 'error', 'error_description' ] as $key ) {
			$text = is_string( $data[ $key ] ?? null ) ? trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', $data[ $key ] ) ) : '';

			if ( '' !== $text && ! in_array( $text, $parts, true ) ) {
				$parts[] = $text;
			}
		}

		if ( [] === $parts ) {
			return null;
		}

		return Str::limit( implode( ' ', $parts ), self::MAX_ERROR_LENGTH );
	}
}
