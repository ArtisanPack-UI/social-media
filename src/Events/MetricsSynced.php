<?php

/**
 * MetricsSynced event.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Events;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Fired after an account's metrics are synced.
 *
 * A sync run fires it twice per account: once for the daily account snapshot
 * (`scope` ACCOUNT) and once for the totals of its recent posts (`scope`
 * TARGETS). A sync that fails doesn't fire it. Hosts use it to clear cached
 * dashboards.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MetricsSynced implements ShouldDispatchAfterCommit
{
	use SerializesModels;

	/**
	 * The scope of an account snapshot sync.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ACCOUNT = 'account';

	/**
	 * The scope of a post totals sync.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TARGETS = 'targets';

	/**
	 * Creates the event.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  string         $scope    What was synced: ACCOUNT or TARGETS.
	 * @param  int            $synced   How many rows were written: 1 for a snapshot, the number of targets otherwise.
	 */
	public function __construct(
		public SocialAccount $account,
		public string $scope,
		public int $synced,
	) {
	}
}
