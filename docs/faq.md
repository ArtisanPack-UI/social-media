---
title: FAQ
menu_order: 95
meta_description: Short answers to common questions about publishing, scheduling, accounts, metrics and testing with the social media package.
---

# FAQ

## Can I try the package without a real social media account?

Yes. `SocialMedia::fake()` swaps in a fake network that records what would have been posted and makes no HTTP requests. [Getting started](getting-started.md) publishes a post to it in a few lines, and [Testing your app](advanced/testing-your-app.md) covers the rest of the fake.

## Does `publishNow()` send the post during the request?

No. It queues a job, and a queue worker sends the post. Scheduled posts also need `social-media:publish-due` in your scheduler. See [Queue and scheduler](installation/queue-and-scheduler.md).

## Can a post go out twice?

Not from a retry the package makes on its own. It only re-sends while the network can recognize the earlier attempt, and otherwise fails the target with "This may have posted". A post can be duplicated only if someone retries that target without checking the account first. See [Idempotency](reliability/idempotency.md).

## Why didn't my post go out when the outage ended?

A post that's more than `publishing.grace_minutes` (60 by default) late becomes `missed` instead of going out hours after its moment. See [Missed posts](reliability/missed-posts.md).

## Does the package shorten text that's too long?

No. It reports a `text_too_long` violation and never truncates, so authors decide what to cut. See [Rendering drafts](usage/rendering-drafts.md#drafts-over-a-limit).

## Can one post have different text on each network?

Yes. Each target has its own segments, so each network gets its own text. See [Publishing posts](usage/publishing-posts.md).

## Can I post a thread to Tumblr?

No. Tumblr has no replies to chain, so a Tumblr target with more than one segment is skipped with `thread_unsupported`. Mastodon and Bluesky support threads. See [Threads](usage/threads.md).

## Do Bluesky accounts outside bsky.social work?

Yes. The package finds each account's PDS from its DID document, so self-hosted and other providers' accounts connect the same way. See [Connecting Bluesky](usage/connecting-bluesky.md).

## Why does Bluesky refuse my password?

The package stores the password so it can sign in again when a session ends, so it only accepts an app password. See [Connecting Bluesky](usage/connecting-bluesky.md).

## Do I need to refresh tokens myself?

No. The package refreshes credentials that expire within five minutes before each call, and `social-media:refresh-accounts` checks every account daily. See [Managing accounts](usage/managing-accounts.md#token-refresh).

## Does disconnecting an account revoke its access?

Yes, where the network allows it. `$account->disconnect()` revokes the Mastodon token or Bluesky session, clears the stored credentials and marks the account `disconnected`. Tumblr can't revoke, so its users remove your app from their own settings, and a Bluesky app password stays valid until its owner deletes it. See [Managing accounts](usage/managing-accounts.md#disconnecting-an-account).

## Do dashboard pages call the networks?

No. `social-media:sync-metrics` copies metrics into local tables, and `SocialMedia::metrics()` only reads those tables. See [Showing metrics](usage/showing-metrics.md).

## How do I stop a staging copy from posting to real accounts?

Bind a publishing gate that's closed outside production. While it's closed nothing is sent, refreshed or synced. See [Publishing gate](installation/publishing-gate.md).

## Can I add a network the package doesn't ship?

Yes. Write a driver and a client against the package's contracts and register them. See [Adding a network](advanced/adding-a-network.md).
