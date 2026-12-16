---
title: Queue and Scheduler
menu_order: 20
meta_description: Run a queue worker, choose a shared cache store, schedule the four package commands and check that the scheduler and worker are running.
---

# Queue and Scheduler

Nothing is sent while a web request waits. `publishNow()` and the scheduler only queue jobs, and a queue worker sends them. Scheduled posts need the Laravel scheduler as well. Without both, posts stay `scheduled` and then become `missed`.

## Choose the queue

Every job the package dispatches runs on one connection and queue, set by `queue.connection` and `queue.name`. Leave them unset to use your application's defaults, or give the package its own queue so a burst of posts doesn't wait behind other work:

```env
SOCIAL_QUEUE_CONNECTION=redis
SOCIAL_QUEUE=social
```

## Run a worker

Run a worker for that queue, under Supervisor, Horizon or your host's process manager:

```bash
php artisan queue:work redis --queue=social
```

A send may take up to a minute less than `publishing.stale_minutes` (15 by default), and `PublishToTarget` sets its own job timeout to match. A long thread that nears it is handed to a fresh job, so the timeout limits one run, not the whole thread. Set the connection's `retry_after` in `config/queue.php` at least 30 seconds higher than that, such as `960` for the default 15 minutes, so the queue doesn't hand a long thread to a second worker while the first is still sending it. A post can't be sent twice either way, but a second delivery wastes an attempt. Laravel's default is 90 seconds, which is too short.

```php
// config/queue.php
'redis' => [
	'driver'      => 'redis',
	'connection'  => env( 'REDIS_QUEUE_CONNECTION', 'default' ),
	'queue'       => env( 'REDIS_QUEUE', 'default' ),
	'retry_after' => 960,
],
```

`SocialMedia::status()->retryAfterIsTooShort()` checks it for you, and `social-media:publish-due` warns in its output and your log while it's too short.

Retries wait on the queue as delayed jobs. Amazon SQS can't delay a job by more than 15 minutes, so on an `sqs` connection a longer wait, such as a 40-minute rate limit, is queued in 15-minute steps: a job that arrives before its target's retry is due queues itself again for the rest of the wait. The same happens when a worker's clock runs slightly ahead, so an early job is never lost.

> **Note:** The `sync` queue runs jobs at once and can't delay one. On it, a send that would be retried after a backoff or a rate limit fails instead. Use it in tests, not in production.

## Choose a cache store

The package keeps its bookkeeping in a cache store: the scheduler and worker stamps, the markers that stop a due post from being dispatched twice, the locks that stop two workers from refreshing one account's credentials at once, and the uniqueness locks of its jobs. Use a store that supports atomic locks and that every server running the scheduler or a worker shares:

```env
SOCIAL_CACHE_STORE=redis
```

Unset, it uses your application's default store. The `array` store forgets everything between runs, and the `file` store isn't shared between servers.

## Schedule the commands

Add the package's commands to `routes/console.php`:

```php
// routes/console.php

use Illuminate\Support\Facades\Schedule;

Schedule::command( 'social-media:publish-due' )->everyMinute();
Schedule::command( 'social-media:sync-metrics' )->hourly();
Schedule::command( 'social-media:refresh-accounts' )->daily();
Schedule::command( 'social-media:prune-metrics' )->daily();
```

| Command | Frequency | What it does |
|---|---|---|
| `social-media:publish-due` | Every minute | Runs the reaper, marks late posts `missed`, queues the posts that are due and queues the worker heartbeat. Required for scheduled posts. |
| `social-media:sync-metrics` | Hourly | Queues a follower and engagement sync for every connected account, each delayed by up to `metrics.jitter_seconds`. |
| `social-media:refresh-accounts` | Daily | Queues a credential check for every connected account, refreshing tokens that are about to expire. |
| `social-media:prune-metrics` | Daily | Deletes metrics older than the retention settings. |

`publish-due` is safe to run on several servers at once: each due post is dispatched once, and the send claims the post before sending, so a duplicate dispatch does nothing. You don't need `onOneServer()`, though it does no harm. The [commands reference](../reference/commands.md) lists each command's output and options.

Only `publish-due` is required for publishing. Without `sync-metrics` the metrics tables stay empty. Without `refresh-accounts`, credentials are still refreshed before each send, but accounts that never post aren't checked and a revoked account is only noticed when it next publishes.

## Check that they're running

`publish-due` stamps "scheduler seen" each time it runs, and queues a small heartbeat job that stamps "worker seen" when a worker picks it up. Read both with `SocialMedia::status()` to warn your users when scheduled posts won't go out:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$status = SocialMedia::status();

if ( ! $status->schedulerIsRunning() ) {
	// The scheduler hasn't run publish-due in the last 5 minutes.
}

if ( ! $status->workerIsRunning( 10 ) ) {
	// No worker has processed the package's queue in the last 10 minutes.
}

$lastRun = $status->schedulerSeenAt(); // CarbonImmutable in UTC, or null.
```

Both checks default to 5 minutes. The heartbeat job is unique for 10 minutes, so while no worker runs, only one heartbeat waits in the queue. When a worker starts again, it can take a few minutes for `workerIsRunning()` to turn true. The stamps live in the package's cache store, so clearing that cache resets them until the next run.

See [`PublishingStatus`](../reference/publishing.md) for every method.
