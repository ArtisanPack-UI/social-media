---
title: Accounts
menu_order: 80
meta_description: The account services: AccountCredentials, AccountHealth, AccountRevoker and RevocationReport, with every public method.
---

# Accounts

The services that keep connected accounts working. Resolve them from the container. [Managing accounts](../usage/managing-accounts.md) shows them in use. The account model itself is in [Models](models.md), and the account events are in [Events](events.md).

## AccountCredentials

`ArtisanPackUI\SocialMedia\Accounts\AccountCredentials`

Refreshes an account's stored credentials and flags accounts that need reconnecting. The package calls it before every send and from the daily check. Use it when your own code calls a network, so the credentials are refreshed first.

Refreshes are serialized by a cache lock on the credential key, not the account, because accounts that share a login (Tumblr blogs) share one single-use refresh token. No refresh happens while the [publishing gate](../installation/publishing-gate.md) is closed.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `REFRESH_WINDOW_SECONDS` | `300` | How close to expiry an access credential is refreshed before a call. |
| `LOCK_SECONDS` | `120` | The longest the refresh lock is held. |
| `LOCK_WAIT_SECONDS` | `30` | How long a refresh waits for another process's refresh of the same login. |

| Method | Returns | Description |
|---|---|---|
| `__construct( PublishingGate $gate, NetworkRegistry $networks )` | | Resolve it from the container instead. |
| `client( SocialAccount $account )` | `NetworkClient` | A client bound to the account, refreshing the credentials first when they expire within `REFRESH_WINDOW_SECONDS`. |
| `needsRefresh( SocialAccount $account )` | `bool` | Whether the access credential expires within `REFRESH_WINDOW_SECONDS`. `false` for credentials that don't expire or can't be read. |
| `refresh( SocialAccount $account, NetworkClient $client )` | `SocialAccount` | Exchanges the credentials for fresh ones and stores them on every account with the same credential key. |
| `markReconnectRequired( SocialAccount $account, string $message )` | `bool` | Moves a `connected` account to `reconnect_required` with a message ready to display, and fires `AccountReconnectRequired`. `false` when the account wasn't `connected`. |
| `markUnreadable( SocialAccount $account )` | `bool` | Moves a `connected` account whose credentials can't be decrypted to `reconnect_required`. `false` when the account wasn't `connected`. |
| `unreadableMessage()` *(static)* | `string` | The message used for credentials that can't be decrypted. |

### `client()`

Gets a client bound to an account. Credentials that can't be decrypted move the account to `reconnect_required`, and a refused refresh moves every account on the login there.

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account. |

**Returns:** `NetworkClient`, bound to the account's current credentials.

**Throws:**

- `UnknownNetworkException` or `InvalidNetworkDriverException` when the account's network can't be used.
- `PublishingGateClosedException` when a refresh is due and the publishing gate is closed.
- `AuthenticationException` when the credentials can't be read or the refresh is refused.
- `RateLimitedException` or `RejectedException` when the network can't refresh them right now.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;

$metrics = app( AccountCredentials::class )->client( $account )->fetchAccountMetrics();
```

### `refresh()`

Exchanges an account's credentials for fresh ones. The gate is checked first. Then the refresh takes the lock and reads the stored credentials again: when another process or a sibling account has already refreshed the login, the account takes those credentials and the network isn't called. Otherwise the network is asked. The new credentials are written to every account with the same credential key. When the network refuses, the stored credentials are read once more, in case a sibling refreshed in the meantime, and if not, every account on the login moves to `reconnect_required`.

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account. |
| `$client` | `NetworkClient` | A client bound to the account. |

**Returns:** `SocialAccount`, with its new credentials. Build a new client from it.

**Throws:**

- `PublishingGateClosedException` when the publishing gate is closed.
- `AuthenticationException` when the network refuses the refresh. The login's accounts now need reconnecting.
- `RateLimitedException` or `RejectedException` when the network can't refresh right now, or another process held the lock too long. Both are retryable.
- `RuntimeException` when saving an account is refused. Nothing is stored.
- `LogicException` when the package's cache store can't lock.

**Since:** 1.0.0

## AccountHealth

`ArtisanPackUI\SocialMedia\Accounts\AccountHealth`

Checks that a connected account's credentials still work. The daily `RefreshAccountAuth` job runs it for every connected account. A check refreshes credentials that are about to expire, then proves them with `verifyAuth()`. Success stamps `last_verified_at` and stores the refreshed profile and metadata. Credentials the network refuses after one refresh, credentials that can't be decrypted, and credentials that now belong to another account move the account to `reconnect_required`.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `__construct( PublishingGate $gate, AccountCredentials $credentials )` | | Resolve it from the container instead. |
| `check( SocialAccount $account )` | `bool` | Checks the account. Does nothing to an account that isn't `connected`. |

### `check()`

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialAccount` | The account. |

