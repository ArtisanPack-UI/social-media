---
title: Adding Images
menu_order: 70
meta_description: Attach images from your media library to a post's segments, with alt text, and check them against each network's limits.
---

# Adding Images

A segment can carry images. The package stores only your media library's id for each image, and asks your media resolver for the file when it sends. Before uploading, it brings each image under the network's size limits.

> **Note:** Images need a media resolver. Without one, a target with images fails validation with `media_resolver_missing`. See [Media resolver](../installation/media-resolver.md).

## Attach images to a segment

Give a segment a `media` list. Each item is an image with your media id and, optionally, alt text:

```php
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$post = SocialPost::create();

$post->addTarget( $account, [
	[
		'body'  => 'Our first loaf of the season.',
		'media' => [
			[
				'kind'     => 'image',
				'media_id' => $photo->id,
				'alt_text' => 'A round sourdough loaf with a dark, blistered crust.',
			],
		],
	],
] );
```

| Key | Required | Description |
|---|---|---|
| `kind` | Yes | Always `image`. Other kinds fail validation with `media_type_unsupported`. |
| `media_id` | Yes | Your media id, as a string or integer. It's passed to your resolver as stored. |
| `alt_text` | No | The image's description. When it's missing or blank, the resolver's default alt text is used. |

The same shape works with `setSegments()`, and each segment of a [thread](threads.md) has its own images.

## Network limits

Each network has its own limits. The package reads them from the network's capabilities, and for Mastodon from the account's server:

| Network | Images per post | Image types | Size | Alt text |
|---|---|---|---|---|
| Mastodon | 4 by default, or the server's limit | The server's image types (JPEG, PNG, GIF and WebP by default) | 16 MB and 33,177,600 pixels by default, or the server's limits | 1,500 characters by default, or the server's limit |
| Bluesky | 4 | JPEG, PNG, WebP, GIF | 2,000,000 bytes, 4,000 pixels per side | 2,000 characters |
| Tumblr | 30 | JPEG, PNG, WebP, GIF | 10 MB (5 MB for GIFs), 100 megapixels, 10,000 pixels per side | 4,096 characters |

To read the limits for an account in code, use its capabilities:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$capabilities = SocialMedia::networks()->driver( $account->network )->capabilities( $account );

$capabilities->media->maxItems;
$capabilities->media->images->mimeTypes;
$capabilities->media->altText->maxLength;
```

All three networks accept a post with images and no text.

## How images are prepared

When a target is sent, each image is resolved to a file and checked:

- An image that already fits is uploaded at its original quality and size, but never with its metadata. EXIF and XMP blocks (GPS coordinates, camera serial numbers, capture times), IPTC data, JPEG comments, PNG text chunks and WebP `EXIF`/`XMP ` chunks are removed from a temporary copy without re-encoding, so location data never leaves your server. ICC color profiles are kept. A JPEG's EXIF orientation is kept in a minimal EXIF block that holds nothing else, so a turned photo still shows upright. GIFs carry no location metadata and are left alone.
- One that's too large is scaled down to the pixel and per-side limits, then re-encoded in its own type, lowering JPEG and WebP quality before the size, until it fits.
- A JPEG with an EXIF rotation is re-encoded upright, so it shows the same way everywhere. Re-encoded files carry no metadata.
- A file whose structure is damaged in a way the metadata remover can't read is re-encoded instead, which drops its metadata too. Only when neither Imagick nor GD can handle the type is such a file uploaded unchanged.
- Types are never converted. An image in a type the network doesn't accept is `media_type_unsupported`, and one that can't be made small enough is `media_too_large`. The type is read from the file itself.
- An image whose header declares more than 100 megapixels, or a GIF whose frames add up to more than 400 megapixels, is `media_too_large` before it's opened, whatever the network's limits. A small file can declare huge dimensions or thousands of frames (a decompression bomb), and decoding it would exhaust the worker's memory. GD also refuses a decode that would need more than 2 GiB when PHP has no memory limit (`memory_limit = -1`), and Imagick reads only the format the file was checked to be, so a file it would read as SVG, PDF or another format is refused.

Imagick is used when it's installed and handles the type, otherwise GD. GD keeps only the first frame of an animated GIF, so animated GIFs over the limits need Imagick.

If an image can't be used when the target is sent, for example because it was deleted, the target is skipped with a message and the other targets still go out. Temporary files are deleted once the send ends. Your resolver's own file is never modified.

## Check images before sending

`validateTarget()` and `validate()` check the number of images, their kind and their alt text, but don't open the files. `validateMedia()` resolves and prepares each image the way a send would, so it also catches missing files and images that can't be made small enough:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;

$capabilities = SocialMedia::networks()->driver( $account->network )->capabilities( $account );

$violations = SocialMedia::validator()->validateMedia( $capabilities, [
	[ 'body' => $body, 'media' => $media ],
] );
```

It reports `media_resolver_missing`, `media_not_found`, `media_type_unsupported`, `media_too_large`, and problems with the resolver's default alt text. Because it reads and may resize the files, run it when the user saves or schedules, not on every keystroke.

It also reports `alt_text_missing` for each image that ends up with no alt text, from the segment or the resolver, on a network that supports alt text. That violation doesn't block the post, so the image is still sent without a description. Show it as a prompt next to the image, so the editor can describe it for people using screen readers.

## Images and link cards

On Bluesky, a post can show images or a link card, not both. When the first segment has images, the card is dropped and validation reports `link_card_dropped`, which doesn't block the post. Tumblr sends both. Mastodon builds its own preview from the URL in the text.

A link card's thumbnail is a separate image: set `image_media_id` in the target's `link_preview`. See [Links and link cards](publishing-posts.md#links-and-link-cards).

The `MediaResolver` contract and `ResolvedMedia` are listed in the [rendering and media reference](../reference/rendering-and-media.md#media).
