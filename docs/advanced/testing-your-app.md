---
title: Testing Your App
menu_order: 10
meta_description: Test publishing, threads, failures, retries, connect flows and teardown with FakeSocialNetwork, without calling a real network.
---

# Testing Your App

`FakeSocialNetwork` stands in for a network in your tests. It records every post, delete and credential call, can be scripted to fail in each of the ways a real network fails, and models each network's idempotency guarantee, so retries behave as they would in production. It never makes an HTTP request. The [testing reference](../reference/testing.md) lists all of its methods.

## Swap in a fake

Call `SocialMedia::fake()` at the start of a test. With no argument it replaces the `fake` network, which is the network the package's model factories build accounts on:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

it( 'shares a new article', function (): void {
	$fake    = SocialMedia::fake();
	$account = SocialAccount::factory()->create();
	$post    = SocialPost::factory()->create();

	$post->addTarget( $account, 'Hello world' );

	SocialMedia::publisher()->publishNow( $post );

	$fake->assertPosted( 'Hello world' );
	expect( $post->fresh()->status->value )->toBe( 'published' );
} );
```

On Laravel's default `sync` test queue, `publishNow()` runs the publish jobs straight away, so the post is published by the time the call returns.

To test against a real network's rules, fake its key instead. The fake keeps the real driver's label, capabilities and credential class, so content validation still follows that network's limits, but nothing is sent:

```php
use ArtisanPackUI\SocialMedia\Networks\Network;

$fake = SocialMedia::fake( Network::BLUESKY );
```

Each call replaces the previous fake for that key, so tests don't leak into each other.

## Check what was posted

```php
$fake->assertPosted( 'Hello world', 1 );          // exactly once
$fake->assertPosted( fn ( $post ) => str_contains( $post->body(), 'world' ) );
$fake->assertNotPosted( 'Draft text' );
$fake->assertNothingPosted();

$fake->assertThreadPosted( [ 'One', 'Two', 'Three' ], $account );

$fake->assertScheduled( now()->addDay() );        // reads the database

$fake->assertDeleted( 'fake-1' );
$fake->assertNothingDeleted();
```

`posts()` returns every `FakePost` for your own expectations, and `calls()` lists every client call, failed ones included.

A thread needs a network with threads. The default fake and the Mastodon and Bluesky fakes have them; Tumblr's doesn't. Turn them off or on with `withoutThreads()` and `withThreads()`, which change the client and the capabilities together.

## Script failures

`failSegment()` fails publishing one segment, and `failOn()` fails any client operation. Both take a `FakeFailure`, apply once by default, and can be limited to one account:

```php
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;

$fake->failSegment( 0, FakeFailure::rejected( 'Text is too long.' ) );
$fake->failSegment( 1, FakeFailure::rateLimited( retryAfter: 120 ) );
$fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::authentication(), times: null );
$fake->failOn( FakeSocialNetwork::FETCH_POST_METRICS, FakeFailure::rejected( retryable: true ), account: $account );
```

| Failure | What the package does |
|---|---|
| `FakeFailure::rejected()` | The target fails, or retries after a backoff when `retryable` is true. |
| `FakeFailure::rateLimited()` | The target waits until the limit resets, without counting an attempt. |
| `FakeFailure::authentication()` | One credential refresh, then the target fails and the account moves to `reconnect_required`. |
| `FakeFailure::ambiguous()` | The segment is re-sent only while the network's idempotency guarantee covers it. |

[Retries and failures](../reliability/retries-and-failures.md) describes each outcome in full.

```php
it( 'reports a rejected post', function (): void {
	$fake = SocialMedia::fake();
	$fake->failSegment( 0, FakeFailure::rejected( 'Nope.' ) );

	$post   = SocialPost::factory()->create();
	$target = $post->addTarget( SocialAccount::factory()->create(), 'Hello' );

	SocialMedia::publisher()->publishNow( $post );

	expect( $target->fresh()->status->value )->toBe( 'failed' );
	$fake->assertNothingPosted();
} );
```

## Test retries on a real queue

The `sync` queue can't delay a job, so on it a failure that would be retried fails the target instead. To test a retry, fake the queue and run the jobs yourself:

```php
use ArtisanPackUI\SocialMedia\Jobs\PublishSocialPost;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use Illuminate\Support\Facades\Queue;

