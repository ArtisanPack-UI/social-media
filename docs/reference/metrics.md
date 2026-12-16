---
title: Metrics
menu_order: 100
meta_description: The metrics classes - MetricsAggregator, Period, AccountSummary, FollowerCount, TopPost, MetricsSync, MetricsSettings and MetricsPruner.
---

# Metrics

The classes that sync, read and prune account and post metrics. They live in the `ArtisanPackUI\SocialMedia\Metrics` namespace. [Showing metrics](../usage/showing-metrics.md) shows them in use, and the `social-media.metrics` settings are in the [configuration reference](configuration.md). The two models that hold the rows, `SocialAccountMetric` and `SocialTargetMetric`, are in the [models reference](models.md), and the sync jobs are in the [publishing reference](publishing.md).

## `MetricsAggregator`

`ArtisanPackUI\SocialMedia\Metrics\MetricsAggregator`

Read-side rollups for analytics pages and dashboard widgets. Get it with `SocialMedia::metrics()` or from the container. Every method reads the package's own tables and never calls a network, so the numbers are as fresh as the last `social-media:sync-metrics` run. Each method runs a fixed number of indexed queries, however many accounts there are. Without an account list, the accounts are filtered with a subquery, and an explicit list of ids is inlined as integers, so neither runs into a database's limit on bound parameters.

A target counts as published by its `published_at`. Methods that take `$accounts` accept an iterable of `SocialAccount` models or positive integer ids, and throw `InvalidArgumentException` for anything else. Null reads every account that isn't `disconnected`.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `MAX_LIMIT` | `100` | The most entries `topPosts()` and `upcomingPosts()` return. Larger limits are lowered to it, and limits under 1 are raised to 1. |

| Method | Returns | Description |
|---|---|---|
| `accountSummaries( Period $period, ?iterable $accounts = null )` | `list<AccountSummary>` | One summary per account, in id order: followers, growth and posts sent over the period. |
| `followerSeries( Period $period, ?iterable $accounts = null )` | `array<int, list<FollowerCount>>` | Each account's follower count per UTC day, keyed by account id. |
| `topPosts( Period $period, int $limit = 10, ?iterable $accounts = null )` | `list<TopPost>` | Posts published in the period, ranked by stored engagement. |
| `upcomingPosts( int $limit = 10, ?DateTimeInterface $from = null )` | `Collection<int, SocialPost>` | The next scheduled posts, soonest first. |

### `accountSummaries()`

Summarizes each account over a period. Followers come from the latest snapshot on or before the period's last day that reports them. Growth is measured from the latest such snapshot before the first day or, for an account first synced during the period, from its earliest snapshot within it.

| Parameter | Type | Description |
|---|---|---|
| `$period` | `Period` | The UTC days. |
| `$accounts` | `iterable<int\|SocialAccount>\|null` | The accounts, or null for every account that isn't disconnected. |

**Returns:** `list<AccountSummary>`, one per account in id order.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Metrics\Period;

$summaries = SocialMedia::metrics()->accountSummaries( Period::lastDays( 30 ) );
```

### `followerSeries()`

Gets each account's follower count per UTC day, for a growth chart. A day has a point only when the account was synced that day and its network reported followers. Missing days are left out rather than filled, so a chart can tell a gap from a flat line.

| Parameter | Type | Description |
|---|---|---|
| `$period` | `Period` | The UTC days. |
| `$accounts` | `iterable<int\|SocialAccount>\|null` | The accounts, or null for every account that isn't disconnected. |

**Returns:** `array<int, list<FollowerCount>>`, the points in date order keyed by account id. Every account asked about has a key, even with no points.

**Since:** 1.0.0

### `topPosts()`

Ranks the targets published in a period by their stored engagement, the sum of the likes, reposts, replies, quotes and notes the network reports. Only targets whose metrics have synced are ranked, and ties go to the most recently published. The totals on each entry are read in the ranking query itself, so they always match the order.

| Parameter | Type | Description |
|---|---|---|
| `$period` | `Period` | The UTC days the targets were published on. |
| `$limit` | `int` | How many to return, from 1 to `MAX_LIMIT`. |
| `$accounts` | `iterable<int\|SocialAccount>\|null` | The accounts, or null for every account that isn't disconnected. |

**Returns:** `list<TopPost>`, best first.

**Since:** 1.0.0

### `upcomingPosts()`

Gets the next scheduled posts, soonest first. Each post comes with its targets, their accounts and their first segments loaded, enough to show its time, networks and an excerpt.

| Parameter | Type | Description |
|---|---|---|
| `$limit` | `int` | How many to return, from 1 to `MAX_LIMIT`. |
| `$from` | `DateTimeInterface\|null` | The earliest scheduled time to include. Defaults to now. |

**Returns:** `Collection<int, SocialPost>`.

**Since:** 1.0.0

## `Period`

`ArtisanPackUI\SocialMedia\Metrics\Period`, a `final readonly` value object.

A run of whole UTC days, both ends included. Account snapshots are stored per UTC day, so periods are UTC days too. Convert them to the site's timezone for display. Create one with `between()` or `lastDays()`; the constructor is private.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$start` | `CarbonImmutable` | The first day, at UTC midnight. |
| `$end` | `CarbonImmutable` | The last day, at UTC midnight. |

