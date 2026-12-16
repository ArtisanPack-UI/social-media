---
title: Connecting Bluesky
menu_order: 20
meta_description: Connect a Bluesky account on any PDS with a handle and an app password, using BlueskyAuth and SocialAccount::connect().
---

# Connecting Bluesky

Bluesky accounts connect with a handle and an **app password**, which the user creates in their Bluesky settings under **Privacy and security → App passwords**. There's no redirect: your form posts both fields, and [`BlueskyAuth`](../reference/networks.md#blueskyauth) signs in.

The account's PDS (the server that hosts it) is read from its DID document, so accounts on any PDS work, not only on `bsky.social`. The handle is verified both ways: the handle must point at the DID, and the DID document must claim the handle.

## What your app stores

Nothing of its own. `SocialAccount::connect()` stores the session in the account's encrypted credentials, with the app password. Bluesky limits how often sessions can be created, so the package creates one at connect, then refreshes it. It only uses the stored app password to start a new session when the refresh token has lapsed.

> **Warning:** Never log the request that carries the app password. Exclude the field from your exception reporting, as Laravel does for `password` fields.

The package refuses the account's main password. If someone signs in with it, the session is deleted and `createSession()` throws a `RejectedException` asking for an app password. The app password is stored, so it must be one the user can revoke on its own.

## Routes

```php
// routes/web.php
use App\Http\Controllers\BlueskyConnectController;
use Illuminate\Support\Facades\Route;

Route::middleware( [ 'auth', 'can:manage-social-accounts' ] )->post( '/social/bluesky/connect', BlueskyConnectController::class )->name( 'social.bluesky.connect' );
```

Connected accounts belong to the whole site, so limit these routes to people allowed to manage them. The `manage-social-accounts` ability here is an example: define it as a gate or policy in your app.

## Sign in

`createSession()` takes a handle (with or without the `@`) or a DID, and the app password. It resolves the PDS, creates the session there, reads the profile and returns a [`ConnectedAccount`](../reference/network-contracts.md).

```php
// app/Http/Controllers/BlueskyConnectController.php
namespace App\Http\Controllers;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuth;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BlueskyConnectController extends Controller
{
	public function __invoke( Request $request, BlueskyAuth $auth ): RedirectResponse
	{
		$validated = $request->validate( [
			'handle'       => [ 'required', 'string', 'max:253' ],
			'app_password' => [ 'required', 'string', 'max:64' ],
		] );

		try {
			$connection = $auth->createSession( $validated['handle'], $validated['app_password'] );
		} catch ( AuthenticationException ) {
			return back()->withErrors( [ 'app_password' => __( 'Bluesky did not accept that handle and app password.' ) ] );
		} catch ( RateLimitedException ) {
			return back()->withErrors( [ 'handle' => __( 'Bluesky is limiting sign-ins. Try again in a few minutes.' ) ] );
		} catch ( NetworkException $exception ) {
			return back()->withErrors( [ 'handle' => $exception->getMessage() ] );
		}

		$account = SocialAccount::connect( $connection );

		return redirect()->route( 'social.accounts' )->with( 'status', __( 'Connected :handle.', [ 'handle' => $account->handle ] ) );
	}
}
```

| Exception | When |
|---|---|
| `AuthenticationException` | The PDS refused the handle and password, or reports the account as deactivated, suspended or taken down. |
| `RateLimitedException` | The PDS is limiting sign-ins. `createSession` has a tight limit. |
| `RejectedException` | The handle doesn't resolve, isn't claimed by its DID, or the password isn't an app password. The message is safe to show. |

To show who the handle belongs to before asking for a password, call `$auth->resolveHandle( $handle )`. It returns a [`BlueskyIdentity`](../reference/networks.md#blueskyidentity) with the DID, the verified handle and the PDS URL.

A handle is looked up in DNS (`_atproto` TXT record) first, then at `https://{handle}/.well-known/atproto-did`. The DNS lookup asks the nameservers in `/etc/resolv.conf` and gives up after `bluesky.dns_timeout` seconds (2 by default), so a nameserver that never answers can't hold up a connect form, health check or refresh job. On a server without `/etc/resolv.conf`, PHP's own lookup is used, which can't be timed out. To use another resolver, bind your own implementation of `ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver` in the container.

## What gets saved

| Attribute | Value |
|---|---|
| `network` | `bluesky` |
| `external_id` | The DID, such as `did:plc:…`. It doesn't change when the user changes their handle. |
| `handle` | `@handle`, when it's verified both ways |
| `profile_url` | `https://bsky.app/profile/{handle or DID}` |
| `metadata` | `did` and `pds_url` |
| `auth` | A [`BlueskyAuthPayload`](../reference/networks.md#blueskyauthpayload), encrypted: the session and the app password |

`SocialAccount::connect()` fires [`AccountConnected`](../reference/events.md) after the transaction commits.

## Moving PDS

An account on `did:plc` that moves to another PDS keeps working: when the stored session can't be refreshed, or the old PDS reports the account as deactivated (which a move does), the package reads the DID document again and signs in on the new PDS. An account on `did:web` has to reconnect after a move. A `did:web` document is whatever its domain serves, so following it automatically could send the app password to a domain someone else has since registered.

An account that's deactivated, suspended or taken down without moving can't post. Its refresh and health checks throw `AuthenticationException`, so it moves to `reconnect_required` until the user reactivates it in Bluesky or reconnects.

## Disconnecting

`$account->disconnect()` ends the stored session through [`BlueskyDriver`](../reference/networks.md#blueskydriver). The app password stays valid until the user deletes it in their Bluesky settings, so tell them to. See [Managing accounts](managing-accounts.md#disconnecting-an-account).
