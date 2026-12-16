---
title: Configuration
menu_order: 20
meta_description: Every key in config/social-media.php, with its default, environment variable and effect.
---

# Configuration

Every key in `config/social-media.php`. Publish the file with `php artisan vendor:publish --tag=social-media-config`. [Configuration](../installation/configuration.md) explains the settings you're most likely to change.

Numeric settings that are missing, negative or not numbers fall back to their defaults, and values past a setting's limit are cut to the limit.

## Networks

| Key | Default | Description |
|---|---|---|
| `networks` | `mastodon`, `bluesky` and `tumblr` | The network drivers, as network key => driver class. Each class implements `Networks\Contracts\NetworkDriver`. Accounts store the key, so keep it stable. Drivers registered at runtime with `SocialMedia::networks()->extend()` replace a configured driver with the same key. |

The default map:

```php
'networks' => [
	Network::MASTODON => MastodonDriver::class,
	Network::BLUESKY  => BlueskyDriver::class,
	Network::TUMBLR   => TumblrDriver::class,
],
```

## Queue

| Key | Default | Description |
|---|---|---|
| `queue.connection` | `null` (env `SOCIAL_QUEUE_CONNECTION`) | The queue connection every package job runs on. `null` uses the application's default. On a `sync` connection, which can't delay a job, a send that would be retried later fails instead. |
| `queue.name` | `null` (env `SOCIAL_QUEUE`) | The queue every package job runs on. `null` uses the connection's default queue. |

## Cache store

| Key | Default | Description |
|---|---|---|
| `cache_store` | `null` (env `SOCIAL_CACHE_STORE`) | The cache store for the package's bookkeeping: the scheduler and worker stamps, the markers that stop a due post from being dispatched twice, the credential refresh locks and the uniqueness locks of its jobs. Use a store with atomic locks that every server shares, such as `redis` or `database`. `null` uses the default store. |

## Publishing gate

| Key | Default | Description |
|---|---|---|
| `publishing_gate` | `null` | The class the package asks before publishing or using stored credentials, implementing `Contracts\PublishingGate`. It's made through the container. `null` uses `OpenPublishingGate`, which is always open. See [Publishing gate](../installation/publishing-gate.md). |

## Media

| Key | Default | Description |
|---|---|---|
| `media.resolver` | `null` | The class that turns a segment's media id into a local file, implementing `Contracts\MediaResolver`. It's made through the container. A resolver registered with `SocialMedia::resolveMediaUsing()` takes priority. With neither, a target with images is skipped. See [Media resolver](../installation/media-resolver.md). |

## Templates

| Key | Default | Description |
|---|---|---|
| `templates.default` | `'{title} {url}'` | The template `SocialMedia::renderer()` uses for every network when the call passes none. |
| `templates.networks` | `[]` | Templates for single networks, as network key => template, used ahead of `templates.default`. |

`{title}`, `{url}`, `{excerpt}` and `{site}` are always available, and `{site}` defaults to `app.name`. See [Rendering drafts](../usage/rendering-drafts.md).

## Outbound HTTP

These apply to requests made through `SafeHttp`: those to hosts an admin types in, such as Mastodon instances, Bluesky PDS and `did:web` hosts, the PLC directory and link-card pages. See [Outbound HTTP](../advanced/outbound-http.md).

| Key | Default | Description |
|---|---|---|
| `http.allow_private_hosts` | `false` (env `SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS`) | Also allow http and hosts on private, loopback, link-local and other reserved addresses, for a local Mastodon or PDS in development. Read as a boolean, so `"false"` and `"off"` are off. Never turn it on in production. |
| `http.connect_timeout` | `5` | Seconds to wait for a connection. |
| `http.timeout` | `20` | Seconds the whole request may take, redirects included. A hung DNS lookup can't be interrupted. |
| `http.max_redirects` | `3` | Redirects a GET or HEAD request may follow, each checked like the first URL. Other methods never follow redirects. |
| `http.max_response_bytes` | `5242880` (5 MiB) | The largest response body accepted. Larger bodies are cut off mid-transfer and the request fails. |

## Bluesky

| Key | Default | Description |
|---|---|---|
| `bluesky.plc_url` | `'https://plc.directory'` (env `SOCIAL_BLUESKY_PLC_URL`) | The PLC directory `did:plc` documents are read from, to find an account's PDS. Requests to it go through `SafeHttp`. |
| `bluesky.dns_timeout` | `2` (env `SOCIAL_BLUESKY_DNS_TIMEOUT`) | Seconds a handle's `_atproto` DNS TXT lookup may take, across all the nameservers in `/etc/resolv.conf`, before handle resolution falls back to the HTTPS well-known URL. Without a readable `/etc/resolv.conf`, the lookup uses PHP's `dns_get_record()`, which can't be timed out. |

## Publishing

Read through `PublishingSettings`. See [Reliability](../reliability.md).

| Key | Default | Description |
|---|---|---|
| `publishing.grace_minutes` | `60` | How late a due post may still be sent. A post later than this becomes `missed`. At least 1. |
| `publishing.stale_minutes` | `15` | How long a send may stay in flight before the reaper treats it as abandoned. At least 2. `PublishToTarget` times out a minute before this. |
| `publishing.max_attempts` | `3` | Send attempts per target in one round of retries. At least 1. Waiting out a rate limit doesn't count as an attempt. |
| `publishing.backoff_seconds` | `[ 60, 300 ]` | The delays before attempts 2, 3 and so on, in seconds. The last delay repeats when there are more attempts than delays. A single number is read as a one-item list. |
| `publishing.max_rate_limit_wait_minutes` | `360` | The longest a target waits out a rate limit. A longer wait fails the target. |

## Metrics

Read through `MetricsSettings`. See [Showing metrics](../usage/showing-metrics.md).

| Key | Default | Description |
|---|---|---|
| `metrics.window_days` | `30` | How many days after publishing a post's totals keep being synced. Older posts keep their last totals. At least 1. |
| `metrics.jitter_seconds` | `900` | The most an account's sync is delayed by, so accounts don't all call their networks at once. An account's delay stays the same from run to run. At most 3000. |
| `metrics.batch_size` | `100` | Posts asked about in one `fetchPostMetrics()` call. The client splits them further where its network needs to. From 1 to 500. |
| `metrics.account_retention_days` | `730` | Days of daily follower snapshots kept. `null` keeps them forever, and a value under 1 or not a whole number falls back to the default. At most 36500. |
| `metrics.target_retention_days` | `365` | Days a post's totals are kept after their last sync. Same rules as `account_retention_days`. Keep it above `window_days`, or posts still being synced lose their totals until the next sync. |
| `metrics.prune_chunk_size` | `1000` | Rows deleted per statement by `social-media:prune-metrics`, so pruning never holds long locks. From 1 to 10000. |
