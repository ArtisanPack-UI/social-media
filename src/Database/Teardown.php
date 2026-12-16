<?php

/**
 * Teardown service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database;

use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;
use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the package's data for a host that's uninstalling it.
 *
 * run() revokes every account's credentials, best effort (AccountRevoker,
 * which skips the revoke while the publishing gate is closed), then drops
 * Tables::all() in the order it returns, children first, then deletes the
 * package's rows from the `migrations` table so a later `migrate` creates
 * the tables again. Running it twice does nothing more. Published copies of
 * the migrations are listed in the report for the host to delete.
 *
 * Run it with queue workers stopped and the application in maintenance mode:
 * it doesn't lock out a reconnect or refresh that saves new credentials while
 * it runs, and those would be dropped without being revoked.
 *
 * Migration rows are matched by the package's migration file names with any
 * date prefix, so copies published with `vendor:publish` are found too.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class Teardown
{
	/**
	 * Creates the teardown.
	 *
	 * @since 1.0.0
	 *
	 * @param  AccountRevoker  $revoker  The credential revoker.
	 */
	public function __construct( protected AccountRevoker $revoker )
	{
	}

	/**
	 * Revokes credentials, drops the tables and forgets the migrations.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool  $revoke  Whether to revoke credentials first.
	 *
	 * @return TeardownReport What was done.
	 */
	public function run( bool $revoke = true ): TeardownReport
	{
		$revocation = $revoke ? $this->revoke() : null;

		return new TeardownReport( $revocation, $this->dropTables(), $this->forgetMigrations(), $this->publishedMigrations() );
	}

	/**
	 * Revokes every account's credentials, the first step of run().
	 *
	 * Callers running the steps themselves can show the report before any
	 * table is dropped, so accounts that still need attention are known even
	 * if a later step fails.
	 *
	 * @since 1.0.0
	 *
	 * @return RevocationReport|null The revocation, or null when there's no accounts table.
	 */
	public function revoke(): ?RevocationReport
	{
		return Schema::hasTable( Tables::ACCOUNTS ) ? $this->revoker->revokeAll() : null;
	}

	/**
	 * Finds published copies of the package's migrations in the host's migrations folder.
	 *
	 * Their `migrations` rows are deleted with the package's, so once the
	 * package is removed the next `migrate` would run them and fail on the
	 * missing package classes. The host must delete them.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $directory  The folder to search, or null for `database_path( 'migrations' )`.
	 *
	 * @return list<string> The files' paths.
	 */
	public function publishedMigrations( ?string $directory = null ): array
	{
		$files = glob( ( $directory ?? database_path( 'migrations' ) ) . '/*.php' );

		if ( false === $files ) {
			return [];
		}

		$names = self::migrationNames();

		return array_values( array_filter(
			$files,
			static fn ( string $file ): bool => in_array( (string) preg_replace( '/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename( $file, '.php' ) ), $names, true ),
		) );
	}

	/**
	 * Drops every package table that exists, in Tables::all() order.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> The tables dropped.
	 */
	public function dropTables(): array
	{
		$dropped = [];

		foreach ( Tables::all() as $table ) {
			if ( ! Schema::hasTable( $table ) ) {
				continue;
			}

			Schema::drop( $table );

			$dropped[] = $table;
		}

		return $dropped;
	}

	/**
	 * Deletes the package's rows from the `migrations` table.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> The migration names deleted.
	 */
	public function forgetMigrations(): array
	{
		$repository = $this->repository();

		if ( ! $repository->repositoryExists() ) {
			return [];
		}

		$patterns = array_map(
			static fn ( string $name ): string => '/^(?:\d{4}_\d{2}_\d{2}_\d{6}_)?' . preg_quote( $name, '/' ) . '$/',
			self::migrationNames(),
		);

		$forgotten = [];

		foreach ( $repository->getRan() as $migration ) {
			foreach ( $patterns as $pattern ) {
				if ( 1 === preg_match( $pattern, (string) $migration ) ) {
					$repository->delete( (object) [ 'migration' => $migration ] );

					$forgotten[] = (string) $migration;

					break;
				}
			}
		}

		return $forgotten;
	}

	/**
	 * Gets the package's migration names without their date prefixes.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> The file names without the `.php` extension or date prefix.
	 */
	public static function migrationNames(): array
	{
		$files = glob( dirname( __DIR__, 2 ) . '/database/migrations/*.php' );

		return array_values( array_map(
			static fn ( string $file ): string => (string) preg_replace( '/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename( $file, '.php' ) ),
			false === $files ? [] : $files,
		) );
	}

	/**
	 * Gets the migration repository, on the default connection.
	 *
	 * @since 1.0.0
	 *
	 * @return MigrationRepositoryInterface The repository.
	 */
	protected function repository(): MigrationRepositoryInterface
	{
		$repository = app( 'migration.repository' );

		$repository->setSource( null );

		return $repository;
	}
}
