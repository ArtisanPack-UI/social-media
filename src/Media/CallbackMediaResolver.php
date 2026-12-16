<?php

/**
 * CallbackMediaResolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use Closure;
use UnexpectedValueException;

/**
 * A media resolver backed by a closure, as registered with `SocialMedia::resolveMediaUsing()`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class CallbackMediaResolver implements MediaResolver
{
	/**
	 * Creates the resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure( int|string ): (ResolvedMedia|null)  $callback  Resolves a media id.
	 */
	public function __construct( protected Closure $callback )
	{
	}

	/**
	 * Resolves a media item through the closure.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string  $mediaId  The host's media id.
	 *
	 * @throws UnexpectedValueException When the closure returns something other than ResolvedMedia or null.
	 *
	 * @return ResolvedMedia|null The file, or null when the media item no longer exists.
	 */
	public function resolve( int|string $mediaId ): ?ResolvedMedia
	{
		$resolved = ( $this->callback )( $mediaId );

		if ( null !== $resolved && ! $resolved instanceof ResolvedMedia ) {
			throw new UnexpectedValueException( sprintf( 'The media resolver closure must return %s or null.', ResolvedMedia::class ) );
		}

		return $resolved;
	}
}
