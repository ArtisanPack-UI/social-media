<?php

/**
 * Social media package configuration.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyDriver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonDriver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrDriver;

return [

	/*
	|--------------------------------------------------------------------------
	| Networks
	|--------------------------------------------------------------------------
	|
	| The network drivers the package can publish to, as key => driver class.
	| The key is what accounts store in their `network` column, and each class
	| implements ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver.
	| Drivers can also be registered at runtime with
	| SocialMedia::networks()->extend( $key, $factory ).
	|
	*/

	'networks' => [
		Network::MASTODON => MastodonDriver::class,
		Network::BLUESKY  => BlueskyDriver::class,
		Network::TUMBLR   => TumblrDriver::class,
	],

	/*
	|--------------------------------------------------------------------------
	| Queue
	|--------------------------------------------------------------------------
	|
	| Every job the package dispatches runs on this connection and queue.
	| Leave either value null to use the application's default. A `sync`
	| connection can't delay a job, so on it a send that would be retried
	| after a backoff or a rate limit fails instead.
	|
	*/

	'queue' => [
		'connection' => env( 'SOCIAL_QUEUE_CONNECTION' ),
		'name'       => env( 'SOCIAL_QUEUE' ),
	],

	/*
	|--------------------------------------------------------------------------
	| Cache store
	|--------------------------------------------------------------------------
	|
	| Where the package keeps its bookkeeping: the "scheduler seen" and
	| "worker seen" stamps, the markers that stop social-media:publish-due
	| from dispatching a post twice, the locks that stop two workers from
	| refreshing one grant's credentials at once, and the heartbeat and
	| account-check jobs' uniqueness locks. Use a store that supports atomic
	| locks and is shared by every server that runs the scheduler or a
	| worker, such as redis or database; the `array` store forgets everything
	| between runs. Null uses the default.
	|
	*/

	'cache_store' => env( 'SOCIAL_CACHE_STORE' ),

	/*
	|--------------------------------------------------------------------------
	| Publishing gate
	|--------------------------------------------------------------------------
	|
	| The class the package asks before publishing. It implements
	| ArtisanPackUI\SocialMedia\Contracts\PublishingGate. While it's closed,
	| due posts wait and age into `missed`, and stored credentials are never
	| refreshed, so a staging copy of the site can't publish to real accounts
	| or spend production's refresh tokens. Null uses the always-open default.
	|
	*/

	'publishing_gate' => null,

	/*
	|--------------------------------------------------------------------------
	| Media
	|--------------------------------------------------------------------------
	|
	| resolver: the class that turns a segment's media id into a local file,
	|           implementing ArtisanPackUI\SocialMedia\Contracts\MediaResolver.
	|           A class string, so config:cache keeps working. A closure can be
	|           registered at runtime with SocialMedia::resolveMediaUsing().
	|           With neither, a target with images fails validation.
	|
	| Images are brought under each network's size limits before upload, with
	| Imagick when it's installed, else GD.
	|
	*/

	'media' => [
		'resolver' => null,
	],

	/*
	|--------------------------------------------------------------------------
	| Templates
	|--------------------------------------------------------------------------
	|
	| The templates SocialMedia::renderer() turns into a draft per network,
	| when the call doesn't pass its own. {title}, {url}, {excerpt} and {site}
	| are always available; {site} defaults to app.name. A placeholder with no
	| value is left as written.
	|
	| default:  the template for every network.
	| networks: templates for single networks, keyed by network key, such as
	|           'bluesky' => '{title}' . PHP_EOL . PHP_EOL . '{url}'.
	|
	*/

	'templates' => [
		'default'  => '{title} {url}',
		'networks' => [],
	],

	/*
	|--------------------------------------------------------------------------
	| Outbound HTTP
	|--------------------------------------------------------------------------
	|
	| Requests to hosts an admin types in, such as a Mastodon instance or a
	| link-card page, go through SafeHttp. It only uses https, refuses hosts
	| on private, loopback, link-local and other reserved addresses (checked
	| after DNS), and checks every redirect the same way.
	|
	| allow_private_hosts: also allow http and non-public hosts, for a local
	|                      Mastodon or PDS in development. Never turn this on
	|                      in production.
	| connect_timeout:     seconds to wait for a connection.
	| timeout:             seconds the whole request may take, redirects
	|                      included. A hung DNS lookup can't be interrupted.
	| max_redirects:       redirects a GET may follow. Other methods never
	|                      follow them.
	| max_response_bytes:  the largest response body accepted.
	|
	*/

	'http' => [
		'allow_private_hosts' => env( 'SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS', false ),
		'connect_timeout'     => 5,
		'timeout'             => 20,
		'max_redirects'       => 3,
		'max_response_bytes'  => 5242880,
	],

	/*
	|--------------------------------------------------------------------------
	| Bluesky
	|--------------------------------------------------------------------------
	|
	| plc_url:     the PLC directory that `did:plc` documents are read from, to
	|              find an account's PDS. Requests to it go through SafeHttp.
	| dns_timeout: seconds a handle's `_atproto` DNS TXT lookup may take, across
	|              all nameservers, before it falls back to the HTTPS
	|              well-known URL.
	|
	*/

	'bluesky' => [
		'plc_url'     => env( 'SOCIAL_BLUESKY_PLC_URL', 'https://plc.directory' ),
		'dns_timeout' => env( 'SOCIAL_BLUESKY_DNS_TIMEOUT', 2 ),
	],

	/*
	|--------------------------------------------------------------------------
	| Publishing
	|--------------------------------------------------------------------------
	|
	| grace_minutes:               how late a due post may still be sent before
	|                              it becomes `missed`. At least 1.
	| stale_minutes:               how long a send may stay in flight before the
	|                              reaper treats it as abandoned. At least 2: a
	|                              send times out a minute before this.
	| max_attempts:                send attempts per target, per round of retries.
	| backoff_seconds:             the delays before attempts 2, 3 and so on.
	| max_rate_limit_wait_minutes: the longest a target waits out a rate limit
	|                              before it fails.
	|
	*/

	'publishing' => [
		'grace_minutes'               => 60,
		'stale_minutes'               => 15,
		'max_attempts'                => 3,
		'backoff_seconds'             => [ 60, 300 ],
		'max_rate_limit_wait_minutes' => 360,
	],

	/*
	|--------------------------------------------------------------------------
	| Metrics
	|--------------------------------------------------------------------------
	|
	| social-media:sync-metrics copies follower counts and post engagement
	| into the package's tables, so pages never call a network. Schedule it
	| hourly. Nothing is synced while the publishing gate is closed.
	|
	| window_days:    how many days after publishing a post's totals keep
	|                 being synced. Older posts keep their last totals.
	| jitter_seconds: the most an account's sync is delayed by, so accounts
	|                 don't all call their networks at once. At most 3000.
	| batch_size:     posts asked about in one fetchPostMetrics() call. The
	|                 network client splits them further where it needs to.
	|
	| social-media:prune-metrics deletes old metrics. Schedule it daily.
	|
	| account_retention_days: days of daily follower snapshots kept. Two
	|                         years by default.
	| target_retention_days:  days a post's totals are kept after their last
	|                         sync. A year by default. Keep it above
	|                         window_days, or posts still being synced lose
	|                         their totals until the next sync.
	|                         For either, null keeps the rows forever, and a
	|                         value under 1 falls back to the default. At
	|                         most 36500 (a hundred years).
	| prune_chunk_size:       rows deleted per statement, so pruning never
	|                         holds long locks. At most 10000.
	|
	*/

	'metrics' => [
		'window_days'            => 30,
		'jitter_seconds'         => 900,
		'batch_size'             => 100,
		'account_retention_days' => 730,
		'target_retention_days'  => 365,
		'prune_chunk_size'       => 1000,
	],

];
