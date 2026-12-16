---
title: Publishing Posts
menu_order: 50
meta_description: Create a post with a target per account, check it against each network's limits, publish it now, and retry, cancel or copy it.
---

# Publishing Posts

A post is one piece of content shared to one or more connected accounts. This page covers building a post, checking it, sending it straight away, and what to do once it has been sent.

## How a post is stored

A post is made of three records:

- **`SocialPost`**: the piece of content as a whole. It holds the status, the due time and an optional link back to the record in your app that it shares (`source_type` and `source_id`).
- **`SocialPostTarget`**: the post on one account. Each target has its own text, link and link preview, so a Bluesky version can be shorter than the Tumblr one.
- **`SocialPostSegment`**: one network post within a target. A single post has one segment, and a [thread](threads.md) has several.

Every target always has at least one segment, and every segment gets an idempotency key that never changes, so a retry can't post twice where the network supports it. See [Idempotency](../reliability/idempotency.md).

The full list of columns and methods is in the [models reference](../reference/models.md).

## Create a post

Create the post, then add a target for each account with `addTarget()`. It creates the target and its segments in one transaction.

```php
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$post = SocialPost::create( [
	'source_type'        => 'article',
	'source_id'          => (string) $article->id,
	'created_by_user_id' => (string) auth()->id(),
	'language'           => 'en',
] );

$mastodon = SocialAccount::where( 'network', 'mastodon' )->firstOrFail();
$bluesky  = SocialAccount::where( 'network', 'bluesky' )->firstOrFail();

$post->addTarget( $mastodon, 'We just published a guide to sourdough: https://example.com/sourdough' );

$post->addTarget(
	$bluesky,
	'We just published a guide to sourdough.',
	link: 'https://example.com/sourdough',
	linkPreview: [
		'title'       => 'A guide to sourdough',
		'description' => 'Everything you need for your first loaf.',
	],
);
```

`addTarget()` takes:

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account to post to. |
| `$segments` | `string\|array` | One body for a single post, or a list of segments for a thread. Each item is a body string or `[ 'body' => …, 'media' => […] ]`. |
| `$link` | `string\|null` | The link to share. |
| `$linkPreview` | `array\|null` | `title`, `description` and `image_media_id` for the link card. |

Set `language` to the post's BCP-47 language tag, such as `en` or `pt-BR`. Bluesky uses it for its language feeds and filters, and Mastodon for its language filters and translation. Tumblr has no post language and ignores it. Leave it null when you don't know it. It's trimmed, an empty value is stored as null, and like the rest of the content it can only change while the post is editable.

A new post starts as a `draft`. Its status and due time aren't mass-assignable: they only change through the publisher, as described below.

> **Tip:** To turn a title and URL into text for each network, use the [post renderer](rendering-drafts.md) and pass its text to `addTarget()`.

## Links and link cards

Each network shows links in its own way, set by its capabilities:

| Network | How links show | What the package sends |
|---|---|---|
| Mastodon | The server builds a preview from the first URL in the text. | Nothing extra. Put the URL in the text. |
| Bluesky | A link card the client builds. | A card from the target's `link` and `link_preview`. With an empty `link_preview`, the package reads the page's Open Graph tags instead, converting them to UTF-8 from the charset the page declares. |
| Tumblr | A native link block. | A link block from the target's `link` and `link_preview`. |

The card always goes with the first segment of a thread. Bluesky can't show a card and images in the same post, so when the first segment has images the card is dropped, and validation reports `link_card_dropped`. That violation and `alt_text_missing` (an image without alt text, see [Adding images](adding-images.md#check-images-before-sending)) are the only ones that don't block the post.

`image_media_id` in the preview is a media id your [media resolver](../installation/media-resolver.md) understands. Bluesky uses it as the card's thumbnail.

## Change a target's content

`setSegments()` replaces a target's content. Segments that already exist at a position are updated in place and keep their idempotency keys, and segments past the new count are deleted.

```php
$target = $post->targets()->firstOrFail();

$target->setSegments( [ 'Updated text for this account.' ] );
```

Content can change while the post is `draft`, `scheduled`, `held` or `missed`. That covers segments, links and adding or removing targets, except that a `scheduled`, `held` or `missed` post must keep at least one target: deleting its last one throws `IllegalTransitionException`. `$post->isEditable()` tells you whether it can, so your editor can lock itself. Once a send starts, the content belongs to the publishing jobs, and any change throws `IllegalTransitionException`.

