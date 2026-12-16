---
title: Overview
menu_order: 0
meta_description: A social media publishing engine for Laravel that posts, schedules and threads to Mastodon, Bluesky and Tumblr and stores metrics locally.
---

# Overview

A social media publishing engine for Laravel. It connects Mastodon, Bluesky and Tumblr accounts, publishes and schedules posts and threads, and copies follower and post metrics into local tables, so no page load ever calls a network API. It has no UI of its own: your application builds the screens and calls the package.

## Features

- Mastodon, Bluesky and Tumblr behind one driver contract, with connect helpers for each network's sign-in flow.
- Posts that go to several accounts at once, each with its own text, images, link card and thread.
- Publish now, schedule, reschedule, hold, release, cancel and retry, all through one publisher that owns every status change.
- Safe retries: each network's idempotency guarantee decides whether an uncertain send may be repeated, so a post is never sent twice.
- A per-minute scheduler command that also recovers stuck sends and marks posts that were never sent in time as `missed`.
- Templates that turn a title, URL and excerpt into a draft per network, measured with each network's own counting rules.
- Account health checks, token refresh and follower and engagement metrics, kept in your database.
- A publishing gate that stops a staging copy of your site from posting to real accounts.
- `FakeSocialNetwork` for testing your application without HTTP calls.
- Messages translated into nine languages, each overridable from your app. See [Translations](installation/translations.md).

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13
- A queue worker and the Laravel scheduler
- The curl extension, and Imagick or GD to post images

## Quick install

```bash
composer require artisanpack-ui/social-media
php artisan migrate
```

## Next steps

- [Getting started](getting-started.md): publish a first post in five minutes, with no network account.
- [Installation](installation.md): configuration, translations, the queue and scheduler, media and the publishing gate.
- [Usage](usage.md): guides for connecting accounts, publishing, scheduling and metrics.
- [Reliability](reliability.md): how retries, idempotency and recovery keep posts from being lost or doubled.
- [Reference](reference.md): configuration, commands, events, models and every public class.
