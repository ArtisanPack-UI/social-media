---
title: Testing
menu_order: 140
meta_description: FakeSocialNetwork, scripted failures, fake posts and clients, and the model factories for testing an app.
---

# Testing

The classes in `ArtisanPackUI\SocialMedia\Testing` and the model factories. [Testing your app](../advanced/testing-your-app.md) shows them in use.

## `FakeSocialNetwork`

`ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork` · implements `NetworkDriver`, `RevokesAuth`

An in-memory network that records every call and can be scripted to fail. Swap it in for any network key with `SocialMedia::fake()` or `FakeSocialNetwork::swap()`. Every account on that network then gets a fake client. It makes no HTTP requests.

Retries behave like the real network's: a publish repeated with the same idempotency key returns the original post while the fake's `IdempotencyGuarantee` covers it, and creates a second post after that. A fake starts with the guarantee of the network it replaces: one hour for Mastodon, none for Tumblr, and permanent for Bluesky and any other key.

**Since:** 1.0.0

### Constants

| Constant | Value | Description |
|---|---|---|
| `DEFAULT_NETWORK` | `fake` | The key used when none is given. The model factories build accounts on it. |
| `PUBLISH` | `publish` | `NetworkClient::publish()`. |
| `PUBLISH_REPLY` | `publishReply` | `SupportsThreads::publishReply()`. |
| `DELETE` | `delete` | `NetworkClient::delete()`. |
| `FETCH_ACCOUNT_METRICS` | `fetchAccountMetrics` | `NetworkClient::fetchAccountMetrics()`. |
| `FETCH_POST_METRICS` | `fetchPostMetrics` | `NetworkClient::fetchPostMetrics()`. |
| `VERIFY_AUTH` | `verifyAuth` | `NetworkClient::verifyAuth()`. |
| `REFRESH_AUTH` | `refreshAuth` | `NetworkClient::refreshAuth()`. |
| `REVOKE_AUTH` | `revokeAuth` | `RevokesAuth::revokeAuth()`, which teardown calls. |
| `OPERATIONS` | `list<string>` | Every operation above, for `failOn()` and `calls()`. |

### Creating and configuring

| Method | Returns | Description |
|---|---|---|
| `__construct( string $network = self::DEFAULT_NETWORK, ?NetworkDriver $original = null )` | | Creates a fake for a key. `$original` is the driver it replaces, which keeps supplying the label, capabilities and payload class. Prefer `swap()`. |
| `static swap( string $network = self::DEFAULT_NETWORK, ?NetworkRegistry $registry = null ): self` | `self` | Replaces a key's driver in the registry with a new fake and returns it. The key needn't be registered. A registered driver keeps supplying the label and capabilities, so validation still follows the real network's rules. A later swap replaces an earlier fake. |
| `withIdempotency( IdempotencyGuarantee $guarantee ): static` | `static` | Sets how long a retried publish returns the original post. |
| `withThreads( ?bool $threads = true ): static` | `static` | Sets whether the network supports threads, in the clients and the capabilities alike. Null follows the capabilities. |
| `withoutThreads(): static` | `static` | Drops threads: clients lose `publishReply()` and the capabilities lose `Feature::THREADS`. |
| `withRevoke( ?bool $revokes = true ): static` | `static` | Sets whether `revokeAuth()` revokes anything. Null follows the network: the replaced driver when it implements `RevokesAuth`, nothing for Tumblr, and a revoke otherwise. |
| `withCapabilities( NetworkCapabilities\|Closure\|null $capabilities ): static` | `static` | Replaces the capabilities, or sets a `Closure(SocialAccount\|null): NetworkCapabilities`. Null restores the default. |
| `withAccountMetrics( ?AccountMetrics $metrics ): static` | `static` | Sets what `fetchAccountMetrics()` returns. Null returns no followers and the account's live post count. |
| `withPostMetrics( PostReference\|string $post, PostMetrics $metrics ): static` | `static` | Sets what `fetchPostMetrics()` returns for one post, whether or not the fake created it. Other live posts report zeros. |
| `withProfile( ?AccountProfile $profile ): static` | `static` | Sets what `verifyAuth()` returns. Null builds a profile from the account's columns. |
| `refreshUsing( ?Closure $callback ): static` | `static` | Sets how `refreshAuth()` builds the new payload, as a `Closure(SocialAccount): AuthPayload`. By default a `FakeAuthPayload` gets new tokens and an expiry an hour away, and any other payload comes back unchanged. |
| `connection( ?string $externalId = null, ?string $handle = null, ?string $displayName = null, ?AuthPayload $auth = null, array $metadata = [], ?string $instanceUrl = null, ?string $avatarUrl = null, ?string $profileUrl = null ): ConnectedAccount` | `ConnectedAccount` | Builds what a network's auth helper returns after a connect, for `SocialAccount::connect()`. On a key with no real driver the credentials default to a fresh `FakeAuthPayload`. A fake that replaced a real driver needs that driver's payload class as `$auth`. Throws `InvalidArgumentException` for the wrong payload class. |

