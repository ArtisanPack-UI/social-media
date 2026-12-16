---
title: Events
menu_order: 40
meta_description: Every Laravel event the social media package fires, when it fires and what it carries.
---

# Events

The package fires ordinary Laravel events. Listen to them with `Event::listen()` or a listener class, the same as your own events. It fires no hooks (`applyFilters()`/`doAction()`), Livewire events or browser events.

Every event implements `ShouldDispatchAfterCommit`. When it's fired inside a database transaction, Laravel holds it until the transaction commits and drops it if the transaction rolls back, so a listener never sees a state that didn't stick. Outside a transaction it's dispatched at once. Every event also uses `SerializesModels`, so a queued listener receives fresh copies of the models.

All event classes live in the `ArtisanPackUI\SocialMedia\Events` namespace.

```php
// app/Providers/AppServiceProvider.php
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use Illuminate\Support\Facades\Event;

public function boot(): void
{
	Event::listen( function ( TargetFailed $event ): void {
		if ( TargetErrorKind::Ambiguous === $event->errorKind ) {
			// Ask an editor to check the network before retrying.
		}
	} );
}
```

## Post events

Post events extend the abstract `PostEvent` base class. Listen to `PostEvent` itself to hear every post status change.

### `PostEvent`

`ArtisanPackUI\SocialMedia\Events\PostEvent`, abstract.

| Property | Type | Description |
|---|---|---|
| `$post` | `SocialPost` | The post, in its new status. |

**Since:** 1.0.0

| Event | Fires when |
|---|---|
| `PostCreated` | A `SocialPost` is created, including a copy made with `SocialPublisher::duplicate()`. Fired from the model's `created` hook. |
| `PostScheduled` | A post becomes `scheduled` through `schedule()` or `publishNow()`, and on every `reschedule()` of a post that's `scheduled`. |
| `PostHeld` | A draft is held with `hold()` until its content goes live. |
| `PostReleased` | A held post is released with `release()` and becomes `scheduled`. It fires instead of `PostScheduled`. |
| `PostCanceled` | A post is canceled with `cancel()`. |
| `PostMissed` | A scheduled post wasn't sent within `publishing.grace_minutes` of its time and becomes `missed`. See [Missed posts](../reliability/missed-posts.md). |
| `PostPublished` | Every target of a post published. |
| `PostPartiallyPublished` | A post finished with some segments published and at least one target failed or skipped, such as a thread that stopped halfway. |
| `PostFailed` | A post finished with no segment published on any target. |

`PostPublished`, `PostPartiallyPublished` and `PostFailed` fire once per post, when its last target finishes and the post rolls up to its outcome. Each subclass adds nothing to `PostEvent`.

**Since:** 1.0.0

## Target events

Target events extend the abstract `TargetEvent` base class and describe one account's share of a post.

### `TargetEvent`

`ArtisanPackUI\SocialMedia\Events\TargetEvent`, abstract.

| Property | Type | Description |
|---|---|---|
| `$target` | `SocialPostTarget` | The target, in its new status. |

**Since:** 1.0.0

### `TargetPublished`

Fires when every segment of a target has published. It comes after the last segment's `SegmentPublished` and before the post's own outcome event. It adds nothing to `TargetEvent`.

**Since:** 1.0.0

### `TargetSkipped`

Fires when a target fails send-time validation and is never sent, such as text over the network's limit or images that can't be used. The target's `error` column says why. Its `error_kind` is `rejected`, or `ambiguous` when a segment's earlier send may have landed, in which case `error` starts with the "may have posted" warning. It adds nothing to `TargetEvent`.

**Since:** 1.0.0

### `TargetFailed`

Fires when a target gives up: a rejection, an ambiguous send that can't be safely retried, a rate limit that would hold it too long, or credentials the network refuses. The target's `error` column holds the message to show.

| Property | Type | Description |
|---|---|---|
| `$target` | `SocialPostTarget` | The failed target. |
| `$errorKind` | `TargetErrorKind` | Why it failed: `Rejected`, `Ambiguous` (it may have posted), `RateLimited` or `Authentication`. |
| `$segmentsPublished` | `int` | How many of its segments published before it failed. |
| `$segmentsTotal` | `int` | How many segments it has. |

Use the counts for a message such as "2 of 5 posts sent". [Retries and failures](../reliability/retries-and-failures.md) explains each kind.

**Since:** 1.0.0

## `SegmentPublished`

`ArtisanPackUI\SocialMedia\Events\SegmentPublished`

Fires when a segment exists on its network, once per post in a thread, so you can show a thread's progress as it goes out.

| Property | Type | Description |
|---|---|---|
| `$segment` | `SocialPostSegment` | The published segment, with its `external_post_id`, `external_url` and `published_at` set. |

**Since:** 1.0.0

## Account events

### `AccountConnected`

`ArtisanPackUI\SocialMedia\Events\AccountConnected`

Fires when `SocialAccount::connect()` saves an account, whether it's new or connected again.

| Property | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The connected account. |
| `$reconnected` | `bool` | Whether the account already existed. |

**Since:** 1.0.0

### `AccountDisconnected`

`ArtisanPackUI\SocialMedia\Events\AccountDisconnected`

Fires when `SocialAccount::disconnect()` disconnects an account. See [Managing accounts](../usage/managing-accounts.md#disconnecting-an-account).

| Property | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account, now `disconnected` with its stored credentials cleared. |
| `$revocation` | `RevocationReport\|null` | What happened to its access on the network, or null when revoking wasn't asked for. |

**Since:** 1.0.0

### `AccountReconnectRequired`

`ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired`

Fires when a connected account moves to `reconnect_required`, because its credentials were refused, can't be refreshed or decrypted, or now belong to a different account. It fires once per move: an account that's already `reconnect_required` doesn't fire it again. Use it to ask the user to connect the account again. See [Managing accounts](../usage/managing-accounts.md).

| Property | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account, now `reconnect_required`. |
| `$message` | `string` | Why it needs reconnecting, ready to display. |

**Since:** 1.0.0

## `MetricsSynced`

`ArtisanPackUI\SocialMedia\Events\MetricsSynced`

Fires after an account's metrics are stored. Each hourly sync fires it twice per account: once for the follower snapshot (scope `ACCOUNT`) and once for the totals of its recent posts (scope `TARGETS`). A sync that fails doesn't fire it. Use it to clear cached dashboards. See [Showing metrics](../usage/showing-metrics.md).

| Constant | Value | Description |
|---|---|---|
| `MetricsSynced::ACCOUNT` | `'account'` | The scope of a follower snapshot sync. |
| `MetricsSynced::TARGETS` | `'targets'` | The scope of a post totals sync. |

| Property | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account. |
| `$scope` | `string` | What was synced: `ACCOUNT` or `TARGETS`. |
| `$synced` | `int` | Rows written: 1 for a snapshot, the number of targets otherwise. |

**Since:** 1.0.0
