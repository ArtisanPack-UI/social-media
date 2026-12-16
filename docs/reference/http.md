---
title: Outbound HTTP
menu_order: 130
meta_description: SafeHttp, SafeUrl, IpAddress and the exceptions for requests to hosts an admin types in.
---

# Outbound HTTP

The guard for requests to hosts an admin supplies, such as a Mastodon instance, a Bluesky PDS or a link-card page. [Outbound HTTP](../advanced/outbound-http.md) explains when to use it and how to test with it. Its settings are the `social-media.http` keys in the [configuration reference](configuration.md).

## `SafeHttp`

`ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp`

Sends requests without letting them reach the server's own network. A URL must be https with no user info. Its host must resolve only to public addresses, and the connection is pinned to the checked address, so DNS can't change its answer between the check and the connect. Pinned requests bypass proxies. GET and HEAD follow at most `max_redirects` redirects, each checked the same way, and drop `Authorization` and `Cookie` when a redirect leaves the original origin. Other methods return redirects unfollowed. Bodies over `max_response_bytes` are cut off and refused, and credential headers set as application-wide HTTP defaults are never sent.

Error statuses are returned, not thrown. Refusals throw `UnsafeRequestException`, and timeouts and connection failures throw Laravel's `ConnectionException`. Requests go through Laravel's HTTP client, so `Http::fake()` works in tests. Pinning needs the curl extension: without it, a URL whose host has to be resolved is refused.

Resolve it from the container: `app( SafeHttp::class )`, or a constructor parameter.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `OPTIONS` | `list<string>` constant | The options `send()` accepts: `headers`, `query`, `json`, `form_params`, `multipart`, `body`, `timeout`, `max_bytes`. Everything else is set by `SafeHttp` so callers can't loosen it. |

| Method | Returns | Description |
|---|---|---|
| `check( string $url ): SafeUrl` | `SafeUrl` | Checks a URL without sending anything, resolving its host. Use it to validate a URL an admin enters before storing it. Throws `UnsafeRequestException`. |
| `get( string $url, array $query = [], array $headers = [] ): Response` | `Response` | Sends a GET. A non-empty `$query` replaces the URL's query. Throws `UnsafeRequestException` or `ConnectionException`. |
| `send( string $method, string $url, array $options = [] ): Response` | `Response` | Sends a request with any of `OPTIONS`. `timeout` is in seconds and covers the whole request, redirects included; `max_bytes` overrides the body limit. Throws `InvalidArgumentException` for an unknown option, `UnsafeRequestException`, `RequestNotSentException` or `ConnectionException`. |
| `allowsPrivateHosts(): bool` | `bool` | Whether `allow_private_hosts` is on. |
| `connectTimeout(): float` | `float` | The connect timeout, in seconds. |
| `timeout(): float` | `float` | The whole-request timeout, in seconds. |
| `maxRedirects(): int` | `int` | The most redirects a GET or HEAD follows. Zero refuses every redirect. |
| `maxResponseBytes(): int` | `int` | The largest response body accepted, in bytes. |

```php
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;

try {
	$url = app( SafeHttp::class )->check( $request->input( 'instance_url' ) );
} catch ( UnsafeRequestException $exception ) {
	return back()->withErrors( [ 'instance_url' => $exception->getMessage() ] );
}

$response = app( SafeHttp::class )->send( 'POST', $url->origin() . '/api/posts', [
	'headers' => [ 'Authorization' => 'Bearer ' . $token ],
	'json'    => [ 'text' => 'Hello' ],
] );
```

## `SafeUrl`

`ArtisanPackUI\SocialMedia\Networks\Http\SafeUrl` · `final readonly`

A URL that passed `SafeHttp`'s checks.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `$url` | `string` | The normalized URL: lowercase scheme and host, the host in ASCII, no fragment. |
| `$scheme` | `string` | `https`, or `http` when private hosts are allowed. |
| `$host` | `string` | The ASCII host, without brackets or a trailing dot. |
| `$port` | `int` | The port, filled in from the scheme when the URL has none. |
| `$address` | `string\|null` | The checked address the connection is pinned to. Null for an IP literal, or when private hosts are allowed. |
| `__construct( string $url, string $scheme, string $host, int $port, ?string $address = null )` | | Creates the URL. |
| `origin(): string` | `string` | The scheme, host and port (left out when it's the default), such as `https://mastodon.social`. |

## `IpAddress`

`ArtisanPackUI\SocialMedia\Networks\Http\IpAddress` · `final`

Tells public addresses from private, loopback, link-local, CGNAT, multicast, documentation and other reserved ones, from the package's own range list. IPv6 must be global unicast, less the special ranges inside it. Well-known NAT64 addresses (`64:ff9b::/96`) are judged by their embedded IPv4 address, and the local-use NAT64 prefix is refused.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `static isPublic( string $address ): bool` | `bool` | Whether an IPv4 or IPv6 address (without brackets) is public and routable. False for invalid input. |
| `static isIp( string $value ): bool` | `bool` | Whether a string is an IP address literal. |

## `UnsafeRequestException`

`ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException` · extends `RuntimeException`

Thrown when `SafeHttp` refuses a URL, a redirect or a response. The message names the host, never the path or query, so it's safe to show an admin. A network client catches it and rethrows it as its own exception, usually a non-retryable `RejectedException`.

**Since:** 1.0.0

| Constant | Reason |
|---|---|
| `INVALID_URL` | `invalid_url`: not an https URL `SafeHttp` can use. |
| `UNRESOLVABLE_HOST` | `unresolvable_host`: the host doesn't resolve. |
| `PRIVATE_ADDRESS` | `private_address`: the host is, or resolves to, a non-public address. |
| `PIN_UNAVAILABLE` | `pin_unavailable`: the host had to be resolved, but the connection can't be pinned (no curl extension), or the transport connected to another address or couldn't say which (a non-curl handler). |
| `TOO_MANY_REDIRECTS` | `too_many_redirects`: more redirects than allowed. |
| `RESPONSE_TOO_LARGE` | `response_too_large`: the body is larger than allowed. It's raised after the request was sent, so treat it as ambiguous for a write. |

| Member | Returns | Description |
|---|---|---|
| `__construct( string $message, string $reason, ?string $host = null )` | | Creates the exception. |
| `$reason` | `string` | One of the reason constants. |
| `$host` | `string\|null` | The host the request was for, when known. |
| `static invalidUrl( string $why, ?string $host = null ): self` | `self` | For a URL `SafeHttp` can't use. |
| `static unresolvable( string $host ): self` | `self` | For a host that doesn't resolve. |
| `static privateAddress( string $host ): self` | `self` | For a host on a private or reserved address. |
| `static pinUnavailable( string $host ): self` | `self` | For a host that can't be contacted without a pin. |
| `static pinUnverified( string $host ): self` | `self` | For a pinned request whose transport connected to another address than the checked one, or didn't report one. Reason `pin_unavailable`. |
| `static tooManyRedirects( string $host, int $max ): self` | `self` | For too many redirects. |
| `static tooLarge( string $host, int $maxBytes ): self` | `self` | For a body over the limit. |

## `RequestNotSentException`

`ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException` · extends `Illuminate\Http\Client\ConnectionException`

Thrown when the whole-request deadline runs out before the request is sent, for example because DNS took the whole budget. The server can't have received the request, so a caller may retry even a write that isn't idempotent. Catch it before `ConnectionException`.

**Since:** 1.0.0
