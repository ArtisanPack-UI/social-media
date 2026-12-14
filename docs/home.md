---
title: Overview
menu_order: 0
---

# Overview

A social media publishing engine for Laravel. It connects Mastodon, Bluesky and Tumblr accounts, publishes and schedules posts and threads, and keeps follower and post metrics in local tables, so no page load ever calls a network API.

> **Note:** This package is in development and has no release yet. These pages fill in as the 1.0 features land.

## Features

- Mastodon, Bluesky and Tumblr clients behind one contract
- Scheduled, held and threaded posts with safe, idempotent retries
- Account and post metrics stored locally

## Requirements

- PHP 8.2 or newer
- Laravel 12 or 13

## Quick install

```bash
composer require artisanpack-ui/social-media
```

## Next steps

- [Getting started](getting-started.md): a working example in five minutes.
- [Usage](usage.md): guides for everyday tasks.
- [Reference](reference.md): configuration, hooks, events and APIs.
