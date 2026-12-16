---
title: Models
menu_order: 50
meta_description: Every Eloquent model, column, relationship, method, enum and factory the social media package ships.
---

# Models

The package's Eloquent models, their status enums and their factories. Table names are constants on `Database\Tables`, listed in the [teardown reference](teardown.md#tables).

Every model stores its dates in UTC and casts them to `CarbonImmutable`. Status columns aren't mass-assignable: they change only through the [publisher](publishing.md) and the package's jobs, so each change is a checked transition that fires its event.

The models are `ArtisanPackUI\SocialMedia\Models\*` and the enums are `ArtisanPackUI\SocialMedia\Enums\*`.

> **Note:** Every string column is plain text, and many hold text from a network or your users: an account's `display_name`, `handle` and `status_message`, a segment's `body`, and a target's `error`, which can include a network's own error message. Print them with `{{ }}` in Blade and `x-text` or `textContent` in JavaScript, never `{!! !!}`, `x-html` or `innerHTML`. URL columns such as `avatar_url`, `profile_url` and a segment's `external_url` only ever hold http(s) URLs.

## SocialAccount

`ArtisanPackUI\SocialMedia\Models\SocialAccount`, table `social_media_accounts`. A connected account on one network. Accounts are unique on (`network`, `external_id`).

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `network` | `string` | The network key, such as `mastodon`. Fillable. |
| `external_id` | `string` | The account's id on the network: `{account id}@{host}` on Mastodon, the DID on Bluesky, the blog UUID on Tumblr. Fillable. |
| `handle` | `string\|null` | The account's handle. Fillable. |
| `display_name` | `string\|null` | Fillable. |
| `avatar_url` | `string\|null` | Only ever an http(s) URL. Fillable. |
| `profile_url` | `string\|null` | Only ever an http(s) URL. Fillable. |
| `instance_url` | `string\|null` | The Mastodon server or Bluesky PDS. Fillable. |
| `auth` | `AuthPayload\|null` | The network's credentials, encrypted at rest. Null when they can't be decrypted, such as after an `APP_KEY` rotation without `APP_PREVIOUS_KEYS`, and after `disconnect()` cleared them. Hidden from serialization. Fillable. |
| `credential_key` | `string` | Identifies the grant behind the credentials, set from `auth`. Accounts that share a grant (such as several Tumblr blogs from one login) share a key, so they're refreshed and revoked once. |
| `status` | `AccountStatus` | Defaults to `connected`. |
| `status_message` | `string\|null` | Why the account needs attention, ready to display. Translated once, in the locale active when it was written. See [Translations](../installation/translations.md#stored-messages-use-the-jobs-locale). |
| `metadata` | `array\|null` | Network extras, such as a Mastodon server's limits in `instance_limits`. Fillable. |
| `connected_at` | `CarbonImmutable` | When the account was last connected. |
| `last_verified_at` | `CarbonImmutable\|null` | When its credentials were last checked. |
| `created_at`, `updated_at` | `CarbonImmutable\|null` | |

| Method | Returns | Description |
|---|---|---|
| `static connect( ConnectedAccount $connection )` | `static` | Saves the result of a connect flow, creating the account or updating the one with the same network and external id. Marks it `connected`, sets `credential_key` and fires `AccountConnected`. Throws `UnknownNetworkException` or `InvalidNetworkDriverException` for a bad network, and `InvalidArgumentException` when the credentials aren't the driver's payload class. |
| `static webUrl( ?string $url )` | `string\|null` | Returns the URL when it's an absolute http(s) URL, otherwise null. Used for `avatar_url` and `profile_url`. |
| `targets()` | `HasMany<SocialPostTarget>` | The post targets on this account. |
| `metrics()` | `HasMany<SocialAccountMetric>` | Daily follower snapshots, oldest first. |
| `hasCredentials()` | `bool` | Whether `auth` could be read. |
| `disconnect( bool $revoke = true )` | `RevocationReport\|null` | Revokes the account's access on the network (best effort), clears `auth`, marks it `disconnected` and fires `AccountDisconnected`. Returns null when `$revoke` is false. See [Managing accounts](../usage/managing-accounts.md#disconnecting-an-account). |

Deleting an account that has post targets throws `LogicException`: targets keep their account so history survives. Disconnect it instead.

See [Connecting Mastodon](../usage/connecting-mastodon.md) and [Managing accounts](../usage/managing-accounts.md).

```php
use ArtisanPackUI\SocialMedia\Models\SocialAccount;

$account = SocialAccount::connect( $connectedAccount );
```

## SocialPost

`ArtisanPackUI\SocialMedia\Models\SocialPost`, table `social_media_posts`. One piece of content shared to one or more accounts. Creating a post fires `PostCreated`.

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `source_type` | `string\|null` | The kind of record in your app the post shares, such as `article`. Up to 100 characters. Fillable. |
| `source_id` | `string\|null` | That record's id. Up to 100 characters. Fillable. Indexed with `source_type`. |
| `status` | `PostStatus` | Defaults to `draft`. |
| `scheduled_at` | `CarbonImmutable\|null` | The due time, or a draft's planned date. Indexed. |
| `created_by_user_id` | `string\|null` | The author. Fillable. |
| `language` | `string\|null` | The post's language, a BCP-47 tag such as `en` or `pt-BR`, sent with every segment to networks that take one (Bluesky `langs`, Mastodon `language`; Tumblr ignores it). Fillable. Trimmed on set, and an empty value is stored as null; the format isn't checked, and a tag over 35 characters throws `InvalidArgumentException`. Like other content, it can only change while the post `isEditable()`. |
| `created_at`, `updated_at` | `CarbonImmutable\|null` | |

| Method | Returns | Description |
|---|---|---|
| `targets()` | `HasMany<SocialPostTarget>` | The post's targets, one per account. |
| `segments()` | `HasManyThrough<SocialPostSegment>` | Every target's segments. |
| `addTarget( SocialAccount $account, string\|array $segments, ?string $link = null, ?array $linkPreview = null )` | `SocialPostTarget` | Adds a target and its segments in one transaction, and returns it with its segments loaded. |
| `isEditable()` | `bool` | Whether the post's content, targets and links can change: it's `draft`, `scheduled`, `held` or `missed`. |

| Constant | Value | Description |
|---|---|---|
| `EDITABLE_STATUSES` | `[ PostStatus::Draft, PostStatus::Scheduled, PostStatus::Held, PostStatus::Missed ]` | The statuses in which content can change. |

Content follows the editing rule in [Publishing posts](../usage/publishing-posts.md#change-a-targets-content). Outside the editable statuses, adding or removing a target, changing a target's `link` or `link_preview`, and changing or deleting a segment throw `IllegalTransitionException`. The one exception is a `failed` or `skipped` target of a `partial` or `failed` post, whose unpublished segments can change before a retry. Changing a target's `social_post_id` or `social_account_id`, or the post's `language`, is refused the same way. Deleting the last target of a post that isn't a `draft` also throws, because a `scheduled`, `held` or `missed` post needs something to send. Status and delivery columns aren't covered: they belong to the publisher. Rows created directly with `create()` aren't checked, so add targets with `addTarget()` and segments with `setSegments()`; the model factories rely on that to build posts in any status for tests.

A post can't be deleted while it's `publishing`: `delete()` throws `IllegalTransitionException`, because a send is in flight and its targets and segments must stay to record what the network returns. Deleting a post in any other status deletes its targets and segments with it. For a `published` or `partial` post, that loses the external ids, so your app can no longer find or take down what was posted.

### `addTarget()`

Adds a target for an account, with its segments.

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account to post to. |
| `$segments` | `string\|array` | One body for a single post, or a list for a thread. Each item is a body string or `[ 'body' => string, 'media' => list<array>\|null ]`. |
| `$link` | `string\|null` | The link to share. |
| `$linkPreview` | `array\|null` | `title`, `description` and `image_media_id`, each optional. |

**Returns:** `SocialPostTarget`, with its segments loaded.

**Throws:** `InvalidArgumentException` when the list is empty or an item has no body. `IllegalTransitionException` when the post isn't `draft`, `scheduled`, `held` or `missed`.

**Since:** 1.0.0

```php
$target = $post->addTarget( $account, [ 'First post.', 'Second post.' ] );
```

See [Publishing posts](../usage/publishing-posts.md).

## SocialPostTarget

`ArtisanPackUI\SocialMedia\Models\SocialPostTarget`, table `social_media_post_targets`. A post on one account. A target always has at least one segment: a new target gets an empty segment 0.

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `social_post_id` | `int` | |
| `social_account_id` | `int` | Fillable. |
| `link` | `string\|null` | The link to share. Fillable. |
| `link_preview` | `array\|null` | `title`, `description` and `image_media_id` for the link card. Fillable. |
| `status` | `TargetStatus` | Defaults to `pending`. |
| `error` | `string\|null` | Why it failed or was skipped, ready to display. Translated once, in the queue worker's locale. See [Translations](../installation/translations.md#stored-messages-use-the-jobs-locale). |
| `error_kind` | `TargetErrorKind\|null` | Why it failed. |
| `attempts` | `int` | Send attempts in the current round. Rate-limited attempts don't count. |
| `publishing_started_at` | `CarbonImmutable\|null` | When the current send claimed the target. |
| `retry_at` | `CarbonImmutable\|null` | When a delayed retry is due. |
| `published_at` | `CarbonImmutable\|null` | When the last segment published. |
| `created_at`, `updated_at` | `CarbonImmutable\|null` | |

| Method | Returns | Description |
|---|---|---|
| `post()` | `BelongsTo<SocialPost>` | The post. |
| `account()` | `BelongsTo<SocialAccount>` | The account. |
| `segments()` | `HasMany<SocialPostSegment>` | The segments, in position order. |
| `metric()` | `HasOne<SocialTargetMetric>` | The latest engagement totals, once metrics have synced. |
| `setSegments( array $segments )` | `static` | Replaces the content with one segment per item, in order. Existing segments are updated in place and keep their idempotency keys; segments past the new count are deleted. Throws `InvalidArgumentException` when the list is empty or an item has no body, and `IllegalTransitionException` when the [editing rule](#socialpost) doesn't allow the change; a refused change is rolled back whole. |
| `isThread()` | `bool` | Whether the target has more than one segment. |
| `isSinglePost()` | `bool` | Whether it has exactly one. |

See [Threads](../usage/threads.md).

## SocialPostSegment

`ArtisanPackUI\SocialMedia\Models\SocialPostSegment`, table `social_media_post_segments`. One network post within a target: the whole post, or one post of a thread.

Each segment gets a UUIDv7 `idempotency_key` when it's created. Changing the key throws `LogicException`, and so does deleting a target's last segment. Changing a segment's `body`, `media` or `position`, or deleting it, throws `IllegalTransitionException` when the [editing rule](#socialpost) doesn't allow it. A segment created without a position goes after the target's last one.

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `social_post_target_id` | `int` | |
| `position` | `int` | 0 for the first post. Fillable. |
| `body` | `string` | The text. Fillable. |
| `media` | `array\|null` | Image items: `kind`, `media_id` and optional `alt_text`. Fillable. See [Adding images](../usage/adding-images.md). |
| `idempotency_key` | `string` | Never changes. See [Idempotency](../reliability/idempotency.md). |
| `status` | `SegmentStatus` | Defaults to `pending`. |
| `first_attempted_at` | `CarbonImmutable\|null` | When the segment was first sent. Never changes after that. |
| `external_post_id` | `string\|null` | The post's id on the network. |
| `external_url` | `string\|null` | The post's public URL. Only an absolute http(s) URL is stored; anything else the network returns, such as a `javascript:` URL from a hostile server, is stored as null. |
| `external_meta` | `array\|null` | Network extras, such as a Bluesky post's `cid`. |
| `published_at` | `CarbonImmutable\|null` | |
| `created_at`, `updated_at` | `CarbonImmutable\|null` | |

| Method | Returns | Description |
|---|---|---|
| `target()` | `BelongsTo<SocialPostTarget>` | The target. |

## SocialAccountMetric

`ArtisanPackUI\SocialMedia\Models\SocialAccountMetric`, table `social_media_account_metrics`. An account's follower counts for one UTC day. Written by the metrics sync; nothing is mass-assignable. See [Showing metrics](../usage/showing-metrics.md).

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `social_account_id` | `int` | |
| `date` | `CarbonImmutable` | The UTC day. Unique with `social_account_id`. |
| `followers` | `int\|null` | Null when the network doesn't report it. |
| `following` | `int\|null` | |
| `posts` | `int\|null` | |
| `captured_at` | `CarbonImmutable` | When the counts were read. The table has no `created_at` or `updated_at`. |

| Member | Type | Description |
|---|---|---|
| `UNIQUE_BY` | `const list<string>` | The upsert key: `[ 'social_account_id', 'date' ]`. |
| `static record( SocialAccount $account, AccountMetrics $metrics, CarbonInterface $capturedAt )` | `static` | Stores the counts as the snapshot for the UTC day of `$capturedAt`, replacing that day's counts if there is a row. A count the network doesn't report keeps the value already stored for that day. |
| `account()` | `BelongsTo<SocialAccount>` | The account. |

## SocialTargetMetric

`ArtisanPackUI\SocialMedia\Models\SocialTargetMetric`, table `social_media_target_metrics`. A target's latest engagement totals, one row per target. Written by the metrics sync; nothing is mass-assignable.

**Since:** 1.0.0

| Column | Type | Description |
|---|---|---|
| `id` | `int` | |
| `social_post_target_id` | `int` | Unique. |
| `likes` | `int\|null` | Null when the network doesn't report it. |
| `reposts` | `int\|null` | Boosts on Mastodon, reposts on Bluesky. |
| `replies` | `int\|null` | |
| `quotes` | `int\|null` | |
| `notes` | `int\|null` | Tumblr's note count. Tumblr reports only this. |
| `engagement` | `int` | The sum of the values the network reported. |
| `synced_at` | `CarbonImmutable` | When the totals were read. The table has no `created_at` or `updated_at`. |

| Member | Type | Description |
|---|---|---|
| `UNIQUE_BY` | `const list<string>` | The upsert key: `[ 'social_post_target_id' ]`. |
| `SYNCED_COLUMNS` | `const list<string>` | The columns each sync replaces: the counts, `engagement` and `synced_at`. |
| `static recordMany( array $metrics, CarbonInterface $syncedAt )` | `int` | Stores the totals of several targets, given as `PostMetrics` keyed by target id, in one upsert. Returns how many targets were written. |
| `static engagementOf( PostMetrics $metrics )` | `int` | Sums the values a network reported, leaving out the ones it didn't. |
| `static reportedCount( ?int $value )` | `int\|null` | Treats a negative count as not reported. |
| `target()` | `BelongsTo<SocialPostTarget>` | The target. |

## Enums

All five are string-backed. The backing value is what's stored in the database.

### PostStatus

`ArtisanPackUI\SocialMedia\Enums\PostStatus`. See [Scheduling and holding](../usage/scheduling-and-holding.md#post-statuses) for the moves between them. **Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Draft` | `draft` | Being written. Not due. |
| `Scheduled` | `scheduled` | Due at `scheduled_at`. |
| `Held` | `held` | Waiting for the host to release it. |
| `Publishing` | `publishing` | Claimed and being sent to its targets. |
| `Published` | `published` | Every target published. |
| `Partial` | `partial` | Some segments published, and some targets failed or were skipped. |
| `Failed` | `failed` | No segment of any target published. |
| `Missed` | `missed` | Not sent within the grace window after it was due. |
| `Canceled` | `canceled` | Canceled before it was sent. |

### TargetStatus

`ArtisanPackUI\SocialMedia\Enums\TargetStatus`. **Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Pending` | `pending` | Waiting to be sent, or to be retried. |
| `Publishing` | `publishing` | A send is in flight. |
| `Published` | `published` | Every segment published. |
| `Failed` | `failed` | Gave up. `error` and `error_kind` say why. |
| `Skipped` | `skipped` | Failed send-time checks and was never sent. `error` says why. |

### SegmentStatus

`ArtisanPackUI\SocialMedia\Enums\SegmentStatus`. **Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Pending` | `pending` | Never sent, or every attempt was definitely refused. Safe to send. |
| `Publishing` | `publishing` | A send is in flight, or the last one ended ambiguously. The post may exist. |
| `Published` | `published` | The post exists on the network. |
| `Failed` | `failed` | The package gave up on this segment. |

### TargetErrorKind

`ArtisanPackUI\SocialMedia\Enums\TargetErrorKind`. Lets a UI tell "may have posted" apart without parsing the message. **Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Rejected` | `rejected` | The network refused the request. Nothing was posted. |
| `Ambiguous` | `ambiguous` | The request may have taken effect. The post may exist. |
| `RateLimited` | `rate_limited` | The network's rate limit would have held the target too long. |
| `Authentication` | `authentication` | The account's credentials are invalid or revoked. |

### AccountStatus

`ArtisanPackUI\SocialMedia\Enums\AccountStatus`. **Since:** 1.0.0

| Case | Value | Meaning |
|---|---|---|
| `Connected` | `connected` | The credentials work, as far as the package knows. |
| `ReconnectRequired` | `reconnect_required` | The credentials failed and couldn't be refreshed. The user must connect again. |
| `Disconnected` | `disconnected` | The user disconnected the account. Its targets keep pointing at it, so post history survives. |

## Factories

Every model has a factory in `ArtisanPackUI\SocialMedia\Database\Factories`, for your own tests. Accounts default to the fake network, so they work with [`SocialMedia::fake()`](../advanced/testing-your-app.md). Factory states set statuses directly, without going through the publisher or firing its events.

**Since:** 1.0.0

| Factory | States |
|---|---|
| `SocialAccountFactory` | `connected()`, `reconnectRequired( string $message = … )`, `disconnected()` |
| `SocialPostFactory` | `inLanguage( string $language )`, `draft()`, `scheduled( ?DateTimeInterface $at = null )`, `held( string $sourceType = 'post', string $sourceId = '1' )`, `publishing()`, `published()`, `partial()`, `failed()`, `missed()`, `canceled()` |
| `SocialPostTargetFactory` | `thread( int $segments = 3 )`, `pending()`, `publishing()`, `published()`, `failed( TargetErrorKind $kind = TargetErrorKind::Rejected, string $message = … )`, `skipped( string $message = … )`. A new target's segment 0 gets a sentence of text. |
| `SocialPostSegmentFactory` | `pending()`, `publishing()`, `published()`, `failed()` |
| `SocialAccountMetricFactory` | None. |
| `SocialTargetMetricFactory` | `tumblr()`, with only `notes` set. |

```php
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;

$account = SocialAccount::factory()->create();
$post    = SocialPost::factory()->scheduled()->create();

SocialPostTarget::factory()->thread( 4 )->for( $post, 'post' )->for( $account, 'account' )->create();
```
