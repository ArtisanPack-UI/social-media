---
title: Publishing
menu_order: 60
meta_description: SocialPublisher, the publishing settings and status, the publishing gate, the publishing exceptions and the package's queued jobs.
---

# Publishing

The classes that move posts through their statuses, report on the scheduler and workers, and decide whether publishing is allowed. For how they behave together, see [Reliability](../reliability.md).

## SocialPublisher

`ArtisanPackUI\SocialMedia\Publishing\SocialPublisher`

The only writer of post, target and segment statuses. Every transition is a compare-and-set on the row, an illegal one throws `IllegalTransitionException` (checked against the stored status, so a stale in-memory model never refuses an action the row allows), and the matching event fires after the transaction commits. It's a container singleton; get it with `SocialMedia::publisher()`.

The first group of methods is for hosts. The second is used by the package's jobs and reaper, and by [network authors' tests](../advanced/testing-your-app.md); hosts shouldn't need them.

**Since:** 1.0.0

### Host methods

| Method | Returns | Description |
|---|---|---|
| `settings()` | `PublishingSettings` | The publishing settings. |
| `publishNow( SocialPost $post )` | `SocialPost` | Makes a `draft`, `scheduled` or `missed` post due now and queues `PublishSocialPost`. Nothing is sent synchronously. Fires `PostScheduled`. |
| `schedule( SocialPost $post, DateTimeInterface $at )` | `SocialPost` | Schedules a `draft`, `scheduled` or `missed` post for a time in the future. Fires `PostScheduled`. |
| `reschedule( SocialPost $post, DateTimeInterface $at )` | `SocialPost` | On a `draft`, moves its planned date (any time, and it doesn't become due). On a `scheduled` or `missed` post, schedules it for `$at`, which must be in the future, and fires `PostScheduled`. |
| `hold( SocialPost $post )` | `SocialPost` | Moves a `draft` to `held`: it waits for `release()`, has no due time and never becomes `missed`. Fires `PostHeld`. |
| `release( SocialPost $post )` | `SocialPost` | Makes a `held` post with at least one target due now and queues it, even while the publishing gate is closed. Fires `PostReleased`. |
| `cancel( SocialPost $post )` | `SocialPost` | Cancels a `draft`, `scheduled`, `held` or `missed` post. Its targets stay `pending`. Fires `PostCanceled`. |
| `retryTarget( SocialPostTarget $target )` | `SocialPostTarget` | Requeues a `failed` or `skipped` target of a `partial` or `failed` post, or of a `publishing` post while another of its targets is being retried. See [Retrying a failed target](../reliability/retries-and-failures.md#retrying-a-failed-target). |
| `duplicate( SocialPost $post )` | `SocialPost` | Copies a post in any status as a new `draft`, with its targets and segments loaded. Fires `PostCreated`. |

`publishNow()`, `schedule()`, `hold()` and `release()` throw `IllegalTransitionException` when the post has no targets. `schedule()` and `reschedule()` throw `InvalidArgumentException` when a due time isn't in the future. Times are converted to UTC.

#### `publishNow()`

Makes a post due now and queues it.

| Parameter | Type | Description |
|---|---|---|
| `$post` | `SocialPost` | A `draft`, `scheduled` or `missed` post with at least one target. |

**Returns:** `SocialPost`, now `scheduled` with `scheduled_at` set to now.

**Throws:** `IllegalTransitionException` when the post is in any other status (a `held` post waits for `release()`) or has no targets.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

SocialMedia::publisher()->publishNow( $post );
```

#### `schedule()`

Schedules a post for a time in the future.

| Parameter | Type | Description |
|---|---|---|
| `$post` | `SocialPost` | A `draft`, `scheduled` or `missed` post with at least one target. |
| `$at` | `DateTimeInterface` | When to publish. Converted to UTC. |

**Returns:** `SocialPost`, now `scheduled`.

**Throws:** `InvalidArgumentException` when `$at` isn't in the future; `IllegalTransitionException` when the post can't be scheduled from its status, or has no targets.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use Carbon\CarbonImmutable;

SocialMedia::publisher()->schedule( $post, CarbonImmutable::parse( '2027-01-15 09:00', 'America/Chicago' ) );
```

#### `retryTarget()`

Puts a failed or skipped target back in the queue. In one transaction, the target becomes `pending` with its attempts and error cleared, its `failed` and `publishing` segments become `pending` (`published` ones are kept), the post becomes `publishing`, and `PublishToTarget` is queued. A post that is already `publishing`, because another of its targets is being retried, stays `publishing`, so a "Retry all" loop works.

| Parameter | Type | Description |
|---|---|---|
| `$target` | `SocialPostTarget` | A `failed` or `skipped` target whose post is `partial`, `failed` or `publishing`. |

**Returns:** `SocialPostTarget`, now `pending`.

**Throws:** `IllegalTransitionException` when the target or its post can't be retried from its status.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

SocialMedia::publisher()->retryTarget( $target );
```

#### `duplicate()`

Copies a post as a new `draft`. The copy keeps the source record (`source_type`, `source_id`), the author, the `language` and every target, including targets on accounts that are no longer connected. Its targets are `pending` with no attempts, its `scheduled_at` is `null`, and each segment gets a new idempotency key.

| Parameter | Type | Description |
|---|---|---|
| `$post` | `SocialPost` | The post to copy, in any status. |

**Returns:** `SocialPost`, the new draft, with `targets` and their `segments` loaded.

**Since:** 1.0.0

### Job and reaper methods

These carry out the transitions the jobs and reaper need. Claims and other compare-and-set methods that return `bool` return `false` when another worker got there first.

| Method | Returns | Description |
|---|---|---|
| `isLate( SocialPost $post )` | `bool` | Whether `scheduled_at` plus `grace_minutes` is earlier than now, compared to the second as `markMissedIfLate()` does. |
| `markMissedIfLate( SocialPost $post )` | `bool` | Moves a late `scheduled` post to `missed` and fires `PostMissed`. `false` when it isn't late or isn't `scheduled`. |
| `claim( SocialPost $post )` | `bool` | `scheduled` → `publishing`. The caller checks lateness and the gate first. |
| `claimTarget( SocialPostTarget $target, bool $countAttempt = true )` | `bool` | `pending` → `publishing`: stamps `publishing_started_at`, clears `retry_at`, and counts an attempt unless `$countAttempt` is false. `false` when the post isn't `publishing` or `retry_at` is still ahead. |
| `renewClaim( SocialPostTarget $target )` | `bool` | Moves `publishing_started_at` to now before the next segment. `false` when the reaper took the target back. |
| `skipTarget( SocialPostTarget $target, string $error, TargetErrorKind $kind = TargetErrorKind::Rejected )` | `SocialPostTarget` | `pending` → `skipped` with `error_kind` `$kind`, fires `TargetSkipped`, and rolls up the post. The sender passes `Ambiguous`, with the "may have posted" warning ahead of the reason, when a segment is still `publishing` from an earlier ambiguous send. |
| `requeueTarget( SocialPostTarget $target, ?DateTimeInterface $retryAt = null )` | `SocialPostTarget` | `publishing` → `pending` after a retryable failure, storing when the retry is due in `retry_at`. Fires no event. |
| `reapTarget( SocialPostTarget $target, DateTimeInterface $startedBefore )` | `bool` | `publishing` → `pending` for a target claimed before the cutoff. Fires no event. |
| `failTarget( SocialPostTarget $target, TargetErrorKind $kind, string $error, ?SocialPostSegment $segment = null )` | `SocialPostTarget` | `publishing` → `failed`, failing the segment being sent (if given), firing `TargetFailed` and rolling up the post. Throws `InvalidArgumentException` when the segment belongs to another target. |
| `failStuckTarget( SocialPostTarget $target, DateTimeInterface $startedBefore, TargetErrorKind $kind, string $error, ?SocialPostSegment $segment = null )` | `bool` | Like `failTarget()`, for a target claimed before the cutoff. |
| `startSegment( SocialPostSegment $segment )` | `SocialPostSegment` | `pending` → `publishing`, setting `first_attempted_at` on the first attempt only. |
| `segmentPublished( SocialPostSegment $segment, PublishedPost $published )` | `SocialPostSegment` | `publishing` → `published`, storing the network's id, URL and meta, and firing `SegmentPublished`. Completes the target after its last segment. |
| `segmentRejected( SocialPostSegment $segment )` | `SocialPostSegment` | `publishing` → `pending` after the network definitely refused it. |
| `completeTarget( SocialPostTarget $target )` | `bool` | Completes a target whose segments are all `published`, fires `TargetPublished` and rolls up the post. |
| `rollUp( SocialPost $post )` | `PostStatus\|null` | Once no target is `pending` or `publishing`, moves a `publishing` post to `published`, `partial` or `failed` and fires the matching event. A `publishing` post with no targets left becomes `failed`. `null` when it isn't ready or another worker rolled it up. |
| `touchStuckPost( SocialPost $post, DateTimeInterface $updatedBefore )` | `bool` | Moves a stuck `publishing` post's `updated_at` to now, so concurrent reaper runs act on it once. |

## PublishingSettings

`ArtisanPackUI\SocialMedia\Publishing\PublishingSettings`

Reads the `social-media.publishing` config, falling back to the default for a missing or invalid value. A container singleton. See [Configuration](configuration.md).

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `MIN_STALE_MINUTES` | `int` | `2`, the lowest `staleMinutes()` returns. |
| `graceMinutes()` | `int` | How late a due post may still be sent. Default 60, at least 1. |
| `staleMinutes()` | `int` | How long a send may stay in flight before the reaper treats it as abandoned. Default 15, at least 2. |
| `sendTimeoutSeconds()` | `int` | The most seconds one `PublishToTarget` run may take: a minute less than `staleMinutes()`, and at least 60. It's the job's `$timeout`, and bounds the whole run, not one segment. A run near it hands the rest of a thread to a fresh job without counting an attempt. |
| `maxAttempts()` | `int` | Send attempts per target, per round of retries. Default 3, at least 1. |
| `backoffSeconds()` | `list<int>` | The delays before attempts 2, 3 and so on. Default `[ 60, 300 ]`. A single number is accepted; negative and non-numeric values are dropped. |
| `maxRateLimitWaitMinutes()` | `int` | The longest a target waits out a rate limit. Default 360. |

## PublishingStatus

`ArtisanPackUI\SocialMedia\Publishing\PublishingStatus`

Records and reports when the scheduler and a queue worker last ran, so a host can warn when publishing has stalled. A container singleton; get it with `SocialMedia::status()`. See [Checking the scheduler and workers](../reliability/stuck-posts-and-the-reaper.md#checking-the-scheduler-and-workers).

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `SCHEDULER_KEY` | `string` | The cache key of the scheduler stamp: `social-media:status:scheduler-seen-at`. |
| `WORKER_KEY` | `string` | The cache key of the worker stamp: `social-media:status:worker-seen-at`. |
| `DEFAULT_RUNNING_WITHIN_MINUTES` | `int` | `5`, the default limit for the `…IsRunning()` checks. |
| `RETRY_AFTER_MARGIN_SECONDS` | `int` | `30`, how much longer than a send `retry_after` must be. |
| `RETRY_AFTER_DRIVERS` | `array<string, int>` | The queue drivers checked, with the `retry_after` they use when it isn't set: `database`, `redis` and `beanstalkd`, each 60. Other drivers, such as `sqs` and `sync`, aren't checked. |
| `static cache()` | `Illuminate\Contracts\Cache\Repository` | The cache store the package keeps its bookkeeping in: `social-media.cache_store`, or the default store. |
| `markSchedulerSeen()` | `void` | Stamps "scheduler seen" now. Called by `social-media:publish-due`. |
| `markWorkerSeen()` | `void` | Stamps "worker seen" now. Called by `RecordWorkerHeartbeat`. |
| `schedulerSeenAt()` | `CarbonImmutable\|null` | When `publish-due` last ran, in UTC, or `null` when it never has or the cache was cleared. |
| `workerSeenAt()` | `CarbonImmutable\|null` | When a worker last ran the heartbeat job, in UTC, or `null`. |
| `schedulerIsRunning( int $withinMinutes = 5 )` | `bool` | Whether `publish-due` ran within that many minutes. |
| `workerIsRunning( int $withinMinutes = 5 )` | `bool` | Whether a worker ran the heartbeat within that many minutes. |
| `queueRetryAfter()` | `int\|null` | The `retry_after` of the connection the package's jobs run on (`social-media.queue.connection`, or the default connection), or null when its driver isn't checked or it's set to null. |
| `minimumRetryAfter()` | `int` | The shortest safe `retry_after`: `PublishingSettings::sendTimeoutSeconds()` plus the margin, 870 by default. |
| `retryAfterIsTooShort()` | `bool` | Whether the queue would hand a long send to a second worker while the first still runs it. `social-media:publish-due` warns while it's true. See [Queue and scheduler](../installation/queue-and-scheduler.md#run-a-worker). |

## PublishingGate

`ArtisanPackUI\SocialMedia\Contracts\PublishingGate`

The contract a host implements to pause publishing, set with the `social-media.publishing_gate` config key or a container binding. While it's closed, due posts wait and age into `missed`, in-flight targets fail, and stored credentials aren't refreshed, synced or revoked. See [Publishing gate](../installation/publishing-gate.md).

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `check()` | `GateDecision` | Whether the package may publish right now. Called before every claim, before each segment, and before credential refreshes, metrics syncs and revokes, so keep it fast. |

## OpenPublishingGate

`ArtisanPackUI\SocialMedia\Support\OpenPublishingGate`

The default gate, used when `social-media.publishing_gate` is `null`. Implements `PublishingGate`.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `check()` | `GateDecision` | Always `GateDecision::open()`. |

## GateDecision

`ArtisanPackUI\SocialMedia\Support\GateDecision`

A gate's answer: open, or closed with a reason ready to display and an optional code for the host's own logic. Immutable; build it with the named constructors.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `static open()` | `GateDecision` | Publishing is allowed. |
| `static closed( string $reason, ?string $code = null )` | `GateDecision` | Publishing is paused. `$reason` is shown to authors, as in "Publishing is paused: {reason}". |
| `isOpen()` | `bool` | Whether publishing is allowed. |
| `ensureOpen()` | `void` | Throws `PublishingGateClosedException` when closed. Call it before any outbound call that uses stored credentials. |
| `reason()` | `string\|null` | Why the gate is closed, or `null` when it's open. |
| `code()` | `string\|null` | The host's code for a closed gate, or `null`. |

```php
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Support\GateDecision;

class EnvironmentPublishingGate implements PublishingGate
{
	public function check(): GateDecision
	{
		if ( app()->environment( 'production' ) ) {
			return GateDecision::open();
		}

		return GateDecision::closed( __( 'This copy of the site isn\'t production.' ), 'not-production' );
	}
}
```

## Exceptions

### IllegalTransitionException

`ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException` extends `LogicException`

Thrown when an action isn't allowed from a post's, target's or segment's current status, such as `cancel()` on a `publishing` post or `release()` on a post that isn't `held`. The message reads like "Can't cancel SocialPost #12 while it is [publishing]."

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$model` | `Illuminate\Database\Eloquent\Model` | The post, target or segment. |
| `$currentStatus` | `BackedEnum` | Its status when the action was refused. |
| `$action` | `string` | The attempted action, such as `publishNow`. |
| `$reason` | `string\|null` | Why it was refused, when the status alone doesn't say (such as "it has no targets"). |

All four are public read-only constructor properties: `__construct( Model $model, BackedEnum $currentStatus, string $action, ?string $reason = null )`.

```php
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

try {
	SocialMedia::publisher()->cancel( $post );
} catch ( IllegalTransitionException $exception ) {
	return back()->withErrors( __( 'This post is already being sent and can\'t be canceled.' ) );
}
```

### PublishingGateClosedException

`ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException` extends `RuntimeException`

Thrown by `GateDecision::ensureOpen()` and by `AccountCredentials::refresh()` while the gate is closed. Its message is "Publishing is paused: {reason}".

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$decision` | `GateDecision` | The closed decision. Public and read-only; set by `__construct( GateDecision $decision )`. |

## Jobs

The package's queued jobs, all in `ArtisanPackUI\SocialMedia\Jobs`. Each runs on the `social-media.queue` connection and queue, and is dispatched by the package; hosts don't dispatch them directly. Jobs whose model was deleted while they waited are dropped (`$deleteWhenMissingModels`).

**Since:** 1.0.0

| Job | Dispatched by | What it does |
|---|---|---|
| `PublishSocialPost( SocialPost $post )` | `social-media:publish-due`, `publishNow()`, `release()` | Checks lateness, then the gate, claims the post and queues one `PublishToTarget` per `pending` target. |
| `PublishToTarget( SocialPostTarget $target, bool $countAttempt = true )` | `PublishSocialPost`, retries, the reaper, `retryTarget()` | Validates, claims and sends one target's segments. `$timeout` is a minute under `stale_minutes`, and at least 60 seconds. |
| `RecordWorkerHeartbeat()` | `social-media:publish-due` | Stamps "worker seen". Unique for 600 seconds (`$uniqueFor`). |
| `RefreshAccountAuth( SocialAccount $account )` | `social-media:refresh-accounts` | Refreshes and verifies one account's credentials. See [Managing accounts](../usage/managing-accounts.md). |
| `SyncAccountMetrics( SocialAccount $account )` | `social-media:sync-metrics` | Stores today's follower count. |
| `SyncTargetMetrics( SocialAccount $account )` | `social-media:sync-metrics` | Syncs the engagement totals of the account's recent posts. |

Every job's constructor arguments are public properties of the same name.

`PublishSocialPost` and `PublishToTarget` each have one public method, `handle()`, which takes its services from the container.

`RecordWorkerHeartbeat`, `RefreshAccountAuth` and the metrics jobs are `ShouldBeUnique`, with the lock in `PublishingStatus::cache()`:

| Member | On | Description |
|---|---|---|
| `uniqueVia()` | all four | The cache store holding the uniqueness lock. |
| `uniqueId()` | `RefreshAccountAuth`, metrics jobs | The account's id, so one job per account (and per kind of sync) is queued at a time. |
| `$uniqueFor` | `RefreshAccountAuth`, metrics jobs | `3600` seconds. |
| `$tries` | `RefreshAccountAuth`, metrics jobs | `3`. |
| `RETRY_DELAYS` | `RefreshAccountAuth`, metrics jobs | `[ 60, 300 ]`, the delays before the second and third tries. |
| `MAX_RATE_LIMIT_WAIT` | `RefreshAccountAuth`, metrics jobs | The longest a rate limit may defer the job, in seconds: `3600` for `RefreshAccountAuth`, `1800` for the metrics jobs. A longer wait gives up until the next scheduled run. |

`SyncAccountMetrics` and `SyncTargetMetrics` extend the abstract `MetricsJob`, which holds the members above and their `handle( MetricsSync $metrics )` method. See [Metrics](metrics.md).
