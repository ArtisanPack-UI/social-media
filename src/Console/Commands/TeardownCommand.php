<?php

/**
 * TeardownCommand.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Console\Commands;

use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Database\Teardown;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Support\Translations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The command a host runs before removing the package.
 *
 *     php artisan social-media:teardown
 *
 * It revokes every connected account's credentials where the network allows
 * it (Mastodon tokens, Bluesky sessions; Tumblr has no revoke), drops the
 * package's tables and deletes their `migrations` rows. Revocation is best
 * effort: a network that can't be reached is reported and teardown goes on.
 * While the publishing gate is closed, nothing is revoked and the tables are
 * still dropped. It asks for confirmation unless `--force` is given, saying
 * first whether credentials will be revoked. It warns about access it
 * couldn't revoke and about published migrations the host must delete.
 *
 * The publishing gate is read once, before asking: when it's closed nothing
 * is revoked for the whole run, even if it opens meanwhile. Revocation
 * results are written before any table is dropped. Run it with queue
 * workers stopped and the application in maintenance mode, so no reconnect
 * saves credentials that would be dropped unrevoked.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TeardownCommand extends Command
{
	/**
	 * The command's signature.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $signature = 'social-media:teardown
		{--force : Run without asking for confirmation}
		{--skip-revoke : Drop the tables without revoking any credentials}';

	/**
	 * The command's description.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $description = 'Revoke social account credentials and drop the social media tables, before uninstalling the package';

	/**
	 * Runs the command.
	 *
	 * @since 1.0.0
	 *
	 * @param  Teardown        $teardown  The teardown.
	 * @param  PublishingGate  $gate      The publishing gate, read once: a gate closed now keeps revocation off for the whole run.
	 *
	 * @return int The exit code.
	 */
	public function handle( Teardown $teardown, PublishingGate $gate ): int
	{
		$revoke     = ! $this->option( 'skip-revoke' );
		$gateReason = null;

		if ( $revoke ) {
			$decision = $gate->check();

			if ( ! $decision->isOpen() ) {
				$revoke     = false;
				$gateReason = (string) $decision->reason();
			}
		}

		if ( ! $this->option( 'force' ) && ! $this->confirm( $this->confirmationQuestion( $revoke, $gateReason ) ) ) {
			$this->components->warn( Translations::line( 'Teardown canceled.' ) );

			return self::FAILURE;
		}

		if ( null !== $gateReason ) {
			$this->components->warn( Translations::line( 'Publishing is paused, so no credentials were revoked: :reason', [ 'reason' => $gateReason ] ) );
		}

		$revocation = $revoke ? $teardown->revoke() : null;

		if ( null !== $revocation ) {
			$this->reportRevocation( $revocation );
		}

		$dropped   = $teardown->dropTables();
		$forgotten = $teardown->forgetMigrations();
		$published = $teardown->publishedMigrations();

		$this->components->info( Translations::choice( 'Dropped :count table.|Dropped :count tables.', count( $dropped ) ) . ' ' . Translations::choice( 'Deleted :count migration record.|Deleted :count migration records.', count( $forgotten ) ) );

		if ( [] !== $published ) {
			$this->components->warn( Translations::line( 'Delete these published migrations before removing the package, or the next migrate will fail:' ) );
			$this->components->bulletList( $published );
		}

		return self::SUCCESS;
	}

	/**
	 * Builds the confirmation question, saying what will happen to credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool         $revoke      Whether credentials are to be revoked.
	 * @param  string|null  $gateReason  The publishing gate's reason, when it's closed.
	 *
	 * @return string The question.
	 */
	protected function confirmationQuestion( bool $revoke, ?string $gateReason ): string
	{
		$question = Translations::line( 'This deletes every social account, post and metric the package stores.' );
		$accounts = Schema::hasTable( Tables::ACCOUNTS ) ? SocialAccount::query()->count() : 0;

		if ( 0 === $accounts ) {
			return $question . ' ' . Translations::line( 'Continue?' );
		}

		$credentials = match ( true ) {
			null !== $gateReason => Translations::line( 'Publishing is paused, so credentials will not be revoked: :reason', [ 'reason' => $gateReason ] ),
			! $revoke            => Translations::line( 'Credentials will not be revoked (--skip-revoke).' ),
			default              => Translations::line( 'Credentials will be revoked on the networks that allow it, calling them now. Pass --skip-revoke on a copy of a production database.' ),
		};

		return implode( ' ', [
			$question,
			Translations::choice( 'It holds :count account.|It holds :count accounts.', $accounts ),
			$credentials,
			Translations::line( 'Continue?' ),
		] );
	}

	/**
	 * Writes what the revocation did, and which access may still be live.
	 *
	 * @since 1.0.0
	 *
	 * @param  RevocationReport  $revocation  The revocation.
	 *
	 * @return void
	 */
	protected function reportRevocation( RevocationReport $revocation ): void
	{
		if ( $revocation->gateClosed() ) {
			$this->components->warn( [] === $revocation->revoked
				? Translations::line( 'Publishing is paused, so no credentials were revoked: :reason', [ 'reason' => (string) $revocation->gateClosedReason ] )
				: Translations::line( 'Publishing is paused, so not all credentials were revoked: :reason', [ 'reason' => (string) $revocation->gateClosedReason ] ) );
		}

		$this->components->info( Translations::choice( 'Revoked credentials for :count account.|Revoked credentials for :count accounts.', count( $revocation->revoked ) ) );

		foreach ( $revocation->failed as $accountId => $message ) {
			$this->components->warn( Translations::line( 'Account :id could not be revoked: :message', [ 'id' => $accountId, 'message' => $message ] ) );
		}

		foreach ( $revocation->skippedByReason() as $reason => $count ) {
			$skipped = match ( $reason ) {
				RevocationReport::SKIPPED_NOTHING_TO_REVOKE => Translations::choice( 'Skipped :count account with nothing the package could revoke (a network with no revoke such as Tumblr, no token, or a session the network refused).|Skipped :count accounts with nothing the package could revoke (a network with no revoke such as Tumblr, no token, or a session the network refused).', $count ),
				RevocationReport::SKIPPED_UNREADABLE        => Translations::choice( 'Skipped :count account whose credentials can\'t be decrypted.|Skipped :count accounts whose credentials can\'t be decrypted.', $count ),
				RevocationReport::SKIPPED_UNKNOWN_NETWORK   => Translations::choice( 'Skipped :count account on a network that is no longer registered.|Skipped :count accounts on a network that is no longer registered.', $count ),
				default                                     => Translations::choice( 'Skipped :count account (:reason).|Skipped :count accounts (:reason).', $count, [ 'reason' => $reason ] ),
			};

			$this->components->warn( $skipped . ' ' . Translations::line( 'Their access may still be live: remove the app in each network\'s settings.' ) );
		}

		if ( [] !== $revocation->revokedOn( Network::BLUESKY ) ) {
			$this->components->warn( Translations::line( 'Bluesky sessions were ended, but app passwords stay valid until deleted in Bluesky\'s settings.' ) );
		}
	}
}