### Scripting failures

| Method | Returns | Description |
|---|---|---|
| `failSegment( int $position, FakeFailure $failure, ?int $times = 1, SocialAccount\|int\|string\|null $account = null ): static` | `static` | Fails publishing the segment at a position, through `publish()` and `publishReply()` alike, for `$times` matching calls (null for every one). `$account` limits it to one account, by model or key. |
| `failOn( string $operation, FakeFailure $failure, ?int $times = 1, SocialAccount\|int\|string\|null $account = null ): static` | `static` | Fails a client operation from `OPERATIONS`. Failing `publish` or `publishReply` here fails every segment. Only those two can fail ambiguously. |

Failures are used in the order they were added. Both throw `InvalidArgumentException` for an invalid position, operation, failure or count.

### Driver and client methods

`key()`, `label()`, `client()`, `capabilities()`, `authPayloadClass()` and `revokeAuth()` implement the [driver contracts](network-contracts.md#contracts). `client()` returns a `FakeThreadedNetworkClient` when the account's capabilities list `Feature::THREADS`, and a `FakeNetworkClient` otherwise. `capabilities()` uses, in order: `withCapabilities()`, the replaced driver's, the package's own for Mastodon, Bluesky and Tumblr, or generous generic limits with threads; then applies `withThreads()`. `authPayloadClass()` is the replaced driver's, or `FakeAuthPayload`. `revokeAuth()` records the call, throws a failure scripted with `failOn( REVOKE_AUTH )`, and returns false when the network has no revoke.

| Method | Returns | Description |
|---|---|---|
| `idempotencyGuarantee(): IdempotencyGuarantee` | `IdempotencyGuarantee` | The guarantee the fake clients report. |

### Inspecting

| Method | Returns | Description |
|---|---|---|
| `posts(): array` | `list<FakePost>` | Posts created on the network, deleted ones included, oldest first. |
| `isDeleted( PostReference\|string $post ): bool` | `bool` | Whether a post was deleted. |
| `deletions(): array` | `list<array{account: SocialAccount, reference: PostReference}>` | Every delete call, oldest first. |
| `idempotencyKeys(): array` | `list<string>` | Every idempotency key a publish was attempted with, in the order first seen. |
| `attempts( string $idempotencyKey ): int` | `int` | Publish attempts made with a key, failed ones included. |
| `calls( ?string $operation = null ): array` | `list<array{operation: string, account: SocialAccount}>` | Client calls made, failed ones included, optionally for one operation. |
| `revocations(): array` | `list<SocialAccount>` | Accounts whose credentials were revoked, in order. |

### Assertions

Each returns the fake, so assertions chain.

| Method | Description |
|---|---|
| `assertPosted( Closure\|string\|null $match = null, ?int $times = null )` | A matching post was created. `$match` is an exact body, a `Closure(FakePost): bool`, or null for any. `$times` is an exact count, or null for at least one. |
| `assertNotPosted( Closure\|string $match )` | No matching post was created. |
| `assertNothingPosted()` | Nothing was posted. |
| `assertThreadPosted( array $segments, SocialAccount\|int\|string\|null $account = null )` | A thread of exactly these segments (bodies or callbacks, in order) was posted: every reply names the first post as its root and the previous one as its parent, and nothing branches off. Throws `InvalidArgumentException` for an empty list. |
| `assertScheduled( Closure\|CarbonInterface\|null $match = null )` | A post in the `scheduled` status has a target on this network. Reads the database. `$match` is the scheduled time (to the second), a `Closure(SocialPost): bool`, or null. |
| `assertDeleted( PostReference\|Closure\|string $post )` | Delete was called for a post, its id, or a `Closure(PostReference, SocialAccount): bool`. |
| `assertNothingDeleted()` | Delete was never called. |
| `assertRevoked( SocialAccount\|int\|string\|null $account = null, ?int $times = null )` | An account's credentials were revoked, at least once or exactly `$times`. |
| `assertNothingRevoked()` | No credentials were revoked. |
| `assertNotDoublePosted()` | No idempotency key produced more than one post for the same account. Retries the network deduplicated pass; a retry after the guarantee lapsed, or on a network without one, fails. |

## `FakeFailure`

`ArtisanPackUI\SocialMedia\Testing\FakeFailure` · `final readonly`

A scripted failure for `failSegment()` and `failOn()`. Create one with a named constructor.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `REJECTED` | `rejected` | Throws `RejectedException`. |
| `RATE_LIMITED` | `rate_limited` | Throws `RateLimitedException`. |
| `AUTHENTICATION` | `authentication` | Throws `AuthenticationException`. |
| `AMBIGUOUS` | `ambiguous` | Throws `AmbiguousException`. |
| `$kind` | `string` | One of the constants. |
| `$message` | `string` | The exception message. |
| `$retryable` | `bool` | Whether a rejection may be retried. |
| `$httpStatus` | `int\|null` | The status the exception reports. |
| `$retryAfter` | `int\|null` | Seconds to wait out a rate limit. |
| `$retryAt` | `CarbonImmutable\|null` | When a rate limit resets. |
| `$landed` | `bool` | Whether an ambiguous publish took effect anyway. |

| Method | Returns | Description |
|---|---|---|
| `static rejected( string $message = 'The network rejected the request.', bool $retryable = false, ?int $httpStatus = 422 ): self` | `self` | A definite refusal. |
| `static rateLimited( ?int $retryAfter = null, ?CarbonInterface $retryAt = null, string $message = 'The network rate limit was reached.' ): self` | `self` | A rate limit, with the wait, the reset time, or neither for the default wait. |
| `static authentication( string $message = 'The account\'s credentials were rejected.', ?int $httpStatus = 401 ): self` | `self` | Credentials the network no longer accepts. |
| `static ambiguous( bool $landed = false, string $message = 'The network did not confirm the post.', ?int $httpStatus = null ): self` | `self` | An unknown outcome. With `$landed`, the post is created before the exception, so a retry exercises the idempotency guarantee. |
| `isAmbiguous(): bool` | `bool` | Whether the failure is ambiguous. |
| `toException( string $network, string $operation ): NetworkException` | `NetworkException` | Builds the exception to throw. |

## `FakePost`

`ArtisanPackUI\SocialMedia\Testing\FakePost` · `final readonly`

A post on a fake network, from `FakeSocialNetwork::posts()` and the assertion callbacks.

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `$network` | `string` | The network key. |
| `$account` | `SocialAccount` | The account that posted. |
| `$request` | `PublishRequest` | The request that created it. |
| `$replyTo` | `ReplyContext\|null` | The thread position, or null for a top-level post. |
| `$published` | `PublishedPost` | What the network returned. |
| `__construct( string $network, SocialAccount $account, PublishRequest $request, ?ReplyContext $replyTo, PublishedPost $published )` | | Creates the post. |
| `id(): string` | `string` | The network id, such as `fake-1`. |
| `reference(): PostReference` | `PostReference` | The reference the network returned. |
| `body(): string` | `string` | The posted text. |
| `position(): int` | `int` | The segment's position in its target, from 0. |
| `idempotencyKey(): string` | `string` | The idempotency key it was sent with. |
| `language(): ?string` | `string\|null` | The language it was sent with, from the post's `language`, or null. |
| `isReply(): bool` | `bool` | Whether it's a reply within a thread. |

## `FakeAuthPayload`

`ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload` · `final readonly` · implements `AuthPayload`

The credentials of accounts on a key with no real driver, including the factories' `fake` accounts.

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `VERSION` | `int` constant, `1` | The payload schema version. |
| `$accessToken` | `string` | The access token. |
| `$refreshToken` | `string\|null` | The refresh token. |
| `$grant` | `string` | Identifies the grant. Accounts with the same grant share a credential key. Default `fake`. |
| `$expiresAt` | `CarbonImmutable\|null` | When the access token expires. |
| `__construct( string $accessToken, ?string $refreshToken = null, string $grant = 'fake', ?CarbonImmutable $expiresAt = null )` | | Creates the payload. |
| `static fromArray( array $data ): static` | `static` | Rebuilds from `toArray()` output. |
| `version(): int` | `int` | The schema version. |
| `expiresAt(): ?CarbonImmutable` | `CarbonImmutable\|null` | The expiry. |
| `credentialKey(): string` | `string` | The grant key. |
| `toArray(): array` | `array<string, mixed>` | The payload data, including `v`. |

## `FakeNetworkClient`

`ArtisanPackUI\SocialMedia\Testing\FakeNetworkClient` · implements `NetworkClient`

The client a fake returns for an account whose network has no threads. Every method passes the call to its `FakeSocialNetwork`, which records it and applies scripted failures.

**Since:** 1.0.0

| Method | Returns |
|---|---|
| `__construct( FakeSocialNetwork $network, SocialAccount $account )` | |
| `publish( PublishRequest $request ): PublishedPost` | `PublishedPost` |
| `delete( PostReference $post ): void` | `void` |
| `fetchAccountMetrics(): AccountMetrics` | `AccountMetrics` |
| `fetchPostMetrics( array $posts ): array` | `array<string, PostMetrics>` |
| `verifyAuth(): AccountProfile` | `AccountProfile` |
| `refreshAuth(): AuthPayload` | `AuthPayload`, not persisted |
| `idempotency(): IdempotencyGuarantee` | `IdempotencyGuarantee` |

## `FakeThreadedNetworkClient`

`ArtisanPackUI\SocialMedia\Testing\FakeThreadedNetworkClient` · extends `FakeNetworkClient` · implements `SupportsThreads`

The client for a network with threads.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost` | `PublishedPost` | Publishes a reply. The parent must be a live post on the fake network, or the reply is rejected. |

## `FakeNetworkDriver`

`ArtisanPackUI\SocialMedia\Testing\FakeNetworkDriver` · extends `FakeSocialNetwork`

The fake for the `fake` key, which the account factory registers when no driver exists for it. `SocialMedia::fake()` replaces it with a fresh fake.

**Since:** 1.0.0

| Member | Description |
|---|---|
| `KEY` | `fake`. |
| `__construct()` | Creates the driver for the `fake` key. |
| `static register( NetworkRegistry $registry ): void` | Registers the driver under its key, unless a driver for the key exists. |

## Model factories

Every model has a factory in `ArtisanPackUI\SocialMedia\Database\Factories`, autoloaded with the package, so `SocialAccount::factory()` and the others work in an app's tests.

**Since:** 1.0.0

| Factory | Default | States |
|---|---|---|
| `SocialAccountFactory` | A connected account on the `fake` network with a `FakeAuthPayload` token pair. | `connected()`, `reconnectRequired( string $message = 'The account\'s credentials were revoked.' )`, `disconnected()` |
| `SocialPostFactory` | A draft post. | `inLanguage( string $language )`, `draft()`, `scheduled( ?DateTimeInterface $at = null )` (a day from now by default), `held( string $sourceType = 'post', string $sourceId = '1' )`, `publishing()`, `published()`, `partial()`, `failed()`, `missed()`, `canceled()` |
| `SocialPostTargetFactory` | A pending target with one segment, on a new post and account. | `thread( int $segments = 3 )`, `pending()`, `publishing()`, `published()`, `failed( TargetErrorKind $kind = TargetErrorKind::Rejected, string $message = 'The network rejected the post.' )`, `skipped( string $message = 'The account is disconnected.' )` |
| `SocialPostSegmentFactory` | A pending segment at the end of a target. | `pending()`, `publishing()`, `published()`, `failed()` |
| `SocialAccountMetricFactory` | A daily follower snapshot. | |
| `SocialTargetMetricFactory` | A post's engagement totals, with `engagement` computed from them. | `tumblr()` (notes only) |

States set the status columns directly, without going through `SocialPublisher` or firing its transition events. To exercise the real transitions, create a draft and call the publisher.