**Returns:** `bool`, whether the account is `connected` and its credentials were verified.

**Throws:**

- `PublishingGateClosedException` when the publishing gate is closed. Nothing is called.
- `UnknownNetworkException` or `InvalidNetworkDriverException` when the account's network can't be used.
- `RateLimitedException` or `RejectedException` when the network can't answer right now. The account is left as it was.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Accounts\AccountHealth;

if ( ! app( AccountHealth::class )->check( $account ) ) {
	// $account->status and $account->status_message say why.
}
```

## AccountRevoker

`ArtisanPackUI\SocialMedia\Accounts\AccountRevoker`

Revokes stored accounts' credentials, best effort: every account for [teardown](teardown.md), which uses it before dropping the tables, or one account for `SocialAccount::disconnect()`. Accounts that share a credential key are revoked once, and an account whose credentials can't be decrypted doesn't stand in for a readable sibling. Each driver that implements `RevokesAuth` revokes with the credentials stored on the account. A failure is recorded and the next account is tried. Accounts are never changed.

Nothing is revoked while the publishing gate is closed. The gate is checked before starting and again before each network call.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `__construct( NetworkRegistry $networks, PublishingGate $gate )` | | Resolve it from the container instead. |
| `revokeAll()` | [`RevocationReport`](#revocationreport) | Revokes every account's credentials, once per credential key. |
| `revokeAccount( SocialAccount $account )` | [`RevocationReport`](#revocationreport) | Revokes one account's credentials, unless another account that isn't disconnected shares its credential key (reported as `shared_credentials`). `SocialAccount::disconnect()` calls it. The gate is checked first. |

```php
use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;

$report = app( AccountRevoker::class )->revokeAll();

if ( $report->gateClosed() ) {
	// $report->gateClosedReason says why nothing more was revoked.
}
```

## RevocationReport

`ArtisanPackUI\SocialMedia\Accounts\RevocationReport`

What `AccountRevoker::revokeAll()` or `revokeAccount()` did for each account. A read-only value object. Every account it reached is in exactly one of `revoked`, `failed` or `skipped`. When the gate closed, the accounts it hadn't reached yet are in none of them.

**Since:** 1.0.0

| Constant | Value | Description |
|---|---|---|
| `SKIPPED_NOTHING_TO_REVOKE` | `'nothing_to_revoke'` | The network has no revoke, as with Tumblr, the account has no credentials to revoke, or `disconnect()` already cleared them. |
| `SKIPPED_UNREADABLE` | `'unreadable'` | The credentials can't be decrypted, for example after an `APP_KEY` rotation. |
| `SKIPPED_UNKNOWN_NETWORK` | `'unknown_network'` | The account's network is no longer registered. |
| `SKIPPED_SHARED_CREDENTIALS` | `'shared_credentials'` | `revokeAccount()` only: another connected account uses the same credentials, such as a second Tumblr blog from the same login, so revoking would cut it off too. |

| Property | Type | Description |
|---|---|---|
| `$revoked` | `list<int\|string>` | Ids of accounts whose credentials were revoked. |
| `$failed` | `array<int\|string, string>` | Failure messages, by account id. |
| `$skipped` | `array<int\|string, string>` | Skip reasons (the `SKIPPED_` constants), by account id. |
| `$gateClosedReason` | `?string` | The publishing gate's reason, when it stopped the revocation. |
| `$networks` | `array<int\|string, string>` | The network key of every account reached, by account id. |

| Method | Returns | Description |
|---|---|---|
| `__construct( array $revoked = [], array $failed = [], array $skipped = [], ?string $gateClosedReason = null, array $networks = [] )` | | Creates the report. |
| `skippedByReason()` | `array<string, int>` | Counts of skipped accounts, keyed by the `SKIPPED_` constants. |
| `revokedOn( string $network )` | `list<int\|string>` | Ids of revoked accounts on a network. |
| `gateClosed()` | `bool` | Whether the publishing gate stopped the revocation, before it started or part way. |
