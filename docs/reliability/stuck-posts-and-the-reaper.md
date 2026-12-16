---
title: Stuck Posts and the Reaper
menu_order: 30
meta_description: What social-media:publish-due does every minute, how the reaper recovers sends a dead worker left behind, and how to check the scheduler and workers.
---

# Stuck Posts and the Reaper

Scheduled publishing is driven by one command, `social-media:publish-due`, which the host schedules every minute. Besides sending due posts, it recovers sends that a dead queue worker left half-done.

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command( 'social-media:publish-due' )->everyMinute();
```

See [Queue and scheduler](../installation/queue-and-scheduler.md) for every scheduler entry the package needs.

## What each run does

In order, `social-media:publish-due`:

1. records "scheduler seen" in the package's cache store
2. runs the reaper (below)
3. moves `scheduled` posts past their grace window to `missed`, firing `PostMissed` for each (see [Missed posts](missed-posts.md))
4. if the publishing gate is open, dispatches `PublishSocialPost` for every `scheduled` post whose `scheduled_at` has passed. While it's closed, it prints "Publishing is paused" and dispatches nothing.
5. queues the `RecordWorkerHeartbeat` job

It's safe to run on several servers at once. Each due post is dispatched once per `stale_minutes`, through an atomic cache `add` on a key made of the post's id and due time, and the job's claim is a compare-and-set, so even a duplicate dispatch can't send a post twice. That needs a cache store with atomic locks that every server shares, set in `social-media.cache_store`.

`PublishSocialPost` then checks lateness and the gate again, claims the post (`scheduled` → `publishing`), and queues one `PublishToTarget` per `pending` target.

## The reaper

A queue worker can die mid-send: a deploy, an out-of-memory kill, a server restart. Its target is left `publishing` with no one sending it. The reaper finds these, and decides each one with the same [re-send rule](idempotency.md#the-re-send-rule) a retry uses.

**Stuck targets** are `publishing` targets claimed more than `stale_minutes` ago (15 by default).

- If a segment was in flight and the network's idempotency guarantee still covers it, and attempts remain, the target goes back to `pending` and `PublishToTarget` is dispatched again.
- If a segment was in flight and isn't covered, or no attempts remain, the target fails as `ambiguous` with "This may have posted. Check the account before retrying."
- If no segment was in flight (the worker died between segments), nothing is in doubt. The target goes back to `pending` while attempts remain, and otherwise fails as `rejected` with "Sending was interrupted, and no attempts remain."

**Stuck posts** are `publishing` posts that haven't changed for `stale_minutes` and have no target in `publishing`. Their fan-out or their final roll-up died.

- If some targets are still `pending`, they're dispatched again. A target waiting out a backoff or rate limit isn't stuck: it's left alone until its `retry_at` is more than `stale_minutes` past, which means its delayed job was lost.
- If every target has finished, the post is rolled up to `published`, `partial` or `failed`.

A re-dispatched target counts its next attempt, even when the lost job was a rate-limit wait. The reaper can't tell which kind of retry was lost, and counting one attempt too many can't double-post.

## Why a live send is never reaped

A worker renews its claim before each segment, so a long thread never looks stale. `PublishToTarget` times out a minute before `stale_minutes`, so a run can't outlive its claim either. The timeout covers the whole run, including image preparation and every segment sent in it, so a run that has sent a segment and gets within two minutes of the timeout hands the rest of the thread to a fresh `PublishToTarget` that doesn't count an attempt. A long thread with many images is never failed just for taking long. That's why `stale_minutes` is at least 2.

> **Note:** Laravel enforces a job's timeout only when PHP's `pcntl` extension is installed on the worker. Without it, a hung send keeps running after the reaper has taken its target back. The package still won't record the segment twice (a segment that's already `published` is left as it is), but the target can lose an attempt and wait another `stale_minutes`. Install `pcntl` on your queue workers.

If the reaper does take a target back from a slow but live worker, the worker's next renewal fails, and it stops before sending anything more. A send that was already on its way still completes the target when it lands.

> **Warning:** Don't lower `stale_minutes` below the time a network call can really take. A send the reaper takes back while it's still running can only end as "This may have posted" on networks without a long idempotency window.

## Checking the scheduler and workers

Nothing publishes unless both the scheduler and a queue worker are running. `PublishingStatus`, available as `SocialMedia::status()`, reports when each was last seen, so an admin screen can warn when one stops:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$status = SocialMedia::status();

if ( ! $status->schedulerIsRunning() ) {
	// social-media:publish-due hasn't run in the last five minutes.
}

if ( ! $status->workerIsRunning( 10 ) ) {
	// No worker has run the heartbeat job in the last ten minutes.
}

$lastSeen = $status->workerSeenAt(); // CarbonImmutable in UTC, or null
```

The scheduler stamp is written by `publish-due` itself. The worker stamp is written by `RecordWorkerHeartbeat`, which `publish-due` queues each run on the package's queue, so it also proves a worker is listening on that queue. Both live in the `social-media.cache_store` cache store with no expiry; clearing that cache makes both report `null` until the next run.

See [PublishingStatus](../reference/publishing.md#publishingstatus) for every method.