it( 'never double posts after a timeout', function (): void {
	Queue::fake();
	config( [ 'queue.default' => 'database' ] );

	$fake = SocialMedia::fake();
	$fake->failSegment( 0, FakeFailure::ambiguous( landed: true ) );

	$post   = SocialPost::factory()->create();
	$target = $post->addTarget( SocialAccount::factory()->create(), 'Hello' );

	SocialMedia::publisher()->publishNow( $post );

	app()->call( [ Queue::pushed( PublishSocialPost::class )->first(), 'handle' ] );
	app()->call( [ Queue::pushed( PublishToTarget::class )->first(), 'handle' ] );

	expect( $target->fresh()->status->value )->toBe( 'pending' );

	$this->travelTo( $target->fresh()->retry_at );
	app()->call( [ Queue::pushed( PublishToTarget::class )->last(), 'handle' ] );

	expect( $target->fresh()->status->value )->toBe( 'published' );
	$fake->assertPosted( 'Hello', 1 )->assertNotDoublePosted();
} );
```

`FakeFailure::ambiguous( landed: true )` creates the post before throwing, like a request that reached the network but timed out. The retry sends the same idempotency key, and the fake returns the original post because its guarantee still covers the first attempt.

## Model each network's idempotency

A fake starts with the guarantee of the network it replaces: an hour for Mastodon, none for Tumblr, and permanent for Bluesky and the default fake. Set another with `withIdempotency()`:

```php
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;

$fake->withIdempotency( IdempotencyGuarantee::none() );
```

With no guarantee, an ambiguous publish is never re-sent: the target fails with "This may have posted", and `assertNotDoublePosted()` still passes. `attempts( $key )` counts the publish attempts made with one idempotency key, and `idempotencyKeys()` lists them all.

## Test a connect flow

Your connect controller normally calls a network's auth helper, which talks to the network. In a test, build the result with `connection()` and pass it to `SocialAccount::connect()`, as the controller would:

```php
it( 'saves a connected account', function (): void {
	$fake = SocialMedia::fake();

	$account = SocialAccount::connect( $fake->connection( handle: '@ada', displayName: 'Ada' ) );

	expect( $account->handle )->toBe( '@ada' );
} );
```

When you fake a real network key, pass credentials of that network's payload class, such as `auth: new MastodonAuthPayload( … )`, because accounts on it store that class.

## Credentials, metrics and health checks

```php
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;

$fake->withAccountMetrics( new AccountMetrics( followers: 1200, following: 80, posts: 340 ) );
$fake->withPostMetrics( 'fake-1', new PostMetrics( likes: 12, reposts: 3, replies: 1 ) );
$fake->withProfile( new AccountProfile( externalId: $account->external_id, handle: '@renamed' ) );
$fake->refreshUsing( fn ( $account ) => new FakeAuthPayload( 'new-access', 'new-refresh' ) );
```

Without these, account metrics report no followers and the account's live post count, post metrics report zeros, the profile comes from the account's columns, and a refresh rotates a `FakeAuthPayload`'s tokens.

## Test teardown

The fake implements credential revocation, so you can check what an uninstall would revoke. Teardown drops tables, so run these tests with `DatabaseMigrations` rather than `RefreshDatabase`:

```php
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;

uses( DatabaseMigrations::class );

$fake    = SocialMedia::fake();
$account = SocialAccount::factory()->create();

Artisan::call( 'social-media:teardown', [ '--force' => true ] );

$fake->assertRevoked( $account );
```

`withRevoke( false )` models a network with no revoke, as Tumblr is, and `failOn( FakeSocialNetwork::REVOKE_AUTH, … )` makes one fail. See [Uninstalling](../usage/uninstalling.md).

## Factories

The model factories are autoloaded with the package, so `SocialAccount::factory()`, `SocialPost::factory()` and the others work in your tests. Their states, such as `SocialPost::factory()->scheduled()` and `SocialAccount::factory()->reconnectRequired()`, set the status directly; use `SocialMedia::publisher()` when the test is about the transition itself. The [testing reference](../reference/testing.md#model-factories) lists every state.
