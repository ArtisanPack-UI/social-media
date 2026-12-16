<?php

/**
 * Outbound HTTP guard.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

use GuzzleHttp\ProxyOptions;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * Sends requests to hosts an admin typed in, without letting them reach the server's own network.
 *
 * Every Mastodon instance URL, Bluesky PDS or `did:web` host, and link-card
 * fetch goes through here (0001). A URL must be https. Its host must resolve
 * only to public addresses, and the request is pinned to the address that was
 * checked, so DNS can't change its answer between the check and the connect.
 * Redirects are followed by hand for GET and HEAD, each one checked the same
 * way, at most `max_redirects` of them, and `Authorization` and `Cookie`
 * headers are dropped when one leaves the original origin. Other methods get
 * the redirect response back unfollowed. Bodies over `max_response_bytes` are
 * cut off and refused.
 *
 * Refusals throw UnsafeRequestException. Timeouts and connection failures
 * throw Laravel's ConnectionException, as any HTTP client call would. Error
 * statuses are returned, not thrown.
 *
 * Setting `social-media.http.allow_private_hosts` turns the address checks
 * off and allows plain http, for a local Mastodon or PDS in development. It's
 * off by default and must stay off in production.
 *
 * Requests go through Laravel's HTTP client, so `Http::fake()` works in
 * tests. Pinning needs the curl extension and Guzzle's curl handler: without
 * the extension, a URL whose host must be resolved is refused, and a response
 * from any address but the checked one (a transport that ignored the pin) is
 * refused too. Pinned requests bypass proxies, since a proxy would resolve
 * the host itself.
 *
 * The `timeout` covers the whole call, redirects included, but PHP can't
 * interrupt a system DNS lookup: a lookup that hangs can overrun it, and the
 * next hop then times out instead of starting.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SafeHttp
{
	/**
	 * The request options send() accepts.
	 *
	 * The rest are Guzzle options SafeHttp sets itself, such as
	 * `allow_redirects`, `verify` and `sink`, so callers can't loosen them.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const OPTIONS = [ 'headers', 'query', 'json', 'form_params', 'multipart', 'body', 'timeout', 'max_bytes' ];

	/**
	 * The shortest time left, in seconds, worth starting a hop with.
	 *
	 * Guzzle's curl handler rounds timeouts to whole milliseconds and refuses zero.
	 *
	 * @since 1.0.0
	 *
	 * @var float
	 */
	private const MIN_HOP_SECONDS = 0.001;

	/**
	 * Response statuses that never carry a body, whatever their Content-Length says.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	private const BODYLESS_STATUSES = [ 204, 304 ];

	/**
	 * Response statuses that redirect.
	 *
	 * @since 1.0.0
	 *
	 * @var list<int>
	 */
	private const REDIRECT_STATUSES = [ 301, 302, 303, 307, 308 ];

	/**
	 * Headers dropped when a redirect leaves the original origin.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private const CREDENTIAL_HEADERS = [ 'authorization', 'cookie', 'proxy-authorization' ];

	/**
	 * Creates the client.
	 *
	 * @since 1.0.0
	 *
	 * @param  Factory       $http      Laravel's HTTP client factory.
	 * @param  HostResolver  $resolver  Looks up host addresses.
	 */
	public function __construct(
		protected Factory $http,
		protected HostResolver $resolver,
	) {
	}

	/**
	 * Checks a URL without sending anything.
	 *
	 * Use it to validate a URL an admin enters, such as a Mastodon instance,
	 * before storing it. The host is resolved, so the check needs DNS.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The URL.
	 *
	 * @throws UnsafeRequestException When the URL isn't https, is malformed, doesn't resolve or reaches a non-public address.
	 *
	 * @return SafeUrl The normalized URL, without its fragment, and the address to connect to.
	 */
	public function check( string $url ): SafeUrl
	{
		$url = trim( $url );

		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL is not valid.' ) );
		}

		try {
			$uri = new Uri( $url );
		} catch ( MalformedUriException ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL is not valid.' ) );
		}

		$scheme = $uri->getScheme();
		$host   = $uri->getHost();

		if ( '' === $host ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL must include a host name.' ) );
		}

		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $this->allowsPrivateHosts() ) ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL must start with https://.' ), $host );
		}

		if ( '' !== $uri->getUserInfo() ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL must not include a user name or password.' ), $host );
		}

		$host = $this->normalizeHost( $host );
		$port = $uri->getPort() ?? ( 'https' === $scheme ? 443 : 80 );
		$uri  = $uri->withHost( str_contains( $host, ':' ) ? '[' . $host . ']' : $host )->withFragment( '' );

		return new SafeUrl( (string) $uri, $scheme, $host, $port, $this->vet( $host ) );
	}

	/**
	 * Sends a GET request.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $url      The URL.
	 * @param  array<string, mixed>  $query    Query parameters, replacing the URL's own query. Empty keeps the URL's query.
	 * @param  array<string, mixed>  $headers  Request headers.
	 *
	 * @throws UnsafeRequestException When the URL, a redirect or the response is refused.
	 * @throws ConnectionException    When the host can't be reached or the request times out.
	 *
	 * @return Response The response, with its body fully read.
	 */
	public function get( string $url, array $query = [], #[SensitiveParameter] array $headers = [] ): Response
	{
		return $this->send( 'GET', $url, array_filter( [ 'query' => $query, 'headers' => $headers ], fn ( array $value ): bool => [] !== $value ) );
	}

	/**
	 * Sends a request.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $method   The HTTP method.
	 * @param  string                $url      The URL.
	 * @param  array<string, mixed>  $options  Any of OPTIONS: Guzzle's `headers`, `query`, `json`, `form_params`, `multipart` and `body`; `timeout` in seconds; and `max_bytes`, the largest body to accept, overriding the config. A non-empty `query` replaces the URL's query, as in Guzzle, and is part of the URL that's checked.
	 *
	 * @throws InvalidArgumentException When an option isn't one of OPTIONS.
	 * @throws UnsafeRequestException   When the URL, a redirect or the response is refused.
	 * @throws RequestNotSentException  When the deadline ran out before the request was sent.
	 * @throws ConnectionException      When the host can't be reached or the request times out.
	 *
	 * @return Response The response, with its body fully read.
	 */
	public function send( string $method, string $url, #[SensitiveParameter] array $options = [] ): Response
	{
		$unknown = array_diff( array_keys( $options ), self::OPTIONS );

		if ( [] !== $unknown ) {
			throw new InvalidArgumentException( sprintf( 'SafeHttp does not accept the option(s): %s.', implode( ', ', $unknown ) ) );
		}

		$method   = strtoupper( $method );
		$maxBytes = $this->positiveInteger( $options['max_bytes'] ?? null, $this->maxResponseBytes(), 1 );
		$timeout  = is_numeric( $options['timeout'] ?? null ) && $options['timeout'] > 0 ? (float) $options['timeout'] : $this->timeout();
		$follow   = in_array( $method, [ 'GET', 'HEAD' ], true );
		$deadline = microtime( true ) + $timeout;
		$target   = $this->check( $this->withQuery( $url, $options['query'] ?? null ) );

		unset( $options['max_bytes'], $options['timeout'], $options['query'] );

		for ( $redirects = 0; ; $redirects++ ) {
			$remaining = $deadline - microtime( true );

			if ( $remaining < self::MIN_HOP_SECONDS ) {
				if ( 0 === $redirects ) {
					throw new RequestNotSentException( sprintf( 'The request to %s timed out before it was sent.', $target->host ) );
				}

				throw new ConnectionException( sprintf( 'The request to %s timed out while following redirects.', $target->host ) );
			}

			$response = $this->dispatch( $method, $target, $options, $remaining, 'HEAD' === $method ? null : $maxBytes );
			$location = $response->header( 'Location' );

			if ( ! $follow || '' === $location || ! in_array( $response->status(), self::REDIRECT_STATUSES, true ) ) {
				return $response;
			}

			if ( $redirects >= $this->maxRedirects() ) {
				throw UnsafeRequestException::tooManyRedirects( $target->host, $this->maxRedirects() );
			}

			$next = $this->check( $this->resolveLocation( $target, $location ) );

			if ( $next->origin() !== $target->origin() ) {
				$options['headers'] = $this->withoutCredentials( $options['headers'] ?? [] );
			}

			$target = $next;
		}
	}

	/**
	 * Checks whether the local-development escape hatch is on.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether http URLs and non-public addresses are allowed.
	 */
	public function allowsPrivateHosts(): bool
	{
		return true === filter_var( config( 'social-media.http.allow_private_hosts', false ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Gets the connect timeout.
	 *
	 * @since 1.0.0
	 *
	 * @return float Seconds.
	 */
	public function connectTimeout(): float
	{
		$value = config( 'social-media.http.connect_timeout' );

		return is_numeric( $value ) && $value > 0 ? (float) $value : 5.0;
	}

	/**
	 * Gets the whole-request timeout.
	 *
	 * @since 1.0.0
	 *
	 * @return float Seconds.
	 */
	public function timeout(): float
	{
		$value = config( 'social-media.http.timeout' );

		return is_numeric( $value ) && $value > 0 ? (float) $value : 20.0;
	}

	/**
	 * Gets the most redirects a GET or HEAD may follow.
	 *
	 * @since 1.0.0
	 *
	 * @return int The limit. Zero refuses every redirect.
	 */
	public function maxRedirects(): int
	{
		return $this->positiveInteger( config( 'social-media.http.max_redirects' ), 3, 0 );
	}

	/**
	 * Gets the largest response body accepted.
	 *
	 * @since 1.0.0
	 *
	 * @return int Bytes.
	 */
	public function maxResponseBytes(): int
	{
		return $this->positiveInteger( config( 'social-media.http.max_response_bytes' ), 5242880, 1 );
	}

	/**
	 * Normalizes a host to lowercase ASCII and refuses forms that resolve unexpectedly.
	 *
	 * Bare numbers and hex labels in the last position, like `2130706433` or
	 * `127.1`, are refused: resolvers read them as IPv4 addresses.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host from the URL.
	 *
	 * @throws UnsafeRequestException When the host isn't a valid name or IP address.
	 *
	 * @return string The normalized host, without brackets or a trailing dot.
	 */
	protected function normalizeHost( string $host ): string
	{
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$address = substr( $host, 1, -1 );

			if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				throw UnsafeRequestException::invalidUrl( __( 'The URL is not valid.' ) );
			}

			return (string) inet_ntop( (string) inet_pton( $address ) );
		}

		$host = strtolower( rtrim( $host, '.' ) );

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $host;
		}

		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			$ascii = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 ) : false;

			if ( false === $ascii ) {
				throw UnsafeRequestException::invalidUrl( __( 'The URL\'s host name is not valid.' ) );
			}

			$host = rtrim( strtolower( $ascii ), '.' );
		}

		$labels = explode( '.', $host );
		$last   = end( $labels );

		if (
			1 !== preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host )
			|| 1 === preg_match( '/^(?:\d+|0x[0-9a-f]*)$/', $last )
		) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL\'s host name is not valid.' ), $host );
		}

		return $host;
	}

	/**
	 * Checks the addresses a host reaches.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The normalized host.
	 *
	 * @throws UnsafeRequestException When the host doesn't resolve or any of its addresses isn't public.
	 *
	 * @return string|null The address to pin the connection to, or null when there's nothing to pin.
	 */
	protected function vet( string $host ): ?string
	{
		if ( $this->allowsPrivateHosts() ) {
			return null;
		}

		if ( IpAddress::isIp( $host ) ) {
			if ( ! IpAddress::isPublic( $host ) ) {
				throw UnsafeRequestException::privateAddress( $host );
			}

			return null;
		}

		$addresses = $this->resolver->resolve( $host );

		if ( [] === $addresses ) {
			throw UnsafeRequestException::unresolvable( $host );
		}

		foreach ( $addresses as $address ) {
			if ( ! IpAddress::isPublic( $address ) ) {
				throw UnsafeRequestException::privateAddress( $host );
			}
		}

		return $addresses[0];
	}

	/**
	 * Builds the Guzzle options for one hop.
	 *
	 * A pinned request never goes through a proxy, including one from the
	 * `HTTPS_PROXY` or `ALL_PROXY` environment variables: over a proxy the
	 * proxy resolves the host itself, so the pin would mean nothing. Guzzle 8
	 * reads `proxy.no` as final. Guzzle 7 leaves environment proxies to
	 * libcurl, so it also gets `CURLOPT_NOPROXY`.
	 *
	 * `stream` is always off, overriding any factory-wide setting: Guzzle
	 * sends streamed requests through its stream handler, which can't pin and
	 * bypasses the size-limited sink.
	 *
	 * @since 1.0.0
	 *
	 * @param  SafeUrl  $target   The checked URL.
	 * @param  float    $timeout  The whole-request timeout, in seconds.
	 *
	 * @return array<string, mixed> The options.
	 */
	protected function transportOptions( SafeUrl $target, float $timeout ): array
	{
		$options = [
			'allow_redirects' => false,
			'connect_timeout' => min( $this->connectTimeout(), $timeout ),
			'timeout'         => $timeout,
			'verify'          => true,
			'stream'          => false,
		];

		if ( null !== $target->address && $this->canPin() ) {
			$address = str_contains( $target->address, ':' ) ? '[' . $target->address . ']' : $target->address;

			$options['curl']  = [ CURLOPT_RESOLVE => [ $target->host . ':' . $target->port . ':' . $address ] ];
			$options['proxy'] = [ 'no' => [ '*' ] ];

			if ( ! class_exists( ProxyOptions::class ) ) {
				$options['curl'][ CURLOPT_NOPROXY ] = '*';
			}
		}

		return $options;
	}

	/**
	 * Resolves a Location header against the URL that sent it.
	 *
	 * @since 1.0.0
	 *
	 * @param  SafeUrl  $target    The URL that redirected.
	 * @param  string   $location  The Location header.
	 *
	 * @throws UnsafeRequestException When the location is malformed.
	 *
	 * @return string The absolute URL to go to next.
	 */
	protected function resolveLocation( SafeUrl $target, string $location ): string
	{
		try {
			return (string) UriResolver::resolve( new Uri( $target->url ), new Uri( trim( $location ) ) );
		} catch ( MalformedUriException ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL is not valid.' ), $target->host );
		}
	}

	/**
	 * Checks whether requests can be pinned to a checked address.
	 *
	 * Pinning uses curl's CURLOPT_RESOLVE. Without the curl extension a
	 * resolved host is refused rather than sent unpinned.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the curl extension is available.
	 */
	protected function canPin(): bool
	{
		return defined( 'CURLOPT_RESOLVE' );
	}

	/**
	 * Checks that a pinned request really connected to the checked address.
	 *
	 * The pin is a curl option, which any other Guzzle handler (a stream or
	 * coroutine handler, or a custom stack) silently ignores, resolving the
	 * host again. So the address curl reports it connected to (`primary_ip`)
	 * must be the checked one. A response with no address counts only when it
	 * never went over the network: a faked response, whose transfer stats
	 * carry no transfer time. Any other transport is refused.
	 *
	 * @since 1.0.0
	 *
	 * @param  Response  $response  The response.
	 * @param  string    $address   The checked address.
	 *
	 * @return bool Whether the connection was made to it.
	 */
	protected function connectedToPin( Response $response, string $address ): bool
	{
		$connectedTo = $response->handlerStats()['primary_ip'] ?? null;

		if ( is_string( $connectedTo ) && '' !== $connectedTo ) {
			$connected = @inet_pton( trim( $connectedTo, '[]' ) );

			return false !== $connected && $connected === @inet_pton( $address );
		}

		$stats = $response->transferStats;

		return null !== $stats && null === $stats->getTransferTime() && [] === $stats->getHandlerStats();
	}

	/**
	 * Applies a `query` option to a URL, as Guzzle would.
	 *
	 * Folding it in before the check means the URL that's checked, sent and
	 * used as the base for relative redirects is the one actually requested.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url    The URL.
	 * @param  mixed   $query  The `query` option: an array, a string, or null.
	 *
	 * @throws UnsafeRequestException When the URL is malformed.
	 *
	 * @return string The URL with its query replaced, or unchanged when the option is empty.
	 */
	protected function withQuery( string $url, mixed $query ): string
	{
		if ( is_array( $query ) ) {
			$query = http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		if ( ! is_string( $query ) || '' === $query ) {
			return $url;
		}

		try {
			return (string) ( new Uri( trim( $url ) ) )->withQuery( $query );
		} catch ( MalformedUriException|InvalidArgumentException ) {
			throw UnsafeRequestException::invalidUrl( __( 'The URL is not valid.' ) );
		}
	}

	/**
	 * Removes credential headers the caller didn't pass for this hop.
	 *
	 * @since 1.0.0
	 *
	 * @param  RequestInterface  $request        The request, after global options and middleware.
	 * @param  list<string>      $callerHeaders  The caller's header names for this hop, lowercase.
	 *
	 * @return RequestInterface The request.
	 */
	protected function stripDefaultCredentials( RequestInterface $request, array $callerHeaders ): RequestInterface
	{
		foreach ( self::CREDENTIAL_HEADERS as $name ) {
			if ( ! in_array( $name, $callerHeaders, true ) ) {
				$request = $request->withoutHeader( $name );
			}
		}

		return $request;
	}

	/**
	 * Drops credential headers.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $headers  The `headers` option.
	 *
	 * @return array<string, mixed> The headers, without Authorization, Cookie or Proxy-Authorization.
	 */
	protected function withoutCredentials( mixed $headers ): array
	{
		if ( ! is_array( $headers ) ) {
			return [];
		}

		return array_filter(
			$headers,
			fn ( mixed $value, mixed $name ): bool => ! in_array( strtolower( (string) $name ), self::CREDENTIAL_HEADERS, true ),
			ARRAY_FILTER_USE_BOTH,
		);
	}

	/**
	 * Sends one hop of a request, keeping at most `$maxBytes` of its body.
	 *
	 * The body goes into a LimitedStream, which aborts the transfer once it's
	 * over the limit. A Content-Length over the limit aborts it as soon as the
	 * headers arrive, except on 204 and 304, which never carry a body. The
	 * final size check covers responses that never pass through the sink, such
	 * as `Http::fake()` ones.
	 *
	 * Credential headers the caller didn't pass for this hop are removed after
	 * the application's global HTTP options and middleware have run, so a
	 * default `Authorization` or `Cookie` never reaches an admin-supplied host.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $method    The HTTP method.
	 * @param  SafeUrl               $target    The checked URL.
	 * @param  array<string, mixed>  $options   The caller's request options.
	 * @param  float                 $timeout   The time left before the whole request's deadline, in seconds.
	 * @param  int|null              $maxBytes  The body limit. Null for HEAD, which has no body.
	 *
	 * @throws UnsafeRequestException When the body is over the limit, the address can't be pinned, or the transport didn't connect to it.
	 * @throws ConnectionException    When the host can't be reached or the request times out.
	 *
	 * @return Response The response.
	 */
	protected function dispatch( string $method, SafeUrl $target, #[SensitiveParameter] array $options, float $timeout, ?int $maxBytes ): Response
	{
		if ( null !== $target->address && ! $this->canPin() ) {
			throw UnsafeRequestException::pinUnavailable( $target->host );
		}

		$transport = $this->transportOptions( $target, $timeout );
		$sink      = null;

		if ( null !== $maxBytes ) {
			$sink = new LimitedStream( $maxBytes );

			$transport['sink']       = $sink;
			$transport['on_headers'] = static function ( ResponseInterface $response ) use ( $sink ): void {
				if ( ! in_array( $response->getStatusCode(), self::BODYLESS_STATUSES, true ) ) {
					$sink->guardLength( $response->getHeaderLine( 'Content-Length' ) );
				}
			};
		}

		$callerHeaders = array_map( fn ( mixed $name ): string => strtolower( (string) $name ), array_keys( is_array( $options['headers'] ?? null ) ? $options['headers'] : [] ) );

		try {
			$response = $this->http
				->withOptions( $transport )
				->withRequestMiddleware( fn ( RequestInterface $request ): RequestInterface => $this->stripDefaultCredentials( $request, $callerHeaders ) )
				->send( $method, $target->url, $options );
		} catch ( Throwable $exception ) {
			if ( null !== $sink && $sink->exceeded ) {
				throw UnsafeRequestException::tooLarge( $target->host, (int) $maxBytes );
			}

			throw $exception;
		}

		if ( null !== $target->address && ! $this->connectedToPin( $response, $target->address ) ) {
			throw UnsafeRequestException::pinUnverified( $target->host );
		}

		if ( null === $sink ) {
			return $response;
		}

		$announced = in_array( $response->status(), self::BODYLESS_STATUSES, true ) ? '' : $response->header( 'Content-Length' );

		if ( $sink->exceeded || $sink->announcesTooMuch( $announced ) || strlen( $response->body() ) > $maxBytes ) {
			throw UnsafeRequestException::tooLarge( $target->host, (int) $maxBytes );
		}

		return $response;
	}

	/**
	 * Reads a whole-number setting.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $value    The value.
	 * @param  int    $default  The default when it isn't usable.
	 * @param  int    $minimum  The smallest usable value.
	 *
	 * @return int The value, or the default.
	 */
	protected function positiveInteger( mixed $value, int $default, int $minimum ): int
	{
		return is_numeric( $value ) && (int) $value >= $minimum ? (int) $value : $default;
	}
}
