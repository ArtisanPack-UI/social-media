---
title: Media Resolver
menu_order: 30
meta_description: Connect the package to your media library with a MediaResolver, so posts can carry images.
---

# Media Resolver

The package doesn't store images. A segment stores your media library's id for each image, and when the post is sent, a media resolver you provide turns that id into a local file. This keeps the package independent of how your application stores files.

Without a resolver, posts without images work as usual, and a target with images is skipped with a message when it's sent.

## Write a resolver

A resolver implements `MediaResolver` and returns a `ResolvedMedia`, or null when the media item no longer exists:

```php
<?php

// app/Social/MediaLibraryResolver.php

namespace App\Social;

use App\Models\Media;
use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use Illuminate\Support\Facades\Storage;

class MediaLibraryResolver implements MediaResolver
{
	public function resolve( int|string $mediaId ): ?ResolvedMedia
	{
		$media = Media::find( $mediaId );

		if ( null === $media ) {
			return null;
		}

		return new ResolvedMedia(
			path: Storage::disk( 'public' )->path( $media->file_path ),
			mime: $media->mime_type,
			altText: $media->alt_text,
			width: (int) $media->width,
			height: (int) $media->height,
		);
	}
}
```

| Property | Description |
|---|---|
| `path` | A readable local file path. |
| `mime` | The MIME type, such as `image/png`. |
| `altText` | The default alt text. Alt text set on the segment wins. |
| `width`, `height` | The size in pixels, or 0 when unknown. The package reads the real size from the file. |
| `temporary` | Whether the package deletes the file after the upload. |

When your files live on a remote disk such as S3, download the file to a temporary path and pass `temporary: true`, so the package deletes it once the upload ends:

```php
$path = tempnam( sys_get_temp_dir(), 'social' );
file_put_contents( $path, Storage::disk( 's3' )->get( $media->file_path ) );

return new ResolvedMedia(
	path: $path,
	mime: $media->mime_type,
	altText: $media->alt_text,
	temporary: true,
);
```

## Register it

Name the class in the config. A class string keeps `config:cache` working, and the class is made through the container, so its constructor can take dependencies:

```php
// config/social-media.php

'media' => [
	'resolver' => App\Social\MediaLibraryResolver::class,
],
```

Or register a closure, or a resolver instance, at runtime. It takes priority over the config. Register it in a service provider's `boot()` method, so queue workers have it too:

```php
// app/Providers/AppServiceProvider.php

use App\Models\Media;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

public function boot(): void
{
	SocialMedia::resolveMediaUsing( function ( int|string $mediaId ): ?ResolvedMedia {
		$media = Media::find( $mediaId );

		return null === $media ? null : new ResolvedMedia( $media->path(), $media->mime_type, $media->alt_text );
	} );
}
```

Pass null to `resolveMediaUsing()` to remove a runtime resolver and fall back to the config.

## What happens to the images

Before each upload, the package brings every image under the network's limits: file size, pixel count, longest side and GIF rules. It resizes and re-encodes in the same type with Imagick, or GD when Imagick isn't installed. It never converts one type to another. Rotated JPEGs come out upright. Every uploaded image goes without its EXIF, XMP, IPTC and text metadata, including one that already fits: its metadata is removed from a temporary copy without re-encoding, so GPS coordinates never leave your server. Your file is never modified.

If the resolver returns null for an item, or an image can't be brought under the limits, the target is skipped with a message and nothing is sent to it. If the resolver throws, the job fails and the target stays `pending`, and the reaper in `social-media:publish-due` sends it again once the post has been stuck for `stale_minutes`. To catch problems while the post is still being written, check the images when it's saved, as [Adding images](../usage/adding-images.md) shows.
