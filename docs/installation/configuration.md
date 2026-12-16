---
title: Configuration
menu_order: 10
meta_description: The settings in config/social-media.php you're most likely to change, and the environment variables that set them.
---

# Configuration

The package works with its defaults. This page covers the settings you're most likely to change. Every key is listed in the [configuration reference](../reference/configuration.md).

## Environment variables

| Variable | Config key | Default |
|---|---|---|
| `SOCIAL_QUEUE_CONNECTION` | `queue.connection` | The application's default connection |
| `SOCIAL_QUEUE` | `queue.name` | The connection's default queue |
| `SOCIAL_CACHE_STORE` | `cache_store` | The application's default store |
| `SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS` | `http.allow_private_hosts` | `false` |
| `SOCIAL_BLUESKY_PLC_URL` | `bluesky.plc_url` | `https://plc.directory` |
| `SOCIAL_BLUESKY_DNS_TIMEOUT` | `bluesky.dns_timeout` | `2` |

```env
SOCIAL_QUEUE_CONNECTION=redis
SOCIAL_QUEUE=social
SOCIAL_CACHE_STORE=redis
```

Everything else is set in the published `config/social-media.php`.

## Networks

`networks` maps a network key to its driver class. Mastodon, Bluesky and Tumblr are registered by default. Remove one to stop offering it, or add your own driver:

```php
// config/social-media.php

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyDriver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonDriver;
use ArtisanPackUI\SocialMedia\Networks\Network;

'networks' => [
	Network::MASTODON => MastodonDriver::class,
	Network::BLUESKY  => BlueskyDriver::class,
],
```

Accounts store the key in their `network` column, so don't rename a key once accounts use it. [Adding a network](../advanced/adding-a-network.md) shows how to write a driver.

## Publishing

`publishing` controls timing and retries:

```php
// config/social-media.php

'publishing' => [
	'grace_minutes'               => 60,
	'stale_minutes'               => 15,
	'max_attempts'                => 3,
	'backoff_seconds'             => [ 60, 300 ],
	'max_rate_limit_wait_minutes' => 360,
],
```

- `grace_minutes` is how late a scheduled post may still go out. A post the scheduler finds later than that becomes `missed` instead of being sent hours after its moment. It's at least 1: a value of 0 is read as 1, because every post would otherwise be late by the time its job runs.
- `max_attempts` and `backoff_seconds` set how often and how quickly a failed send is retried.
- `max_rate_limit_wait_minutes` is the longest a target waits out a network's rate limit before it fails.
- `stale_minutes` is how long a send may run before the reaper treats it as abandoned.

[Reliability](../reliability.md) explains how these fit together.

## Templates

`templates` sets the default text `SocialMedia::renderer()` builds for each network when a call doesn't pass its own:

```php
// config/social-media.php

'templates' => [
	'default'  => '{title} {url}',
	'networks' => [
		'bluesky' => '{title}' . PHP_EOL . PHP_EOL . '{url}',
	],
],
```

See [Rendering drafts](../usage/rendering-drafts.md).

## Metrics

`metrics` sets how long post engagement keeps being synced and how long metrics are kept. The defaults sync a post's totals for 30 days after it's published, keep two years of daily follower counts and keep post totals for a year. See [Showing metrics](../usage/showing-metrics.md).

## Outbound HTTP

`http` limits the requests the package makes to hosts an admin types in, such as a Mastodon instance or a page a link card is built from. They must use https and resolve to public addresses. To connect a Mastodon instance or Bluesky PDS running on your own machine, turn on private hosts in your local `.env` only:

```env
SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS=true
```

> **Warning:** Never turn on `allow_private_hosts` in production. It lets an admin-supplied URL reach services on your internal network.

[Outbound HTTP](../advanced/outbound-http.md) covers the rest of these settings.
