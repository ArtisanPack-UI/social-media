# 0002: Data model and migration schema

**Status:** Proposed · **Issue:** #2 · **Date:** 2026-12-13
**Source plan:** `plans/plugins/07-social-media-manager.md` in the Keystone repo, §5.2, §5.4, §10.1, §10.3
**Builds on:** [0001: Public contracts](0001-public-contracts.md)

This record fixes every table, column, index and cast before the first migration is written (#6, #19). It doesn't specify the status *transitions* (#3) or the capability limits (#4). It only fixes how those values are stored.

## Conventions

- **Table prefix `social_media_`.** The issue suggested `social_accounts`. That name is widely used for Laravel Socialite login tables, even though Socialite ships no migration, so a host app that uses social sign-in may already have one. The longer prefix also matches the package name.
- **Model namespace** `ArtisanPackUI\SocialMedia\Models\`. Model names are unchanged from the plan: `SocialAccount`, `SocialPost`, `SocialPostTarget`, `SocialPostSegment`, `SocialAccountMetric` and `SocialTargetMetric`. Each sets `$table` explicitly. Foreign keys follow the model names (`social_account_id`, `social_post_id`, `social_post_target_id`), which is what Eloquent derives by default.
- **Status columns are `string(32)`, never database enums.** Each one is cast to a backed PHP enum in `ArtisanPackUI\SocialMedia\Enums\`. The stored values are snake_case (`reconnect_required`), and the cases are TitleCase (`ReconnectRequired`). Adding a state later needs no migration, and the same migrations behave identically on SQLite, MySQL and PostgreSQL.
- **Casts go in the `$casts` property, not a `casts()` method.** `casts()` is ignored on Laravel 10, and several sibling packages silently lost every cast that way.
- **Every package time column is a `dateTime` stored in UTC through a custom `UtcDateTime` cast.** That includes `created_at` and `updated_at`. Eloquent normally writes datetimes in `app.timezone`, and Keystone sets `app.timezone` to the *site* timezone (plan §4.4). With plain casts:
  - changing the site timezone would silently move every scheduled post
  - DST overlaps would be ambiguous

  The cast converts to UTC on write and reads values back as UTC `CarbonImmutable`. Package queries compare against `now( 'UTC' )`. `dateTime` is used instead of `timestamp` to avoid MySQL's session-timezone conversion and its 2038 ceiling.
- **Every index is named explicitly**, with a `sm_` prefix. Several generated names would pass MySQL's 64-character limit. For example, `social_media_post_segments_social_post_target_id_position_unique` is 65 characters.
- **Primary keys** are `bigIncrements`. JSON columns use `json()`.
- **Host identifiers are opaque strings with no foreign key:** `source_*`, `created_by_user_id` and media ids. The package can't know whether the host uses integer, UUID or ULID keys, or what its tables are called.

## Tables

### `social_media_accounts`

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `network` | string(32) | Registry key (`mastodon`, `bluesky`, `tumblr`), not an enum (0001) |
| `external_id` | string(255) | Unique within the network. Mastodon: `{account id}@{instance host}`, because account ids are only unique per instance. Bluesky: the DID. Tumblr: the blog UUID. |
| `handle` | string(255) nullable | |
| `display_name` | string(255) nullable | |
| `avatar_url` | text nullable | |
| `profile_url` | text nullable | |
| `instance_url` | string(255) nullable | Mastodon only, normalized `https://host` |
| `auth` | text | Encrypted, versioned JSON, cast through `AsAuthPayload` (see [Auth payload storage](#auth-payload-storage)) |
| `credential_key` | char(64) | `sha256( AuthPayload::credentialKey() )`: non-secret, and shared by accounts on one grant |
| `status` | string(32) | `AccountStatus`: `connected`, `reconnect_required` or `disconnected` |
| `status_message` | text nullable | Why the account needs reconnecting, ready to display |
| `metadata` | json nullable | Non-secret facts: Mastodon instance limits, the Bluesky DID and PDS URL, the Tumblr user name |
| `connected_at` | dateTime | |
| `last_verified_at` | dateTime nullable | Last successful health check (plan §6.2) |
| `created_at`, `updated_at` | dateTime | |

Indexes: unique `sm_accounts_network_external_unique` (`network`, `external_id`), which is the upsert key for `SocialAccount::connect()`. Also `sm_accounts_credential_key_index` (`credential_key`).

There are no soft deletes. `disconnected` is the soft state. Targets keep pointing at the account, so post history survives a disconnect.

### `social_media_posts`

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `source_type` | string(100) nullable | Opaque. Keystone stores the content type slug. |
| `source_id` | string(100) nullable | Opaque record id |
| `status` | string(32) | `PostStatus`: `draft`, `scheduled`, `held`, `publishing`, `published`, `partial`, `failed`, `missed` or `canceled` |
| `scheduled_at` | dateTime nullable | UTC. Publish-now stamps the current time, so every post that isn't a draft has a calendar position. |
| `created_by_user_id` | string(64) nullable | Opaque host user id, with no foreign key |
| `language` | string(35) nullable | The post's BCP-47 language tag, sent as Bluesky `langs` and Mastodon `language` |
| `created_at`, `updated_at` | dateTime | |

Indexes:

- `sm_posts_status_scheduled_index` (`status`, `scheduled_at`): due posts
- `sm_posts_scheduled_index` (`scheduled_at`): calendar range
- `sm_posts_source_index` (`source_type`, `source_id`): finding the `held` post for a record

### `social_media_post_targets`

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `social_post_id` | foreignId | Cascades on delete |
| `social_account_id` | foreignId | Restricts on delete (history survives, see above) |
| `link` | text nullable | |
| `link_preview` | json nullable | `{ "title": ?string, "description": ?string, "image_media_id": ?string }` |
| `status` | string(32) | `TargetStatus`: `pending`, `publishing`, `published`, `failed` or `skipped` |
| `error` | text nullable | Message ready to display |
| `error_kind` | string(32) nullable | `rejected`, `ambiguous`, `rate_limited` or `authentication` (0001). Lets the UI show "may have posted" without parsing the message. |
| `attempts` | unsignedSmallInteger | Default 0 |
| `publishing_started_at` | dateTime nullable | Set on entering `publishing`, cleared on leaving it. The reaper's clock: `updated_at` moves for unrelated reasons. |
| `retry_at` | dateTime nullable | When a delayed retry (backoff or rate-limit wait) is due. Set when a retryable failure returns the target to `pending`, cleared when it's claimed. The stuck-post reaper leaves a target alone until this has passed (#11). |
| `published_at` | dateTime nullable | |
| `created_at`, `updated_at` | dateTime | |

Indexes:

- unique `sm_targets_post_account_unique` (`social_post_id`, `social_account_id`): one target per account per post
- `sm_targets_status_started_index` (`status`, `publishing_started_at`): the reaper
- `sm_targets_account_published_index` (`social_account_id`, `published_at`): the metrics sync window and top posts per account

### `social_media_post_segments`

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `social_post_target_id` | foreignId | Cascades on delete |
| `position` | unsignedSmallInteger | 0-based. A plain post is one segment at position 0. |
| `body` | text | |
| `media` | json nullable | See [Media JSON](#media-json) |
| `idempotency_key` | uuid | **UUIDv7** (`Str::uuid7()`), set in the model's `creating` hook and never changed afterwards (0001) |
| `status` | string(32) | `SegmentStatus`: `pending`, `publishing`, `published` or `failed`. #3 may refine the values, and the column type allows it. |
| `first_attempted_at` | dateTime nullable | Set on the first send attempt and never changed. Input to `IdempotencyGuarantee::covers()`. |
| `external_post_id` | string(512) nullable | `PostReference::$id`. AT-URIs on `did:web` accounts can be long, and the column is never indexed. |
| `external_url` | text nullable | |
| `external_meta` | json nullable | `PostReference::$meta`, such as the Bluesky `cid` |
| `published_at` | dateTime nullable | |
| `created_at`, `updated_at` | dateTime | |

Indexes: unique `sm_segments_target_position_unique` (`social_post_target_id`, `position`) and unique `sm_segments_idempotency_unique` (`idempotency_key`).

There's no index on `external_post_id`. Metrics sync loads a target's segment 0 and matches the batch response in memory.

### `social_media_account_metrics`

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `social_account_id` | foreignId | Cascades on delete |
| `date` | date | UTC day |
| `followers`, `following`, `posts` | unsignedBigInteger nullable | `null` means the network doesn't report the value, never 0 (0001) |
| `captured_at` | dateTime | |

Indexes: unique `sm_account_metrics_account_date_unique` (`social_account_id`, `date`), which is the upsert key and serves the growth time series. Also `sm_account_metrics_date_index` (`date`) for pruning.

### `social_media_target_metrics`

One row per published target holding the latest values. It isn't a time series, because the plan only asks for per-post totals. A thread's metrics are those of its segment 0 (the post people see in their feeds).

| Column | Type | Notes |
|---|---|---|
| `id` | bigIncrements | |
| `social_post_target_id` | foreignId | Cascades on delete |
| `likes`, `reposts`, `replies`, `quotes`, `notes` | unsignedBigInteger nullable | Same `null` rule |
| `engagement` | unsignedBigInteger | Sum of the non-null values, computed on write, so "top posts" sorts without per-network arithmetic in SQL |
| `synced_at` | dateTime | |

Indexes: unique `sm_target_metrics_target_unique` (`social_post_target_id`), the upsert key. Also `sm_target_metrics_synced_index` (`synced_at`) for pruning.

## Media JSON

`social_media_post_segments.media` is an ordered list. Each item:

```json
{ "kind": "image", "media_id": "42", "alt_text": "A red bicycle against a brick wall" }
```

- `kind` is required, and v1.0 accepts only `image`. v1.1 adds `video` items with optional extra keys (such as `thumbnail_media_id`) without a schema change. Readers ignore keys they don't know.
- `media_id` is stored as a string, whatever the host's key type is.
- `alt_text` is the segment's own alt text. When it's `null`, the `MediaResolver` default applies.

## Auth payload storage

`AsAuthPayload` encrypts the payload with `Crypt::encryptString( json_encode( $payload->toArray() ) )`. On read, it hydrates the driver's `AuthPayload` class, found through `NetworkRegistry` from the row's `network`. The stored array always includes `v`, the payload version from 0001.

If the payload can't be decrypted, the cast does **not** throw. Typically that happens after an `APP_KEY` rotation without `APP_PREVIOUS_KEYS`. Instead, the account reads as having no usable credentials, and the next health check or send moves it to `reconnect_required` with a message about the key change. A rotated key shouldn't take down the whole publishing pipeline.

#6 adds a test asserting that no token, secret or app password appears in plaintext in the `auth` column.

## Query paths

| Query | Served by |
|---|---|
| Due posts: `status = scheduled AND scheduled_at <= now` | `sm_posts_status_scheduled_index` |
| Calendar range: `scheduled_at BETWEEN …` | `sm_posts_scheduled_index` |
| The `held` post for a source record | `sm_posts_source_index` |
| Stale `publishing` targets | `sm_targets_status_started_index` |
| Targets published in the last N days, per account | `sm_targets_account_published_index` |
| Accounts sharing a grant | `sm_accounts_credential_key_index` |
| Follower series and daily snapshot upsert | `sm_account_metrics_account_date_unique` |
| Pruning | `sm_account_metrics_date_index`, `sm_target_metrics_synced_index` |

## Table list

`ArtisanPackUI\SocialMedia\Database\Tables` holds one constant per table and `Tables::all(): list<string>`, which returns the tables in **drop order** (children first):

1. `social_media_target_metrics`
2. `social_media_account_metrics`
3. `social_media_post_segments`
4. `social_media_post_targets`
5. `social_media_posts`
6. `social_media_accounts`

Models read their `$table` from these constants, and #23's teardown drops `Tables::all()` in order. Nothing else hard-codes a table name.

## Migrations

There's one migration file per table, created in dependency order: accounts, posts, targets, segments, account metrics, target metrics. The service provider loads them with `loadMigrationsFrom()` (#5), and they're also publishable for hosts that want to customize them. #6 runs them on SQLite, MySQL and PostgreSQL in CI.

## Changes to 0001

- Mastodon's `ConnectedAccount::$externalId` is `{account id}@{instance host}`, not the bare id. The upsert key stays (`network`, `external_id`).
