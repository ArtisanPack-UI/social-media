---
title: Connecting Mastodon
menu_order: 10
meta_description: Connect a Mastodon account on any instance with OAuth, using the MastodonAuth helpers and SocialAccount::connect().
---

# Connecting Mastodon

Mastodon accounts connect with OAuth. Each instance is its own server, so your app registers itself once on every instance someone connects from, then sends the user to that instance to approve access.

Your app owns the flow: the form, the routes, the OAuth `state`, and where the app registration is stored. The package makes every HTTP call through [`MastodonAuth`](../reference/networks.md#mastodonauth), and [`SocialAccount::connect()`](../reference/models.md) saves the result. Mastodon-compatible servers, such as Pleroma or GoToSocial, use the same flow.

## What your app stores

| What | Where | Why |
|---|---|---|
| The app registration, one per instance | Your own table or settings, encrypted | `registerApp()` returns a [`MastodonAppRegistration`](../reference/networks.md#mastodonappregistration) with a client secret. Reuse it for every account on that instance. |
| The OAuth `state` and PKCE verifier | The session, for the length of one connect | To check the callback came from the request you started. |
| The connected account | The package's `social_media_accounts` table | `SocialAccount::connect()` stores it, with the token encrypted. |

The access token, the client id and the client secret are copied into the account's encrypted credentials, so the package can publish and revoke without asking your app again. Mastodon tokens don't expire, so there's nothing to refresh.

## Routes

```php
// routes/web.php
use App\Http\Controllers\MastodonConnectController;
use Illuminate\Support\Facades\Route;

Route::middleware( [ 'auth', 'can:manage-social-accounts' ] )->group( function (): void {
	Route::post( '/social/mastodon/connect', [ MastodonConnectController::class, 'redirect' ] )->name( 'social.mastodon.connect' );
	Route::get( '/social/mastodon/callback', [ MastodonConnectController::class, 'callback' ] )->name( 'social.mastodon.callback' );
} );
```

Connected accounts belong to the whole site, so limit these routes to people allowed to manage them. The `manage-social-accounts` ability here is an example: define it as a gate or policy in your app.

## Send the user to their instance

The user types their instance, such as `mastodon.social`. `normalizeInstanceUrl()` accepts a bare host or a URL and returns `https://host`. It checks the host through the package's [outbound HTTP guard](../advanced/outbound-http.md), so private and reserved addresses are refused. A `RejectedException` message is safe to show the user.

```php
// app/Http/Controllers/MastodonConnectController.php
namespace App\Http\Controllers;

use App\Models\MastodonInstance;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAppRegistration;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuth;
use ArtisanPackUI\SocialMedia\Networks\Support\Pkce;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MastodonConnectController extends Controller
{
	public function redirect( Request $request, MastodonAuth $auth ): RedirectResponse
	{
		$request->validate( [ 'instance' => [ 'required', 'string', 'max:255' ] ] );

		try {
			$instanceUrl = $auth->normalizeInstanceUrl( $request->string( 'instance' )->toString() );
			$app         = $this->registration( $auth, $instanceUrl );
		} catch ( RejectedException $exception ) {
			return back()->withErrors( [ 'instance' => $exception->getMessage() ] );
		}

		$state = Str::random( 40 );
		$pkce  = Pkce::generate();

		$request->session()->put( 'mastodon_connect', [
			'state'    => $state,
			'verifier' => $pkce['verifier'],
			'instance' => $instanceUrl,
		] );

		return redirect()->away( $auth->authorizeUrl(
			$app,
			route( 'social.mastodon.callback' ),
			$state,
			$pkce['challenge'],
		) );
	}

	/**
	 * Gets the stored registration for an instance, registering the app the first time.
	 */
	protected function registration( MastodonAuth $auth, string $instanceUrl ): MastodonAppRegistration
	{
		$instance = MastodonInstance::query()->firstWhere( 'url', $instanceUrl );

		if ( null !== $instance ) {
			return MastodonAppRegistration::fromArray( $instance->registration );
		}

		$app = $auth->registerApp(
			$instanceUrl,
			config( 'app.name' ),
			[ route( 'social.mastodon.callback' ) ],
			config( 'app.url' ),
		);

		MastodonInstance::query()->create( [
			'url'          => $instanceUrl,
			'registration' => $app->toArray(),
		] );

		return $app;
	}
}
```

`MastodonInstance` stands for whatever your app uses to keep registrations. Give its `registration` column the `encrypted:array` cast, because it holds the client secret.

`registerApp()` asks for the [`DEFAULT_SCOPES`](../reference/networks.md#mastodonauth): `read:accounts`, `read:statuses`, `write:statuses` and `write:media`. That's enough to publish, delete and read metrics. The redirect URI you pass to `authorizeUrl()` must be one of the URIs the app registered, or it throws `InvalidArgumentException`. If your callback URL changes, register the app again.

PKCE is optional. Mastodon supports it from 4.3. Pass `null` as the challenge, and leave out the verifier at the callback, to skip it.

## Handle the callback

Check the `state`, then exchange the code. `exchangeCode()` gets the token, reads the account and the instance's limits, and returns a [`ConnectedAccount`](../reference/network-contracts.md). If reading the account fails, it revokes the new token before throwing, so no token is left behind.

Add this method to the same controller, and import `ArtisanPackUI\SocialMedia\Models\SocialAccount` and `ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException` at the top of the file:

```php
public function callback( Request $request, MastodonAuth $auth ): RedirectResponse
{
	$pending = $request->session()->pull( 'mastodon_connect' );

	if ( null === $pending || ! is_string( $request->query( 'state' ) ) || ! hash_equals( $pending['state'], $request->query( 'state' ) ) ) {
		abort( 403 );
	}

	if ( ! is_string( $request->query( 'code' ) ) ) {
		return redirect()->route( 'social.accounts' )->withErrors( [ 'mastodon' => __( 'Mastodon access was not granted.' ) ] );
	}

	$instance = MastodonInstance::query()->where( 'url', $pending['instance'] )->firstOrFail();
	$app      = MastodonAppRegistration::fromArray( $instance->registration );

	try {
		$connection = $auth->exchangeCode(
			$app,
			$request->query( 'code' ),
			route( 'social.mastodon.callback' ),
			$pending['verifier'],
		);
	} catch ( NetworkException $exception ) {
		return redirect()->route( 'social.accounts' )->withErrors( [ 'mastodon' => $exception->getMessage() ] );
	}

	$account = SocialAccount::connect( $connection );

	return redirect()->route( 'social.accounts' )->with( 'status', __( 'Connected :handle.', [ 'handle' => $account->handle ] ) );
}
```

## What gets saved

`SocialAccount::connect()` creates the account, or updates it when the same account connects again, and fires [`AccountConnected`](../reference/events.md) after the transaction commits. For Mastodon:

| Attribute | Value |
|---|---|
| `network` | `mastodon` |
| `external_id` | `{account id}@{instance host}`, because account ids are only unique per instance |
| `handle` | `@username@domain`. The domain is the instance host, or the account domain the instance reports when it serves its API from a subdomain of it, such as `@me@example.com` for an instance at `social.example.com`. |
| `instance_url` | `https://instance.host` |
| `metadata.instance_limits` | The instance's character, media and alt-text limits, which drafts and validation use |
| `auth` | A [`MastodonAuthPayload`](../reference/networks.md#mastodonauthpayload), encrypted |

The daily [account check](managing-accounts.md) reads the limits again, so an instance that raises its character limit is picked up without a reconnect.

## Disconnecting

`$account->disconnect()` revokes the token through [`MastodonDriver`](../reference/networks.md#mastodondriver), with the client credentials stored on the account, so you don't need the registration. See [Managing accounts](managing-accounts.md#disconnecting-an-account).

To revoke a token you hold yourself, call `$auth->revoke( $app, $accessToken )`. `registrationFor( $payload )` rebuilds the registration a stored payload came from, for this purpose only.
