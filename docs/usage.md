---
title: Usage
menu_order: 30
meta_description: Guides for connecting Mastodon, Bluesky and Tumblr accounts, publishing and scheduling posts and threads, and reading metrics.
---

# Usage

These guides cover the everyday tasks: connecting accounts, writing and publishing posts, and showing what they did. Each one links to the [reference](reference.md) for the full API.

## Connecting accounts

- [Connecting Mastodon](usage/connecting-mastodon.md): register an app on the instance, send the user to authorize it and store the account.
- [Connecting Bluesky](usage/connecting-bluesky.md): resolve a handle and create a session with an app password, on any PDS.
- [Connecting Tumblr](usage/connecting-tumblr.md): run the OAuth flow with your Tumblr app and let the user pick which blogs to connect.
- [Managing accounts](usage/managing-accounts.md): keep credentials fresh, check account health, handle reconnects and disconnect accounts.

## Publishing

- [Publishing posts](usage/publishing-posts.md): create a post with its targets and segments, validate it and publish it now.
- [Rendering drafts](usage/rendering-drafts.md): turn a template and your content into a draft for each network, measured against its limits.
- [Adding images](usage/adding-images.md): attach images with alt text and let the package fit them to each network.
- [Scheduling and holding posts](usage/scheduling-and-holding.md): schedule, reschedule, hold, release and cancel posts.
- [Threads](usage/threads.md): publish a post as a thread of segments on the networks that support it.

## After publishing

- [Showing metrics](usage/showing-metrics.md): sync follower counts and post engagement, then read them for dashboards.
- [Uninstalling](usage/uninstalling.md): revoke credentials and drop the package's tables before removing it.

What happens when a send fails, times out or is retried is covered in [Reliability](reliability.md).
