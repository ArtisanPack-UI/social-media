<?php

/**
 * TargetStatus enum.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Enums;

/**
 * The status of one account target of a post.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
enum TargetStatus: string
{
	/**
	 * Waiting to be sent, or to be retried.
	 *
	 * @since 1.0.0
	 */
	case Pending = 'pending';

	/**
	 * A send is in flight.
	 *
	 * @since 1.0.0
	 */
	case Publishing = 'publishing';

	/**
	 * Every segment published.
	 *
	 * @since 1.0.0
	 */
	case Published = 'published';

	/**
	 * Gave up. `error` and `error_kind` say why.
	 *
	 * @since 1.0.0
	 */
	case Failed = 'failed';

	/**
	 * Failed send-time validation and was never sent.
	 *
	 * @since 1.0.0
	 */
	case Skipped = 'skipped';
}
