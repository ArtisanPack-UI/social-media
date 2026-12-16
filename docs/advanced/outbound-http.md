---
title: Outbound HTTP
menu_order: 30
meta_description: How the package keeps requests to admin-supplied hosts off your private network, and how to use SafeHttp in your own code.
---

# Outbound HTTP

Some hosts the package calls are typed in by an admin: a Mastodon instance, a Bluesky account's PDS or `did:web` host, or a page a Bluesky link card is built from. Without care, a URL like `https://10.0.0.5/` or a domain that resolves to `127.0.0.1` would let whoever types it make your server send requests into its own network. Every request to such a host goes through `SafeHttp`, which prevents that. The [HTTP reference](../reference/http.md) lists its full API.

## What SafeHttp checks

- **https only**, with no user info in the URL. Odd numeric host forms that resolvers read as IPv4 addresses, such as `2130706433` or `127.1`, are refused.
- **Public addresses only.** The host is resolved, and every address it resolves to must be public. Private, loopback, link-local, CGNAT, multicast, documentation and other reserved ranges are refused, for IPv4 and IPv6.
- **Pinned connections.** The connection goes to the address that was checked, so DNS can't return a different answer between the check and the connect. Pinned requests bypass proxies, including ones set through `HTTPS_PROXY`, because a proxy would resolve the host itself. The pin is a curl option, so after each response `SafeHttp` checks the address curl reports it connected to, and refuses the response (`pin_unavailable`) when it isn't the checked one or the transport can't say. A non-curl Guzzle handler, such as a stream or coroutine handler set on Laravel's HTTP client, is therefore refused rather than allowed to resolve the host again. Faked responses from `Http::fake()` never reach the network and are accepted.
- **Checked redirects.** GET and HEAD follow at most `max_redirects` redirects, each checked the same way, and drop `Authorization` and `Cookie` when a redirect leaves the original origin. Other methods return a redirect without following it.
- **Bounded responses.** Bodies over `max_response_bytes` are cut off mid-transfer and refused, and the `timeout` covers the whole request, redirects included.
- **No stray credentials.** `Authorization`, `Cookie` and `Proxy-Authorization` headers set as application-wide HTTP defaults are removed; only headers the caller passed for the request are sent.

A refusal throws `UnsafeRequestException` with a reason code and a message that names the host but never the path or query, so it's safe to show an admin.

## Configuration

The `social-media.http` keys set the limits:

```php
// config/social-media.php
'http' => [
	'allow_private_hosts' => env( 'SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS', false ),
	'connect_timeout'     => 5,
	'timeout'             => 20,
	'max_redirects'       => 3,
	'max_response_bytes'  => 5242880,
],
```

`allow_private_hosts` turns the address checks off and allows plain http, for a Mastodon instance or PDS running on your own machine during development. Never turn it on in production. Every key is described in the [configuration reference](../reference/configuration.md).

> **Note:** Pinning needs PHP's curl extension and Guzzle's curl handler, which Laravel's HTTP client uses by default. Without the extension, `SafeHttp` refuses any URL whose host it would have to resolve. With another handler, it refuses the response.

## Validate a URL before storing it

Call `check()` when an admin enters a URL, so a bad one is caught on the form instead of at publish time. It resolves the host but sends nothing:

```php
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;

try {
	$url = app( SafeHttp::class )->check( $request->input( 'instance_url' ) );
} catch ( UnsafeRequestException $exception ) {
	return back()->withErrors( [ 'instance_url' => $exception->getMessage() ] );
}

$instanceUrl = $url->origin(); // https://mastodon.example
```

The Mastodon connect helper already does this when it normalizes an instance URL, so you only need it for URLs your own code uses.

## Use it in your own code

`SafeHttp` isn't only for the package. Use it in a [custom network driver](adding-a-network.md), or anywhere your app fetches a URL a user supplied:

```php
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;

$http = app( SafeHttp::class );

$page = $http->get( $url, headers: [ 'Accept' => 'text/html' ] );

$created = $http->send( 'POST', $instance . '/api/posts', [
	'headers'   => [ 'Authorization' => 'Bearer ' . $token ],
	'json'      => [ 'text' => 'Hello' ],
	'timeout'   => 10,
	'max_bytes' => 65536,
] );
```

`send()` accepts the options in `SafeHttp::OPTIONS`; any other option throws `InvalidArgumentException`. Error statuses come back as normal responses. Besides `UnsafeRequestException`, expect:

- `RequestNotSentException`, when the deadline ran out before the request was sent. The server never saw it, so even a write is safe to retry.
- Laravel's `ConnectionException`, which `RequestNotSentException` extends, for a failed connection or a timeout. During a write, the request may have arrived.

## Testing

`SafeHttp` sends through Laravel's HTTP client, so `Http::fake()` intercepts its requests. The address check still runs first and needs the host to resolve. For a made-up test host, turn on `allow_private_hosts` in the test:

```php
use Illuminate\Support\Facades\Http;

config( [ 'social-media.http.allow_private_hosts' => true ] );

Http::preventStrayRequests();
Http::fake( [ 'acme.test/*' => Http::response( [ 'id' => '1' ] ) ] );
```

`Http::preventStrayRequests()` makes sure a request you forgot to fake fails instead of reaching the network.

## Limits

PHP can't interrupt a system DNS lookup. A lookup that hangs can overrun `timeout`, and the next hop then times out instead of starting. Point the server at a resolver that answers or fails quickly.
