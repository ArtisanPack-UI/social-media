---
title: Reliability
menu_order: 40
meta_description: How the package avoids double posts, retries failures, recovers stuck sends and handles posts that missed their time.
---

# Reliability

Social networks time out, rate-limit and go down, and queue workers die mid-send. The package is built so that none of this produces a double post or a post that waits silently forever:

- **No double posts.** A send whose outcome is unknown is retried only while the network itself deduplicates it. Otherwise the target fails with "This may have posted. Check the account before retrying." and a person decides.
- **Nothing runs twice by accident.** Every status change is a compare-and-set on the database row, so duplicate jobs, concurrent scheduler runs and a reaper racing a slow worker all resolve to one winner.
- **Failures are retried, then reported.** Retryable failures back off and try again up to `max_attempts`. Rate limits are waited out without using up attempts. What can't be retried fails with a message ready to show the author.
- **Stuck sends are recovered.** The reaper, run by `social-media:publish-due` every minute, picks up sends a dead worker left behind.
- **Late posts aren't sent late.** A post that couldn't go out within its grace window becomes `missed` and waits for the author instead of going out hours late.

## Statuses

A post has one or more targets (one per account), and each target has one or more segments (one network post each; more than one makes a thread). Each level has its own status.

| Level | Status | Meaning |
|---|---|---|
| Post | `draft` | Being written. Not due. |
| Post | `held` | Waiting for the host to call `release()`, typically when its content goes live. Never becomes `missed` on its own. |
| Post | `scheduled` | Due at `scheduled_at`. |
| Post | `publishing` | Claimed; its targets are being sent. |
| Post | `published` | Every target published. |
| Post | `partial` | Finished, and something was published, but not everything. |
| Post | `failed` | Finished, and no segment of any target was published. |
| Post | `missed` | Not sent within `grace_minutes` of its time. |
| Post | `canceled` | Canceled before sending. |
| Target | `pending` | Not sent yet, or waiting for a retry. |
| Target | `publishing` | A worker is sending its segments. |
| Target | `published` | All its segments are published. |
| Target | `failed` | Gave up. `error` and `error_kind` say why. |
| Target | `skipped` | Failed send-time validation, such as too long for the network or a disconnected account. |
| Segment | `pending` | Never sent, or every attempt was definitely refused. Safe to send. |
| Segment | `publishing` | A send is in flight or ended ambiguously. The post may exist. |
| Segment | `published` | The post exists. `external_post_id` and `external_url` are set. |
| Segment | `failed` | The send that failed the target. Later segments stay `pending`. |

The main post transitions:

| From | Action | To |
|---|---|---|
| `draft` | `schedule()`, `publishNow()` | `scheduled` |
| `draft` | `hold()` | `held` |
| `held` | `release()` | `scheduled` (due now) |
| `scheduled` | claimed by `PublishSocialPost` | `publishing` |
| `scheduled` | not sent within the grace window | `missed` |
| `missed` | `publishNow()`, `schedule()`, `reschedule()` | `scheduled` |
| `publishing` | every target finished | `published`, `partial` or `failed` |
| `partial`, `failed` | `retryTarget()` | `publishing` |
| `draft`, `scheduled`, `held`, `missed` | `cancel()` | `canceled` |

Any other move throws `IllegalTransitionException`. A `publishing` post can't be canceled, because a send in flight can't be recalled. See [Publishing](reference/publishing.md#socialpublisher) for every method.

## In this section

- [Retries and failures](reliability/retries-and-failures.md): how each kind of network failure is handled, and how to retry a failed target.
- [Idempotency](reliability/idempotency.md): what each network guarantees about repeated sends, and where "This may have posted" comes from.
- [Stuck posts and the reaper](reliability/stuck-posts-and-the-reaper.md): what `social-media:publish-due` does each minute, and how to check the scheduler and workers are running.
- [Missed posts](reliability/missed-posts.md): the grace window, the publishing gate, and what to do with a post that missed its time.