| Method | Returns | Description |
|---|---|---|
| `static between( DateTimeInterface\|string $from, DateTimeInterface\|string $to )` | `Period` | From the UTC day of `$from` to the UTC day of `$to`. Throws `InvalidArgumentException` when the last day is before the first, or a value isn't a date. |
| `static lastDays( int $days, ?DateTimeInterface $today = null )` | `Period` | The last `$days` UTC days ending on `$today` (default: today in UTC), today included. Throws `InvalidArgumentException` when `$days` is under 1. |
| `startsAt()` | `CarbonImmutable` | The first day at UTC midnight. |
| `endsBefore()` | `CarbonImmutable` | The day after the last, at UTC midnight, for a half-open `>= startsAt() AND < endsBefore()` range. |
| `days()` | `int` | How many days the period covers, at least 1. |

```php
use ArtisanPackUI\SocialMedia\Metrics\Period;

$november = Period::between( '2026-11-01', '2026-11-30' );
$november->days(); // 30
```

## `AccountSummary`

`ArtisanPackUI\SocialMedia\Metrics\AccountSummary`, a `final readonly` value object returned by `accountSummaries()`.

A count the network doesn't report, or that hasn't synced yet, is `null`, never 0.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account. |
| `$followers` | `int\|null` | Followers on the period's last day, from the latest snapshot on or before it. |
| `$followersOn` | `CarbonImmutable\|null` | The UTC day of the snapshot `$followers` comes from. |
| `$followersAtStart` | `int\|null` | Followers just before the period: the latest snapshot before its first day, else the earliest within it. |
| `$growth` | `int\|null` | `$followers` minus `$followersAtStart`, which can be negative. Null when either is null. |
| `$postsSent` | `int` | Posts the account published in the period. A thread counts once. |

## `FollowerCount`

`ArtisanPackUI\SocialMedia\Metrics\FollowerCount`, a `final readonly` value object: one point of `followerSeries()`.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$date` | `CarbonImmutable` | The UTC day, at midnight. |
| `$followers` | `int` | The followers at that day's latest sync that reported them. |

## `TopPost`

`ArtisanPackUI\SocialMedia\Metrics\TopPost`, a `final readonly` value object: one entry of `topPosts()`.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$target` | `SocialPostTarget` | The published target. |
| `$account` | `SocialAccount` | The account it was published to. |
| `$post` | `SocialPost` | The post. |
| `$segment` | `SocialPostSegment\|null` | Its first segment: the post people see in their feeds. |
| `$metric` | `SocialTargetMetric` | Its latest synced totals. |
| `$engagement` | `int` | The stored engagement the ranking sorts by. |
| `$url` | `string\|null` | The post on the network, http(s) only. Null when the network gave none. |
| `$sourceType` | `string\|null` | The source reference your app stored on the post. |
| `$sourceId` | `string\|null` | The source record's id. |
| `$publishedAt` | `CarbonImmutable` | When the target was published, in UTC. |

## `MetricsSync`

`ArtisanPackUI\SocialMedia\Metrics\MetricsSync`

