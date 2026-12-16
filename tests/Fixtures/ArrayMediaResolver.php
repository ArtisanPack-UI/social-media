<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;

/**
 * A media resolver backed by a static map, for config-string tests.
 *
 * @since 1.0.0
 */
class ArrayMediaResolver implements MediaResolver
{
	/**
	 * The media, by id.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, ResolvedMedia>
	 */
	public static array $media = [];

	/**
	 * The ids asked for, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public static array $calls = [];

	/**
	 * Resolves a media id from the map.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string  $mediaId  The id.
	 *
	 * @return ResolvedMedia|null The media, or null.
	 */
	public function resolve( int|string $mediaId ): ?ResolvedMedia
	{
		self::$calls[] = (string) $mediaId;

		return self::$media[ (string) $mediaId ] ?? null;
	}
}
