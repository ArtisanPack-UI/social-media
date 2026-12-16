<?php

/**
 * SocialMedia facade.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Static access to the SocialMedia class.
 *
 * @method static \ArtisanPackUI\SocialMedia\Networks\NetworkRegistry networks() Gets the network driver registry.
 * @method static \ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator validator() Gets the content validator.
 * @method static \ArtisanPackUI\SocialMedia\Publishing\SocialPublisher publisher() Gets the publisher, which owns every status transition.
 * @method static \ArtisanPackUI\SocialMedia\Publishing\PublishingStatus status() Gets whether the scheduler and a queue worker are running.
 * @method static \ArtisanPackUI\SocialMedia\Metrics\MetricsAggregator metrics() Gets the analytics rollups, which read local tables only.
 * @method static \ArtisanPackUI\SocialMedia\Rendering\PostRenderer renderer() Gets the template renderer and its draft filters.
 * @method static void resolveMediaUsing( \Closure|\ArtisanPackUI\SocialMedia\Contracts\MediaResolver|null $resolver ) Registers the media resolver at runtime.
 * @method static \ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork fake( string $network = 'fake' ) Replaces a network with a fake for testing.
 *
 * @see \ArtisanPackUI\SocialMedia\SocialMedia
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SocialMedia extends Facade
{
	/**
	 * Gets the container binding the facade resolves.
	 *
	 * @since 1.0.0
	 *
	 * @return string The container binding.
	 */
	protected static function getFacadeAccessor(): string
	{
		return 'social-media';
	}
}
