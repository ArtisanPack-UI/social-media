---
title: Network Contracts
menu_order: 120
meta_description: The contracts, value objects, capabilities and exceptions a network driver is built from.
---

# Network Contracts

Everything a network driver implements, receives or throws. [Adding a network](../advanced/adding-a-network.md) walks through using these to build a driver. The shipped Mastodon, Bluesky and Tumblr drivers are listed in the [networks reference](networks.md).

## Contracts

### `NetworkDriver`

`ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver`

Describes one network and builds its clients. Drivers are registered under their key in `social-media.networks` or with `NetworkRegistry::extend()`, and are built by the container, so constructor dependencies are injected.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `key(): string` | `string` | The stable key stored in an account's `network` column, such as `mastodon`. It must match the key the driver is registered under. |
| `label(): string` | `string` | The network's display name. |
| `client( SocialAccount $account ): NetworkClient` | `NetworkClient` | Builds a client bound to one account. |
| `capabilities( ?SocialAccount $account = null ): NetworkCapabilities` | `NetworkCapabilities` | The network's limits. Account-aware, because some limits (such as a Mastodon instance's) depend on the account. |
| `authPayloadClass(): string` | `class-string<AuthPayload>` | The class an account's encrypted `auth` column hydrates into. |

### `NetworkClient`

`ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient`

