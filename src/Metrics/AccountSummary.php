<?php

/**
 * AccountSummary value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Carbon\CarbonImmutable;

/**
 * One account's follower count, follower growth and posts sent over a period.
 *
 * A count the network doesn't report, or that hasn't been synced yet, is
 * `null`, never 0.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class AccountSummary
{
	/**
	 * Creates the summary.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount         $account           The account.
	 * @param  int|null              $followers         The followers on the period's last day, from the latest snapshot on or before it.
	 * @param  CarbonImmutable|null  $followersOn       The UTC day of the snapshot `$followers` comes from.
	 * @param  int|null              $followersAtStart  The followers just before the period: the latest snapshot before its first day, or else the earliest within it.
	 * @param  int|null              $growth            `$followers` minus `$followersAtStart`, which can be negative. Null when either is.
	 * @param  int                   $postsSent         How many posts the account published in the period. A thread counts once.
	 */
	public function __construct(
		public SocialAccount $account,
		public ?int $followers,
		public ?CarbonImmutable $followersOn,
		public ?int $followersAtStart,
		public ?int $growth,
		public int $postsSent,
	) {
	}
}
