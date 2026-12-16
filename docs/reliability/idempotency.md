---
title: Idempotency
menu_order: 20
meta_description: What Mastodon, Bluesky and Tumblr guarantee about repeated sends, and when the package re-sends a post whose outcome is unknown.
---

# Idempotency

When a send times out or the network answers with a server error, the post may or may not exist. Sending it again could post it twice, and not sending it could lose it. The package resolves this per network, using what each network guarantees about repeated sends.

## Idempotency keys

Every segment gets an `idempotency_key` (a UUIDv7) when it's created. The key never changes, even when the segment's text is edited, and it's sent with every attempt. Networks that support it use the key to recognize a repeated send and return the original post instead of creating a new one.

`duplicate()` gives the copy's segments new keys, so a duplicated post is a new post as far as the networks are concerned.

## What each network guarantees

Each network client reports its guarantee through `NetworkClient::idempotency()`, which returns an `IdempotencyGuarantee`:

| Network | Guarantee | How |
|---|---|---|
| Mastodon | `forSeconds( 3600 )` | The key goes in the `Idempotency-Key` header. Mastodon keeps it for one hour, and a repeat within that hour returns the original status. Mastodon-compatible servers that ignore the header get the same treatment, so test yours before relying on it. |
| Bluesky | `permanent()` | The record key is derived from the idempotency key, and the package reads it with `getRecord` before every write and after an ambiguous one. An existing record is returned instead of being written again. |
| Tumblr | `none()` | Tumblr has no way to deduplicate a post. |

A network you add yourself declares its own guarantee; see [Adding a network](../advanced/adding-a-network.md).

## The re-send rule

A segment whose send ended ambiguously stays `publishing`. Before it's sent again, by a retry or by [the reaper](stuck-posts-and-the-reaper.md), the package checks:

```php
$client->idempotency()->covers(
	$segment->first_attempted_at,
	now( 'UTC' )->addSeconds( $publisher->settings()->sendTimeoutSeconds() ),
);
```

Coverage is checked at the end of the send window, not at the moment the check runs. The request reaches the network only after the segment's images upload, and a `PublishToTarget` run can't outlive its timeout, so a re-send is approved only when the key will still be live when the post arrives. With the default `stale_minutes` of 15, that's about 14 minutes inside Mastodon's one-hour window.

- **Covered:** it's sent again, and the network deduplicates.
- **Not covered:** it isn't sent. The target fails with `error_kind` `ambiguous` and the message "This may have posted. Check the account before retrying."

`first_attempted_at` is set on the segment's first send and never changes, so the window counts from the first attempt, however many retries, rate-limit waits and worker crashes follow. No combination of backoff, reaper delay and rate-limit wait can make a re-send outside the window.

In practice:

- **Mastodon** re-sends an ambiguous post for up to an hour after the first attempt, then fails with "This may have posted."
- **Bluesky** always re-sends, and never double-posts.
- **Tumblr** never re-sends an ambiguous post. It fails with "This may have posted" straight away.

On every network, a request that never left isn't ambiguous: a DNS, connect or TLS failure, a connect timeout, or a [`SafeHttp`](../advanced/outbound-http.md) deadline spent before sending. It's retried like any other retryable failure, even for a post.

A segment that was definitely refused goes back to `pending`, and a `pending` segment is always safe to send, however old its key is.

## "This may have posted"

The message means the package can't tell whether the post exists, and won't guess. Show it to the author with the target, and ask them to check the account:

- If the post is there, leave the target as it is, or cancel any follow-up work in your app.
- If it isn't, retry the target with `SocialMedia::publisher()->retryTarget( $target )`.

Retrying resets the segment to `pending` and sends it, so on Tumblr, or on Mastodon after the hour, a post that did go out will be posted a second time. That's why the decision is left to a person. See [Retries and failures](retries-and-failures.md#retrying-a-failed-target).

```php
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;

$uncertain = SocialPostTarget::query()
	->where( 'status', TargetStatus::Failed->value )
	->where( 'error_kind', TargetErrorKind::Ambiguous->value )
	->with( 'account' )
	->get();
```
