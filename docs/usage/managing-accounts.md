---
title: Managing Accounts
menu_order: 40
meta_description: Keep connected accounts working: the daily check, token refresh, reconnect_required, reconnecting, disconnecting, revoking and deleting.
---

# Managing Accounts

Once an account is connected, the package keeps its credentials fresh and tells you when someone needs to sign in again. This page covers the account lifecycle: checks, refreshes, reconnecting, disconnecting and deleting.

## Account statuses

Every [`SocialAccount`](../reference/models.md) has a `status`, an `ArtisanPackUI\SocialMedia\Enums\AccountStatus`:

| Status | Meaning | Publishing |
|---|---|---|
| `connected` | The credentials work, as far as the package knows. | Posts send. |
| `reconnect_required` | The network refused the credentials, even after a refresh, or they can't be decrypted. `status_message` says why, ready to display. | Targets on the account fail with that message. |
| `disconnected` | Your app stopped using the account. | Targets still waiting to send are skipped. |

`last_verified_at` is when the credentials last passed a check. Show it beside the status so admins can see an account that hasn't been checked in a while.

```php
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;

$needsAttention = SocialAccount::query()
	->where( 'status', AccountStatus::ReconnectRequired )
	->get( [ 'id', 'network', 'handle', 'status_message' ] );
```

> **Note:** Every string the package returns is plain text. Profile fields such as `display_name` and `handle` come from the network, and `status_message` can include the network's own error text, so treat them as untrusted. Print them with `{{ }}` in Blade and `x-text` or `textContent` in JavaScript, never `{!! !!}`, `x-html` or `innerHTML`. Links such as `avatar_url` and `profile_url` are already limited to http(s) URLs.

## The daily check

Schedule `social-media:refresh-accounts` once a day. See [Queue and scheduler](../installation/queue-and-scheduler.md).

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command( 'social-media:refresh-accounts' )->daily();
```

The command queues one `RefreshAccountAuth` job per `connected` account. Each job:

1. Refreshes the credentials when they expire within five minutes. Bluesky and Tumblr access tokens last hours at most, so a daily check always rotates their refresh tokens before those lapse.
2. Proves the credentials work with a call to the network.
3. On success, stamps `last_verified_at` and stores the refreshed profile and metadata, such as a renamed handle, a new avatar or a Mastodon instance's new limits.
4. Moves the account to `reconnect_required` when the network refuses the credentials after one refresh, when they can't be decrypted, or when they now belong to a different account.

A check that can't reach the network is tried again after one and five minutes, then left until the next day. The account keeps its status, and `last_verified_at` shows when it last passed.

While the [publishing gate](../installation/publishing-gate.md) is closed, nothing is queued. A staging copy of your database holds production's refresh tokens, and refreshing them there would spend them and break production.

### Checking one account now

To check an account right away, for example from a **Check connection** button, dispatch the job or call [`AccountHealth`](../reference/accounts.md#accounthealth) directly:

```php
use ArtisanPackUI\SocialMedia\Accounts\AccountHealth;
use ArtisanPackUI\SocialMedia\Jobs\RefreshAccountAuth;

RefreshAccountAuth::dispatch( $account );

// Or synchronously:
$healthy = app( AccountHealth::class )->check( $account );
```

`check()` returns whether the account is `connected` and verified. It does nothing to an account that isn't `connected`. It throws `PublishingGateClosedException` while the gate is closed, and `RateLimitedException` or `RejectedException` when the network can't answer, leaving the account as it was.

## Token refresh

You don't refresh tokens yourself. Before every send, the package refreshes credentials that expire within five minutes, and after an authentication failure it refreshes once and retries.

Accounts that share a login share one refresh token, which is spent each time it's used. Tumblr blogs from one login are the common case. The package handles this:

- Refreshes take a cache lock on the login's credential key, so two workers never spend the same refresh token. Use a [`cache_store`](../installation/configuration.md) that supports locks and is shared by every server.
- The new tokens are written to every account on the login.
- When the network refuses a refresh, every account on the login moves to `reconnect_required`.

If your own code calls a network, for example to delete a published post, get the client through [`AccountCredentials`](../reference/accounts.md#accountcredentials) so it refreshes first:

```php
use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;

