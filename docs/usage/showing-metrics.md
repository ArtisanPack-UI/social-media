---
title: Showing Metrics
menu_order: 100
meta_description: Sync follower counts and post engagement into local tables, read them for dashboards, and prune old rows.
---

# Showing Metrics

The package copies follower counts and post engagement from each network into its own tables. Dashboards then read those tables through `SocialMedia::metrics()`, so a page load never waits on a network.

## Syncing metrics

Schedule `social-media:sync-metrics` once an hour. Each run queues two jobs per `connected` account: `SyncAccountMetrics` stores the day's follower snapshot, and `SyncTargetMetrics` stores the latest totals of the account's posts published in the last `window_days` days.

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command( 'social-media:sync-metrics' )->hourly();
Schedule::command( 'social-media:prune-metrics' )->daily();
```

[Queue and scheduler](../installation/queue-and-scheduler.md) lists every scheduler entry the package needs.

A few things to know about the sync:

- **It's spread out.** Each account's jobs are delayed by up to `jitter_seconds` (900 by default), so the accounts don't all call their networks on the hour. An account gets the same delay every run.
- **It respects the publishing gate.** While the [publishing gate](../installation/publishing-gate.md) is closed, the command queues nothing, and a queued job skips its sync.
- **It's safe to repeat.** Every write is an upsert: one follower snapshot per account per UTC day, and one row of totals per published target.
- **Failures stay contained.** When a network can't answer, the job retries after 60 and then 300 seconds, and waits out a rate limit that lifts within 30 minutes. Past that it gives up until the next hourly run. Refused credentials move the account to `reconnect_required` and fire [`AccountReconnectRequired`](../reference/events.md#accountreconnectrequired).
- **Old posts keep their last totals.** A post's totals stop syncing `window_days` (30 by default) after it was published. A thread's totals are those of its first post, and a post the network no longer returns keeps its last stored totals.

Each finished sync fires [`MetricsSynced`](../reference/events.md#metricssynced), which is a good place to clear cached dashboard widgets.

```php
// app/Providers/AppServiceProvider.php
use ArtisanPackUI\SocialMedia\Events\MetricsSynced;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

public function boot(): void
{
	Event::listen( function ( MetricsSynced $event ): void {
		Cache::forget( 'dashboard.social.' . $event->account->getKey() );
	} );
}
```

To sync one account right away, such as just after it connects, call the service directly. It throws when the network refuses or the gate is closed, so wrap it the way your page needs.

```php
use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;

$snapshot = app( MetricsSync::class )->syncAccount( $account );
$synced   = app( MetricsSync::class )->syncTargets( $account );
```

## Reading metrics for a dashboard

`SocialMedia::metrics()` returns the `MetricsAggregator`. Its methods read the package's tables only, run a fixed number of queries however many accounts you have, and take a `Period` of whole UTC days.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Metrics\Period;

$period  = Period::lastDays( 30 );
$metrics = SocialMedia::metrics();

$summaries = $metrics->accountSummaries( $period );
$series    = $metrics->followerSeries( $period );
$topPosts  = $metrics->topPosts( $period, 5 );
$upcoming  = $metrics->upcomingPosts( 5 );
```

Every method that takes accounts accepts a list of `SocialAccount` models or ids as its last argument. Leave it out to read every account that isn't `disconnected`.

```php
$summaries = $metrics->accountSummaries( Period::between( '2026-11-01', '2026-11-30' ), [ $mastodon, $bluesky->id ] );
```

### Account summaries

`accountSummaries()` returns one `AccountSummary` per account, with its followers at the end of the period, its growth over the period and how many posts it sent. A count the network doesn't report, or that hasn't been synced yet, is `null`, never 0, so show that it's unknown rather than a zero. A bare dash is read out as "dash", or skipped, by screen readers, so hide it from them and give them the words instead:

```blade
<dl>
	@foreach ( $summaries as $summary )
		<dt>{{ $summary->account->display_name ?? $summary->account->handle }}</dt>
		<dd>
			@if ( null === $summary->followers )
				<span aria-hidden="true">—</span>
				<span class="sr-only">{{ __( 'Not available' ) }}</span>
			@else
				{{ $summary->followers }}
			@endif
			@if ( null !== $summary->growth )
				{{ __( ':growth this period', [ 'growth' => sprintf( '%+d', $summary->growth ) ] ) }}
			@endif
		</dd>
	@endforeach
</dl>
```

### Follower growth chart

`followerSeries()` returns each account's points keyed by account id. A day without a sync has no point, so a chart can tell a gap from a flat line.

```php
$labels = [];
$values = [];

foreach ( $series[ $account->id ] as $point ) {
	$labels[] = $point->date->toDateString();
	$values[] = $point->followers;
}
```

### Top posts

`topPosts()` ranks the posts published in the period by stored engagement: the sum of likes, reposts, replies, quotes and notes the network reports. Only posts whose metrics have synced are ranked. Each `TopPost` carries the target, account, post, first segment, its totals in `metric`, and a link to the post on the network.

```blade
@foreach ( $topPosts as $top )
	@php( $label = Str::limit( (string) $top->segment?->body, 80 ) ?: __( 'Post on :network', [ 'network' => $top->account->network ] ) )
	@if ( $top->url )
		<a href="{{ $top->url }}">{{ $label }}</a>
	@else
		<span>{{ $label }}</span>
	@endif
	{{ trans_choice( ':count interaction|:count interactions', $top->engagement, [ 'count' => $top->engagement ] ) }}
@endforeach
```

`url` is `null` when the network gave no link, and an image-only post has an empty `body`. The example only renders a link when there's a URL, so it never points back at the current page, and falls back to a label so the link always has a name. Give every link a text, and announce unknown counts in words.

`sourceType` and `sourceId` hold the source reference your app stored on the post, so you can link back to the content it shared.

### Upcoming posts

`upcomingPosts()` returns the next scheduled posts, soonest first, with their targets, accounts and first segments loaded: enough for a time, the network icons and an excerpt.

> **Note:** Every string the package returns is plain text, and profile fields such as `display_name` and `handle`, error messages and post bodies come from the network or your users. Print them with `{{ }}` in Blade and `x-text` or `textContent` in JavaScript, never `{!! !!}`, `x-html` or `innerHTML`. Links such as `TopPost::$url`, a segment's `external_url`, `avatar_url` and `profile_url` are already limited to http(s) URLs.

> **Note:** Periods are UTC days, because snapshots are stored per UTC day. Convert dates to your site's timezone when you display them.

## Pruning old metrics

Schedule `social-media:prune-metrics` once a day. It deletes follower snapshots older than `account_retention_days` (two years by default) and post totals last synced more than `target_retention_days` ago (a year by default), a chunk of `prune_chunk_size` rows at a time, so it never holds a long lock. Set either retention to `null` to keep those rows forever. Pruning never calls a network, so it runs while the publishing gate is closed too.

Keep `target_retention_days` above `window_days`. Otherwise posts still being synced lose their totals until the next sync writes them again.

Every setting is listed in the [configuration reference](../reference/configuration.md), and every class used here is in the [metrics reference](../reference/metrics.md).