Talks to one network on behalf of one account. A client reads the account's decrypted payload and metadata but never writes the account: persisting a refreshed payload is the caller's job. Clients classify failures into the [network exceptions](#exceptions); the jobs decide what to retry.

**Since:** 1.0.0

| Method | Returns | Throws | Description |
|---|---|---|---|
| `publish( PublishRequest $request ): PublishedPost` | `PublishedPost` | `AmbiguousException`, `RejectedException` | Publishes one segment as a top-level post. |
| `delete( PostReference $post ): void` | `void` | `RejectedException` | Deletes a post. A post that's already gone counts as success. |
| `fetchAccountMetrics(): AccountMetrics` | `AccountMetrics` | `RejectedException` | Reads the account's follower, following and post counts. |
| `fetchPostMetrics( array $posts ): array` | `array<string, PostMetrics>` | `RejectedException` | Reads metrics for a `list<PostReference>`, batched however the network needs. Keyed by `PostReference::$id`; a missing key means the post is deleted or no longer visible. |
| `verifyAuth(): AccountProfile` | `AccountProfile` | `AuthenticationException`, `RejectedException` | Proves the stored credentials work and returns the current profile. Read-only: it never rotates a token. |
| `refreshAuth(): AuthPayload` | `AuthPayload` | `AuthenticationException`, `RejectedException` | Exchanges the stored credentials for fresh ones and returns the new payload, without persisting it. A network whose tokens don't expire returns the stored payload. |
| `idempotency(): IdempotencyGuarantee` | `IdempotencyGuarantee` | | How long a repeated publish with the same idempotency key is safe. |

### `SupportsThreads`

`ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads`

Implemented by clients whose network supports threads. A client without it can't be handed a reply. Its driver's capabilities must list `Feature::THREADS` exactly when its clients implement this, so compose-time validation and sending agree.

**Since:** 1.0.0

| Method | Returns | Throws | Description |
|---|---|---|---|
| `publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost` | `PublishedPost` | `AmbiguousException`, `RejectedException` | Publishes one segment as a reply. `$replyTo` holds the thread's first post and the post being replied to. |

### `RevokesAuth`

`ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth`

Implemented by drivers whose network can revoke stored credentials. Teardown calls it once per credential key before dropping the package's tables, after checking the publishing gate. It must read only the account's stored payload, never host settings. A driver without it has nothing to revoke.

**Since:** 1.0.0

| Method | Returns | Throws | Description |
|---|---|---|---|
| `revokeAuth( SocialAccount $account ): bool` | `bool` | `RejectedException` | Revokes the account's credentials. Credentials the network already considers revoked count as revoked. Returns false when the account has none the network can revoke. |

### `AuthPayload`

`ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload`

A network's stored credentials, encrypted at rest in the account's `auth` column. A payload holds everything needed to publish, refresh and revoke, including a copy of the app credentials that issued the grant.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `version(): int` | `int` | The payload's schema version, so a later release can migrate stored rows. |
| `expiresAt(): ?CarbonImmutable` | `CarbonImmutable\|null` | When the access credential expires, or null when it doesn't. Credentials expiring within five minutes are refreshed before a call. |
| `credentialKey(): string` | `string` | Identifies the credential grant, not the account. Accounts sharing a grant (Tumblr blogs from one login) share a key, so refresh locks and writes cover all of them. |
| `toArray(): array` | `array<string, mixed>` | Serializes the payload for storage. Include a `v` version key. |
| `static fromArray( array $data ): static` | `static` | Rebuilds a payload from `toArray()` output. |

**Secrets in traces and dumps.** The bundled payloads (`BlueskyAuthPayload`, `MastodonAuthPayload`, `TumblrAuthPayload`), `MastodonAppRegistration`, `TumblrAppCredentials` and `FakeAuthPayload` mark every secret constructor parameter `#[\SensitiveParameter]`, and so do the network helpers that take a password, token, OAuth code or PKCE verifier (`BlueskyAuth`, `BlueskyApi::call()`, `MastodonApi::send()`, `MastodonAuth::exchangeCode()`, `TumblrApi::send()`, `TumblrAuth::exchangeCode()`, `Pkce::challenge()`, `SafeHttp::send()` and others). An exception's stack trace, which Laravel writes to the log and to `failed_jobs.exception`, then shows `Object(SensitiveParameterValue)` instead of the first characters of the secret. Their `__debugInfo()` replaces each secret with `[redacted]`, so `var_dump()`, `print_r()` and Xdebug show the non-secret fields (DID, PDS URL, instance URL, client id, scope, expiry and so on) without the secrets. Symfony's VarDumper (`dump()`, `dd()`) reads public properties directly, so don't dump a payload there in production.

A custom payload should do the same: mark its secret constructor parameters `#[\SensitiveParameter]`, mark any method parameter that receives a secret, and add a `__debugInfo()` that redacts them. See [Adding a network](../advanced/adding-a-network.md#credentials).

## Network keys and capabilities

### `NetworkCapabilities`

`ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities` · `final readonly` · implements `JsonSerializable`

What a network accepts: text, media and link limits, and features. Hosts read it instead of hard-coding limits, get it from `NetworkDriver::capabilities()`, and can ship `toArray()` to a frontend.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `VERSION` | `int` constant, `1` | The version of the serialized form. |
| `$network` | `string` | The network key. |
| `$text` | `TextLimits` | The text limits. |
| `$media` | `MediaLimits` | The media limits. |
| `$link` | `LinkBehavior` | How the network shows a target's link. |
| `$features` | `list<string>` | Supported features, from [`Feature`](#feature). |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $network, TextLimits $text, MediaLimits $media, LinkBehavior $link, array $features = [] )` | | Creates the capabilities. |
| `static fromArray( array $data ): self` | `self` | Rebuilds from `toArray()` output. Unknown keys are ignored; a `v` newer than `VERSION` is refused. Throws `InvalidArgumentException` for a missing or invalid value. |
| `withText( TextLimits $text ): self` | `self` | A copy with different text limits. |
| `withMedia( MediaLimits $media ): self` | `self` | A copy with different media limits. |
| `measure( string $text ): int` | `int` | Measures text the way the network does, in the text unit. |
| `sentText( string $text ): string` | `string` | The text the client actually sends, such as Bluesky's text with shortened links. |
| `validateText( string $text, bool $hasMedia = false ): array` | `list<Violation>` | Checks text against every text limit. Text that isn't valid UTF-8 is reported as `invalid_encoding`. |
| `supports( string $feature ): bool` | `bool` | Whether a feature is listed. |
| `toArray(): array` | `array` | A stable snake_case structure: `v`, `network`, `text`, `media`, `link`, `features`. |
| `jsonSerialize(): array` | `array` | The same as `toArray()`. |

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$capabilities = SocialMedia::networks()->driver( 'bluesky' )->capabilities( $account );

$length     = $capabilities->measure( $draft );
$violations = $capabilities->validateText( $draft );
$threads    = $capabilities->supports( 'threads' );
```

### `TextLimits`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits` · `final readonly`

A network's text limits and the counting rule that measures text against them.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `$counter` | `string` | The counting rule: `mastodon`, `bluesky` or `tumblr`, or the class name of your own `TextCounter`. Any other value sends the text unchanged and counts it in `$unit`. |
| `$unit` | `TextUnit` | The unit `maxLength` and `maxBlockLength` are counted in. |
| `$maxLength` | `int\|null` | The longest text, or null for no practical limit. |
| `$maxBytes` | `int\|null` | The most UTF-8 bytes of the text that's sent. |
| `$maxBlockLength` | `int\|null` | The longest single line (text block). |
| `$urlLength` | `int\|null` | The fixed weight of a URL. |
| `$emptyAllowedWithMedia` | `bool` | Whether a post with images may have no text. Defaults to true. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $counter, TextUnit $unit, ?int $maxLength = null, ?int $maxBytes = null, ?int $maxBlockLength = null, ?int $urlLength = null, bool $emptyAllowedWithMedia = true )` | | Creates the limits. |
| `static fromArray( array $data ): self` | `self` | Rebuilds the `text` part of serialized capabilities. Throws `InvalidArgumentException` for a missing or invalid value. |
| `toArray(): array` | `array` | `counter`, `unit`, `max_length`, `max_bytes`, `max_block_length`, `url_length`, `empty_allowed_with_media`. |

### `MediaLimits`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\MediaLimits` · `final readonly`

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `$maxItems` | `int` | The most media items on one post. |
| `$images` | `ImageLimits` | The image limits. |
| `$altText` | `AltTextLimits` | The alt-text limit. |

| Method | Returns | Description |
|---|---|---|
| `__construct( int $maxItems, ImageLimits $images, AltTextLimits $altText )` | | Creates the limits. |
| `static fromArray( array $data ): self` | `self` | Rebuilds the `media` part of serialized capabilities. |
| `toArray(): array` | `array` | `max_items`, `images`, `alt_text`. |

### `ImageLimits`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits` · `final readonly`

The byte and pixel ceilings are targets for the image preparer, which brings images under them before upload.

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `$mimeTypes` | `list<string>` | The image types the network accepts. |
| `$maxBytes` | `int` | The largest image file. |
| `$maxPixels` | `int\|null` | The most pixels (width × height). |
| `$maxDimension` | `int\|null` | The longest side, in pixels. |
| `$gifMaxBytes` | `int\|null` | The largest GIF, when lower than `$maxBytes`. |
| `$gifMaxPixels` | `int\|null` | The most pixels in a GIF, when lower than `$maxPixels`. |

| Method | Returns | Description |
|---|---|---|
| `__construct( array $mimeTypes, int $maxBytes, ?int $maxPixels = null, ?int $maxDimension = null, ?int $gifMaxBytes = null, ?int $gifMaxPixels = null )` | | Creates the limits. |
| `static fromArray( array $data ): self` | `self` | Rebuilds the `media.images` part of serialized capabilities. |
| `accepts( string $mimeType ): bool` | `bool` | Whether the network accepts an image type, such as `image/png`. |
| `toArray(): array` | `array` | `mime_types`, `max_bytes`, `max_pixels`, `max_dimension`, `gif_max_bytes`, `gif_max_pixels`. |

### `AltTextLimits`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\AltTextLimits` · `final readonly`

**Since:** 1.0.0

| Member | Type | Description |
|---|---|---|
| `$maxLength` | `int` | The longest alt text. |
| `$unit` | `TextUnit` | The unit it's counted in. |

| Method | Returns | Description |
|---|---|---|
| `__construct( int $maxLength, TextUnit $unit )` | | Creates the limit. |
| `static fromArray( array $data ): self` | `self` | Rebuilds the `media.alt_text` part of serialized capabilities. |
| `toArray(): array` | `array` | `max_length`, `unit`. |

### `TextUnit`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit` · string-backed enum

**Since:** 1.0.0

| Case | Value | Counts |
|---|---|---|
| `Graphemes` | `graphemes` | Extended grapheme clusters: what a reader sees as one character. |
| `CodePoints` | `code_points` | Unicode code points. |
| `Utf16` | `utf16` | UTF-16 code units, which is JavaScript's `string.length`. |
| `Utf8Bytes` | `utf8_bytes` | UTF-8 bytes. |

| Method | Returns | Description |
|---|---|---|
| `measure( string $text ): int` | `int` | Measures UTF-8 text in this unit. Throws `InvalidArgumentException` for invalid UTF-8, and `RuntimeException` when graphemes can't be counted. |

### `LinkBehavior`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior` · string-backed enum

How a network shows a target's link.

**Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Unfurled` | `unfurled` | The network builds its own preview from the URL in the text. The client sends nothing extra. |
| `Card` | `card` | The client attaches the `LinkCard` built from the target's `link_preview` as a preview. |
| `Block` | `block` | The client posts the link as a native link block. |

### `Feature`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature`

Feature flags for `NetworkCapabilities::$features`. They're plain strings so later versions can add flags without breaking hosts.

**Since:** 1.0.0

| Constant | Value | Meaning |
|---|---|---|
| `THREADS` | `threads` | The network supports threads. Must agree with the client implementing `SupportsThreads`. |
| `ALT_TEXT` | `alt_text` | Images can carry alt text. |
| `LINK_CARD_WITH_MEDIA` | `link_card_with_media` | A link preview is still shown when the post has images. |
| `EMPTY_TEXT_WITH_MEDIA` | `empty_text_with_media` | A post with images may have no text. |

### `TextCounter`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter`

A counting rule: the text that's actually sent, and how it's measured. The shipped rules are `MastodonTextCounter`, `BlueskyTextCounter` and `TumblrTextCounter`, chosen by `TextLimits::$counter`. A network you add can implement its own and name it by class in `TextLimits::$counter`. The class must be constructible with no arguments, and one instance is reused, so keep it stateless. A key that's neither a shipped rule nor a `TextCounter` class uses plain counting in the limits' unit.

```php
use App\SocialMedia\AcmeTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;

$text = new TextLimits( counter: AcmeTextCounter::class, unit: TextUnit::Graphemes, maxLength: 500 );
```

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `sentText( string $text, TextLimits $limits ): string` | `string` | The text the client sends. |
| `measure( string $text, TextLimits $limits ): int` | `int` | The length, in the limits' unit. |
| `blocks( string $sentText ): array` | `list<string>` | The blocks `maxBlockLength` applies to, in order. |

### `Violation`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation` · `final readonly` · implements `JsonSerializable`

One way content breaks a network's limits. The code is a stable string to switch on; the message is translated in the locale active when it was created. See [Translations](../installation/translations.md).

**Since:** 1.0.0

| Constant | Code | Meaning |
|---|---|---|
| `TEXT_TOO_LONG` | `text_too_long` | The text is longer than the network allows. |
| `TEXT_TOO_MANY_BYTES` | `text_too_many_bytes` | The sent text has too many UTF-8 bytes. |
| `TEXT_BLOCK_TOO_LONG` | `text_block_too_long` | One line is too long. `index` is the 1-based line number. |
| `TEXT_EMPTY` | `text_empty` | The text is empty and no images allow that. |
| `INVALID_ENCODING` | `invalid_encoding` | The text, or an item's alt text, isn't valid UTF-8. `index` is the media index for alt text. |
| `TOO_MANY_MEDIA` | `too_many_media` | More media items than the network allows. |
| `MEDIA_TYPE_UNSUPPORTED` | `media_type_unsupported` | A media item's kind or type isn't accepted. |
| `MEDIA_TOO_LARGE` | `media_too_large` | A media item is still too large after preparation. |
| `MEDIA_NOT_FOUND` | `media_not_found` | The media resolver returned nothing for an item, or it has no id. |
| `MEDIA_RESOLVER_MISSING` | `media_resolver_missing` | The post has images but no valid media resolver is configured. |
| `ALT_TEXT_TOO_LONG` | `alt_text_too_long` | An item's alt text is too long. |
| `THREAD_UNSUPPORTED` | `thread_unsupported` | The target is a thread and the network doesn't support threads. |
| `LINK_CARD_DROPPED` | `link_card_dropped` | The link preview won't show because the post has images. Informational: it doesn't block. |
| `ALT_TEXT_MISSING` | `alt_text_missing` | An image has no alt text from the segment or the media resolver, on a network that supports alt text. `index` is the media index. Reported only by `validateMedia()`. Informational: it doesn't block. |

| Member | Type | Description |
|---|---|---|
| `$code` | `string` | The stable code. |
| `$message` | `string` | The translated message. |
| `$segment` | `int\|null` | The segment position, when the violation belongs to one. |
| `$index` | `int\|null` | The 0-based media index, or the 1-based line number for a text block. |
| `$limit` | `int\|null` | The limit that was passed. |
| `$actual` | `int\|null` | The measured value. |

| Method | Returns | Description |
|---|---|---|
| `__construct( string $code, string $message, ?int $segment = null, ?int $index = null, ?int $limit = null, ?int $actual = null )` | | Creates a violation with your own message. |
| `static make( string $code, ?int $segment = null, ?int $index = null, ?int $limit = null, ?int $actual = null ): self` | `self` | Creates a violation with the package's message for its code. |
| `forSegment( int $segment ): self` | `self` | A copy that belongs to a segment. |
| `describe(): string` | `string` | The message with the 1-based post it belongs to, such as `Post 3: The text is 320 characters long. The limit is 300.`, for a thread. A violation without a segment returns the bare message. Skip reasons for a thread are built from it. |
| `isBlocking(): bool` | `bool` | Whether it blocks the target. Only `link_card_dropped` and `alt_text_missing` don't. |
| `toArray(): array` | `array` | `code`, `message`, `segment`, `index`, `limit`, `actual`. |
| `jsonSerialize(): array` | `array` | The same as `toArray()`. |

### `ContentValidator`

`ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator`

Checks a target's content against its network's capabilities, at compose time and again before sending. Get it with `SocialMedia::validator()`. [Publishing posts](../usage/publishing-posts.md) shows it in a compose form.

**Since:** 1.0.0

| Member | Description |
|---|---|
| `IMAGE_KIND` | `'image'`, the only media kind 1.0 accepts. |
| `__construct( NetworkRegistry $networks, ?TargetMediaPreparer $media = null )` | Built by the container. |

| Method | Returns | Description |
|---|---|---|
| `validateTarget( SocialPostTarget $target ): array` | `list<Violation>` | Checks a saved target with its account's capabilities. Violations carry each segment's saved position. Throws `UnknownNetworkException` or `InvalidNetworkDriverException` when the account's driver is missing or invalid. |
| `validate( NetworkCapabilities $capabilities, array $segments, bool $hasLink = false ): array` | `list<Violation>` | Checks content that may not be saved yet. `$segments` is a list of bodies, or of `['body' => …, 'media' => […]]` arrays. Thread support comes first, then each segment's violations, then the link card. No segments at all is `text_empty`. |
| `validateMedia( NetworkCapabilities $capabilities, array $segments ): array` | `list<Violation>` | Resolves every image and checks it can be brought under the network's limits. It reads the files, so run it on save rather than on every keystroke. It also reports a non-blocking `alt_text_missing` for each image without alt text. |
| `validateSegment( NetworkCapabilities $capabilities, string $body, ?array $media = null, int $position = 0 ): array` | `list<Violation>` | Checks one segment's text and media. |

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$capabilities = SocialMedia::networks()->driver( $account->network )->capabilities( $account );

$violations = SocialMedia::validator()->validate( $capabilities, [ 'First post', 'Second post' ], hasLink: true );
```

## Data objects

All are `final readonly` classes in `ArtisanPackUI\SocialMedia\Networks\Data` with public promoted properties, created with their constructors.

**Since:** 1.0.0

### `PublishRequest`

One segment to publish. The job sends the same request unchanged on every retry.

| Property | Type | Description |
|---|---|---|
| `$idempotencyKey` | `string` | The segment's UUIDv7 idempotency key. Send it to the network as its idempotency key when it has one. |
| `$body` | `string` | The post text. |
| `$media` | `list<PreparedMedia>` | Images to attach, in order, already within the network's limits. Default `[]`. |
| `$link` | `LinkCard\|null` | The target's link and preview, on segment 0 only, when the target has a link. The client handles it as its `LinkBehavior` says. |
| `$position` | `int` | The segment's 0-based position in its thread. Default 0. |
| `$language` | `string\|null` | The post's language, a BCP-47 tag such as `en` or `pt-BR`, or null when the post has none. Send it where the network takes a language, such as Bluesky's `langs` or Mastodon's `language`, and ignore it otherwise. Its format isn't checked. Default null. |

### `PublishedPost`

| Property | Type | Description |
|---|---|---|
| `$reference` | `PostReference` | The post on the network. |
| `$publishedAt` | `CarbonImmutable` | When the network says it was published. |

### `PostReference`

| Property | Type | Description |
|---|---|---|
| `$id` | `string` | The network's post id. |
| `$url` | `string\|null` | The post's public URL. |
| `$meta` | `array<string, scalar>` | Extra identifiers the network needs later, such as Bluesky's `cid`. Stored in the segment's `external_meta` and passed back in `ReplyContext` and metric reads. |

### `ReplyContext`

| Property | Type | Description |
|---|---|---|
| `$root` | `PostReference` | The thread's first post. |
| `$parent` | `PostReference` | The post being replied to. |

### `PreparedMedia`

An image ready to upload, already within the network's limits.

| Property | Type | Description |
|---|---|---|
| `$path` | `string` | A readable local file. It's deleted once the send ends. |
| `$mime` | `string` | The MIME type. |
| `$altText` | `string\|null` | The alt text. |
| `$width` | `int` | Width in pixels. |
| `$height` | `int` | Height in pixels. |
| `$bytes` | `int` | File size in bytes. |

### `LinkCard`

A target's link and preview, built from its `link` and `link_preview`. Sent with segment 0 only.

| Property | Type | Description |
|---|---|---|
| `$url` | `string` | The linked URL. |
| `$title` | `string\|null` | The preview title. |
| `$description` | `string\|null` | The preview description. |
| `$thumbnail` | `PreparedMedia\|null` | The preview image. |

### `ConnectedAccount`

The result of a successful connect. Pass it to `SocialAccount::connect()` to save the account.

| Property | Type | Description |
|---|---|---|
| `$network` | `string` | The network key. |
| `$externalId` | `string` | The account's id, unique within the network. |
| `$auth` | `AuthPayload` | The credentials, stored encrypted. Must be the driver's `authPayloadClass()`. |
| `$handle` | `string\|null` | The handle. |
| `$displayName` | `string\|null` | The display name. |
| `$avatarUrl` | `string\|null` | The avatar URL. |
| `$profileUrl` | `string\|null` | The public profile URL. |
| `$instanceUrl` | `string\|null` | The normalized instance URL, for instance-based networks. |
| `$metadata` | `array<string, mixed>` | Non-secret facts, such as instance limits or a DID. |

### `AccountProfile`

An account's current profile, returned by `verifyAuth()`.

| Property | Type | Description |
|---|---|---|
| `$externalId` | `string` | The account's id. A different id than the stored one moves the account to `reconnect_required`. |
| `$handle` | `string\|null` | The handle. |
| `$displayName` | `string\|null` | The display name. |
| `$avatarUrl` | `string\|null` | The avatar URL. Kept only when it's http(s). |
| `$profileUrl` | `string\|null` | The public profile URL. Kept only when it's http(s). |
| `$metadata` | `array<string, mixed>` | Refreshed non-secret facts. |

### `AccountMetrics`

An account's counts. `null` means the network doesn't report the value, never zero.

| Property | Type |
|---|---|
| `$followers` | `int\|null` |
| `$following` | `int\|null` |
| `$posts` | `int\|null` |

### `PostMetrics`

A post's engagement counts. `null` means the network doesn't report the value.

| Property | Type | Description |
|---|---|---|
| `$likes` | `int\|null` | Likes or favorites. |
| `$reposts` | `int\|null` | Reposts or boosts. |
| `$replies` | `int\|null` | Replies. |
| `$quotes` | `int\|null` | Quote posts. |
| `$notes` | `int\|null` | Tumblr notes. |

### `IdempotencyGuarantee`

How long a network honors a repeated publish with the same idempotency key. When a publish is ambiguous, the job re-sends it only while `covers()` holds for the segment's first attempt; otherwise the target fails with "This may have posted". See [Idempotency](../reliability/idempotency.md).

| Member | Returns | Description |
|---|---|---|
| `$seconds` | `int\|null` | The window: `0` for none, null for permanent. |
| `static none(): self` | `self` | The network doesn't deduplicate. An ambiguous publish is never re-sent. |
| `static forSeconds( int $seconds ): self` | `self` | Deduplicated for a window after the first attempt. Throws `InvalidArgumentException` for a negative window. |
| `static permanent(): self` | `self` | A repeated publish is always safe. |
| `covers( CarbonInterface $firstAttemptAt, CarbonInterface $now ): bool` | `bool` | Whether a retry at `$now` is still deduplicated. |

## Exceptions

Every client and auth-helper failure is a `NetworkException`. Each subclass answers one question for the caller: could this have posted? [Retries and failures](../reliability/retries-and-failures.md) describes what the jobs do with each.

```text
RuntimeException
└── NetworkException (abstract)
    ├── AmbiguousException
    └── RejectedException
        ├── RateLimitedException
        └── AuthenticationException
```

All are in `ArtisanPackUI\SocialMedia\Networks\Exceptions`. Messages are shown to admins, so keep tokens and other secrets out of them.

**Since:** 1.0.0

### `NetworkException`

| Member | Type | Description |
|---|---|---|
| `__construct( string $message, string $network, string $operation, ?int $httpStatus = null, array $context = [], ?Throwable $previous = null )` | | Creates the exception. |
| `$network` | `string` | The network key. |
| `$operation` | `string` | The client or helper method that failed, such as `publish`. |
| `$httpStatus` | `int\|null` | The HTTP status, when a response arrived. |
| `$context` | `array<string, mixed>` | Non-secret details for logging. |

### `AmbiguousException`

A write may have taken effect: a timeout after sending, a dropped connection or a 5xx response. Throw it only from `publish()` and `publishReply()`. It has `NetworkException`'s constructor.

### `RejectedException`

The request definitely didn't take effect.

| Member | Type | Description |
|---|---|---|
| `__construct( string $message, string $network, string $operation, bool $retryable = false, ?int $httpStatus = null, array $context = [], ?Throwable $previous = null )` | | Creates the exception. |
| `$retryable` | `bool` | Whether the same request may succeed later, such as after a transport failure before sending or a 5xx on a read. Validation, permission and not-found errors aren't retryable. |

### `RateLimitedException`

A rate limit. Always retryable. Give whichever of `$retryAfter` and `$retryAt` the network reported, and the other is derived. With neither, the wait is `DEFAULT_RETRY_AFTER`. Waits are capped at `RateLimitHeaders::MAX_RETRY_AFTER` (one day).

| Member | Type | Description |
|---|---|---|
| `__construct( string $message, string $network, string $operation, ?int $retryAfter = null, ?CarbonImmutable $retryAt = null, ?int $httpStatus = 429, array $context = [], ?Throwable $previous = null )` | | Creates the exception. |
| `DEFAULT_RETRY_AFTER` | `int` constant, `60` | Seconds to wait when the network reports no reset time. |
| `$retryAfter` | `int` | Seconds until a retry is allowed. |
| `$retryAt` | `CarbonImmutable` | When a retry is allowed. |

### `AuthenticationException`

The stored credentials are invalid or revoked. Never retryable as-is: the caller refreshes once, then moves the account to `reconnect_required`.

| Member | Description |
|---|---|
| `__construct( string $message, string $network, string $operation, ?int $httpStatus = 401, array $context = [], ?Throwable $previous = null )` | Creates the exception. |

### `UnknownNetworkException`

Extends `InvalidArgumentException`. Thrown when no driver is registered for a key.

| Member | Type | Description |
|---|---|---|
| `__construct( string $network )` | | Creates the exception. |
| `$network` | `string` | The unknown key. |

### `InvalidNetworkDriverException`

Extends `LogicException`. Thrown when `social-media.networks` is malformed or a registered driver is invalid.

| Method | Returns | Description |
|---|---|---|
| `static notADriver( string $network, string $type ): self` | `self` | The registered class doesn't implement `NetworkDriver`. |
| `static keyMismatch( string $network, string $reported ): self` | `self` | The driver's `key()` differs from the key it's registered under. |
| `static invalidConfig(): self` | `self` | The config isn't a key => driver class map. |

## Support helpers

### `Pkce`

`ArtisanPackUI\SocialMedia\Networks\Support\Pkce` · `final`

Generates OAuth PKCE pairs (RFC 7636) with the S256 method. Keep the verifier with your OAuth state and send the challenge on the authorization request.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `static generate(): array` | `array{verifier: string, challenge: string}` | A 64-character verifier and its S256 challenge. |
| `static challenge( string $verifier ): string` | `string` | The base64url SHA-256 of a verifier, without padding. |

```php
use ArtisanPackUI\SocialMedia\Networks\Support\Pkce;

[ 'verifier' => $verifier, 'challenge' => $challenge ] = Pkce::generate();
```

### `RateLimitHeaders`

`ArtisanPackUI\SocialMedia\Networks\Support\RateLimitHeaders` · `final`

Turns rate-limit headers into seconds to wait. It reads `Retry-After` (delta seconds or an HTTP date), then `X-RateLimit-Reset`, then `ratelimit-reset`, and the first usable one wins. The reset headers accept an ISO 8601 time with an explicit offset, epoch seconds, or small numbers as delta seconds.

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `MAX_RETRY_AFTER` | `int` constant, `86400` | The longest wait reported, in seconds. |
| `static retryAfter( array $headers, ?CarbonInterface $now = null ): ?int` | `int\|null` | Seconds to wait, never negative, or null when no header is usable. Header names are case-insensitive; pass `Response::headers()`. |
