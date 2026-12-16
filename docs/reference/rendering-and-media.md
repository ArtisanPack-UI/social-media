---
title: Rendering and Media
menu_order: 70
meta_description: The PostRenderer, RenderContext and RenderedDraft classes, and the MediaResolver contract and ResolvedMedia value object.
---

# Rendering and Media

The classes that turn templates into per-network drafts, and the contract your app implements so the package can upload images.

## Rendering

### PostRenderer

`ArtisanPackUI\SocialMedia\Rendering\PostRenderer`. Renders a template and variables into a draft per target, then measures and validates each draft against its network's limits. It's a singleton: get it with `SocialMedia::renderer()` or `app( PostRenderer::class )`. See [Rendering drafts](../usage/rendering-drafts.md).

**Since:** 1.0.0

| Member | Returns | Description |
|---|---|---|
| `VARIABLES` | `const list<string>` | The variables every template can use: `[ 'title', 'url', 'excerpt', 'site' ]`. |
| `DEFAULT_TEMPLATE` | `const string` | `{title} {url}`, used when neither the call nor the config gives a template. |
| `__construct( NetworkRegistry $networks )` | | Created by the container. The templates and `app.name` are read from the config at render time, so a per-request config (such as a tenant's name under Octane) is used. |
| `filter( Closure $filter )` | `static` | Adds a filter, `fn ( string $text, RenderContext $context ): string`, that every draft passes through before it's measured. Filters run in the order they were added. |
| `forgetFilters()` | `static` | Removes every filter. |
| `render( iterable $targets, array $variables, ?string $template = null, array $templates = [], bool $hasMedia = false )` | `list<RenderedDraft>` | Renders a draft for each target, in order. |
| `renderFor( SocialAccount\|string $target, array $variables, ?string $template = null, array $templates = [], bool $hasMedia = false )` | `RenderedDraft` | Renders the draft for one target. |

#### `render()`

Renders a draft for each target.

| Parameter | Type | Description |
|---|---|---|
| `$targets` | `iterable<SocialAccount\|string>` | Accounts, measured with their own limits (such as their Mastodon server's), or network keys, measured with the network's defaults. |
| `$variables` | `array<string, float\|int\|string\|Stringable\|null>` | The variables. Names are lowercase letters, digits and underscores, starting with a letter. `{title}`, `{url}`, `{excerpt}` and `{site}` are always set; a missing one is empty, and `{site}` defaults to `app.name`. |
| `$template` | `string\|null` | The template for every network without its own. Null uses the configured templates. |
| `$templates` | `array<string, string>` | Templates for single networks, keyed by network key. |
| `$hasMedia` | `bool` | Whether the post will have images, so empty text is allowed where the network accepts that. |

The template for a network is the first of: `$templates[ $network ]`, `$template`, `social-media.templates.networks.{network}`, `social-media.templates.default`, then `DEFAULT_TEMPLATE`.

A placeholder with no variable is left as written. An empty variable leaves no doubled spaces, a line it leaves blank is dropped, and the result is trimmed. A draft over a limit keeps its full text and reports the violation.

**Returns:** `list<RenderedDraft>`, in the order of the targets.

**Throws:** `InvalidArgumentException` when a target, variable name, value or template isn't valid; `UnexpectedValueException` when a filter doesn't return a string; `UnknownNetworkException` or `InvalidNetworkDriverException` when a target's network has no valid driver.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$drafts = SocialMedia::renderer()->render(
	$accounts,
	[
		'title' => $article->title,
		'url'   => route( 'articles.show', $article ),
	],
	templates: [ 'bluesky' => '{title}' . PHP_EOL . PHP_EOL . '{url}' ],
);
```

### RenderContext

`ArtisanPackUI\SocialMedia\Rendering\RenderContext`. A readonly value object a filter receives with each draft's text.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `network` | `string` | The network key, such as `bluesky`. |
| `account` | `SocialAccount\|null` | The account the draft is for. Null when it was rendered for a network key. |
| `capabilities` | `NetworkCapabilities` | The limits the draft is measured against. |
| `template` | `string` | The template that was rendered. |
| `variables` | `array<string, string>` | The variables, with `title`, `url`, `excerpt` and `site` always set. |

The constructor takes the same values in that order.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Rendering\RenderContext;

SocialMedia::renderer()->filter(
	fn ( string $text, RenderContext $context ): string => 'tumblr' === $context->network ? strtoupper( $text ) : $text,
);
```

### RenderedDraft

`ArtisanPackUI\SocialMedia\Rendering\RenderedDraft`. A readonly value object: one network's draft, measured against its limits. Implements `JsonSerializable`.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `network` | `string` | The network key. |
| `account` | `SocialAccount\|null` | The account, or null when rendered for a network key. |
| `capabilities` | `NetworkCapabilities` | The limits it was measured against. |
| `template` | `string` | The template that was rendered. |
| `text` | `string` | The draft text, after the filters. |
| `sentText` | `string` | The text the network client would send, such as Bluesky's text with shortened links. |
| `length` | `int` | The length from `NetworkCapabilities::measure()`. 0 when the text isn't valid UTF-8. |
| `violations` | `list<Violation>` | The violations from `NetworkCapabilities::validateText()`, or `invalid_encoding` when the text isn't valid UTF-8. |

| Method | Returns | Description |
|---|---|---|
| `isBlocked()` | `bool` | Whether any violation blocks the draft from being sent. |
| `toArray()` | `array` | `network`, `account_id`, `template`, `text`, `sent_text`, `length`, `max_length` (the network's limit, or null) and `violations` (each as `Violation::toArray()`). Bytes that aren't valid UTF-8 become U+FFFD; the properties keep the raw bytes. |
| `jsonSerialize()` | `array` | The same as `toArray()`. |

The constructor takes the properties in the order above. `Violation` and `NetworkCapabilities` are in the [network contracts reference](network-contracts.md).

## Media

### MediaResolver

`ArtisanPackUI\SocialMedia\Contracts\MediaResolver`. The contract your app implements to turn a media id stored on a segment into a local file. Set the class in `social-media.media.resolver`, or register a closure or instance with `SocialMedia::resolveMediaUsing()`, which takes precedence over the config. See [Media resolver](../installation/media-resolver.md).

**Since:** 1.0.0

#### `resolve()`

Resolves a media item to a readable local file.

| Parameter | Type | Description |
|---|---|---|
| `$mediaId` | `int\|string` | Your media id, as stored on the segment. |

**Returns:** `ResolvedMedia|null`. Null when the item no longer exists; the target is then skipped with a message. A resolver backed by a remote disk downloads the file to a temporary path and sets `temporary`, and the package deletes it after the upload.

**Since:** 1.0.0

```php
namespace App\Social;

use App\Models\Media;
use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

class LibraryMediaResolver implements MediaResolver
{
	public function resolve( int|string $mediaId ): ?ResolvedMedia
	{
		$media = Media::find( $mediaId );

		if ( null === $media ) {
			return null;
		}

		return new ResolvedMedia(
			path: $media->absolutePath(),
			mime: $media->mime_type,
			altText: $media->alt_text,
		);
	}
}
```

### ResolvedMedia

`ArtisanPackUI\SocialMedia\Support\ResolvedMedia`. A readonly value object: a media item resolved to a local file.

**Since:** 1.0.0

| Property | Type | Default | Description |
|---|---|---|---|
| `path` | `string` | | A readable local file path. |
| `mime` | `string` | | The MIME type, such as `image/png`. The package reads the real type from the file. |
| `altText` | `string\|null` | `null` | The default alt text. A segment's own `alt_text` wins. |
| `width` | `int` | `0` | The width in pixels, or 0 when unknown. |
| `height` | `int` | `0` | The height in pixels, or 0 when unknown. |
| `temporary` | `bool` | `false` | Whether the package deletes the file after the upload. |

The constructor takes the properties in that order, with the same defaults.

The package never modifies the file at `path`. Before upload it reads the real type and dimensions from the file, then uploads either the file itself or a temporary copy, which it deletes when the send ends:

- an image that fits and carries no metadata is uploaded as it is;
- an image that fits but carries EXIF, XMP, IPTC or text metadata is copied without that metadata and without re-encoding (a JPEG's orientation is kept);
- an image over the network's limits, or a JPEG with an EXIF rotation, is re-encoded, which drops all metadata.
- an image whose header declares more than 100 megapixels (`ImagePreparer::MAX_DECODE_PIXELS`), or a GIF whose frames add up to more than 400 megapixels (`ImagePreparer::MAX_DECODE_FRAME_PIXELS`), is `media_too_large` and is never opened.

See [Adding images](../usage/adding-images.md#how-images-are-prepared).

### Registering a resolver at runtime

`SocialMedia::resolveMediaUsing( Closure|MediaResolver|null $resolver )` registers the resolver for the rest of the request or worker process, ahead of the config. A closure takes the media id and returns `ResolvedMedia` or null. Null removes the runtime resolver. See the [facade reference](facade.md).

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

SocialMedia::resolveMediaUsing( function ( int|string $mediaId ): ?ResolvedMedia {
	$path = storage_path( "app/media/{$mediaId}.jpg" );

	return is_file( $path ) ? new ResolvedMedia( $path, 'image/jpeg' ) : null;
} );
```

> **Note:** Register a closure in a service provider's `boot()` so queue workers have it too. A class in the config also survives `config:cache`.