$client = app( AccountCredentials::class )->client( $target->account );

foreach ( $target->segments as $segment ) {
	if ( null !== $segment->external_post_id ) {
		$client->delete( new PostReference( $segment->external_post_id, $segment->external_url, $segment->external_meta ?? [] ) );
	}
}
```

Each segment of a thread is its own post on the network, so delete them one by one.

## Reacting to `reconnect_required`

The package fires `ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired` when an account moves to `reconnect_required`. Listen for it to tell an admin:

```php
// app/Listeners/NotifyAccountNeedsReconnecting.php
namespace App\Listeners;

use App\Models\User;
use App\Notifications\SocialAccountNeedsReconnecting;
use ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired;
use Illuminate\Support\Facades\Notification;

class NotifyAccountNeedsReconnecting
{
	public function handle( AccountReconnectRequired $event ): void
	{
		Notification::send(
			User::query()->where( 'is_admin', true )->get(),
			new SocialAccountNeedsReconnecting( $event->account, $event->message ),
		);
	}
}
```

The event carries the `account` and the `message`, and fires after the database transaction commits. See the [events reference](../reference/events.md).

Credentials that can't be decrypted usually mean `APP_KEY` changed. Put the old key in `APP_PREVIOUS_KEYS` and the accounts read again; otherwise they have to reconnect. `$account->hasCredentials()` tells you whether an account's credentials can be read.

## Reconnecting

To reconnect, run the account's connect flow again: [Mastodon](connecting-mastodon.md), [Bluesky](connecting-bluesky.md) or [Tumblr](connecting-tumblr.md). `SocialAccount::connect()` finds the existing account by network and external id, replaces its credentials and profile, sets it back to `connected` and clears `status_message`. [`AccountConnected`](../reference/events.md) fires with `reconnected` set to `true`.

The user has to sign in as the same account. Signing in as a different one creates a new account and leaves the old one as it was.

Targets that failed while the account needed reconnecting stay failed. Retry them with the publisher once the account is back. See [Retries and failures](../reliability/retries-and-failures.md).

## Disconnecting an account

`disconnect()` revokes the account's access on the network, clears its stored credentials and marks it `disconnected`. Targets keep pointing at the account, so post history and metrics stay.

```php
$report = $account->disconnect();

if ( [] !== $report->failed ) {
	// The network refused the revoke. The account is disconnected anyway.
}
```

Pending targets on a disconnected account are skipped with "The account is disconnected." Connecting the account again with `SocialAccount::connect()` restores it with fresh credentials. The metrics rollups leave disconnected accounts out by default. The `AccountDisconnected` event fires after the change commits, carrying the account and the revocation report.

### Revoking access

Revoking is best effort and never stops the disconnect. The stored credentials are cleared even when the revoke fails or is skipped, so the package can't revoke them later: if the report shows a failure, ask the user to remove your app in their account settings. `disconnect()` returns a [`RevocationReport`](../reference/accounts.md#revocationreport) for the account:

| Network | What revoking does |
|---|---|
| Mastodon | Revokes the access token. |
| Bluesky | Ends the stored session. The app password stays valid until the user deletes it in their Bluesky settings. |
| Tumblr | Can't revoke. The report says `nothing_to_revoke`, and the user removes your app in their Tumblr settings. |

Nothing is revoked while the [publishing gate](../installation/publishing-gate.md) is closed, since revoking from a staging copy would cut off production. The report's `gateClosed()` is then true. Nothing is revoked either while another connected account shares the credentials, such as a second Tumblr blog from the same login. The report then lists the account as `shared_credentials`, and disconnecting the last account on the grant revokes it.

To disconnect without touching the network, pass `revoke: false`. `disconnect()` then returns null:

```php
$account->disconnect( revoke: false );
```

## Deleting an account

An account with post history can't be deleted: targets keep their account so history survives, and `delete()` throws `LogicException` saying to disconnect it instead. An account with no targets can be deleted, and its follower snapshots go with it.

```php
if ( $account->targets()->exists() ) {
	$account->disconnect();
} else {
	$account->delete();
}
```

To remove everything the package stores, including every account, use [teardown](uninstalling.md).
