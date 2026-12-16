---
title: Adding a Network
menu_order: 20
meta_description: Build a driver for another network: the contracts to implement, how to classify failures, idempotency, SafeHttp, registration and tests.
---

# Adding a Network

A network is a driver and a registry entry. Models, jobs, retries, the publishing gate and metrics all work through the [network contracts](../reference/network-contracts.md), so a new network needs no changes anywhere else. This page builds a driver for "Acme", an imaginary instance-based network with a small JSON API, and explains each piece as it goes.

## The pieces

| Piece | Contract | Job |
|---|---|---|
| Driver | `NetworkDriver` | Names the network, builds clients, reports capabilities and the credential class. |
| Client | `NetworkClient` | Publishes, deletes, reads metrics, checks and refreshes credentials for one account. |
| Threads | `SupportsThreads` | Optional. A client that can post replies. |
| Revocation | `RevokesAuth` | Optional. A driver that can revoke credentials when the package is uninstalled. |
| Credentials | `AuthPayload` | The account's stored credentials, encrypted in its `auth` column. |
| Capabilities | `NetworkCapabilities` | The network's text, media and link limits, and its features. |

Your app also connects accounts: it runs the network's sign-in flow however the network requires and saves the result with `SocialAccount::connect()`. The package's auth helpers for the shipped networks (see [Connecting Mastodon](../usage/connecting-mastodon.md)) are examples of that flow.

## Credentials

The payload holds everything the client needs to publish, refresh and revoke. It's encrypted at rest and rebuilt with `fromArray()` whenever the account is read.

```php
// app/SocialNetworks/Acme/AcmeAuthPayload.php
namespace App\SocialNetworks\Acme;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;
use SensitiveParameter;

final readonly class AcmeAuthPayload implements AuthPayload
{
	public function __construct(
		#[SensitiveParameter] public string $accessToken,
		public string $userId,
	) {
	}

	public function __debugInfo(): array
	{
		return [ 'accessToken' => '[redacted]', 'userId' => $this->userId ];
	}

	public static function fromArray( array $data ): static
	{
		return new static( (string) $data['access_token'], (string) $data['user_id'] );
	}

	public function version(): int
	{
		return 1;
	}

	public function expiresAt(): ?CarbonImmutable
	{
		return null;
	}

	public function credentialKey(): string
	{
		return 'acme:' . $this->userId;
	}

	public function toArray(): array
	{
		return [
			'v'            => 1,
			'access_token' => $this->accessToken,
			'user_id'      => $this->userId,
		];
	}
}
```

- **`credentialKey()`** identifies the grant, not the account. When one sign-in covers several accounts (as a Tumblr login covers several blogs), give them all the same key: refreshes are locked per key and written to every account that shares it, so a single-use refresh token is never spent twice.
- **`expiresAt()`** returns null for tokens that don't expire. When it returns a time, the package calls `refreshAuth()` once the credentials are within five minutes of it, before publishing and from `social-media:refresh-accounts`.
- **`version()`** and the `v` key let a later release of your driver recognize and migrate rows it stored earlier.
- **`#[SensitiveParameter]` and `__debugInfo()`** keep the secrets out of logs. Mark every secret parameter, in the payload's constructor and in any helper that takes a token, password or OAuth code, so a stack trace in the log or in `failed_jobs` shows `Object(SensitiveParameterValue)` instead of the first characters of the secret. `__debugInfo()` hides them from `var_dump()`, `print_r()` and Xdebug.

## Capabilities

Capabilities are the network's rules. Compose-time validation, send-time checks, the image preparer and any limits your app shows in its editor all read them.

```php
use ArtisanPackUI\SocialMedia\Networks\Capabilities\AltTextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\MediaLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

new NetworkCapabilities(
	network: 'acme',
	text: new TextLimits(
		counter: 'acme',
		unit: TextUnit::Graphemes,
		maxLength: 500,
	),
	media: new MediaLimits(
		maxItems: 4,
		images: new ImageLimits(
			mimeTypes: [ 'image/jpeg', 'image/png' ],
			maxBytes: 5_000_000,
		),
		altText: new AltTextLimits( maxLength: 1000, unit: TextUnit::Graphemes ),
	),
	link: LinkBehavior::Unfurled,
	features: [ Feature::THREADS, Feature::ALT_TEXT ],
);
```

