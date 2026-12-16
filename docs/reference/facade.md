---
title: Facade
menu_order: 10
meta_description: The SocialMedia facade and every method on it, the entry point to publishing, metrics, rendering, media and testing.
---

# Facade

`ArtisanPackUI\SocialMedia\Facades\SocialMedia` is the entry point to the package. It proxies the `ArtisanPackUI\SocialMedia\SocialMedia` class, which the service provider binds as a singleton, so you can also type-hint that class and have it injected.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `networks()` | [`NetworkRegistry`](networks.md#networkregistry) | The network driver registry, for resolving drivers or registering new ones. |
| `publisher()` | [`SocialPublisher`](publishing.md#socialpublisher) | The publisher, the only place post, target and segment statuses change. |
| `status()` | [`PublishingStatus`](publishing.md#publishingstatus) | Whether the scheduler and a queue worker are running. |
| `metrics()` | [`MetricsAggregator`](metrics.md#metricsaggregator) | The rollups analytics pages and dashboard widgets read. They read local tables only. |
| `renderer()` | [`PostRenderer`](rendering-and-media.md#postrenderer) | Turns a template and variables into a draft per network, and holds your draft filters. |
| `validator()` | [`ContentValidator`](network-contracts.md#contentvalidator) | Checks a target's content against its network's capabilities. |
| `resolveMediaUsing( Closure\|MediaResolver\|null $resolver )` | `void` | Registers the media resolver at runtime, ahead of the `social-media.media.resolver` config. Null removes it. |
| `fake( string $network = 'fake' )` | [`FakeSocialNetwork`](testing.md#fakesocialnetwork) | Replaces a network with a fake for testing and returns the fake. |

## `SocialMedia::resolveMediaUsing()`

Registers the resolver that turns a segment's media ids into local files. A resolver registered here wins over the class in the `social-media.media.resolver` config key. Use the config key when you can, because a closure can't be cached with `config:cache`.

| Parameter | Type | Description |
|---|---|---|
| `$resolver` | `Closure\|MediaResolver\|null` | A closure that takes a media id and returns `ResolvedMedia` or null, a `MediaResolver` instance, or null to remove the runtime resolver. |

**Returns:** `void`

**Since:** 1.0.0

```php
use App\Models\Attachment;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

SocialMedia::resolveMediaUsing( function ( int|string $id ): ?ResolvedMedia {
	$attachment = Attachment::find( $id );

	if ( null === $attachment ) {
		return null;
	}

	return new ResolvedMedia( $attachment->path, $attachment->mime_type, $attachment->alt_text );
} );
```

See [Setting up the media resolver](../installation/media-resolver.md) for the full contract.

## `SocialMedia::fake()`

Swaps a network's driver for a [`FakeSocialNetwork`](testing.md#fakesocialnetwork) in the container. Every account on that network then gets a fake client that records its calls and makes no HTTP requests.

| Parameter | Type | Description |
|---|---|---|
| `$network` | `string` | The network key to replace, such as `mastodon`. Defaults to `fake`. |

**Returns:** `FakeSocialNetwork`, the fake, for scripting failures and making assertions.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$fake = SocialMedia::fake( 'mastodon' );
```

See [Testing your app](../advanced/testing-your-app.md).
