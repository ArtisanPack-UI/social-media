<?php

/**
 * TeardownReport.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database;

use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;

/**
 * What Teardown did.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TeardownReport
{
	/**
	 * Creates the report.
	 *
	 * @since 1.0.0
	 *
	 * @param  RevocationReport|null  $revocation           The revocation, or null when it wasn't attempted (asked not to, or no accounts table).
	 * @param  list<string>           $droppedTables        The tables that existed and were dropped, in drop order.
	 * @param  list<string>           $forgottenMigrations  The `migrations` rows deleted.
	 * @param  list<string>           $publishedMigrations  Paths of published copies of the migrations, which the host must delete before removing the package.
	 */
	public function __construct(
		public ?RevocationReport $revocation,
		public array $droppedTables,
		public array $forgottenMigrations,
		public array $publishedMigrations = [],
	) {
	}
}
