---
title: Commands
menu_order: 30
meta_description: Every Artisan command the package ships, with its options, what it does and how often to schedule it.
---

# Commands

The package registers five Artisan commands. Four of them belong in your scheduler, as [Queue and scheduler](../installation/queue-and-scheduler.md) shows. None take arguments.

```php
// routes/console.php

use Illuminate\Support\Facades\Schedule;

Schedule::command( 'social-media:publish-due' )->everyMinute();
Schedule::command( 'social-media:sync-metrics' )->hourly();
Schedule::command( 'social-media:refresh-accounts' )->daily();
Schedule::command( 'social-media:prune-metrics' )->daily();
```

## `social-media:publish-due`

Drives scheduled publishing. Schedule it every minute.

Each run, in order:

1. Stamps "scheduler seen" for `SocialMedia::status()`.
2. Runs the reaper, which recovers sends a dead worker left behind: a stuck target goes back to `pending` when its network's idempotency guarantee allows a re-send and attempts remain, and fails otherwise. Stuck posts get their pending targets dispatched again or their status rolled up. See [Stuck posts and the reaper](../reliability/stuck-posts-and-the-reaper.md).
3. Moves `scheduled` posts later than `publishing.grace_minutes` to `missed`, firing `PostMissed` for each.
4. While the publishing gate is open, queues `PublishSocialPost` for every `scheduled` post that is due. While it's closed, warns with the gate's reason and queues nothing.
5. Queues the `RecordWorkerHeartbeat` job.
6. Warns when the queue connection's `retry_after` is shorter than a send can take (`SocialMedia::status()->retryAfterIsTooShort()`): in its output on every run, and in your log at most once an hour.

All times are compared in UTC. It's safe to run on several servers at once: each due post is dispatched at most once per `publishing.stale_minutes` through an atomic cache `add`, and a rescheduled post gets a fresh chance. The send itself claims the post with a compare-and-set, so a duplicate dispatch does nothing.

```text
Dispatched 2 due, 0 missed; reaper requeued 0, failed 0, re-dispatched 0 and rolled up 0.
```

**Exit code:** always 0. A post that can't be dispatched is reported to your exception handler and tried again on the next run.

**Since:** 1.0.0

## `social-media:sync-metrics`

Copies follower counts and post engagement into the package's tables. Schedule it hourly.

While the publishing gate is open, it queues a `SyncAccountMetrics` and a `SyncTargetMetrics` job for every `connected` account. Both are delayed by the account's jitter, from 0 to `metrics.jitter_seconds`, which stays the same from run to run (the `crc32` of the account id modulo `jitter_seconds + 1`), so accounts don't all call their networks at the top of the hour. Post totals are synced for posts published within the last `metrics.window_days`. While the gate is closed, it warns with the gate's reason and queues nothing.

```text
Queued metrics syncs for 4 accounts.
```

See [Showing metrics](../usage/showing-metrics.md).

**Since:** 1.0.0

## `social-media:refresh-accounts`

Checks every connected account's credentials. Schedule it daily.

While the publishing gate is open, it queues a `RefreshAccountAuth` job for every `connected` account. Each job refreshes credentials that expire within five minutes, which keeps long-lived refresh tokens in use, verifies them with the network, stamps `last_verified_at` and stores the account's current profile. An account whose credentials are refused, can't be decrypted or now belong to a different account moves to `reconnect_required` and fires `AccountReconnectRequired`. While the gate is closed, it warns and queues nothing, so a staging copy never spends production's refresh tokens.

```text
Queued 4 account checks.
```

See [Managing accounts](../usage/managing-accounts.md).

**Since:** 1.0.0

## `social-media:prune-metrics`

Deletes metrics past their retention. Schedule it daily.

It deletes daily follower snapshots older than `metrics.account_retention_days` and post totals last synced more than `metrics.target_retention_days` ago, `metrics.prune_chunk_size` rows per statement. A retention of `null` keeps that table's rows forever. It never calls a network, so it runs while the publishing gate is closed too. Running it twice deletes nothing more.

```text
Deleted 120 follower snapshots. Deleted 36 post metrics.
```

**Since:** 1.0.0

## `social-media:teardown`

Removes the package's data before you uninstall it. Don't schedule it.

```bash
php artisan social-media:teardown
```

| Option | Description |
|---|---|
| `--force` | Run without asking for confirmation. |
| `--skip-revoke` | Drop the tables without revoking any credentials. Use it on a copy of a production database. |

It:

1. Reads the publishing gate once. When it's closed, nothing is revoked for the whole run.
2. Asks for confirmation, saying how many accounts it holds and whether their credentials will be revoked, unless `--force` is given.
3. Revokes each account's credentials where the network allows it: Mastodon tokens are revoked and Bluesky sessions are deleted. Tumblr has no revoke. Accounts sharing credentials are revoked once. A network that can't be reached is reported and the teardown goes on.
4. Drops the package's tables and deletes their rows from the `migrations` table, so a later `migrate` would recreate them.
5. Warns about access it couldn't revoke and lists published copies of the migrations, which you must delete before removing the package.

Run it with queue workers stopped and the application in maintenance mode, so a reconnect can't save credentials that are then dropped without being revoked. Bluesky app passwords stay valid after their session ends, until the user deletes them in Bluesky's settings.

**Exit code:** 1 when you decline the confirmation, otherwise 0. Failed revocations don't change the exit code.

See [Uninstalling](../usage/uninstalling.md).

**Since:** 1.0.0