- **Text counting.** `TextLimits::$counter` names the counting rule. The package ships `mastodon`, `bluesky` and `tumblr` rules, and you can pass the class name of your own [`TextCounter`](../reference/network-contracts.md#textcounter) when the network counts differently, such as weighting links or rewriting the text before it's sent. Any other key sends the text unchanged and measures it in `$unit`. Pick the unit the network counts in, and use a shipped key only when the network counts exactly as that one does.
- **Features.** List `Feature::THREADS` exactly when your client implements `SupportsThreads`. Validation trusts the capabilities and sending trusts the client, so the two must agree.
- **Links.** When a target has a link, the first segment's `PublishRequest::$link` carries a `LinkCard` built from the target's `link_preview`. `LinkBehavior` tells validation and your app's editor what the client does with it: `Unfurled` ignores it and lets the network build its preview from the URL in the text, `Card` attaches it as a preview, and `Block` posts it as a native link block.
- **Language.** Every segment's `PublishRequest::$language` carries the post's BCP-47 language tag, or null. Send it when the network takes a post language, as Bluesky does with `langs` and Mastodon with `language`, and ignore it when it doesn't.
- **Per-account limits.** `capabilities()` receives the account, so a network whose limits vary by instance can read them from the account's `metadata`, as Mastodon does.

## The driver

The driver is built by the container, so its constructor can ask for services.

```php
// app/SocialNetworks/Acme/AcmeDriver.php
namespace App\SocialNetworks\Acme;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

class AcmeDriver implements NetworkDriver
{
	public const KEY = 'acme';

	public function __construct( protected SafeHttp $http )
	{
	}

	public function key(): string
	{
		return self::KEY;
	}

	public function label(): string
	{
		return 'Acme';
	}

	public function client( SocialAccount $account ): NetworkClient
	{
		return new AcmeClient( $account, $this->http );
	}

	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		return new NetworkCapabilities( /* as above */ );
	}

	public function authPayloadClass(): string
	{
		return AcmeAuthPayload::class;
	}
}
```

`key()` must return the key the driver is registered under, or the registry throws `InvalidNetworkDriverException`. Keep it stable: it's stored in every account's `network` column.

## The client

A client acts for one account. It reads `$account->auth` (already decrypted into your payload class) and the account's columns, but never writes the account: the package persists refreshed credentials and profile changes itself.

```php
// app/SocialNetworks/Acme/AcmeClient.php
namespace App\SocialNetworks\Acme;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use Carbon\CarbonImmutable;

class AcmeClient implements NetworkClient, SupportsThreads
{
	public function __construct(
		protected SocialAccount $account,
		protected SafeHttp $http,
	) {
	}

	public function publish( PublishRequest $request ): PublishedPost
	{
		return $this->post( $request, null );
	}

	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost
	{
		return $this->post( $request, $replyTo->parent->id );
	}

	public function delete( PostReference $post ): void
	{
		try {
			$this->call( 'DELETE', '/api/posts/' . rawurlencode( $post->id ), 'delete' );
		} catch ( RejectedException $exception ) {
			if ( 404 !== $exception->httpStatus ) {
				throw $exception;
			}
		}
	}

	public function fetchAccountMetrics(): AccountMetrics
	{
		$data = $this->call( 'GET', '/api/me', 'fetchAccountMetrics' )->json();

		return new AccountMetrics(
			followers: $data['followers'] ?? null,
			following: $data['following'] ?? null,
			posts: $data['posts'] ?? null,
		);
	}

	public function fetchPostMetrics( array $posts ): array
	{
		$metrics = [];

		foreach ( $posts as $post ) {
			try {
				$data = $this->call( 'GET', '/api/posts/' . rawurlencode( $post->id ), 'fetchPostMetrics' )->json();
			} catch ( RejectedException $exception ) {
				if ( 404 === $exception->httpStatus ) {
					continue;
				}

				throw $exception;
			}

			$metrics[ $post->id ] = new PostMetrics( likes: $data['likes'] ?? null, replies: $data['replies'] ?? null );
		}

		return $metrics;
	}

	public function verifyAuth(): AccountProfile
	{
		$data = $this->call( 'GET', '/api/me', 'verifyAuth' )->json();

		return new AccountProfile(
			externalId: (string) $data['id'],
			handle: $data['handle'] ?? null,
			displayName: $data['name'] ?? null,
		);
	}

	public function refreshAuth(): AuthPayload
	{
		return $this->account->auth;
	}

	public function idempotency(): IdempotencyGuarantee
	{
		return IdempotencyGuarantee::forSeconds( 86400 );
	}

	protected function post( PublishRequest $request, ?string $replyTo ): PublishedPost
	{
		$data = $this->call( 'POST', '/api/posts', 'publish', [
			'headers' => [ 'Idempotency-Key' => $request->idempotencyKey ],
			'json'    => array_filter( [
				'text'        => $request->body,
				'in_reply_to' => $replyTo,
			] ),
		], true )->json();

		return new PublishedPost(
			new PostReference( (string) $data['id'], $data['url'] ?? null ),
			CarbonImmutable::parse( $data['created_at'] ?? 'now' ),
		);
	}
}
```

What the contract expects of each method:

- **`publish()` and `publishReply()`** send `PublishRequest::$body`, attach `$media` (images already prepared within your limits, with alt text) and handle `$link` as your `LinkBehavior` says. Send `$idempotencyKey` as the network's idempotency key when it has one, and `$language` as the post's language when the network takes one. For a reply, `ReplyContext` gives the thread's first post and the post being replied to. Return the post's id and URL; anything else you'll need later (such as Bluesky's `cid`) goes in `PostReference::$meta`, which is stored and handed back with replies and metric reads.
- **`delete()`** treats a post that's already gone as success.
- **`fetchPostMetrics()`** leaves out posts that are deleted or no longer visible, and uses `null` for counts the network doesn't report, never zero.
- **`verifyAuth()`** is read-only. If it returns a different `externalId` than the account's, the account is moved to `reconnect_required`, because the credentials now belong to someone else.
- **`refreshAuth()`** returns new credentials without saving them. A network whose tokens don't expire returns the stored payload.

