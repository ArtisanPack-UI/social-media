<?php

/**
 * TopPost value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;

/**
 * One published target in a top-posts ranking, with what a page needs to link to it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TopPost
{
	/**
	 * Creates the entry.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget        $target       The published target.
	 * @param  SocialAccount           $account      The account it was published to.
	 * @param  SocialPost              $post         The logical post.
	 * @param  SocialPostSegment|null  $segment      Its first segment: the post people see in their feeds.
	 * @param  SocialTargetMetric      $metric       Its latest synced totals.
	 * @param  int                     $engagement   The stored engagement the ranking sorts by.
	 * @param  string|null             $url          The post on the network, http(s) only. Null when the network gave none.
	 * @param  string|null             $sourceType   The host's source reference, as stored on the post.
	 * @param  string|null             $sourceId     The host's source record id.
	 * @param  CarbonImmutable         $publishedAt  When the target was published, in UTC.
	 */
	public function __construct(
		public SocialPostTarget $target,
		public SocialAccount $account,
		public SocialPost $post,
		public ?SocialPostSegment $segment,
		public SocialTargetMetric $metric,
		public int $engagement,
		public ?string $url,
		public ?string $sourceType,
		public ?string $sourceId,
		public CarbonImmutable $publishedAt,
	) {
	}
}
