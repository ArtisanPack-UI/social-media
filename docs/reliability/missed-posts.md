---
title: Missed Posts
menu_order: 40
meta_description: The grace window, how a closed publishing gate makes posts missed, and how to let authors publish, reschedule or cancel a missed post.
---

# Missed Posts

A post that can't go out within `grace_minutes` of its time (60 by default) becomes `missed` instead of being sent late. A post about something happening now is rarely worth sending hours later, so the package leaves the decision to the author.

## When a post is missed

A `scheduled` post becomes `missed` when `scheduled_at` plus `grace_minutes` is in the past and either:

- `social-media:publish-due` looks at it, which it does every minute, or
- its `PublishSocialPost` job runs, however it was dispatched.

So it happens whenever a post couldn't be sent in time:

- the scheduler or every queue worker was down
- the queue was too backed up to reach the job
- the [publishing gate](#while-the-publishing-gate-is-closed) was closed for the whole window

The grace window applies to `publishNow()` and `release()` too. Both make the post due now and queue it, and if the job doesn't run within the window, the post is `missed`.

A `held` post has no due time, so it never becomes `missed` while it's waiting. Once `release()` makes it due, the grace window applies as for any other post.

Posts that are already `publishing` are never made `missed`. Their targets carry on, retry or fail as described in [Retries and failures](retries-and-failures.md).

## While the publishing gate is closed

The publishing gate lets the host pause all publishing, for example on a staging copy of the site that shares production's database. See [Publishing gate](../installation/publishing-gate.md).

While the gate is closed:

- due posts stay `scheduled`, and `publish-due` dispatches nothing. If the gate reopens within the grace window, they go out on the next run.
- posts still closed out at the end of their grace window become `missed`
- `release()` still consumes the hold and makes the post due now, so the host's one-off "content is live" signal isn't lost. The post then waits for the gate like any other due post.
- a target that is mid-send when the gate closes fails as `rejected` with "Publishing is paused: …" and the gate's reason. It can be retried once the gate opens.

## Changing the grace window

```php
// config/social-media.php
'publishing' => [
	'grace_minutes' => 180,
	// …
],
```

Set it to how late a post can still be useful. A larger window rides out longer outages, but also means a post can appear hours after it was meant to.

## Handling a missed post

`PostMissed` fires when a post becomes `missed`. Tell the author, and offer three actions:

| Action | Call | Result |
|---|---|---|
| Publish it now | `SocialMedia::publisher()->publishNow( $post )` | `scheduled`, due now, and queued |
| Pick a new time | `SocialMedia::publisher()->schedule( $post, $at )` or `reschedule( $post, $at )` | `scheduled` at `$at`, which must be in the future |
| Drop it | `SocialMedia::publisher()->cancel( $post )` | `canceled` |

```php
use App\Models\User;
use App\Notifications\SocialPostMissed;
use ArtisanPackUI\SocialMedia\Events\PostMissed;
use Illuminate\Support\Facades\Event;

// app/Providers/AppServiceProvider.php, in boot()
Event::listen( function ( PostMissed $event ): void {
	$post   = $event->post;
	$author = User::query()->find( $post->created_by_user_id );

	$author?->notify( new SocialPostMissed( $post ) );
} );
```

`SocialPostMissed` here stands for your own notification class. The event fires after the transaction commits, so a listener never sees a status that was rolled back.

To list missed posts on a dashboard:

```php
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$missed = SocialPost::query()
	->where( 'status', PostStatus::Missed->value )
	->orderByDesc( 'scheduled_at' )
	->get();
```

If posts are being missed regularly, check that the scheduler and a worker are running with [`SocialMedia::status()`](stuck-posts-and-the-reaper.md#checking-the-scheduler-and-workers).
