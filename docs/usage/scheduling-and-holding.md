---
title: Scheduling and Holding
menu_order: 80
meta_description: Schedule a post for later, move its date, or hold it until the content it shares goes live, then release it.
---

# Scheduling and Holding

A post can go out now, at a set time, or when something in your app happens, such as the article it shares being published. Every change goes through the publisher, which `SocialMedia::publisher()` returns.

## Post statuses

| Status | Meaning |
|---|---|
| `draft` | Being written. Not due. |
| `scheduled` | Due at `scheduled_at`. |
| `held` | Waiting for your app to release it. |
| `publishing` | Being sent to its targets. |
| `published`, `partial`, `failed` | Finished. See [Publishing posts](publishing-posts.md#what-happens-when-it-sends). |
| `missed` | Not sent within the grace window after it was due. |
| `canceled` | Canceled before it was sent. |

The publisher allows only these moves, and throws `IllegalTransitionException` for anything else:

| Method | From | To |
|---|---|---|
| `publishNow()` | `draft`, `scheduled`, `missed` | `scheduled`, due now, and queued |
| `schedule()` | `draft`, `scheduled`, `missed` | `scheduled` |
| `reschedule()` | `draft` | `draft`, with a new planned date |
| `reschedule()` | `scheduled`, `missed` | `scheduled` |
| `hold()` | `draft` | `held` |
| `release()` | `held` | `scheduled`, due now, and queued |
| `cancel()` | `draft`, `scheduled`, `held`, `missed` | `canceled` |

Every move except a draft's `reschedule()` needs the post to have at least one target. Each move is a compare-and-set on the post's status, so two requests racing to change the same post can't both win.

## Schedule a post

`schedule()` makes a post due at a time in the future:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use Carbon\CarbonImmutable;

SocialMedia::publisher()->schedule( $post, CarbonImmutable::parse( '2027-01-15 09:00', 'America/Chicago' ) );
```

The time can be in any time zone; the package stores it in UTC. A time that isn't in the future throws `InvalidArgumentException`. `PostScheduled` fires.

Nothing is queued until the post is due. The `social-media:publish-due` command, which your scheduler runs every minute, queues each due post once. See [Queue and scheduler](../installation/queue-and-scheduler.md).

## Move a post's date

`reschedule()` moves a post's date:

```php
SocialMedia::publisher()->reschedule( $post, now()->addDay() );
```

- On a `draft`, it sets the planned date, for example where a calendar shows it. Any date is allowed, past or future, and the post stays a draft.
- On a `scheduled` or `missed` post, it moves the due time, which must be in the future, and the post becomes `scheduled`.

To make a scheduled post go out straight away instead, call `publishNow()`.

## Hold a post until your content goes live

A held post has no due time. It waits until your app calls `release()`, which suits a social post that should go out when a scheduled article is published, whenever that turns out to be.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$post = SocialPost::create( [
	'source_type' => 'article',
	'source_id'   => (string) $article->id,
] );

$post->addTarget( $account, $text );

SocialMedia::publisher()->hold( $post );
```

Only a `draft` can be held. Then, when the article goes live:

```php
use ArtisanPackUI\SocialMedia\Enums\PostStatus;

$held = SocialPost::where( 'source_type', 'article' )
	->where( 'source_id', (string) $article->id )
	->where( 'status', PostStatus::Held )
	->get();

foreach ( $held as $post ) {
	SocialMedia::publisher()->release( $post );
}
```

`release()` makes the post due now and queues it, and `PostReleased` fires. A held post never becomes `missed` on its own, because it has no due time.

The hold is always used up, even while the [publishing gate](../installation/publishing-gate.md) is closed. The gate is checked when the post is sent, and a post that stays blocked past the grace window becomes `missed`.

> **Tip:** `source_type` and `source_id` are indexed together, so finding the posts that belong to a record is cheap.

## When a post is late

A scheduled post is sent as long as it's no more than `social-media.publishing.grace_minutes` (60 by default) past its due time. After that it becomes `missed` and `PostMissed` fires, rather than going out hours late. This can happen when queue workers or the scheduler were down, or the publishing gate was closed.

A `missed` post can be published now, rescheduled or canceled. See [Missed posts](../reliability/missed-posts.md).

## Cancel a scheduled post

`cancel()` stops a post that hasn't started sending:

```php
SocialMedia::publisher()->cancel( $post );
```

Its targets stay `pending`, and `PostCanceled` fires. To use the content again later, [copy the post](publishing-posts.md#copy-a-post) as a new draft.

## Show the schedule

`scheduled_at` is indexed, so a calendar or queue view can query it directly:

```php
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$upcoming = SocialPost::where( 'status', PostStatus::Scheduled )
	->where( 'scheduled_at', '>=', now( 'UTC' ) )
	->orderBy( 'scheduled_at' )
	->with( 'targets.account' )
	->get();
```

The package stores every date in UTC, so compare against UTC times, as above.

The metrics aggregator's `upcomingPosts()` returns the same list, ready for a dashboard. See [Showing metrics](showing-metrics.md).

Every publisher method is listed in the [publishing reference](../reference/publishing.md).
