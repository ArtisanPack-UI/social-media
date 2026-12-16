---
title: Threads
menu_order: 90
meta_description: Publish a thread of several posts to Mastodon or Bluesky, show its progress, and resume a thread that stopped partway.
---

# Threads

A thread is a target with more than one segment. The first segment is posted, and each one after it is posted as a reply to the one before. Every segment is sent with the post's `language`. Mastodon and Bluesky support threads. Tumblr doesn't.

## Create a thread

Pass a list of segments to `addTarget()`, one item per post in the thread:

```php
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$post = SocialPost::create();

$post->addTarget( $bluesky, [
	'Five things we learned baking 100 loaves this year. 🧵',
	'1. Weigh everything. Cups lie.',
	'2. A cold overnight proof makes the crumb more forgiving.',
	[
		'body'  => '3. Steam matters more than oven temperature.',
		'media' => [
			[ 'kind' => 'image', 'media_id' => $photo->id, 'alt_text' => 'Two loaves side by side, one pale and one well risen.' ],
		],
	],
], link: 'https://example.com/100-loaves' );
```

Each item is a body string or an array with a `body` and optional `media`, as on [Adding images](adding-images.md). Segments are stored at positions 0, 1, 2 and so on, in the order you give them.

A target can be a single post on one account and a thread on another. `isThread()` and `isSinglePost()` on the target tell them apart.

To change a thread's content, pass the whole new list to `setSegments()`. Segments that already exist at a position keep their idempotency keys, and any past the new count are deleted.

## Limits apply to each post

Each segment is checked on its own against the network's text, image and alt text limits, so every post in the thread has the full character limit. Violations carry the segment's position in `segment`, so you can show the error next to the right post:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

foreach ( SocialMedia::validator()->validateTarget( $target ) as $violation ) {
	$errors[ $violation->segment ?? 0 ][] = $violation->message;
}
```

A thread on a network without threads gets a `thread_unsupported` violation, and the target is skipped when it's sent. Combine the posts into one for that account.

The link card goes with the first post only. On Bluesky, if the first post has images, the card is dropped (`link_card_dropped`).

## How a thread is sent

The segments are sent in order, by one job per target:

1. Segment 0 is posted.
2. Each later segment is posted as a reply. Mastodon replies to the previous post; Bluesky gets both the thread's first post and the previous one, as it needs.
3. After each post lands, the segment becomes `published` and records its `external_post_id` and `external_url`, and `SegmentPublished` fires.
4. When the last segment is published, the target becomes `published`.

Retries happen per segment. A retry resumes at the first segment that isn't published, so the posts already in the thread are never sent again. See [Retries and failures](../reliability/retries-and-failures.md).

## Show a thread's progress

Each segment has its own status, so you can show how far a thread got:

```php
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;

$segments = $target->segments;

$sent  = $segments->where( 'status', SegmentStatus::Published )->count();
$total = $segments->count();

echo "{$sent} of {$total} sent";
```

| Segment status | Meaning |
|---|---|
| `pending` | Not sent yet, or every attempt was definitely refused. Safe to send. |
| `publishing` | A send is in flight, or the last one ended ambiguously. The post may exist. |
| `published` | The post exists on the network. |
| `failed` | The package gave up on this segment. |

## When a thread stops partway

If a segment fails for good, the target fails and only that segment becomes `failed`. The segments after it stay `pending`. A thread that had already posted some segments leaves the post `partial`, not `failed`.

To finish the thread, retry the target. Its published segments are kept, and sending resumes at the failed segment:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

SocialMedia::publisher()->retryTarget( $target );
```

You can fix the failed segment's content with `setSegments()` before retrying, as long as you keep the published segments' content unchanged and in the same positions.

See [Publishing posts](publishing-posts.md#retry-a-failed-target) for when a retry is allowed.
