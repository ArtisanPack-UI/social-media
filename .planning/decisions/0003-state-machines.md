# 0003: Post, target and segment state machines

**Status:** Proposed · **Issue:** #3 · **Date:** 2026-12-13
**Source plan:** `plans/plugins/07-social-media-manager.md` in the Keystone repo, §5.2, §10.1
**Builds on:** [0001: Public contracts](0001-public-contracts.md), [0002: Data model](0002-data-model.md)

This record is the authority on the three status fields. The publisher (#9), the jobs (#10), the `publish-due` command and reaper (#11), and every host UI follow these tables. When code and this record disagree, the code is wrong.

## Ground rules

- **One writer.** Only `SocialPublisher` and the jobs, through the publisher's methods, change a status. Models expose no status setters.
- **Compare-and-set.** Every transition is a conditional update: `UPDATE … SET status = :to WHERE id = :id AND status = :from`. If no row changes, someone else won the race, and the caller re-reads instead of overwriting. Concurrent `publish-due` runs, duplicate dispatches and a reaper racing a slow worker all resolve this way. Nothing relies on locks for correctness.
- **Illegal transitions throw** `IllegalTransitionException`, carrying the model, the current status and the attempted action. They never silently do nothing (#9).
- **Times are UTC** (0002), and "now" means `now( 'UTC' )`.
- **Events fire after the transaction commits** (`ShouldDispatchAfterCommit`). A listener never sees a state that was rolled back.

Settings referred to below, all under `social-media.publishing`:

| Key | Default | Meaning |
|---|---|---|
| `grace_minutes` | 60 | How late a due post may still be sent |
| `stale_minutes` | 15 | How long a send may stay in flight before the reaper treats it as abandoned |
| `max_attempts` | 3 | Send attempts per target, per round of retries |
| `backoff_seconds` | `[ 60, 300 ]` | Delay before attempts 2 and 3 |
| `max_rate_limit_wait_minutes` | 360 | The longest a target will wait out a rate limit before it fails |

## Post

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> scheduled: schedule / publishNow
    draft --> held: hold
    held --> scheduled: release
    scheduled --> scheduled: reschedule
    scheduled --> publishing: claim (due, gate open, within grace)
    scheduled --> missed: due + grace passed
    missed --> scheduled: publishNow / reschedule
    publishing --> published: roll-up
    publishing --> partial: roll-up
    publishing --> failed: roll-up
    partial --> publishing: retryTarget
    failed --> publishing: retryTarget
    draft --> canceled: cancel
    scheduled --> canceled: cancel
    held --> canceled: cancel
    missed --> canceled: cancel
```

| From | Action | To | Conditions and effects |
|---|---|---|---|
| `draft` | `schedule( $at )` | `scheduled` | `$at` is in the future and the post has at least one target. Sets `scheduled_at`. |
| `draft` | `publishNow()` | `scheduled` | At least one target. Sets `scheduled_at` to now and dispatches `PublishSocialPost` straight away. |
| `draft` | `hold()` | `held` | At least one target. `scheduled_at` stays `null`. |
| `draft` | `reschedule( $at )` | `draft` | Moves a planned date on the calendar. Doesn't make the post due. |
| `held` | `release()` | `scheduled` | Sets `scheduled_at` to now and dispatches `PublishSocialPost`. See [Held and release](#held-and-release). |
| `scheduled` | `schedule( $at )` / `reschedule( $at )` | `scheduled` | `$at` is in the future. |
| `scheduled` | `publishNow()` | `scheduled` | Sets `scheduled_at` to now and dispatches. |
| `scheduled` | claim | `publishing` | Done by `PublishSocialPost`. See [Claiming a due post](#claiming-a-due-post). |
| `scheduled` | late check | `missed` | `scheduled_at + grace_minutes` is earlier than now when `publish-due` or a claim looks at the post. |
| `missed` | `publishNow()` | `scheduled` | As from `draft`. |
| `missed` | `schedule( $at )` / `reschedule( $at )` | `scheduled` | `$at` is in the future. |
| `publishing` | roll-up | `published`, `partial` or `failed` | Once every target is terminal. See [Roll-up](#roll-up). |
| `partial`, `failed` | `retryTarget( $target )` | `publishing` | See [Retrying a target](#retrying-a-target). |
| `draft`, `scheduled`, `held`, `missed` | `cancel()` | `canceled` | Targets stay `pending`. The post's status is what counts. |
| any | `duplicate()` | (new post) `draft` | See [Duplicating](#duplicating). |

Every other combination throws. In particular:

- A post that is `publishing` can't be canceled, because a send in flight can't be recalled.
- `published` and `canceled` are terminal.
- `publishNow()` on a `held` post throws. A held post waits for its content, and the host calls `release()` when the content goes live.

**Editing.** Body, media, link and target changes are allowed in `draft`, `scheduled`, `held` and `missed`. In `partial` and `failed`, only the unpublished segments of `failed` or `skipped` targets can be edited, ready for a retry. Editing a segment keeps its `idempotency_key` (0002). If an earlier attempt did post, the network returns that original post (Mastodon, or the Bluesky `getRecord` check), not the edited one. That's the price of never double-posting.

### Claiming a due post

`publish-due` dispatches `PublishSocialPost` for every `scheduled` post whose `scheduled_at` has passed. `publishNow()` and `release()` dispatch it directly. Whichever way it was dispatched, the job does the following, in order:

1. **Lateness.** If `scheduled_at + grace_minutes` is earlier than now, compare-and-set `scheduled` → `missed`, fire `PostMissed`, and stop. This applies to publish-now posts as well: when the queue worker has been down for two hours, a post that was urgent then is still news to nobody now.
2. **Gate.** If `PublishingGate::check()` is closed, stop and leave the post `scheduled`. A later `publish-due` run tries again. If the gate stays closed past the grace window, step 1 makes the post `missed`.
3. **Claim.** Compare-and-set `scheduled` → `publishing`. If the claim fails, another dispatch has already claimed the post, and the job stops.
4. **Fan out** one `PublishToTarget` per `pending` target.

Duplicate dispatches are harmless: only one of them wins the claim in step 3.

### Held and release

`held` is the general form of "post when the content goes live." A held post has no due time, so it **never ages into `missed` directly.**

`release()` always consumes the hold, **even while the publishing gate is closed.** It moves the post to `scheduled` with `scheduled_at` set to now. The gate is then enforced when the post is claimed: a closed gate leaves the post `scheduled`, and after the grace window it becomes `missed`, the author is told, and the post can be published now or rescheduled.

This replaces the provisional "release while the gate is closed leaves the post held" criterion that #1 added to this issue. If `release()` left the post held, the host's one-off "content was published" signal would be lost. Once the gate reopened, the post would wait forever for a release that had already happened. Consuming the hold also keeps the plan's rule that un-publishing and re-publishing content doesn't share it again: the second publish finds no `held` post.

`release()` on a post that isn't `held` throws. A host listener looks for the record's `held` post first and does nothing when there isn't one.

## Target

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> publishing: claim
    pending --> skipped: send-time validation fails
    publishing --> pending: retryable failure (attempts left)
    publishing --> published: last segment published
    publishing --> failed: terminal failure
    failed --> pending: retryTarget
    skipped --> pending: retryTarget
```

| From | Trigger | To | Effects |
|---|---|---|---|
| `pending` | `PublishToTarget` claims | `publishing` | Sets `publishing_started_at`. Increments `attempts`, unless the previous attempt was rate-limited (see [Failure handling](#failure-handling)). |
| `pending` | Send-time validation fails | `skipped` | Validation runs before the claim: capabilities (#4), account `disconnected`, or media missing from the resolver. Sets `error`, with `error_kind` `rejected`. When a segment is still `publishing` from an ambiguous attempt, the skip reports `ambiguous` and the error starts with "This may have posted." Fires `TargetSkipped`. |
| `publishing` | All segments `published` | `published` | Sets `published_at` and clears `publishing_started_at`. Fires `TargetPublished`. |
| `publishing` | Retryable failure | `pending` | Clears `publishing_started_at`. The job is released with a delay (see [Failure handling](#failure-handling)). |
| `publishing` | Terminal failure | `failed` | Clears `publishing_started_at`. Sets `error` and `error_kind`. Fires `TargetFailed`. |
| `failed`, `skipped` | `retryTarget()` | `pending` | See [Retrying a target](#retrying-a-target). |

Before each segment is sent, the job checks the account status and the gate:

- **Account `reconnect_required`:** the target becomes `failed` with `error_kind` `authentication`. It isn't skipped, so it can be retried after the account is reconnected.
- **Gate closed in mid-publish:** the target becomes `failed` with `error_kind` `rejected` and the gate's reason ("Publishing is paused: …"). The user can retry it. Leaving it `pending` would strand it, because nothing re-dispatches targets of a post that's already `publishing` once the gate reopens.

## Segment

A segment is one network post. Its status records **what the package knows** about whether that post exists:

| Status | Meaning |
|---|---|
| `pending` | Never sent, or every attempt so far was definitely rejected. It's safe to send. |
| `publishing` | A send is in flight, or the last send **ended ambiguously**. The post may exist. |
| `published` | The post exists. `external_post_id`, `external_url`, `external_meta` and `published_at` are set. |
| `failed` | The package has given up on this segment. |

| From | Trigger | To | Effects |
|---|---|---|---|
| `pending` | Send starts | `publishing` | Sets `first_attempted_at` if it's `null`. The value never changes after that. |
| `publishing` | Network returns the post | `published` | Fires `SegmentPublished`. |
| `publishing` | `RejectedException` (including rate limits) | `pending` | The send definitely didn't happen. |
| `publishing` | `AmbiguousException`, or the worker dies | stays `publishing` | Outcome unknown. |
| `publishing` or `pending` | Target fails terminally | `failed` | Only the segment being sent. Later segments stay `pending`, so the UI can say "2 of 5 sent." |
| `failed` or `publishing` | `retryTarget()` | `pending` | The user has accepted the risk (see [Retrying a target](#retrying-a-target)). |

### The re-send rule

Before sending a segment that is still in `publishing` from an earlier attempt (outcome unknown), the job checks:

```php
$client->idempotency()->covers( $segment->first_attempted_at, now( 'UTC' )->addSeconds( $sendTimeoutSeconds ) )
```

Coverage is checked against the end of the send window, not the moment of the check: the request reaches the network after the segment's media uploads, and a `PublishToTarget` run can't outlive its timeout. The reaper applies the same margin.

- **Covered:** send again. The network deduplicates (Mastodon's `Idempotency-Key`, the Bluesky rkey and `getRecord` check).
- **Not covered:** the target becomes `failed` with `error_kind` `ambiguous` and the message "This may have posted. Check the account before retrying." Tumblr always lands here.

A segment in `pending` is always safe to send, however old its key is. That's why rate-limit waits don't matter here: a rate-limited attempt returns the segment to `pending`.

That holds only for a segment that was `pending` when the send started. When a **re-send** of a segment already in `publishing` is rejected or rate-limited, the segment **stays `publishing`**. The refusal proves only that the re-send didn't happen. It says nothing about the earlier ambiguous attempt, so the next attempt applies the re-send rule again. Otherwise an ambiguous send, then a rate-limited re-send with a long wait, would make the segment look safe after the idempotency window had closed. The "returns to `pending`" entries in the segment and failure-handling tables apply to fresh sends only.

This rule makes Mastodon's roughly one-hour idempotency window safe **by construction.** No combination of backoff, reaper delay and rate-limit wait can double-post, because a re-send outside the window is refused, not attempted. The defaults keep a normal run well inside the window: three attempts, 6 minutes of backoff and a 15-minute reaper. The window only comes into play after an ambiguous failure followed by a long outage.

Segments publish in `position` order. A retry resumes at the first segment that isn't `published`, and replies to the last published one (#10).

## Failure handling

How `PublishToTarget` maps the 0001 exceptions onto target transitions:

| Exception | Target | Segment | Attempt counted | Next step |
|---|---|---|---|---|
| `RejectedException`, `retryable` | `pending`, or `failed` once `attempts` reaches `max_attempts` | `pending` | yes | Released after `backoff_seconds` |
| `RejectedException`, not retryable | `failed` (`rejected`) | `failed` | yes | |
| `RateLimitedException` | `pending`, or `failed` (`rate_limited`) if `retryAt` is more than `max_rate_limit_wait_minutes` away | `pending` | **no** | Released until `retryAt` |
| `AuthenticationException` | One inline auth refresh and re-send. If it fails again: `failed` (`authentication`), and the account becomes `reconnect_required` (#18) | `pending` | yes | |
| `AmbiguousException` | `pending` if covered and attempts remain, otherwise `failed` (`ambiguous`) | stays `publishing` | yes | Released after `backoff_seconds`. The [re-send rule](#the-re-send-rule) applies. |

Rate limits don't count as attempts, so a network that's merely busy can't exhaust a target. The wait cap stops a daily posting cap from leaving a target `pending` for most of a day without anyone being told.

## Roll-up

**Segment results to target:** covered by the target table above. A target is `published` only when all its segments are.

**Target results to post:** this is evaluated whenever a target reaches `published`, `failed` or `skipped`, and only once no target is `pending` or `publishing`:

| Condition | Post |
|---|---|
| Every target `published` | `published`. Fires `PostPublished`. |
| No segment of any target `published` | `failed`. Fires `PostFailed`. |
| Anything else | `partial`. Fires `PostPartiallyPublished`. |

The segment-level test is what makes a half-sent thread a `partial` post, even when it's the post's only target: two of five segments went out, so something was published.

Roll-up is a compare-and-set from `publishing`, so two targets finishing at the same moment produce one post transition.

## Reaper

`publish-due` runs the reaper every minute, before it dispatches due posts.

1. **Stuck targets:** targets in `publishing` whose `publishing_started_at` is more than `stale_minutes` ago. The worker sending them is presumed dead, and the segment in flight is still `publishing`, so the outcome is unknown. Apply the [re-send rule](#the-re-send-rule):
   - covered and attempts remain: target → `pending`, and dispatch `PublishToTarget`
   - otherwise: target → `failed` (`ambiguous`)

   A live worker renews its claim before each segment, moving `publishing_started_at` with a compare-and-set on the value it holds, so a long thread never looks stale. A worker whose target the reaper took back fails that check and stops before sending more. `PublishToTarget` times out a minute under `stale_minutes` (which is at least 2), so one run can't outlive its claim either. The timeout bounds the whole run, so a run that has sent a segment and nears it requeues the target, without counting an attempt, for a fresh job to continue the thread. A target the reaper returned to `pending` still completes when the abandoned send lands, and a claimed retry that finds every segment `published` completes the target. A target claim also requires `retry_at` to be due, so no duplicate job can jump a backoff or a rate-limit wait.

   A target with no segment in `publishing` died between segments, so nothing is in doubt: it goes back to `pending` while attempts remain, and is otherwise `failed` (`rejected`). Both moves compare-and-set on `publishing_started_at` too, so a target that a new worker claimed in the meantime is left alone.

   This replaces "Tumblr targets always go to `failed`" in the plan with the general rule, which gives the same result for Tumblr.
2. **Stuck posts:** posts in `publishing` whose `updated_at` is more than `stale_minutes` ago, and which have no target in `publishing`.
   - If some targets are still `pending`, the fan-out died: dispatch `PublishToTarget` for them. Target claims are compare-and-set, so a duplicate does nothing. A target waiting out a backoff or a rate limit isn't stuck: it's left alone until its `retry_at` is more than `stale_minutes` ago, which means its delayed job was lost.
   - Each run that acts on a stuck post first moves its `updated_at` with a compare-and-set, so concurrent runs act on it once, and the next run waits another `stale_minutes`.
   - If every target is terminal, the roll-up died: run it.

## Retrying a target

`retryTarget( $target )` is allowed when the target is `failed` or `skipped` and the post is `partial` or `failed`, or already `publishing` because another of its targets is being retried. In one transaction:

- target → `pending`, with `attempts` set to 0 and `error` and `error_kind` cleared
- its segments in `failed` or `publishing` → `pending`. `published` segments are kept, so a thread resumes where it stopped.
- post → `publishing` (a post already `publishing` stays there; the roll-up waits until no target is `pending` or `publishing`)
- dispatch `PublishToTarget`

Resetting a `publishing` segment to `pending` deliberately overrides the re-send rule. A user retrying an ambiguous failure has been told "this may have posted, check first," and the retry is their decision. Within a network's idempotency window, the network still deduplicates.

A `skipped` target is validated again when it's claimed. It's skipped again unless its content or account was fixed first.

## Duplicating

`duplicate( $post )` works on a post in any state. It creates a new `draft` with:

- the same `source_type` and `source_id`. A held lookup only matches `held` posts, so a duplicate never captures a later release.
- a `null` `scheduled_at`
- the same targets, all `pending` with no attempts, including targets on accounts that are no longer `connected`. The composer flags those.
- the same segments, each with a **new** `idempotency_key`, so the copy is a new post as far as the networks are concerned

Duplicating fires `PostCreated`, the same as any new post.

## Events

| Event | Fired on |
|---|---|
| `PostCreated` | Any new post, including duplicates |
| `PostScheduled` | → `scheduled` from `draft` or `missed` through `schedule()` or `publishNow()`, and every reschedule of a `scheduled` post |
| `PostHeld` | `draft` → `held` |
| `PostReleased` | `held` → `scheduled` (instead of `PostScheduled`) |
| `PostMissed` | `scheduled` → `missed` |
| `PostCanceled` | → `canceled` |
| `PostPublished` | `publishing` → `published` |
| `PostPartiallyPublished` | `publishing` → `partial` |
| `PostFailed` | `publishing` → `failed` |
| `TargetPublished` | Target → `published` |
| `TargetFailed` | Target → `failed`. The payload includes `error_kind` and the "n of m segments sent" count. |
| `TargetSkipped` | Target → `skipped` |
| `SegmentPublished` | Segment → `published`, which lets a host show thread progress |

These are deliberately left without events: claims, transitions back to `pending` and reaper resets. They're mechanics, not outcomes, and a host shouldn't react to them. Account events (`AccountConnected`, `AccountReconnectRequired`) belong to #18.

## Changes to other records and issues

- **#1's provisional criterion on this issue:** `release()` while the gate is closed does **not** leave the post held. See [Held and release](#held-and-release).
- **#9:** add `reschedule()` and the `PostCreated`, `PostHeld`, `PostReleased`, `PostPartiallyPublished`, `PostFailed` and `SegmentPublished` events, and use `IllegalTransitionException`.
- **#10:** the [failure handling](#failure-handling) table, the rule that rate limits don't count as attempts with its wait cap, the [re-send rule](#the-re-send-rule) keyed on the segment's status, and failing on a closed gate instead of stranding the target.
- **#11:** the reaper uses the re-send rule instead of a network list, and also reconciles stuck posts. The late check runs inside `PublishSocialPost` too, not only in `publish-due`.
