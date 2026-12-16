<?php

/**
 * MediaResolver contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Contracts;

use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

/**
 * Turns a host media id into a local file the package can upload.
 *
 * The package stores only the host's media id on a segment, so it works with
 * any media library. Configure the resolver as a class string in
 * `social-media.media.resolver`, which keeps `config:cache` working, or
 * register a closure at runtime with `SocialMedia::resolveMediaUsing()`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface MediaResolver
{
	/**
	 * Resolves a media item to a readable local file.
	 *
	 * A resolver backed by a remote disk downloads the file to a temporary
	 * path and flags it `temporary`, and the package deletes it after the
	 * upload.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string  $mediaId  The host's media id, as stored on the segment.
	 *
	 * @return ResolvedMedia|null The file, or null when the media item no longer exists. The target is then skipped with a message.
	 */
	public function resolve( int|string $mediaId ): ?ResolvedMedia;
}