Copies an account's follower counts and its recent posts' engagement into the package's tables. The queued `SyncAccountMetrics` and `SyncTargetMetrics` jobs call it, and you can call it directly to sync one account now. Both syncs check the [publishing gate](../installation/publishing-gate.md) before every network call, skip accounts that aren't `connected`, and only upsert, so they're safe to repeat. When the network refuses the credentials, they're refreshed once and the call retried; a second refusal moves the account to `reconnect_required`.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `__construct( PublishingGate $gate, AccountCredentials $credentials, MetricsSettings $settings )` | | Resolve it from the container. |
| `syncAccount( SocialAccount $account )` | `SocialAccountMetric\|null` | Stores the account's counts as its snapshot for today's UTC day and fires `MetricsSynced` with the `ACCOUNT` scope. Null when the account isn't `connected`. |
| `syncTargets( SocialAccount $account )` | `int\|null` | Stores the latest totals of the account's targets published within `window_days`, in batches of `batch_size`, and fires `MetricsSynced` with the `TARGETS` scope. Returns how many targets were written, or null when the account isn't `connected`. |
| `windowTargets( SocialAccount $account )` | `Builder<SocialPostTarget>` | The query for the account's targets published within the sync window, with each target's first segment loaded. |

`syncAccount()` and `syncTargets()` throw:

| Exception | When |
|---|---|
| `PublishingGateClosedException` | The publishing gate is closed. |
| `UnknownNetworkException`, `InvalidNetworkDriverException` | The account's network isn't registered or its driver is invalid. |
| `AuthenticationException` | The network refused the credentials after a refresh. The account now needs reconnecting. |
| `RateLimitedException`, `RejectedException` | The network can't answer right now. |

Each batch of `syncTargets()` is written before the next is fetched, so a failure partway keeps what was synced. A thread's totals are those of its first segment, and a post the network no longer returns keeps its last stored totals.

```php
use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;

$snapshot = app( MetricsSync::class )->syncAccount( $account );
```

## `MetricsSettings`

`ArtisanPackUI\SocialMedia\Metrics\MetricsSettings`

Reads the `social-media.metrics` config, falling back to the defaults for missing or invalid values.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `MAX_JITTER_SECONDS` | `3000` | The longest jitter, so the hourly runs never overlap. |
| `MAX_BATCH_SIZE` | `500` | The most posts asked about in one `fetchPostMetrics()` call. |
| `MAX_PRUNE_CHUNK_SIZE` | `10000` | The most rows one prune statement deletes. |
| `MAX_RETENTION_DAYS` | `36500` | The longest retention: a hundred years. |

| Method | Returns | Description |
|---|---|---|
| `windowDays()` | `int` | Days after publishing that a target's metrics keep syncing, at least 1. |
| `jitterSeconds()` | `int` | The longest delay before an account's sync, at most `MAX_JITTER_SECONDS`. |
| `batchSize()` | `int` | Posts passed to one `fetchPostMetrics()` call, from 1 to `MAX_BATCH_SIZE`. |
| `accountRetentionDays()` | `int\|null` | Days of follower snapshots kept, from 1 to `MAX_RETENTION_DAYS`, or null to keep them forever. |
| `targetRetentionDays()` | `int\|null` | Days a post's totals are kept after their last sync, from 1 to `MAX_RETENTION_DAYS`, or null to keep them forever. |
| `pruneChunkSize()` | `int` | Rows deleted per prune statement, from 1 to `MAX_PRUNE_CHUNK_SIZE`. |

A retention that isn't a whole number of at least 1 day falls back to its default, so an invalid value never deletes more than the default would.

## `MetricsPruner`

`ArtisanPackUI\SocialMedia\Metrics\MetricsPruner`

Deletes metrics older than the retention settings. `social-media:prune-metrics` calls it. Rows go a chunk of `prune_chunk_size` at a time, oldest first, through each table's pruning index, so no lock is held for long and an interrupted run loses nothing. A post's totals are only deleted when they haven't synced since the cutoff, so a sync that lands mid-prune keeps its row. It never calls a network.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `__construct( MetricsSettings $settings )` | | Resolve it from the container. |
| `pruneAccountMetrics( ?CarbonInterface $now = null )` | `int` | Deletes follower snapshots for days before the retention window. Returns how many were deleted. |
| `pruneTargetMetrics( ?CarbonInterface $now = null )` | `int` | Deletes post totals last synced before the retention window. Returns how many were deleted. |
| `accountCutoff( ?CarbonInterface $now = null )` | `CarbonImmutable\|null` | The first day of snapshots that is kept, at UTC midnight, or null when they're kept forever. |
| `targetCutoff( ?CarbonInterface $now = null )` | `CarbonImmutable\|null` | The earliest last-sync time whose totals are kept, in UTC, or null when they're kept forever. |

`$now` is the time to count back from, and defaults to now.