After a `partial` or `failed` post, a `failed` or `skipped` target can still change its unpublished segments before you [retry it](#retry-a-failed-target). Its published segments must stay as they are, at the same positions, so pass them back unchanged:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

// The first segment is already on the network; fix the second and retry.
$target->setSegments( [ 'First post.', 'Second post, shortened.' ] );

SocialMedia::publisher()->retryTarget( $target );
```

A refused edit changes nothing: `setSegments()` runs in one transaction.

## Check a post before sending

The package checks every target again when it sends, and skips a target that breaks its network's limits. Check while the user is still editing, so they can fix the problem first. `SocialMedia::validator()` returns the `ContentValidator`:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

foreach ( $post->targets as $target ) {
	$violations = SocialMedia::validator()->validateTarget( $target );

	foreach ( $violations as $violation ) {
		if ( $violation->isBlocking() ) {
			$errors[ $target->id ][] = $violation->message;
		}
	}
}
```

Each `Violation` has a `code` (such as `text_too_long` or `thread_unsupported`), a `message` ready to display, and the `segment`, `index`, `limit` and `actual` values it applies to. `toArray()` serializes it for a frontend.

For a [thread](threads.md), say which post each message is about: show `segment + 1` next to it, or use `describe()`, which returns the message prefixed with the post number (`Post 3: …`). Show each message next to the field it applies to, and tie the two together with `aria-describedby`, so people using screen readers hear the problem when they reach that post. When a thread's target is skipped, its `error` already names each post this way.

To check content that isn't saved yet, such as a live character count in a composer, pass the account's capabilities and the segments to `validate()`:

```php
$capabilities = SocialMedia::networks()
	->driver( $account->network )
	->capabilities( $account );

$violations = SocialMedia::validator()->validate(
	$capabilities,
	[ $body ],
	hasLink: null !== $link,
);
```

`validateTarget()` and `validate()` don't open image files. `validateMedia()` does, so run it when the user saves or schedules rather than on every keystroke. See [Adding images](adding-images.md#check-images-before-sending).

Every violation code and every validator method is listed in the [network contracts reference](../reference/network-contracts.md).

## Publish now

`publishNow()` makes the post due now and queues it. Nothing is sent during the request: a queue worker sends it.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

SocialMedia::publisher()->publishNow( $post );
```

It works on a `draft`, `scheduled` or `missed` post that has at least one target, and moves it to `scheduled` with `scheduled_at` set to now. Anything else throws `IllegalTransitionException`. To send later, see [Scheduling and holding](scheduling-and-holding.md).

> **Note:** Publishing needs a queue worker, and the `social-media:publish-due` command in the scheduler. See [Queue and scheduler](../installation/queue-and-scheduler.md).

## What happens when it sends

When the job runs, the post moves to `publishing` and each target is sent by its own job, so one account's failure never holds up another. Before sending, a target is skipped if its account is disconnected, its content breaks the network's limits, or it's a thread on a network without threads. A skipped target gets `skipped` status and a message in `error`.

Once every target has finished, the post rolls up to its outcome:

| Post status | Meaning |
|---|---|
| `published` | Every target published. |
| `partial` | Some segments published, and some targets failed or were skipped. A half-sent thread counts here. |
| `failed` | No segment published on any target. |

Each target ends as `published`, `failed` or `skipped`. A failed target's `error` holds a message ready to display, translated in the queue worker's locale (see [Translations](../installation/translations.md#stored-messages-use-the-jobs-locale)), and `error_kind` says why it failed:

| `error_kind` | Meaning |
|---|---|
| `rejected` | The network refused the post. Nothing was posted. |
| `ambiguous` | The request may have taken effect. Show the message, which warns that the post may exist. |
| `rate_limited` | The network's rate limit would have held the target for too long. |
| `authentication` | The account's credentials failed. The user has to [reconnect the account](managing-accounts.md). |

Each segment records its `external_post_id`, `external_url` and `published_at` once it's on the network, so you can link to the published post:

```php
foreach ( $post->targets()->with( 'segments', 'account' )->get() as $target ) {
	$url = $target->segments->first()?->external_url;
}
```

Every status change fires an event, such as `PostPublished`, `PostPartiallyPublished`, `TargetFailed` and `SegmentPublished`. See the [events reference](../reference/events.md). Retries, rate limits and ambiguous failures are covered in [Reliability](../reliability.md).

## Retry a failed target

`retryTarget()` sends a `failed` or `skipped` target again, as long as its post is `partial` or `failed`. The target's attempts and error are reset, and its published segments are kept, so a thread picks up where it stopped.

```php
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$failed = $post->targets()->where( 'status', TargetStatus::Failed )->get();

foreach ( $failed as $target ) {
	SocialMedia::publisher()->retryTarget( $target );
}
```

> **Warning:** For an `ambiguous` failure, the earlier attempt may already be on the network. Retrying is the user's decision, and on a network that can't detect duplicates it may post twice. Ask before you retry.

## Cancel a post

`cancel()` stops a post that hasn't started sending. It works on a `draft`, `scheduled`, `held` or `missed` post, and the post becomes `canceled`.

```php
SocialMedia::publisher()->cancel( $post );
```

A post that is sending or finished can't be canceled. To take a published post down, delete it on the network.

## Copy a post

`duplicate()` copies a post in any status as a new `draft`. The copy keeps the source record, the author, the language, every target and its content. It has no date, every target is `pending`, and every segment gets a new idempotency key, so the networks treat it as a new post.

```php
$copy = SocialMedia::publisher()->duplicate( $post );
```

Use it to share a published post again, or to try again after a post was `missed` or `canceled`.

Every publisher method is listed in the [publishing reference](../reference/publishing.md).
