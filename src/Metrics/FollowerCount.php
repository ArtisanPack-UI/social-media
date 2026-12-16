<?php

/**
 * FollowerCount value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use Carbon\CarbonImmutable;

/**
 * One point of an account's follower time series.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class FollowerCount
{
	/**
	 * Creates the point.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonImmutable  $date       The UTC day, at midnight.
	 * @param  int              $followers  The followers at that day's latest sync.
	 */
	public function __construct(
		public CarbonImmutable $date,
		public int $followers,
	) {
	}
}
