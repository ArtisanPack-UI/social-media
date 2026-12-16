<?php

/**
 * MediaResolvers registry.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Finds the host's media resolver.
 *
 * A closure registered at runtime with `SocialMedia::resolveMediaUsing()`
 * wins. Otherwise the class named in `social-media.media.resolver` is made
 * through the container. With neither, there's no resolver, and a target
 * with images fails validation.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class MediaResolvers
{
	/**
	 * The config key that names the resolver class.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const CONFIG_KEY = 'social-media.media.resolver';

	/**
	 * The resolver registered at runtime, if any.
	 *
	 * @since 1.0.0
	 *
	 * @var MediaResolver|null
	 */
	protected ?MediaResolver $runtime = null;

	/**
	 * Creates the registry.
	 *
	 * @since 1.0.0
	 *
	 * @param  Container  $container  Makes the configured resolver class.
	 */
	public function __construct( protected Container $container )
	{
	}

	/**
	 * Registers a resolver at runtime, ahead of the configured class. Null removes it.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure|MediaResolver|null  $resolver  A closure that takes a media id and returns ResolvedMedia or null, or a resolver.
	 *
	 * @return void
	 */
	public function using( Closure|MediaResolver|null $resolver ): void
	{
		$this->runtime = $resolver instanceof Closure ? new CallbackMediaResolver( $resolver ) : $resolver;
	}

	/**
	 * Gets the resolver: the runtime one, else the configured class.
	 *
	 * @since 1.0.0
	 *
	 * @throws InvalidArgumentException When the config names something that isn't a MediaResolver.
	 *
	 * @return MediaResolver|null The resolver, or null when none is configured.
	 */
	public function resolver(): ?MediaResolver
	{
		if ( null !== $this->runtime ) {
			return $this->runtime;
		}

		$class = config( self::CONFIG_KEY );

		if ( null === $class || '' === $class ) {
			return null;
		}

		$resolver = is_string( $class ) && class_exists( $class ) ? $this->container->make( $class ) : null;

		if ( ! $resolver instanceof MediaResolver ) {
			throw new InvalidArgumentException( sprintf(
				'The %s config must name a class that implements %s.',
				self::CONFIG_KEY,
				MediaResolver::class,
			) );
		}

		return $resolver;
	}
}