## Classify every failure

The jobs decide what to retry from the exception's type, so the one rule a client must follow is to answer: could this request have taken effect?

| Exception | Meaning | What the publish job does |
|---|---|---|
| `RejectedException` | It definitely didn't take effect. | Fails the target, or retries after `backoff_seconds` when `retryable` is true, up to `max_attempts`. |
| `RateLimitedException` | Rate limited. | Waits until `retryAt` without counting an attempt, up to `max_rate_limit_wait_minutes`. |
| `AuthenticationException` | The credentials are invalid or revoked. | Refreshes once, then fails the target and moves the account to `reconnect_required`. A refused refresh moves every account on the same credential key. |
| `AmbiguousException` | A write may have taken effect. Throw it only from `publish()` and `publishReply()`. | Re-sends while `idempotency()` covers the segment's first attempt; otherwise fails the target with "This may have posted". |

Anything else a client throws escapes the job as an ordinary exception. Catch transport and parsing errors and map them. Here's the mapping the example uses:

```php
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

protected function call( string $method, string $path, string $operation, array $options = [], bool $posting = false ): Response
{
	$options['headers'] = array_merge(
		[
			'Accept'        => 'application/json',
			'Authorization' => 'Bearer ' . $this->account->auth->accessToken,
		],
		$options['headers'] ?? [],
	);

	try {
		$response = $this->http->send( $method, rtrim( (string) $this->account->instance_url, '/' ) . $path, $options );
	} catch ( UnsafeRequestException $exception ) {
		throw new RejectedException( $exception->getMessage(), AcmeDriver::KEY, $operation, previous: $exception );
	} catch ( RequestNotSentException $exception ) {
		throw new RejectedException( $exception->getMessage(), AcmeDriver::KEY, $operation, retryable: true, previous: $exception );
	} catch ( ConnectionException $exception ) {
		if ( $posting ) {
			throw new AmbiguousException( $exception->getMessage(), AcmeDriver::KEY, $operation, previous: $exception );
		}

		throw new RejectedException( $exception->getMessage(), AcmeDriver::KEY, $operation, retryable: true, previous: $exception );
	}

	$status = $response->status();

	if ( $response->successful() ) {
		return $response;
	}

	if ( 429 === $status ) {
		throw new RateLimitedException( 'Acme is rate limiting requests.', AcmeDriver::KEY, $operation, RateLimitHeaders::retryAfter( $response->headers() ) );
	}

	if ( 401 === $status ) {
		throw new AuthenticationException( 'Acme refused the account\'s credentials.', AcmeDriver::KEY, $operation );
	}

	$message = sprintf( 'Acme refused the request (HTTP %d).', $status );

	if ( $posting && ( 408 === $status || $status >= 500 ) ) {
		throw new AmbiguousException( $message, AcmeDriver::KEY, $operation, $status );
	}

	throw new RejectedException( $message, AcmeDriver::KEY, $operation, $status >= 500 || 408 === $status, $status );
}
```

- A refused host (`UnsafeRequestException`) is a non-retryable rejection. Its message names only the host. The one exception is `RESPONSE_TOO_LARGE` on a write: it's raised after the request was sent, so treat it as ambiguous.
- `RequestNotSentException` means the request never left, so even a write is safely retryable. Catch it before `ConnectionException`, which it extends.
- A lost connection or a timeout during a write is ambiguous; during a read it's a retryable rejection.
- `RateLimitHeaders::retryAfter()` reads `Retry-After`, `X-RateLimit-Reset` and `ratelimit-reset`. Pass `retryAt` instead when the network reports a reset time some other way, such as a daily cap.
- Exception messages are shown to admins in the post's status. Write them for a person, and keep tokens and other secrets out of them and out of `$context`.

## Idempotency

`idempotency()` tells the package how long the network deduplicates a repeated publish with the same key. It's what makes retrying a timed-out post safe.

