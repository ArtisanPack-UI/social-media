---
title: Networks
menu_order: 90
meta_description: The network registry and every public Mastodon, Bluesky and Tumblr class: auth helpers, credentials, drivers, clients, capabilities and counters.
---

# Networks

The network registry, and the public classes of the three networks the package ships with. The connect guides show the auth helpers in use: [Mastodon](../usage/connecting-mastodon.md), [Bluesky](../usage/connecting-bluesky.md) and [Tumblr](../usage/connecting-tumblr.md). The contracts these classes implement, and the value objects they pass around, are in [Network contracts](network-contracts.md). To add a network of your own, see [Adding a network](../advanced/adding-a-network.md).

## Network

`ArtisanPackUI\SocialMedia\Networks\Network`

Keys of the networks the package ships with. Network keys are plain strings, not an enum, so a new network only needs a driver and a registry entry.

**Since:** 1.0.0

| Constant | Value |
|---|---|
| `MASTODON` | `'mastodon'` |
| `BLUESKY` | `'bluesky'` |
| `TUMBLR` | `'tumblr'` |

## NetworkRegistry

`ArtisanPackUI\SocialMedia\Networks\NetworkRegistry`

Resolves network drivers by key. Drivers come from the [`social-media.networks`](configuration.md) config, a map of key to driver class, and from runtime registrations with `extend()`. A runtime registration replaces a configured driver with the same key. Get it with `SocialMedia::networks()`, or resolve it from the container. The config and the container are read when a driver is first resolved, not when the registry is built, so it stays current under Octane.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `driver( string $key )` | `NetworkDriver` | The driver for a network key. Throws `UnknownNetworkException` when none is registered, and `InvalidNetworkDriverException` when the registered one is invalid. |
| `extend( string $key, Closure $factory )` | `static` | Registers a driver factory at runtime. The factory receives the container and returns a `NetworkDriver` whose `key()` is `$key`. |
| `has( string $key )` | `bool` | Whether a driver is registered for the key. |
| `keys()` | `list<string>` | Every registered key, configured ones first. |

`has()` and `keys()` throw `InvalidNetworkDriverException` when the networks config is malformed.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

foreach ( SocialMedia::networks()->keys() as $key ) {
	$labels[ $key ] = SocialMedia::networks()->driver( $key )->label();
}
```

## Mastodon

### MastodonAuth

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuth`

Stateless helpers for connecting a Mastodon account with OAuth. Your app owns the flow and stores the app registration; these methods make the HTTP calls. Resolve it with `app( MastodonAuth::class )`. Calls go through [`SafeHttp`](http.md). They aren't gated by the publishing gate. See [Connecting Mastodon](../usage/connecting-mastodon.md).

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `DEFAULT_SCOPES` | `[ 'read:accounts', 'read:statuses', 'write:statuses', 'write:media' ]` | Enough to publish, delete and read metrics. |

