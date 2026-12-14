<?php

/**
 * PublishedPost value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

use Carbon\CarbonImmutable;

/**
 * A post the network accepted.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class PublishedPost
{
	/**
	 * Creates the published post.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference    $reference    The post on the network.
	 * @param  CarbonImmutable  $publishedAt  When the network says it was published.
	 */
	public function __construct(
		public PostReference $reference,
		public CarbonImmutable $publishedAt,
	) {
	}
}