| Guarantee | When to use it |
|---|---|
| `IdempotencyGuarantee::permanent()` | A repeated publish can never create a second post, for example because the client derives the post's id from `$idempotencyKey`, or looks the key up before writing (as the Bluesky client does). |
| `IdempotencyGuarantee::forSeconds( $n )` | The network honors an idempotency key for a limited window, as Mastodon does for an hour. |
| `IdempotencyGuarantee::none()` | The network has no deduplication, as Tumblr doesn't. An ambiguous publish is never re-sent. |

Promise only what the network really guarantees. Overstating it turns a timeout into a double post. See [Idempotency](../reliability/idempotency.md).

## Use SafeHttp for hosts admins type in

When the host your client calls comes from an admin (an instance URL, a self-hosted server, a page to build a link card from), send the request through [`SafeHttp`](outbound-http.md), as the example does. It refuses private and reserved addresses, pins the connection to the address it checked, checks every redirect, and caps response sizes. A client for a network with one fixed public API host can use Laravel's `Http` client directly.

## Revoke credentials on uninstall

If the network can revoke a token, implement `RevokesAuth` on the driver. `social-media:teardown` calls it once per credential key before dropping the package's tables:

```php
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;

class AcmeDriver implements NetworkDriver, RevokesAuth
{
	public function revokeAuth( SocialAccount $account ): bool
	{
		$auth = $account->auth;

		if ( ! $auth instanceof AcmeAuthPayload ) {
			return false;
		}

		$response = $this->http->send( 'POST', rtrim( (string) $account->instance_url, '/' ) . '/api/oauth/revoke', [
			'json' => [ 'token' => $auth->accessToken ],
		] );

		if ( ! $response->successful() ) {
			throw new RejectedException( 'Acme refused to revoke the token.', self::KEY, 'revoke', httpStatus: $response->status() );
		}

		return true;
	}
}
```

Read only the account's stored payload, never your app's settings, so revocation still works while the app is being uninstalled. Throw `RejectedException` when the network refuses or can't be reached; a token the network already considers revoked counts as revoked.

## Register the driver

Add it to the published config:

```php
// config/social-media.php
use App\SocialNetworks\Acme\AcmeDriver;

'networks' => [
	Network::MASTODON => MastodonDriver::class,
	Network::BLUESKY  => BlueskyDriver::class,
	Network::TUMBLR   => TumblrDriver::class,
	AcmeDriver::KEY   => AcmeDriver::class,
],
```

Or register it at runtime, such as from a package's service provider, without touching the app's config:

```php
use App\SocialNetworks\Acme\AcmeDriver;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

public function boot(): void
{
	SocialMedia::networks()->extend( AcmeDriver::KEY, fn ( $app ) => $app->make( AcmeDriver::class ) );
}
```

Then connect accounts by passing a `ConnectedAccount` with your payload to `SocialAccount::connect()`:

```php
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;

$account = SocialAccount::connect( new ConnectedAccount(
	network: AcmeDriver::KEY,
	externalId: $user['id'],
	auth: new AcmeAuthPayload( $token, $user['id'] ),
	handle: $user['handle'],
	instanceUrl: $instanceUrl,
) );
```

`connect()` refuses a payload that isn't the driver's `authPayloadClass()`.

## Test it

Fake the HTTP layer and drive the client through the real publish flow:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use Illuminate\Support\Facades\Http;

it( 'publishes a thread to Acme', function (): void {
	config( [ 'social-media.http.allow_private_hosts' => true ] );

	Http::preventStrayRequests();
	Http::fake( [
		'acme.test/api/posts' => Http::sequence()
			->push( [ 'id' => '1', 'url' => 'https://acme.test/p/1' ] )
			->push( [ 'id' => '2', 'url' => 'https://acme.test/p/2' ] ),
	] );

	$account = SocialAccount::connect( new ConnectedAccount(
		network: AcmeDriver::KEY,
		externalId: 'u1',
		auth: new AcmeAuthPayload( 'token', 'u1' ),
		instanceUrl: 'https://acme.test',
	) );

	$post   = SocialPost::factory()->create();
	$target = $post->addTarget( $account, [ 'One', 'Two' ] );

	SocialMedia::publisher()->publishNow( $post );

	expect( $target->fresh()->status->value )->toBe( 'published' );
	Http::assertSent( fn ( $request ) => 'Two' === $request['text'] && '1' === $request['in_reply_to'] );
} );
```

`allow_private_hosts` lets `SafeHttp` reach a test host without a DNS lookup; leave it off outside tests. Also test the failure mapping: a 503 on `publish()` should throw `AmbiguousException`, and the same status on a read should throw a retryable `RejectedException`. Once the driver works, app code that only publishes through it can be tested with [`FakeSocialNetwork`](testing-your-app.md) by faking the `acme` key: the fake keeps your driver's label, capabilities and payload class.