| Method | Returns | Description |
|---|---|---|
| `normalizeInstanceUrl( string $input )` | `string` | Normalizes an instance an admin typed, a bare host or a URL, to `https://host` (with a port when it isn't the default). Throws `RejectedException`, with a message safe to show, when it isn't usable. Needs DNS. |
| `registerApp( string $instanceUrl, string $clientName, array $redirectUris, ?string $website = null, array $scopes = self::DEFAULT_SCOPES )` | [`MastodonAppRegistration`](#mastodonappregistration) | Registers an app with `POST /api/v1/apps`. Store the result, once per instance. Throws `InvalidArgumentException` with no redirect URI, `RejectedException` when the instance refuses. |
| `authorizeUrl( MastodonAppRegistration $app, string $redirectUri, string $state, ?string $codeChallenge = null )` | `string` | The authorization URL. `$codeChallenge` is a PKCE S256 challenge, for Mastodon 4.3 and later. Throws `InvalidArgumentException` when the redirect URI isn't registered. |
| `exchangeCode( MastodonAppRegistration $app, string $code, string $redirectUri, ?string $codeVerifier = null )` | `ConnectedAccount` | Exchanges the code for a token, then reads the account and the instance's limits (into `metadata.instance_limits`). The handle uses the instance's account domain when the API is served from a subdomain of it. Revokes the token if a read fails. Throws `AuthenticationException` or `RejectedException` when the instance refuses. |
| `revoke( MastodonAppRegistration $app, string $accessToken )` | `void` | Revokes a token with `POST /oauth/revoke`. A token that's already revoked isn't an error. Throws `RejectedException` when the instance refuses. |
| `registrationFor( MastodonAuthPayload $auth )` | `MastodonAppRegistration` | The registration a stored payload was issued by. Its redirect URIs are unknown, so it can only revoke. Throws `InvalidArgumentException` when the payload's instance URL isn't an http(s) origin. |

The constructor takes an internal class; resolve the helper from the container.

### MastodonAppRegistration

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAppRegistration`

An app registered on one Mastodon instance. A read-only value object. Store it once per instance, encrypted, because it holds the client secret.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$instanceUrl` | `string` | The normalized instance URL, `https://host`. |
| `$clientId` | `string` | The client id. |
| `$clientSecret` | `string` | The client secret. |
| `$redirectUris` | `list<string>` | The registered redirect URIs. |
| `$scopes` | `list<string>` | The registered scopes. Defaults to `MastodonAuth::DEFAULT_SCOPES`. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $instanceUrl, string $clientId, string $clientSecret, array $redirectUris, array $scopes = MastodonAuth::DEFAULT_SCOPES )` | | Throws `InvalidArgumentException` when the instance URL isn't an http(s) origin. |
| `fromArray( array $data )` *(static)* | `self` | Rebuilds a registration from `toArray()`. Throws `InvalidArgumentException` when a required field is missing or the URL is invalid. |
| `toArray()` | `array` | `instance_url`, `client_id`, `client_secret`, `redirect_uris` and `scopes`, for storage. |

### MastodonAuthPayload

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload`

A Mastodon account's stored credentials, implementing [`AuthPayload`](network-contracts.md). It copies the app's client id and secret, so the package can revoke the token without your app. Mastodon tokens don't expire. Stored encrypted in the account's `auth` column.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `VERSION` | `1` | The payload schema version. |

| Property | Type | Description |
|---|---|---|
| `$instanceUrl` | `string` | `https://host`. |
| `$accountId` | `string` | The account's id on the instance. |
| `$clientId` | `string` | The app's client id. |
| `$clientSecret` | `string` | The app's client secret. |
| `$accessToken` | `string` | The access token. |
| `$tokenType` | `string` | Normally `Bearer`. |
| `$scope` | `string` | The granted scopes, space-separated. |
| `$createdAt` | `?int` | When the token was issued, as a Unix timestamp. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $instanceUrl, string $accountId, string $clientId, string $clientSecret, string $accessToken, string $tokenType = 'Bearer', string $scope = '', ?int $createdAt = null )` | | Creates the payload. |
| `fromArray( array $data )` *(static)* | `static` | Rebuilds a payload from storage. Missing fields become empty strings, so a damaged row still loads and fails on its first call. |
| `version()` | `int` | `VERSION`. |
| `expiresAt()` | `?CarbonImmutable` | Always `null`. |
| `credentialKey()` | `string` | `mastodon:{instance host}:{account id}`. |
| `host()` | `string` | The instance's host, with any port. |
| `isUsable()` | `bool` | Whether the instance URL and access token are set. |
| `toArray()` | `array<string, mixed>` | The stored array. |

### MastodonDriver

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonDriver`

