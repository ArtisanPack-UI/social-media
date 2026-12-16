<?php

/**
 * Main SocialMedia class.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia;

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Media\MediaResolvers;
use ArtisanPackUI\SocialMedia\Metrics\MetricsAggregator;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use ArtisanPackUI\SocialMedia\Rendering\PostRenderer;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Closure;

/**
 * Entry point for the social media package, reached through the SocialMedia facade.
 *
 * Its public methods arrive with the issues that need them; the media resolver
 * comes with #13.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SocialMedia
{
	/**
	 * Creates the entry point.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkRegistry  $networks  The network driver registry.
	 */
	public function __construct( protected NetworkRegistry $networks )
	{
	}

	/**
	 * Gets the network driver registry, for resolving drivers or registering new ones.
	 *
	 * @since 1.0.0
	 *
	 * @return NetworkRegistry The registry.
	 */
	public function networks(): NetworkRegistry
	{
		return $this->networks;
	}

	/**
	 * Gets the publisher, the only place post, target and segment statuses change.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialPublisher The publisher.
	 */
	public function publisher(): SocialPublisher
	{
		return app( SocialPublisher::class );
	}

	/**
	 * Gets whether the scheduler and a queue worker are running, from the stamps `social-media:publish-due` keeps.
	 *
	 * @since 1.0.0
	 *
	 * @return PublishingStatus The status.
	 */
	public function status(): PublishingStatus
	{
		return app( PublishingStatus::class );
	}

	/**
	 * Gets the rollups analytics pages and dashboard widgets read. They read local tables only.
	 *
	 * @since 1.0.0
	 *
	 * @return MetricsAggregator The aggregator.
	 */
	public function metrics(): MetricsAggregator
	{
		return app( MetricsAggregator::class );
	}

	/**
	 * Gets the renderer that turns a template and variables into a draft per network, and holds the host's draft filters.
	 *
	 * @since 1.0.0
	 *
	 * @return PostRenderer The renderer.
	 */
	public function renderer(): PostRenderer
	{
		return app( PostRenderer::class );
	}

	/**
	 * Registers the media resolver at runtime, ahead of the `social-media.media.resolver` config. Null removes it.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure|MediaResolver|null  $resolver  A closure that takes a media id and returns ResolvedMedia or null, or a resolver.
	 *
	 * @return void
	 */
	public function resolveMediaUsing( Closure|MediaResolver|null $resolver ): void
	{
		app( MediaResolvers::class )->using( $resolver );
	}

	/**
	 * Gets the validator that checks a target's content against its network's capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @return ContentValidator The validator.
	 */
	public function validator(): ContentValidator
	{
		return new ContentValidator( $this->networks );
	}

	/**
	 * Replaces a network with a FakeSocialNetwork for testing, and returns the fake.
	 *
	 * Every account on that network then gets a fake client that records its
	 * calls and makes no HTTP requests.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network  The network key, such as `mastodon`.
	 *
	 * @return FakeSocialNetwork The fake.
	 */
	public function fake( string $network = FakeSocialNetwork::DEFAULT_NETWORK ): FakeSocialNetwork
	{
		return FakeSocialNetwork::swap( $network, $this->networks );
	}
}
