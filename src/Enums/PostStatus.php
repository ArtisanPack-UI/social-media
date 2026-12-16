<?php

/**
 * PostStatus enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Enums;

/**
 * The status of a post. Transitions are defined in decision record 0003.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum PostStatus: string
{
	/**
	 * Being written. Not due.
	 *
	 * @since 1.0.0
	 */
	case Draft = 'draft';

	/**
	 * Due at `scheduled_at`.
	 *
	 * @since 1.0.0
	 */
	case Scheduled = 'scheduled';

	/**
	 * Waiting for the host to release it when its content goes live.
	 *
	 * @since 1.0.0
	 */
	case Held = 'held';

	/**
	 * Claimed and being sent to its targets.
	 *
	 * @since 1.0.0
	 */
	case Publishing = 'publishing';

	/**
	 * Every target published.
	 *
	 * @since 1.0.0
	 */
	case Published = 'published';

	/**
	 * Some segments published and some targets failed or were skipped.
	 *
	 * @since 1.0.0
	 */
	case Partial = 'partial';

	/**
	 * No segment of any target published.
	 *
	 * @since 1.0.0
	 */
	case Failed = 'failed';

	/**
	 * Not sent within the grace window after it was due.
	 *
	 * @since 1.0.0
	 */
	case Missed = 'missed';

	/**
	 * Canceled before it was sent.
	 *
	 * @since 1.0.0
	 */
	case Canceled = 'canceled';
}
