---
title: Getting Started
menu_order: 10
meta_description: Install the package and publish a first post to a fake network in a feature test, with no network account or credentials.
---

# Getting Started

This page takes you from installing the package to a published post in about five minutes. It posts to the package's fake network, so you don't need a Mastodon, Bluesky or Tumblr account yet.

## Install the package

```bash
composer require artisanpack-ui/social-media
php artisan migrate
```

The service provider registers itself, and the migrations run with your application's own `migrate`.

## Publish a first post

Every post belongs to a `SocialPost`, which has one target per account it goes to. A target holds one or more segments: one segment is a single post, more make a thread. The publisher moves the post through its statuses and queues the jobs that send it.

`SocialMedia::fake()` swaps a network for a fake that records what it would have posted. Put this in a feature test:

```php
<?php

// tests/Feature/SocialMediaTest.php

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

it( 'publishes a post', function (): void {
	$fake = SocialMedia::fake();

	$account = SocialAccount::connect( $fake->connection( handle: 'demo' ) );

	$post = SocialPost::create();
	$post->addTarget( $account, 'Hello from Laravel!' );

	SocialMedia::publisher()->publishNow( $post );

	expect( $post->fresh()->status )->toBe( PostStatus::Published );

	$fake->assertPosted( 'Hello from Laravel!' );
} );
```

```bash
php artisan test --filter='publishes a post'
```

Here's what happened:

1. `$fake->connection()` built the `ConnectedAccount` a network's connect helper returns after sign-in, and `SocialAccount::connect()` stored it with its credentials encrypted.
2. `addTarget()` added the account as a target with one segment.
3. `publishNow()` made the post due now and queued `PublishSocialPost`. Laravel's test environment uses the `sync` queue, so the job ran at once and sent the segment through the fake.

Pass an array of bodies to `addTarget()` to post a thread instead: `$post->addTarget( $account, [ 'First', 'Second' ] )`.

## Next steps

- [Installation](installation.md): set up the queue worker and the scheduler, which real publishing needs.
- [Connecting Mastodon](usage/connecting-mastodon.md), [Bluesky](usage/connecting-bluesky.md) or [Tumblr](usage/connecting-tumblr.md): sign in a real account.
- [Publishing posts](usage/publishing-posts.md): targets, segments, link cards and validation.
- [Scheduling and holding](usage/scheduling-and-holding.md): publish later.
- [Testing your app](advanced/testing-your-app.md): everything the fake can script and assert.
