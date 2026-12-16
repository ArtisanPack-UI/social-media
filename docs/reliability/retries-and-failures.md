---
title: Retries and Failures
menu_order: 10
meta_description: How each kind of network failure is retried or reported, the retry settings, and how to retry a failed target.
---

# Retries and Failures

Each target is sent by its own `PublishToTarget` job, so one account's failure never holds up another. The job sends the target's segments in order and stops at the first failure. What happens next depends on what the network said.

## Kinds of failure

Network clients report failures with four exceptions from `ArtisanPackUI\SocialMedia\Networks\Exceptions`. The job maps each one to a retry or a failure:

| The network… | Exception | Counts as an attempt | What happens |
|---|---|---|---|
| refused the request, but it may work later (a 5xx on a non-post call, a connection that never reached the server, a host whose DNS lookup failed) | `RejectedException` with `retryable` true | Yes | Back to `pending`, retried after the backoff delay. Fails as `rejected` once `max_attempts` is reached. |
| refused the request for good (validation error, post too long, forbidden) | `RejectedException` with `retryable` false | Yes | Fails as `rejected` with the network's message. |
| rate-limited the request | `RateLimitedException` | No | Back to `pending`, retried at the network's `retryAt`. Fails as `rate_limited` if that's more than `max_rate_limit_wait_minutes` away. |
| refused the credentials | `AuthenticationException` | Yes | The credentials are refreshed once and the segment re-sent. If that fails too, the target fails as `authentication` and the account moves to `reconnect_required`. |
| may or may not have posted (a timeout or 5xx on the post itself) | `AmbiguousException` | Yes | Retried only while the network's [idempotency guarantee](idempotency.md) covers the segment. Otherwise fails as `ambiguous` with "This may have posted. Check the account before retrying." |

Rate limits don't use up attempts, so a busy network can't exhaust a target. The wait cap stops a daily posting cap from leaving a target `pending` for most of a day without anyone being told.

A segment that was definitely refused goes back to `pending`, so it's always safe to send again. A segment whose send was ambiguous stays `publishing`, and every later attempt checks the idempotency guarantee first. If a re-send of such a segment is then refused or rate-limited, the target still fails as `ambiguous`, with the "may have posted" warning in front of the network's message, because the refusal says nothing about the earlier attempt.

## Checks before each segment

Before each segment is sent, the job checks:

- **The publishing gate.** A gate that closed mid-send fails the target as `rejected` with "Publishing is paused: …" and the gate's reason. See [Missed posts](missed-posts.md#while-the-publishing-gate-is-closed).
- **The account.** A disconnected account fails the target as `rejected`. An account in `reconnect_required`, or one whose stored credentials can't be decrypted, fails it as `authentication`.
- **The credentials.** Credentials that expire within five minutes are refreshed first. A closed gate stops that refresh, and a refresh the network refuses moves every account sharing the grant to `reconnect_required`. See [Managing accounts](../usage/managing-accounts.md).

These failures aren't skipped, so the author can retry the target once the account or gate is fixed.

## Skipped targets

Before a target is claimed, it's validated against its network, and it's `skipped` (not sent at all) when:

- its text or images break the network's limits (it's never truncated)
- it has more than one segment and the network doesn't support threads
- its account is disconnected
- its images can't be resolved or brought under the network's limits
- its account's network isn't registered

The target's `error` holds the reason, `error_kind` is `rejected`, and `TargetSkipped` fires. Fix the content or account, then retry the target.

One exception: when a segment is still `publishing` from an earlier ambiguous send, the earlier send may have landed. The skip is then reported with `error_kind` `ambiguous`, and the error starts with "This may have posted. Check the account before retrying." ahead of the reason, so the author checks the account before retrying.

## Settings

The retry settings live under `social-media.publishing` in `config/social-media.php`:

| Key | Default | Meaning |
|---|---|---|
| `max_attempts` | `3` | Send attempts per target, per round of retries. At least 1. |
| `backoff_seconds` | `[ 60, 300 ]` | The delays before attempts 2, 3 and so on. When there are more attempts than delays, the last delay repeats. |
| `max_rate_limit_wait_minutes` | `360` | The longest a target waits out a rate limit before it fails. |

```php
// config/social-media.php
'publishing' => [
	'grace_minutes'               => 60,
	'stale_minutes'               => 15,
	'max_attempts'                => 5,
	'backoff_seconds'             => [ 60, 300, 900, 1800 ],
	'max_rate_limit_wait_minutes' => 360,
],
```

Keep a normal run of retries well inside Mastodon's one-hour idempotency window. The defaults (three attempts, six minutes of backoff) leave plenty of room. Longer backoff is still safe, because an ambiguous segment outside the window fails instead of being re-sent, but more ambiguous sends end as "This may have posted" instead of being retried.

## Queues that can't delay

Retries are delayed jobs. The `sync` queue driver runs a delayed job straight away, inside the job that failed, so a backoff or rate-limit wait would never happen. On a `sync` connection, a failure that would otherwise be retried fails the target instead.

Run the package on a real queue (`database`, `redis`, …) in production. Set it with `SOCIAL_QUEUE_CONNECTION` and `SOCIAL_QUEUE`; see [Queue and scheduler](../installation/queue-and-scheduler.md).

## Showing failures

A failed or skipped target carries what the author needs:

| Column | Holds |
|---|---|
| `status` | `failed` or `skipped` (`TargetStatus`) |
| `error` | The message, ready to display |
| `error_kind` | `rejected`, `ambiguous`, `rate_limited` or `authentication` (`TargetErrorKind`) |
| `attempts` | Attempts made in this round |

Only the segment being sent when the target failed becomes `failed`. Earlier segments stay `published` and later ones `pending`, so a thread can show "2 of 5 sent." The `TargetFailed` event carries the same counts:

```php
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Events\TargetFailed;
use Illuminate\Support\Facades\Event;

Event::listen( function ( TargetFailed $event ): void {
	$target = $event->target;

	if ( TargetErrorKind::Ambiguous === $event->errorKind ) {
		// Ask the author to check the account before retrying.
	}

	logger()->warning( 'Social post failed', [
		'target'  => $target->id,
		'message' => $target->error,
		'sent'    => $event->segmentsPublished . ' of ' . $event->segmentsTotal,
	] );
} );
```

See [Events](../reference/events.md) for every event.

## Retrying a failed target

`retryTarget()` puts a `failed` or `skipped` target of a `partial` or `failed` post back in the queue. Retrying several targets of the same post works too: after the first retry the post is `publishing`, and later retries leave it there.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;

$target = SocialPostTarget::query()->findOrFail( $targetId );

SocialMedia::publisher()->retryTarget( $target );
```

In one transaction it:

- moves the target to `pending`, resets `attempts` to 0 and clears `error` and `error_kind`
- moves its `failed` and `publishing` segments to `pending`, keeping the `published` ones, so a thread resumes where it stopped and replies to the last segment that went out
- moves the post back to `publishing`, or leaves it there when another target is already being retried
- queues `PublishToTarget`

Resetting a `publishing` segment overrides the idempotency check on purpose: the author was told "This may have posted" and chose to retry. Within the network's idempotency window, the network still deduplicates. Each segment keeps its idempotency key, so editing its text before a retry doesn't make it a new post on networks that deduplicate. If the earlier attempt did post, the network returns that original post, not the edited one.

A `skipped` target is validated again when it's claimed, and is skipped again unless its content or account was fixed first.

`retryTarget()` throws `IllegalTransitionException` when the target isn't `failed` or `skipped`, or its post isn't `partial`, `failed` or `publishing`.