The Mastodon driver, registered under `mastodon`. Implements `NetworkDriver` and `RevokesAuth`. Get it with `SocialMedia::networks()->driver( 'mastodon' )`.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `key()` | `string` | `mastodon`. |
| `label()` | `string` | `Mastodon`. |
| `client( SocialAccount $account )` | `NetworkClient` | A [`MastodonClient`](#mastodonclient) bound to the account. |
| `capabilities( ?SocialAccount $account = null )` | `NetworkCapabilities` | The account's instance limits over the stock values, or the stock values without an account. |
| `authPayloadClass()` | `class-string` | `MastodonAuthPayload::class`. |
| `revokeAuth( SocialAccount $account )` | `bool` | Revokes the account's token with the app credentials in its payload. `false` when it has no token. Throws `RejectedException` when the instance refuses or can't be reached. Doesn't check the publishing gate. |

The constructor takes internal classes; resolve the driver through the registry.

### MastodonClient

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonClient`

Publishes to, reads from and deletes on one Mastodon account. Implements `NetworkClient` and `SupportsThreads`. A post's language, when set, is sent as the status's `language`. Built by `MastodonDriver::client()`; get one through [`AccountCredentials::client()`](accounts.md#accountcredentials) so its credentials are fresh. It reads the account's credentials on every call and never writes the account.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `IDEMPOTENCY_SECONDS` | `3600` | How long Mastodon keeps an `Idempotency-Key`. |
| `METRICS_BATCH_SIZE` | `20` | The most ids in one `GET /api/v1/statuses?id[]=` call. |

| Method | Returns | Description |
|---|---|---|
| `publish( PublishRequest $request )` | `PublishedPost` | Posts a segment as a top-level status, with its `Idempotency-Key`. The reference's url is the status `url`, or its `uri` when `url` isn't an http(s) URL, and null when neither is. |
| `publishReply( PublishRequest $request, ReplyContext $replyTo )` | `PublishedPost` | Posts a segment as a reply, with `in_reply_to_id`. |
| `delete( PostReference $post )` | `void` | Deletes a status. One that's already gone counts as deleted. |
| `fetchAccountMetrics()` | `AccountMetrics` | Followers, following and status count. |
| `fetchPostMetrics( array $posts )` | `array<array-key, PostMetrics>` | Favourites, boosts, replies and quotes, keyed by status id. Batched on Mastodon 4.3 and later, one status at a time otherwise. Deleted or hidden statuses are left out. Numeric ids become int keys, so look metrics up by id. |
| `verifyAuth()` | `AccountProfile` | Proves the token works and returns the profile, with the instance's current limits in `metadata.instance_limits`. The handle uses the instance's account domain when the API is served from a subdomain of it. |
| `refreshAuth()` | `AuthPayload` | Returns the stored payload unchanged. |
| `idempotency()` | `IdempotencyGuarantee` | One hour. |

### MastodonCapabilities

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities`

Mastodon's [capabilities](network-contracts.md): the stock values, overlaid with the limits an instance reports. The limits are cached on the account in `metadata.instance_limits`, under the keys in `INSTANCE_LIMIT_KEYS`. A key that's missing or invalid keeps its stock value.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `MAX_CHARACTERS` | `500` | The stock character limit. |
| `MAX_MEDIA_ATTACHMENTS` | `4` | The stock media limit per status. |
| `IMAGE_SIZE_LIMIT` | `16_777_216` | The stock image size limit, 16 MiB. |
| `IMAGE_MATRIX_LIMIT` | `33_177_600` | The stock pixel limit. |
| `GIF_MATRIX_LIMIT` | `921_600` | The GIF pixel limit. The API doesn't report it. |
| `DESCRIPTION_LIMIT` | `1500` | The alt-text limit assumed when the instance doesn't report one. |
| `IMAGE_MIME_TYPES` | `[ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ]` | The stock image types. |
| `INSTANCE_LIMIT_KEYS` | `array<string, string>` | The `metadata.instance_limits` keys (`max_characters`, `characters_reserved_per_url`, `max_media_attachments`, `image_size_limit`, `image_matrix_limit`, `supported_mime_types`, `description_limit`) and the instance API field each caches. |

| Method | Returns | Description |
|---|---|---|
| `forAccount( ?SocialAccount $account = null )` *(static)* | `NetworkCapabilities` | The account's instance limits over the stock values. |
| `make( array $instanceLimits = [] )` *(static)* | `NetworkCapabilities` | Capabilities from limits keyed as in `INSTANCE_LIMIT_KEYS`. An empty array gives the stock values. |

### MastodonTextCounter

`ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonTextCounter`

The `mastodon` counting rule, implementing [`TextCounter`](network-contracts.md) and mirroring Mastodon's own: every http(s) URL counts as `urlLength` characters (23 unless the instance says otherwise), a mention `@user@domain` counts as `@user`, and the result is counted in graphemes. Bare domains count literally. The text is sent unchanged.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `KEY` | `'mastodon'` | The counter key. |
| `DEFAULT_URL_LENGTH` | `23` | The URL weight when the limits don't set one. |
| `URL_PLACEHOLDER` | `'x'` | The stand-in for a URL in the countable text. |

| Method | Returns | Description |
|---|---|---|
| `sentText( string $text, TextLimits $limits )` | `string` | The text, unchanged. |
| `measure( string $text, TextLimits $limits )` | `int` | The length as Mastodon counts it. Saturates at `PHP_INT_MAX`. |
| `blocks( string $sentText )` | `list<string>` | The whole text as one block. |
| `countableText( string $text )` | `array{text: string, urls: int}` | The text Mastodon counts, with each URL as one `x`, and the number of URLs. |

## Bluesky

### BlueskyAuth

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuth`

Stateless helpers for connecting a Bluesky account with an app password. The account's PDS comes from its DID document, so accounts on any PDS work. Resolve it with `app( BlueskyAuth::class )`. Calls go through [`SafeHttp`](http.md). See [Connecting Bluesky](../usage/connecting-bluesky.md).

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `resolveHandle( string $handle )` | [`BlueskyIdentity`](#blueskyidentity) | Resolves a handle, with or without `@`, to its DID and PDS, verified both ways. Throws `RejectedException` when it doesn't resolve or isn't claimed by its DID. |
| `createSession( string $identifier, string $appPassword )` | `ConnectedAccount` | Signs in with a handle or DID and an app password, then reads the profile. The external id is the DID, and `metadata` holds `did` and `pds_url`. |
| `refreshSession( BlueskyAuthPayload $auth )` | `BlueskyAuthPayload` | Exchanges the refresh JWT for a new session. The old refresh JWT is spent, so store the result. Throws `AuthenticationException` when the refresh JWT is expired or revoked, or the PDS reports the account as not active (`context['xrpc_error']` is `AccountInactive`), `RejectedException` otherwise. |
| `deleteSession( BlueskyAuthPayload $auth )` | `bool` | Ends a session. `false` when there was no session or the PDS refused its credentials. Throws `RejectedException` for other refusals. |
| `startSession( BlueskyIdentity $identity, string $appPassword, string $operation )` | `BlueskyAuthPayload` | Creates a session on a resolved identity's PDS. `$operation` names the call in exceptions. `createSession()` uses it; you normally won't. Throws `AuthenticationException` when the PDS refuses or reports the account as not active, `RejectedException` when the session is for another account or wasn't made with an app password. |

`createSession()` throws:

- `AuthenticationException` when the PDS refuses the credentials, or reports the account as deactivated, suspended or taken down.
- `RateLimitedException` when the PDS is limiting sign-ins.
- `RejectedException` when the identifier can't be resolved, or the password isn't an app password. The message is safe to show.

The constructor takes internal classes; resolve the helper from the container.

### BlueskyIdentity

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyIdentity`

A resolved atproto identity. A read-only value object.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$did` | `string` | The DID, `did:plc:…` or `did:web:…`. |
| `$handle` | `?string` | The handle, lowercased, when it's verified both ways. |
| `$pdsUrl` | `string` | The PDS URL, `https://host`, without a trailing slash. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $did, ?string $handle, string $pdsUrl )` | | Creates the identity. |

### BlueskyAuthPayload

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload`

A Bluesky account's stored session, implementing [`AuthPayload`](network-contracts.md). The session is stored and refreshed, never created per publish, because sign-ins are tightly rate limited. The app password is kept, encrypted, so a new session can start when the refresh JWT has lapsed. Refresh JWTs are single-use.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `VERSION` | `1` | The payload schema version. |
| `EXPIRY_LEEWAY_SECONDS` | `30` | How many seconds before its expiry the access JWT counts as expired. |

| Property | Type | Description |
|---|---|---|
| `$did` | `string` | The account's DID. |
| `$pdsUrl` | `string` | The PDS URL. |
| `$appPassword` | `string` | The app password the session was created with. |
| `$accessJwt` | `string` | The access JWT. |
| `$refreshJwt` | `string` | The refresh JWT. |
| `$accessExpiresAt` | `?int` | When the access JWT expires, as a Unix timestamp. |
| `$refreshExpiresAt` | `?int` | When the refresh JWT expires, as a Unix timestamp. |
| `$handle` | `?string` | The verified handle when the session was created. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $did, string $pdsUrl, string $appPassword, string $accessJwt, string $refreshJwt, ?int $accessExpiresAt = null, ?int $refreshExpiresAt = null, ?string $handle = null )` | | Creates the payload. |
| `fromArray( array $data )` *(static)* | `static` | Rebuilds a payload from storage. Missing fields become empty strings. |
| `fromSession( string $did, string $pdsUrl, string $appPassword, string $accessJwt, string $refreshJwt, ?string $handle = null )` *(static)* | `self` | Builds a payload from a session response, reading the expiries from the JWTs. |
| `version()` | `int` | `VERSION`. |
| `expiresAt()` | `?CarbonImmutable` | When the access JWT expires. |
| `accessExpired()` | `bool` | Whether the access JWT is within `EXPIRY_LEEWAY_SECONDS` of its expiry or past it. |
| `credentialKey()` | `string` | `bluesky:{did}`. |
| `host()` | `string` | The PDS host, with any port. |
| `isUsable()` | `bool` | Whether the DID, PDS URL and access JWT are set. |
| `toArray()` | `array<string, mixed>` | The stored array. |

### BlueskyDriver

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyDriver`

The Bluesky driver, registered under `bluesky`. Implements `NetworkDriver` and `RevokesAuth`.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `key()` | `string` | `bluesky`. |
| `label()` | `string` | `Bluesky`. |
| `client( SocialAccount $account )` | `NetworkClient` | A [`BlueskyClient`](#blueskyclient) bound to the account. |
| `capabilities( ?SocialAccount $account = null )` | `NetworkCapabilities` | Bluesky's capabilities, the same for every account. |
| `authPayloadClass()` | `class-string` | `BlueskyAuthPayload::class`. |
| `revokeAuth( SocialAccount $account )` | `bool` | Ends the stored session. The app password stays valid until the user deletes it. `false` when there was no session or its credentials were refused. Throws `RejectedException` when the PDS refuses or can't be reached. Doesn't check the publishing gate. |

The constructor takes internal classes; resolve the driver through the registry.

### BlueskyClient

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyClient`

Publishes to, reads from and deletes on one Bluesky account. Implements `NetworkClient` and `SupportsThreads`. A post's language, when set, is sent as the record's `langs`, which drives Bluesky's language feeds and filters. Built by `BlueskyDriver::client()`.

Posts are written under a record key derived from the segment's idempotency key, and carry that key in the `artisanpackIdempotencyKey` field. Before writing, the client looks the key up: a record the segment made on an earlier attempt is returned instead of posting again, so the idempotency guarantee is permanent. An expired access JWT is reported as an `AuthenticationException` without a call, so the caller refreshes.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `COLLECTION` | `'app.bsky.feed.post'` | The collection posts are written to. |
| `PROFILE_URL` | `'https://bsky.app/profile/'` | The web URL profiles live under. |
| `METRICS_BATCH_SIZE` | `25` | The most URIs in one `getPosts` call. |
| `MAX_MENTION_LOOKUPS` | `20` | The most distinct mentions resolved per post. The rest stay plain text. |
| `KEY_FIELD` | `'artisanpackIdempotencyKey'` | The record field holding the segment's idempotency key. |
| `MAX_RECORD_KEY_PROBES` | `16` | The most record keys tried for one segment. |
| `MENTION_LOOKUP_BUDGET` | `10` | Seconds all mention lookups for one post may take. |
| `MENTION_LOOKUP_TIMEOUT` | `5` | Seconds to resolve one mention. |

| Method | Returns | Description |
|---|---|---|
| `parseAtUri( string $uri )` *(static)* | `?array{repo: string, collection: string, rkey: string}` | Splits an `at://` record URI. `null` when it isn't one. |
| `publish( PublishRequest $request )` | `PublishedPost` | Posts a segment. The reference's id is the AT-URI, and `meta.cid` its CID. Images go up as blobs; without images, the link card is built from the target's link preview or the page's Open Graph tags. |
| `publishReply( PublishRequest $request, ReplyContext $replyTo )` | `PublishedPost` | Posts a reply with the thread's root and parent. |
| `delete( PostReference $post )` | `void` | Deletes a post. One that's already gone counts as deleted. |
| `fetchAccountMetrics()` | `AccountMetrics` | Followers, following and post count. |
| `fetchPostMetrics( array $posts )` | `array<string, PostMetrics>` | Likes, reposts, replies and quotes, keyed by AT-URI, 25 posts a call. Deleted or hidden posts are left out. |
| `verifyAuth()` | `AccountProfile` | Proves the session works. `metadata` holds the DID and PDS URL. Throws `AuthenticationException` when the PDS reports the account as not active. |
| `refreshAuth()` | `AuthPayload` | Refreshes the session, or starts one from the stored app password when the refresh JWT has lapsed or the PDS reports the account as not active, following a PDS move for `did:plc` only. Store the result: the old refresh JWT is spent. |
| `idempotency()` | `IdempotencyGuarantee` | Permanent. |

### BlueskyCapabilities

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities`

Bluesky's capabilities, the same for every account. A post has one embed, so a post with images gets no link card.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `MAX_GRAPHEMES` | `300` | The grapheme limit. |
| `MAX_BYTES` | `3000` | The UTF-8 byte limit. |
| `MAX_IMAGES` | `4` | Images per post. |
| `IMAGE_MAX_BYTES` | `2_000_000` | The image size limit. |
| `IMAGE_MAX_DIMENSION` | `4000` | The longest side images are brought under. |
| `ALT_TEXT_MAX_LENGTH` | `2000` | The alt-text cap, in UTF-16 code units. |
| `IMAGE_MIME_TYPES` | `[ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ]` | The image types Bluesky accepts. |

| Method | Returns | Description |
|---|---|---|
| `make()` *(static)* | `NetworkCapabilities` | Builds the capabilities. |

### BlueskyTextCounter

`ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyTextCounter`

The `bluesky` counting rule, implementing [`TextCounter`](network-contracts.md): the text that's sent, after the official app's link shortening, counted in graphemes, with its UTF-8 bytes checked separately. An http(s) link loses its scheme, and a path longer than 15 characters becomes its first 13 followed by `...`. Bare domains are links but keep their written form. The client builds the sent text the same way, so the count and the post match.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `KEY` | `'bluesky'` | The counter key. |

| Method | Returns | Description |
|---|---|---|
| `sentText( string $text, TextLimits $limits )` | `string` | The text with its links shortened. |
| `measure( string $text, TextLimits $limits )` | `int` | The length of the shortened text, in the limits' unit. |
| `blocks( string $sentText )` | `list<string>` | The whole text as one block. |
| `shorten( string $text )` | `string` | The text with every link shortened. |
| `shortUrl( string $url )` | `string` | One URL shortened. Anything that isn't an http(s) URL comes back unchanged. |

### TxtResolver

`ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver`

The interface handle resolution uses to read a handle's `_atproto` DNS TXT records. The package binds an implementation that asks the nameservers in `/etc/resolv.conf` over UDP and gives up after `bluesky.dns_timeout` seconds. Bind your own to use another resolver, such as DNS over HTTPS. A lookup should return quickly: a slow one holds up connect forms, health checks and refresh jobs.

```php
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;

$this->app->bind( TxtResolver::class, MyTxtResolver::class );
```

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `lookup( string $name )` | `list<string>` | The TXT records' text for `$name`, such as `_atproto.alice.example.com`, with a record's split strings joined. Empty when there are none or the lookup fails. |

## Tumblr

### TumblrAuth

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuth`

Stateless helpers for connecting Tumblr blogs with OAuth 2. Your app registers the Tumblr app and passes its keys as [`TumblrAppCredentials`](#tumblrappcredentials). Resolve it with `app( TumblrAuth::class )`. Tumblr documents no PKCE and has no revoke endpoint. See [Connecting Tumblr](../usage/connecting-tumblr.md).

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `DEFAULT_SCOPES` | `[ 'basic', 'write', 'offline_access' ]` | `offline_access` is what returns a refresh token. |
| `DEFAULT_EXPIRES_IN` | `2520` | The access token lifetime assumed when Tumblr doesn't send one, in seconds. |

| Method | Returns | Description |
|---|---|---|
| `authorizeUrl( TumblrAppCredentials $app, string $redirectUri, string $state, array $scopes = self::DEFAULT_SCOPES )` | `string` | The authorization URL. Keep `offline_access` in the scopes. |
| `exchangeCode( TumblrAppCredentials $app, string $code, string $redirectUri )` | [`TumblrGrant`](#tumblrgrant) | Exchanges the code for tokens and reads the user's blogs. Throws `AuthenticationException` or `RejectedException` when Tumblr refuses, or returns no refresh token. |
| `refresh( TumblrAppCredentials $app, TumblrAuthPayload $auth )` | `TumblrAuthPayload` | Exchanges the refresh token for new tokens, keeping the old refresh token when no new one comes back. Store the result on every account with its credential key. Throws `AuthenticationException` when the refresh token is refused or missing, `RejectedException` otherwise. |
| `user( string $accessToken, string $operation )` | `array` | The `user` object from `GET /v2/user/info`. `$operation` names the call in errors. Throws `AuthenticationException` or `RejectedException`. |

The constructor takes an internal class; resolve the helper from the container.

### TumblrAppCredentials

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAppCredentials`

A Tumblr app's OAuth consumer key and secret, which your app keeps in its own settings. They're copied into every payload the app issues. A read-only value object.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$clientId` | `string` | The OAuth consumer key. |
| `$clientSecret` | `string` | The OAuth consumer secret. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $clientId, string $clientSecret )` | | Creates the credentials. |

### TumblrGrant

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrGrant`

The result of a Tumblr login: the user and every blog they can post to, each a `ConnectedAccount` with the same payload. Let the user pick blogs and pass each to `SocialAccount::connect()`. A read-only value object.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$userName` | `string` | The Tumblr user's name. |
| `$blogs` | `list<ConnectedAccount>` | One account per blog, primary blog first. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $userName, array $blogs )` | | Creates the grant. |
| `blog( string $identifier )` | `?ConnectedAccount` | The blog with that UUID (such as `t:0aY0xL2Fi1OFJg4YxpmegQ`) or name, or `null` when the user can't post to it. |

### TumblrBlog

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrBlog`

The profile fields of one blog in a `GET /v2/user/info` response. A read-only value object. `exchangeCode()` uses it to build the grant's accounts.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$uuid` | `string` | The blog's UUID, which survives a rename. |
| `$name` | `string` | The blog's short name. |
| `$title` | `?string` | The blog's title. |
| `$avatarUrl` | `?string` | The widest avatar's URL. |
| `$url` | `?string` | The blog's URL. |
| `$primary` | `bool` | Whether it's the user's primary blog. |
| `$followers` | `?int` | The follower count, when reported. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $uuid, string $name, ?string $title, ?string $avatarUrl, ?string $url, bool $primary, ?int $followers )` | | Creates the blog. |
| `fromArray( mixed $blog )` *(static)* | `?self` | Reads one entry of `user.blogs`. `null` when it has no UUID or name. |
| `allFromUser( array $user )` *(static)* | `list<self>` | Every blog in a `user` object, primary first. |
| `displayName()` | `string` | The title, or the name when there's no title. |
| `metadata( string $userName )` | `array<string, mixed>` | `blog_name`, `user_name` and `primary`, for the account's metadata. |

### TumblrAuthPayload

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload`

A Tumblr login's stored credentials, implementing [`AuthPayload`](network-contracts.md). One payload covers every blog from the login. The app's keys are copied in, because the refresh token only works with the app that issued it.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `VERSION` | `1` | The payload schema version. |

| Property | Type | Description |
|---|---|---|
| `$clientId` | `string` | The app's consumer key. |
| `$clientSecret` | `string` | The app's consumer secret. |
| `$accessToken` | `string` | The access token. |
| `$refreshToken` | `string` | The refresh token. |
| `$expiresAt` | `?int` | When the access token expires, as a Unix timestamp. |
| `$scope` | `string` | The granted scopes, space-separated. |
| `$userName` | `string` | The Tumblr user's name. |
| `$tokenType` | `string` | Normally `bearer`. |
| `$grantId` | `string` | The primary blog's UUID, which identifies the login. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $clientId, string $clientSecret, string $accessToken, string $refreshToken, ?int $expiresAt, string $scope, string $userName, string $tokenType = 'bearer', string $grantId = '' )` | | Creates the payload. |
| `fromArray( array $data )` *(static)* | `static` | Rebuilds a payload from storage. Missing fields become empty strings. |
| `version()` | `int` | `VERSION`. |
| `expiresAt()` | `?CarbonImmutable` | When the access token expires, in UTC, or `null` when unknown. |
| `credentialKey()` | `string` | `tumblr:{client id}:{primary blog UUID}`, shared by every blog from the login. Without a grant id: `tumblr:{client id}:name:{user name}`. |
| `app()` | `TumblrAppCredentials` | The app credentials that issued the grant. |
| `isUsable()` | `bool` | Whether the access token is set. |
| `isRefreshable()` | `bool` | Whether the refresh token and app credentials are set. |
| `toArray()` | `array<string, mixed>` | The stored array. |

### TumblrDriver

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrDriver`

The Tumblr driver, registered under `tumblr`. Implements `NetworkDriver` only: Tumblr can't revoke.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `key()` | `string` | `tumblr`. |
| `label()` | `string` | `Tumblr`. |
| `client( SocialAccount $account )` | `NetworkClient` | A [`TumblrClient`](#tumblrclient) bound to the blog. |
| `capabilities( ?SocialAccount $account = null )` | `NetworkCapabilities` | Tumblr's capabilities, the same for every blog. |
| `authPayloadClass()` | `class-string` | `TumblrAuthPayload::class`. |

The constructor takes internal classes; resolve the driver through the registry.

### TumblrClient

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrClient`

Publishes to, reads from and deletes on one Tumblr blog, identified by its UUID. Implements `NetworkClient` but not `SupportsThreads`: Tumblr has no threads. Tumblr has no post language, so a post's `language` isn't sent. Built by `TumblrDriver::client()`. Tumblr takes no idempotency key, so an ambiguous post fails its target with "This may have posted" rather than being sent again.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `UPLOAD_TIMEOUT` | `120` | Seconds a post with images may take. The images go in the same request. |
| `POSTS_PAGE_SIZE` | `20` | The page size when reading recent posts. |
| `METRICS_MAX_PAGES` | `5` | Pages of recent posts read for metrics before looking up the rest one at a time. |

| Method | Returns | Description |
|---|---|---|
| `publish( PublishRequest $request )` | `PublishedPost` | Posts a segment in NPF: one text block per line, image blocks with alt text, and the link card as a link block. |
| `delete( PostReference $post )` | `void` | Deletes a post. One that's already gone counts as deleted. |
| `fetchAccountMetrics()` | `AccountMetrics` | The blog's follower count. Following and post counts are `null`. |
| `fetchPostMetrics( array $posts )` | `array<array-key, PostMetrics>` | Note counts, which combine likes, reblogs and replies, keyed by post id. Deleted posts are left out. Numeric ids become int keys, so look metrics up by id. |
| `verifyAuth()` | `AccountProfile` | Proves the token works and the user can still post to the blog. |
| `refreshAuth()` | `AuthPayload` | Exchanges the refresh token for new tokens. Persists nothing. |
| `idempotency()` | `IdempotencyGuarantee` | None. |

### TumblrCapabilities

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities`

Tumblr's capabilities, the same for every blog. There's no thread support and no practical limit on a whole post, only a limit on each text block (each line).

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `MAX_BLOCK_LENGTH` | `4096` | Code points per text block. |
| `MAX_IMAGES` | `30` | Image blocks per post. |
| `IMAGE_MAX_BYTES` | `10_000_000` | The image size limit. |
| `IMAGE_MAX_PIXELS` | `100_000_000` | The pixel limit. |
| `IMAGE_MAX_DIMENSION` | `10_000` | The longest image side. |
| `GIF_MAX_BYTES` | `5_000_000` | The GIF size limit. |
| `ALT_TEXT_MAX_LENGTH` | `4096` | The alt-text limit, in code points. |
| `IMAGE_MIME_TYPES` | `[ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ]` | The image types Tumblr accepts. |

| Method | Returns | Description |
|---|---|---|
| `make()` *(static)* | `NetworkCapabilities` | Builds the capabilities. |

### TumblrTextCounter

`ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrTextCounter`

The `tumblr` counting rule, implementing [`TextCounter`](network-contracts.md): code points, with the limit applied to each line, since each line becomes its own text block.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `KEY` | `'tumblr'` | The counter key. |

| Method | Returns | Description |
|---|---|---|
| `lines( string $text )` *(static)* | `list<string>` | The lines that become text blocks. `\r\n`, `\r` and `\n` all end a line. |
| `sentText( string $text, TextLimits $limits )` | `string` | The text, unchanged. |
| `measure( string $text, TextLimits $limits )` | `int` | The whole text's length, in the limits' unit. |
| `blocks( string $sentText )` | `list<string>` | The text split into lines. |
