<?php

/**
 * SyncMetricsCommand.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Console\Commands;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Jobs\SyncAccountMetrics;
use ArtisanPackUI\SocialMedia\Jobs\SyncTargetMetrics;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSettings;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Illuminate\Console\Command;
use Throwable;

/**
 * The hourly command that copies network metrics into the package's tables.
 *
 * Schedule it once an hour in the host application:
 *
 *     Schedule::command( 'social-media:sync-metrics' )->hourly();
 *
 * It queues a SyncAccountMetrics and a SyncTargetMetrics job per `connected`
 * account, each delayed by the account's jitter (up to
 * `social-media.metrics.jitter_seconds`) so the accounts don't all call
 * their networks at the top of the hour. An account's jitter stays the same
 * from run to run. While the publishing gate is closed, nothing is queued.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SyncMetricsCommand extends Command
{
	/**
	 * The command's signature.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $signature = 'social-media:sync-metrics';

	/**
	 * The command's description.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $description = 'Queue a metrics sync for every connected social account';

	/**
	 * Gets an account's delay, which stays the same from run to run.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  int            $jitter   The longest delay, in seconds.
	 *
	 * @return int The delay, from 0 to $jitter seconds.
	 *
	 * @internal
	 */
	public static function jitterFor( SocialAccount $account, int $jitter ): int
	{
		if ( $jitter <= 0 ) {
			return 0;
		}

		return crc32( 'social-media:metrics:' . $account->getKey() ) % ( $jitter + 1 );
	}

	/**
	 * Runs the command.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate   $gate      The host's publishing gate.
	 * @param  MetricsSettings  $settings  The metrics config.
	 *
	 * @return int The exit code.
	 */
	public function handle( PublishingGate $gate, MetricsSettings $settings ): int
	{
		$decision = $gate->check();

		if ( ! $decision->isOpen() ) {
			$this->components->warn( __( 'Publishing is paused, so no metrics were synced: :reason', [ 'reason' => (string) $decision->reason() ] ) );

			return self::SUCCESS;
		}

		$jitter = $settings->jitterSeconds();
		$queued = 0;

		SocialAccount::query()
			->where( 'status', AccountStatus::Connected->value )
			->lazyById( 100 )
			->each( function ( SocialAccount $account ) use ( $jitter, &$queued ): void {
				$delay = static::jitterFor( $account, $jitter );

				try {
					SyncAccountMetrics::dispatch( $account )->delay( $delay );
					SyncTargetMetrics::dispatch( $account )->delay( $delay );
				} catch ( Throwable $exception ) {
					report( $exception );

					return;
				}

				$queued++;
			} );

		$this->components->info( trans_choice( 'Queued a metrics sync for :count account.|Queued metrics syncs for :count accounts.', $queued ) );

		return self::SUCCESS;
	}
}
