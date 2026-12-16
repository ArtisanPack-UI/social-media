<?php

/**
 * RefreshAccountsCommand.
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
use ArtisanPackUI\SocialMedia\Jobs\RefreshAccountAuth;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * The daily command that checks every connected account's credentials.
 *
 * Schedule it once a day in the host application:
 *
 *     Schedule::command( 'social-media:refresh-accounts' )->daily();
 *
 * It queues a RefreshAccountAuth job per `connected` account. Each job
 * refreshes credentials that are about to expire, which keeps long-lived
 * refresh tokens in use, verifies them, and moves accounts the network
 * refuses to `reconnect_required`. While the publishing gate is closed,
 * nothing is queued: a refresh would spend refresh tokens a production copy
 * of the site still holds.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RefreshAccountsCommand extends Command
{
	/**
	 * The command's signature.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $signature = 'social-media:refresh-accounts';

	/**
	 * The command's description.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $description = 'Queue a credential health check, with a refresh where due, for every connected social account';

	/**
	 * Runs the command.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate  $gate  The host's publishing gate.
	 *
	 * @return int The exit code.
	 */
	public function handle( PublishingGate $gate ): int
	{
		$decision = $gate->check();

		if ( ! $decision->isOpen() ) {
			$this->components->warn( __( 'Publishing is paused, so no credentials were checked: :reason', [ 'reason' => (string) $decision->reason() ] ) );

			return self::SUCCESS;
		}

		$queued = 0;

		SocialAccount::query()
			->where( 'status', AccountStatus::Connected->value )
			->lazyById( 100 )
			->each( function ( SocialAccount $account ) use ( &$queued ): void {
				try {
					Bus::dispatch( new RefreshAccountAuth( $account ) );
				} catch ( Throwable $exception ) {
					report( $exception );

					return;
				}

				$queued++;
			} );

		$this->components->info( trans_choice( 'Queued :count account check.|Queued :count account checks.', $queued ) );

		return self::SUCCESS;
	}
}
