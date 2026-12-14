<?php

/**
 * SegmentStatus enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Enums;

/**
 * What the package knows about whether a segment exists on the network.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum SegmentStatus: string
{
	/**
	 * Never sent, or every attempt was definitely rejected. Safe to send.
	 *
	 * @since 1.0.0
	 */
	case Pending = 'pending';

	/**
	 * A send is in flight, or the last one ended ambiguously. The post may exist.
	 *
	 * @since 1.0.0
	 */
	case Publishing = 'publishing';

	/**
	 * The post exists on the network.
	 *
	 * @since 1.0.0
	 */
	case Published = 'published';

	/**
	 * The package gave up on this segment.
	 *
	 * @since 1.0.0
	 */
	case Failed = 'failed';
}
