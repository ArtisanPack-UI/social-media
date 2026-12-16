# 0001: Public contracts

**Status:** Proposed · **Issue:** #1 · **Date:** 2026-12-13
**Source plan:** `plans/plugins/07-social-media-manager.md` in the Keystone repo, §5.1, §10.1

This record fixes the package's public PHP surface before any client is written:

- the network client contracts
- the stateless auth helpers
- the error taxonomy
- the seams a host app plugs into

v1.0 ships Mastodon, Bluesky and Tumblr. Adding a later network must take only a new `Networks/{Name}/` directory and a registry entry, with no change to models, jobs or the state machine.

Out of scope here: table layouts (#2), status transitions (#3) and `NetworkCapabilities` and counting (#4). Where this record needs something from them, it says so under [Inputs to sibling issues](#inputs-to-sibling-issues).

> **Note:** API limits and lifetimes quoted below are working assumptions. Confirm each one against the current docs in the client issue that implements it (#15, #16, #17). The contracts don't depend on the exact numbers.

## Principles

1. **The host never calls a network API.** Every HTTP request to Mastodon, Bluesky or Tumblr is made by this package, including the requests made while connecting an account.
2. **The package owns no flow.** It renders no forms, handles no redirects, keeps no session state and stores no app-level credentials. The host owns those.
3. Rules 1 and 2 meet in the **auth helpers.** They are stateless methods: the host passes everything in and gets value objects back.
4. **Clients classify, jobs decide.** A client reports *what happened*: rejected, ambiguous or rate-limited. Retry policy lives in the jobs (#10). The jobs read only generic signals, so a new network needs no job changes.
5. **The network key is a string.** There is no enum. A `Network` enum would have to be edited for every new network, so networks are registered instead.

## Namespaces

```text
ArtisanPackUI\SocialMedia\
  Networks\
    Contracts\{NetworkClient, SupportsThreads, NetworkDriver, AuthPayload}
    Data\{PublishRequest, PreparedMedia, LinkCard, PostReference, ReplyContext,
          PublishedPost, AccountProfile, AccountMetrics, PostMetrics,
          ConnectedAccount, IdempotencyGuarantee}
    Exceptions\{NetworkException, RejectedException, RateLimitedException,
                AuthenticationException, AmbiguousException}
    NetworkRegistry
    Mastodon\{MastodonDriver, MastodonClient, MastodonAuth, MastodonAuthPayload,
              MastodonAppRegistration, MastodonMediaUploader}
    Bluesky\{BlueskyDriver, BlueskyClient, BlueskyAuth, BlueskyAuthPayload,
             BlueskyIdentity, BlueskyMediaUploader}
    Tumblr\{TumblrDriver, TumblrClient, TumblrAuth, TumblrAuthPayload,
            TumblrAppCredentials, TumblrGrant, TumblrApi, TumblrBlog, TumblrNpf}
  Contracts\{PublishingGate, MediaResolver}
  Support\{GateDecision, ResolvedMedia, OpenPublishingGate}
```

Every class under `Data\` is a `final readonly` value object.

## Network registration

```php
interface NetworkDriver
{
	/** Stable key stored on `social_accounts.network`, such as `mastodon`. */
	public function key(): string;

	public function label(): string;

	public function client( SocialAccount $account ): NetworkClient;

	/** Defined by #4. Account-aware, because Mastodon limits are per instance. */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities;

	/** @return class-string<AuthPayload> */
	public function authPayloadClass(): string;
}
```

`NetworkRegistry` resolves drivers from `config( 'social-media.networks' )`, a map of key to driver class. It also accepts runtime registrations through `NetworkRegistry::extend( string $key, Closure $factory )`. Jobs, models and the publisher only ever call `NetworkRegistry::driver( $account->network )`. The package defines key constants on `Networks\Network` (`Network::MASTODON`, `Network::BLUESKY`, `Network::TUMBLR`), but nothing switches on them.

Auth helpers are **not** on the driver, because their signatures differ per network. A host resolves them by class from the container, for example `app( MastodonAuth::class )`.

## `NetworkClient`

One client instance is bound to one `SocialAccount`. Clients read the account's decrypted auth payload and metadata. They never write the account. Persisting a refreshed payload is the caller's job (see [Token refresh](#token-refresh)).

```php
interface NetworkClient
{
	/**
	 * Publishes one segment as a top-level post.
	 *
	 * @throws RejectedException|AmbiguousException
	 */
	public function publish( PublishRequest $request ): PublishedPost;

	/**
	 * Deletes a post. Idempotent: a post that's already gone counts as success.
	 *
	 * @throws RejectedException
	 */
	public function delete( PostReference $post ): void;

	/** @throws RejectedException */
	public function fetchAccountMetrics(): AccountMetrics;

	/**
	 * Batch read. The client chooses the batching strategy.
	 *
	 * @param  list<PostReference>  $posts
	 *
	 * @return array<string, PostMetrics> Keyed by PostReference::$id. A missing key means
	 *                                    the post is deleted or no longer visible.
	 *
	 * @throws RejectedException
	 */
	public function fetchPostMetrics( array $posts ): array;

	/**
	 * Proves the stored credentials work and returns the current profile.
	 * Read-only: never rotates a token.
	 *
	 * @throws AuthenticationException|RejectedException
	 */
	public function verifyAuth(): AccountProfile;

	/**
	 * Exchanges the stored credentials for fresh ones and returns the new payload.
	 * It doesn't persist anything.
	 *
	 * @throws AuthenticationException|RejectedException
	 */
	public function refreshAuth(): AuthPayload;

	/** How long a repeated publish with the same idempotency key is safe. */
	public function idempotency(): IdempotencyGuarantee;
}
```

### `SupportsThreads`

```php
interface SupportsThreads
{
	/** @throws RejectedException|AmbiguousException */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost;
}
```

Replies are a separate method on a capability interface, not a nullable argument on `publish()`. That way a client without threads can't be handed a reply at all. On networks without threads, the segments are collapsed into a single segment when the target is built (plan §3), before any job runs. A job that finds more than one segment on such a target skips the target with a validation error. It never calls a reply method that isn't there. Mastodon and Bluesky implement it. Tumblr doesn't.

### Value objects

| Class | Fields | Notes |
|---|---|---|
| `PublishRequest` | `idempotencyKey: string`, `body: string`, `media: list<PreparedMedia>`, `link: ?LinkCard`, `position: int`, `language: ?string` | `link` is set on segment 0 only. `language` is the post's BCP-47 tag, or null. The job sends the request unchanged on every retry. |
| `PreparedMedia` | `path: string`, `mime: string`, `altText: ?string`, `width: int`, `height: int`, `bytes: int` | Already within the network's limits (`ImagePreparer`, #13). The client uploads it through its own `{Name}MediaUploader` as part of `publish()`. |
| `LinkCard` | `url: string`, `title: ?string`, `description: ?string`, `thumbnail: ?PreparedMedia` | Built from the target's `link_preview`. Bluesky renders an external embed from it. Mastodon ignores everything but the URL in the body. Tumblr uses a link block. |
| `PostReference` | `id: string`, `url: ?string`, `meta: array<string, scalar>` | `id` is the network's id: the Mastodon status id, the Bluesky AT-URI or the Tumblr post id. `meta` holds what threading needs beyond the id, such as the Bluesky `cid`. |
| `PublishedPost` | `reference: PostReference`, `publishedAt: CarbonImmutable` | |
| `ReplyContext` | `root: PostReference`, `parent: PostReference` | Mastodon uses `parent` only. Bluesky needs both. |
| `AccountProfile` | `externalId`, `handle`, `displayName`, `avatarUrl`, `profileUrl`, `metadata: array` | `metadata` carries refreshed non-secret facts, such as Mastodon instance limits. |
| `AccountMetrics` | `followers: ?int`, `following: ?int`, `posts: ?int` | `null` means the network doesn't report the value. Never fill it with 0. |
| `PostMetrics` | `likes: ?int`, `reposts: ?int`, `replies: ?int`, `quotes: ?int`, `notes: ?int` | Same `null` rule. Tumblr reports `notes` only. |
| `IdempotencyGuarantee` | `none()`, `forSeconds( int )`, `permanent()`, `covers( CarbonInterface $firstAttemptAt, CarbonInterface $now ): bool` | |

### Per-network mapping

| Operation | Mastodon | Bluesky | Tumblr |
|---|---|---|---|
| `publish` / `publishReply` | `POST /api/v1/statuses` with an `Idempotency-Key` header, using `in_reply_to_id` for replies. Uploaded media is polled until processed, within a time limit. | `com.atproto.repo.createRecord` with an explicit `rkey` derived from the key (see below). Replies set `reply.root` and `reply.parent`. | `POST /v2/blog/{blog}/posts`, NPF, with images sent as multipart. |
| `delete` | `DELETE /api/v1/statuses/:id` | `com.atproto.repo.deleteRecord` | `POST /v2/blog/{blog}/post/delete` |
| `fetchAccountMetrics` | `GET /api/v1/accounts/verify_credentials` | `app.bsky.actor.getProfile` | `GET /v2/blog/{blog}/followers` (`total_users`) |
| `fetchPostMetrics` | `GET /api/v1/statuses?id[]=…` (4.3+), falling back to one call per id | `app.bsky.feed.getPosts`, chunked (25 URIs per call) | Recent `GET /v2/blog/{blog}/posts` pages matched by id |
| `verifyAuth` | `verify_credentials`, plus `GET /api/v2/instance` for limits | `com.atproto.server.getSession` | `GET /v2/user/info` |
| `refreshAuth` | Returns the payload unchanged: Mastodon tokens don't expire. | `com.atproto.server.refreshSession`, falling back to `createSession` from the stored app password | `POST /v2/oauth2/token` with `grant_type=refresh_token` |
| `idempotency` | `forSeconds( 3600 )`: Mastodon keeps keys for about an hour | `permanent()` | `none()` |

**Bluesky record keys.** `app.bsky.feed.post` records are keyed by TID: a 53-bit microsecond timestamp plus a 10-bit clock id. The segment's `idempotency_key` is a UUIDv7 (#2). The client derives the TID from it deterministically:

- timestamp: the UUID's milliseconds × 1000 + (`rand_a` mod 1000)
- clock id: the low 10 bits of `rand_b`

Keys stay time-ordered, and the same segment always gets the same key. Before re-sending after an ambiguous failure, the client calls `com.atproto.repo.getRecord` for that key. If the record exists, the client returns it as the published post instead of creating it again. That's why the guarantee is `permanent()`.

Two UUIDv7 keys made in the same millisecond share `rand_a` and can share the low bits of `rand_b`, so their TIDs can collide (#16 measured about 1 in 7,000 keys with ramsey/uuid). Each record therefore carries the segment's full idempotency key in an extra `artisanpackIdempotencyKey` field, which lexicon records allow. A `getRecord` hit only counts when that field matches. A key that holds another segment's record is skipped, and the client tries the same timestamp plus 1, 2, … microseconds (at most 16 keys). The sequence is the same on every attempt, so a retry walks to its own record. The PDS answers a duplicate rkey on `createRecord` with a generic 500 (an `Error` thrown by the MST), so that write is ambiguous and is resolved the same way.

## Stateless auth helpers

Rules for every helper:

- It takes all its input as arguments and returns value objects.
- It touches no database, session, cache or config beyond HTTP timeouts.
- It never redirects.
- The host generates and checks OAuth `state`, and PKCE verifiers where they're used. The package provides `Pkce::generate(): array{verifier: string, challenge: string}` as a convenience.
- Every user-supplied host (a Mastodon instance URL, a Bluesky PDS or `did:web` host) goes through `SafeHttp` (#14).
- Failures throw the same exceptions as the client.

A successful connect returns a `ConnectedAccount`:

| Field | Type | |
|---|---|---|
| `network` | `string` | |
| `externalId` | `string` | Mastodon `{account id}@{instance host}` (account ids are only unique per instance, see 0002), Bluesky DID, Tumblr blog UUID |
| `handle`, `displayName`, `avatarUrl`, `profileUrl` | `?string` | |
| `instanceUrl` | `?string` | Mastodon only |
| `auth` | `AuthPayload` | Becomes the encrypted payload |
| `metadata` | `array` | Non-secret: instance limits, DID, PDS URL |

The host persists it through the package with `SocialAccount::connect( ConnectedAccount $connection )`, implemented in #6. That method upserts on (`network`, `external_id`) and fires `AccountConnected`.

### Mastodon: `MastodonAuth`

| Method | Calls | Returns |
|---|---|---|
| `normalizeInstanceUrl( string $input ): string` | none (SafeHttp validation only) | `https://host` with no path |
| `registerApp( string $instanceUrl, string $clientName, array $redirectUris, ?string $website = null, array $scopes = self::DEFAULT_SCOPES ): MastodonAppRegistration` | `POST /api/v1/apps` | instance URL, `clientId`, `clientSecret`, redirect URIs, scopes. **The host stores it**, once per instance. |
| `authorizeUrl( MastodonAppRegistration $app, string $redirectUri, string $state, ?string $codeChallenge = null ): string` | none | The URL to send the user to |
| `exchangeCode( MastodonAppRegistration $app, string $code, string $redirectUri, ?string $codeVerifier = null ): ConnectedAccount` | `POST /oauth/token`, then `verify_credentials` and `GET /api/v2/instance` | The account, with instance limits in `metadata` |
| `revoke( MastodonAppRegistration $app, string $accessToken ): void` | `POST /oauth/revoke` | |

`DEFAULT_SCOPES` is `read:accounts read:statuses write:statuses write:media`.

### Bluesky: `BlueskyAuth`

| Method | Calls | Returns |
|---|---|---|
| `resolveHandle( string $handle ): BlueskyIdentity` | DNS `_atproto` TXT or `/.well-known/atproto-did`, then the DID document (`plc.directory` or `did:web`) | `did`, `handle`, `pdsUrl`. The handle is verified both ways against the DID document's `alsoKnownAs`. |
| `createSession( string $identifier, string $appPassword ): ConnectedAccount` | `resolveHandle` (when given a handle), then `{pds}/xrpc/com.atproto.server.createSession` and `getProfile` | The account. The app password goes into the payload (see the [payload shapes](#encrypted-auth-payload)). |
| `refreshSession( BlueskyAuthPayload $auth ): BlueskyAuthPayload` | `com.atproto.server.refreshSession` | A new payload. The old refresh JWT is now **spent**. |
| `deleteSession( BlueskyAuthPayload $auth ): void` | `com.atproto.server.deleteSession` | |

`createSession` is tightly rate-limited by the PDS, which is one reason sessions are persisted and refreshed, never re-created per publish (plan §10.2).

### Tumblr: `TumblrAuth`

| Method | Calls | Returns |
|---|---|---|
| `authorizeUrl( TumblrAppCredentials $app, string $redirectUri, string $state, array $scopes = [ 'basic', 'write', 'offline_access' ] ): string` | none | The URL to send the user to |
| `exchangeCode( TumblrAppCredentials $app, string $code, string $redirectUri ): TumblrGrant` | `POST /v2/oauth2/token`, then `GET /v2/user/info` | `TumblrGrant`: `userName` plus `blogs: list<ConnectedAccount>`, one per blog the user can post to. All of them share one token set. The host lets the user pick which blogs to connect. |
| `refresh( TumblrAppCredentials $app, TumblrAuthPayload $auth ): TumblrAuthPayload` | `POST /v2/oauth2/token` with `grant_type=refresh_token` | A new payload. Assume the refresh token rotates, and always store what comes back. |

Tumblr has no revoke endpoint. `TumblrAppCredentials` holds `clientId` and `clientSecret`, which the host collects in its settings.

Notes from #17:

- Tumblr documents no PKCE parameters, so `authorizeUrl` sends none. Disconnecting a blog doesn't revoke the grant: the user removes the app in their Tumblr settings.
- `exchangeCode` refuses a token response without a refresh token (an `AuthenticationException` asking for `offline_access`). A missing `expires_in` is taken as 2520 seconds, the docs' example value, so `expiresAt()` is never `null` and #18 always refreshes.
- `refresh` keeps the old refresh token when none comes back, and the old scope when none is sent.
- Images travel in the same multipart request as the post (`json` part first, then one part per image named by its NPF `identifier`), so there's no separate uploader. `TumblrNpf` builds the content blocks. A link card becomes a `link` block with only the fields it has; a thumbnail file can't be attached, and with only a URL Tumblr fetches the OpenGraph data itself.
- Post metrics read up to 5 pages of 20 recent posts and match them by id, then look the rest up with `?id=`. `api_key` is sent alongside the bearer token, since the docs list `/posts` as API-key authenticated.
- Because an ambiguous Tumblr post fails for good, `TumblrApi` separates a connection that was never made (curl resolve, connect, TLS and proxy failures, and connect timeouts) from one lost after sending. The first is a retryable rejection even for a post. 503 means posting is switched off, so it's retryable and never ambiguous.
- The credential key is `tumblr:{client_id}:{primary blog UUID}`, not `tumblr:{user_name}` as first planned. The user name follows the primary blog's name, which can be renamed and then taken by someone else, and `AccountCredentials::refresh()` writes a refreshed payload to every account with the key, so two logins sharing a name-based key would overwrite each other's tokens. The UUID is stored as `grant_id` and kept across refreshes. The client id is part of the key so a blog reconnected through a new app doesn't share a key with siblings still on the old app's grant.
- `expires_at` counts from the token request, not from after the profile lookup.
- `AccountCredentials::refresh()` re-reads the stored payload before refreshing, and again when the refresh is refused. When a sibling blog has already rotated the shared refresh token, the account takes the stored payload instead of spending a stale token or asking for a reconnect. #18 added the lock on the credential key; a refresh that still finds nothing new and is refused moves every account on the grant to `reconnect_required`, since they share the dead grant.
- `SafeHttp` throws `RequestNotSentException` (a `ConnectionException`) when its deadline runs out before the first hop is sent, so Tumblr retries it even for a post.
- The daily caps (`403` with `8023` or `8004`) reset at midnight US Eastern: the `reset_at` in the docs' `/v2/user/limits` example is 05:00 UTC.

## Encrypted auth payload

`social_accounts.auth` is stored encrypted, through a custom cast (#6), as JSON. It hydrates into the driver's `AuthPayload` class:

```php
interface AuthPayload
{
	/** Payload schema version, so a later change can migrate stored rows. */
	public function version(): int;

	/** When the access credential expires. `null` means it doesn't. */
	public function expiresAt(): ?CarbonImmutable;

	/**
	 * Identifies the credential grant, not the account. Accounts that share a grant
	 * share a key (Tumblr blogs from one login), so refresh locks and writes cover all of them.
	 */
	public function credentialKey(): string;

	public function toArray(): array;

	public static function fromArray( array $data ): static;
}
```

**The payload is self-sufficient.** It holds everything the package needs to publish, refresh and revoke without asking the host. App credentials are copied into it on purpose: a refresh token works only with the client id that issued it. Looking up the host's *current* keys at refresh time would therefore break the moment an admin rotated them, and storing a copy is correct, not just convenient. Rotating app keys means reconnecting, either way.

| Network | Payload fields (`v: 1`) | `expiresAt` | `credentialKey` |
|---|---|---|---|
| Mastodon | `instance_url`, `client_id`, `client_secret`, `access_token`, `token_type`, `scope`, `created_at` | `null` | `mastodon:{instance host}:{account id}` |
| Bluesky | `did`, `pds_url`, `app_password`, `access_jwt`, `refresh_jwt`, `access_expires_at`, `refresh_expires_at` | `access_expires_at`, read from the JWT `exp` | `bluesky:{did}` |
| Tumblr | `client_id`, `client_secret`, `access_token`, `refresh_token`, `expires_at`, `scope`, `user_name`, `token_type`, `grant_id` | `expires_at`. Access tokens last well under an hour. | `tumblr:{client_id}:{primary blog UUID}` (`grant_id`); `tumblr:{client_id}:name:{user_name}` for a login with no blogs |

Non-secret facts that the UI or queries need stay in plain columns or `metadata`, not only in the payload. Examples: the DID, the PDS URL, the instance URL, cached instance limits. Some of them, such as the DID, appear in both places on purpose. The client still needs them when metadata is stale, and the copy in the payload is the one it trusts.

Bluesky's stored app password is what lets an account recover by itself when its refresh JWT has lapsed. It's a secret the user can revoke in their Bluesky settings at any time, and it's stored only encrypted.

### Token refresh

On-demand refresh (#18) works like this:

1. Before any client call, if `expiresAt()` falls within 5 minutes, take a cache lock on `credentialKey()`. Don't lock on the account id.
2. Re-read the payload inside the lock. If another worker has already refreshed it, use that.
3. Otherwise call `refreshAuth()`.
4. Write the new payload to **every** account with that credential key.

Bluesky refresh tokens are single-use, and Tumblr refresh tokens should be treated the same way. With them, a per-account lock, or a write to only one of two Tumblr blogs, would destroy the grant.

## Error taxonomy

Every client and helper failure is a `NetworkException`. Each subclass answers one question for the caller: **could this have posted?**

```text
NetworkException (abstract; network key, operation, httpStatus, context)
├── RejectedException          definitely did not take effect
│   ├── RateLimitedException   + retryAfter (seconds) and retryAt
│   └── AuthenticationException  credentials invalid or revoked
└── AmbiguousException         a write may have taken effect
```

`RejectedException` carries `retryable: bool`:

- **Retryable:** a 429, or a transport failure before the request was sent (DNS, connection refused, TLS handshake).
- **Not retryable:** validation (400 or 422), permission or suspension (403), a missing reply parent (404), and `AuthenticationException`. These are shown to the user as they are. `AuthenticationException` is always non-retryable, and the caller attempts one refresh and then marks the account `ReconnectRequired` (#18).

`AmbiguousException` is raised **only by `publish` and `publishReply`**, after the request may have reached the server: a timeout after sending, a dropped connection, or a 5xx response. Other operations never raise it:

- Reads are never ambiguous.
- Media uploads aren't either: an orphaned upload is harmless, so upload failures count as rejected and retryable.
- `delete` treats a 404 as success, so it can always be retried.

Whether an ambiguous publish may be retried is decided by the job, not the client. It's safe while `$client->idempotency()->covers( $segment->first_attempted_at, now() )` holds. Otherwise the target fails with "This may have posted. Check the account before retrying." This one rule produces each network's behavior from plan §10.1:

- Mastodon retries within the hour.
- Bluesky always retries, because of the `getRecord` check.
- Tumblr fails straight away.

Rate limits are normalized from each network's headers into `retryAfter` seconds:

- Mastodon: `X-RateLimit-Reset`, an ISO time
- Bluesky: `ratelimit-reset`, epoch seconds
- `Retry-After` wherever it's present

Tumblr's daily post cap is also a `RateLimitedException`, with `retryAt` set to the cap's reset time.

## Host seams

### `PublishingGate`

```php
interface PublishingGate
{
	public function check(): GateDecision;
}
```

`GateDecision::open()` or `GateDecision::closed( string $reason, ?string $code = null )`, with `isOpen()`, `reason()` and `code()`. The reason is meant for display, and the code is for the host's own logic. The default binding is `OpenPublishingGate`. A host replaces it through the `social-media.publishing_gate` config key, which takes a class string, or with a container binding.

While the gate is closed, the package makes **no outbound call that uses a stored credential:**

- no publish and no `release()` (due posts age into `missed`, #3)
- no metrics sync
- no **auth refresh**
- no **revoke**

The last two go beyond what the plan states, and they matter. A clone of a production database holds production's refresh tokens. If the clone refreshed a Bluesky or Tumblr token, it would spend that token and break production. If it revoked one during an uninstall, it would revoke production's. Calls the host makes itself through the auth helpers, such as connecting a new account on staging, aren't gated.

### `MediaResolver`

```php
interface MediaResolver
{
	/** Returns `null` when the media item no longer exists. The target is then skipped with a message. */
	public function resolve( int|string $mediaId ): ?ResolvedMedia;
}
```

`ResolvedMedia` holds:

- `path`: a readable local file path
- `mime`
- `altText`: the default. A segment's own alt text wins.
- `width` and `height`
- `temporary: bool`

A resolver backed by a remote disk downloads to a temporary file and sets `temporary` to `true`. The package deletes the file after the upload.

Configure it as a class string in `social-media.media.resolver`, so that `config:cache` keeps working (closures can't be cached). A closure can be registered at runtime with `SocialMedia::resolveMediaUsing( Closure $resolver )`. With no resolver configured, publishing any target that has media fails validation with a configuration error.

### Queue

All package jobs use `social-media.queue.connection` (env `SOCIAL_QUEUE_CONNECTION`, default `null`, which means the app default) and `social-media.queue.name` (env `SOCIAL_QUEUE`, default `null`, which means the connection's default queue). There's no other queue configuration.

## Inputs to sibling issues

The contracts above need a few things that other design issues own:

- **#2:**
  - `idempotency_key` is a **UUIDv7** (Bluesky derives its record key from it).
  - Segments need a `first_attempted_at` timestamp for `IdempotencyGuarantee::covers()`, and somewhere to keep `PostReference::$meta`, such as an `external_meta` JSON column for the Bluesky `cid`.
  - `social_accounts` needs an indexed, non-secret `credential_key` column for shared-grant refresh.
- **#3:** the reaper and the retry backoff must leave Mastodon retries inside its one-hour idempotency window. A gate closed at `release()` leaves the post `held`. Whether a held post can later go `missed` is for #3 to decide.
- **#4:** `NetworkDriver::capabilities()` takes an optional account so Mastodon limits come from the instance. Thread support is in both places: on the client (`SupportsThreads`) for behavior, and on `NetworkCapabilities` for the UI.
- **#23:** teardown checks the publishing gate before revoking anything. As built, `AccountRevoker` checks it before starting and again before each network call. Revocation goes through an optional `RevokesAuth` driver contract, so `NetworkDriver` stays unchanged; Mastodon and Bluesky implement it, and Tumblr doesn't. It runs once per credential key.

## Alternatives considered

- **A `Network` enum.** Rejected because every new network would edit it (principle 5).
- **`publish( PublishRequest, ?ReplyContext )` on `NetworkClient`.** Rejected because a client without threads would have to reject replies at run time. `SupportsThreads::publishReply()` makes that a type error.
- **A host `AppCredentialsResolver` seam for client keys and secrets.** Rejected because refresh tokens are bound to the client that issued them, so the copy in the payload is the correct one to use.
- **Clients deciding retry safety (`AmbiguousException::$safeToRetry`).** Rejected because Mastodon's window depends on when the segment was *first* sent, and the job knows that, not the client.
