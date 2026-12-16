---
title: Connecting Tumblr
menu_order: 30
meta_description: Connect Tumblr blogs with OAuth 2, using TumblrAuth, a blog picker and SocialAccount::connect().
---

# Connecting Tumblr

Tumblr connects with OAuth 2. One login can post to several blogs, so after the user approves access your app shows the blogs and lets them pick which ones to connect. Each blog becomes its own account, and they all share the login's tokens.

Your app owns the flow: registering the Tumblr app, keeping its keys, the OAuth `state`, and the blog picker. [`TumblrAuth`](../reference/networks.md#tumblrauth) makes the HTTP calls, and [`SocialAccount::connect()`](../reference/models.md) saves each blog.

## Register the app

Register an app at [tumblr.com/oauth/apps](https://www.tumblr.com/oauth/apps), with your callback URL as the default callback and in the OAuth2 redirect URLs. Keep the **OAuth consumer key** and **secret** in your app's settings, encrypted. The package never reads them from config. You pass them in as [`TumblrAppCredentials`](../reference/networks.md#tumblrappcredentials).

```php
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAppCredentials;

$app = new TumblrAppCredentials(
	clientId: $settings->tumblr_consumer_key,
	clientSecret: $settings->tumblr_consumer_secret,
);
```

The keys are copied into every connected blog's encrypted credentials, because a refresh token only works with the app that issued it. If you rotate the keys or switch to a new app, existing blogs keep refreshing with the old ones until they reconnect, and they stop working once you delete the old app.

## What your app stores

| What | Where | Why |
|---|---|---|
| The consumer key and secret | Your settings, encrypted | To start a connect. |
| The OAuth `state` | The session, for one connect | To check the callback came from the request you started. |
| The [`TumblrGrant`](../reference/networks.md#tumblrgrant) | The session, encrypted, until the user picks blogs | It holds the tokens for every blog the user can post to. |
| The chosen blogs | The package's `social_media_accounts` table | `SocialAccount::connect()` stores each one. |

## Routes

```php
// routes/web.php
use App\Http\Controllers\TumblrConnectController;
use Illuminate\Support\Facades\Route;

Route::middleware( [ 'auth', 'can:manage-social-accounts' ] )->group( function (): void {
	Route::post( '/social/tumblr/connect', [ TumblrConnectController::class, 'redirect' ] )->name( 'social.tumblr.connect' );
	Route::get( '/social/tumblr/callback', [ TumblrConnectController::class, 'callback' ] )->name( 'social.tumblr.callback' );
	Route::post( '/social/tumblr/blogs', [ TumblrConnectController::class, 'store' ] )->name( 'social.tumblr.blogs' );
} );
```

Connected accounts belong to the whole site, so limit these routes to people allowed to manage them. The `manage-social-accounts` ability here is an example: define it as a gate or policy in your app.

## Send the user to Tumblr

`authorizeUrl()` asks for the `basic`, `write` and `offline_access` scopes. Keep `offline_access`: it's what returns a refresh token, and `exchangeCode()` refuses a grant without one. Tumblr documents no PKCE parameters, so none are sent.

```php
// app/Http/Controllers/TumblrConnectController.php
namespace App\Http\Controllers;

use App\Support\TumblrSettings;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuth;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrGrant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TumblrConnectController extends Controller
{
	public function redirect( Request $request, TumblrAuth $auth ): RedirectResponse
	{
		$state = Str::random( 40 );

		$request->session()->put( 'tumblr_state', $state );

		return redirect()->away( $auth->authorizeUrl(
			TumblrSettings::app(),
			route( 'social.tumblr.callback' ),
			$state,
		) );
	}
}
```

`TumblrSettings::app()` stands for wherever your app builds its `TumblrAppCredentials`.

## Handle the callback

`exchangeCode()` gets the tokens and reads the user's blogs. It returns a `TumblrGrant` with the user name and one [`ConnectedAccount`](../reference/network-contracts.md) per blog the user can post to, primary blog first. Keep the grant in the session, encrypted, and show the picker.

```php
public function callback( Request $request, TumblrAuth $auth ): RedirectResponse|View
{
	$state = $request->session()->pull( 'tumblr_state' );

	if ( null === $state || ! is_string( $request->query( 'state' ) ) || ! hash_equals( $state, $request->query( 'state' ) ) ) {
		abort( 403 );
	}

	if ( ! is_string( $request->query( 'code' ) ) ) {
		return redirect()->route( 'social.accounts' )->withErrors( [ 'tumblr' => __( 'Tumblr access was not granted.' ) ] );
	}

	try {
		$grant = $auth->exchangeCode( TumblrSettings::app(), $request->query( 'code' ), route( 'social.tumblr.callback' ) );
	} catch ( NetworkException $exception ) {
		return redirect()->route( 'social.accounts' )->withErrors( [ 'tumblr' => $exception->getMessage() ] );
	}

	$request->session()->put( 'tumblr_grant', Crypt::encrypt( $grant ) );

	return view( 'social.tumblr-blogs', [ 'grant' => $grant ] );
}
```

Each blog's `ConnectedAccount` has the blog's UUID as `externalId`, its name as `handle` and its title as `displayName`. Show those in the picker and post back the UUIDs:

```blade
{{-- resources/views/social/tumblr-blogs.blade.php --}}
<form method="POST" action="{{ route( 'social.tumblr.blogs' ) }}">
	@csrf
	@foreach ( $grant->blogs as $blog )
		<x-artisanpack-checkbox
			name="blogs[]"
			:value="$blog->externalId"
			:label="$blog->displayName . ' (' . $blog->handle . ')'"
		/>
	@endforeach
	<x-artisanpack-button type="submit" color="primary">{{ __( 'Connect blogs' ) }}</x-artisanpack-button>
</form>
```

## Save the chosen blogs

`TumblrGrant::blog()` finds a blog by UUID or name, and returns null for a blog the user can't post to, so a tampered form can't connect someone else's blog.

```php
public function store( Request $request ): RedirectResponse
{
	$request->validate( [ 'blogs' => [ 'required', 'array' ], 'blogs.*' => [ 'string' ] ] );

	$encrypted = $request->session()->pull( 'tumblr_grant' );

	if ( null === $encrypted ) {
		return redirect()->route( 'social.accounts' )->withErrors( [ 'tumblr' => __( 'The Tumblr sign-in expired. Connect again.' ) ] );
	}

	/** @var TumblrGrant $grant */
	$grant = Crypt::decrypt( $encrypted );

	foreach ( $request->input( 'blogs' ) as $uuid ) {
		$blog = $grant->blog( $uuid );

		if ( null !== $blog ) {
			SocialAccount::connect( $blog );
		}
	}

	return redirect()->route( 'social.accounts' )->with( 'status', __( 'Tumblr blogs connected.' ) );
}
```

`SocialAccount::connect()` fires [`AccountConnected`](../reference/events.md) for each blog after the transaction commits.

## What gets saved

| Attribute | Value |
|---|---|
| `network` | `tumblr` |
| `external_id` | The blog's UUID, such as `t:0aY0xL2Fi1OFJg4YxpmegQ`. It survives a rename. |
| `handle` | The blog's name |
| `display_name` | The blog's title, or its name when it has none |
| `metadata` | `blog_name`, `user_name` and `primary` |
| `auth` | A [`TumblrAuthPayload`](../reference/networks.md#tumblrauthpayload), encrypted, shared by every blog from the login |

Blogs from one login share a credential key, `tumblr:{consumer key}:{primary blog UUID}`. Tumblr may rotate the refresh token on each refresh, so the package writes new tokens to every blog with that key at once. A refresh Tumblr refuses moves all of them to `reconnect_required`. See [Managing accounts](managing-accounts.md).

## Disconnecting

Tumblr has no revoke endpoint. `$account->disconnect()` stops the package from using a blog and clears the credentials stored for it, but the grant stays valid until the user removes your app in their Tumblr settings under **Apps**. Tell them to. See [Managing accounts](managing-accounts.md#disconnecting-an-account).
