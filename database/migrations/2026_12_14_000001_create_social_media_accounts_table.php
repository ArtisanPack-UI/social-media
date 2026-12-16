<?php

/**
 * Creates the social media accounts table.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
	/**
	 * Runs the migration.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create( Tables::ACCOUNTS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->string( 'network', 32 );
			$table->string( 'external_id', 255 );
			$table->string( 'handle', 255 )->nullable();
			$table->string( 'display_name', 255 )->nullable();
			$table->text( 'avatar_url' )->nullable();
			$table->text( 'profile_url' )->nullable();
			$table->string( 'instance_url', 255 )->nullable();
			$table->text( 'auth' )->nullable();
			$table->char( 'credential_key', 64 );
			$table->string( 'status', 32 );
			$table->text( 'status_message' )->nullable();
			$table->json( 'metadata' )->nullable();
			$table->dateTime( 'connected_at' );
			$table->dateTime( 'last_verified_at' )->nullable();
			$table->dateTime( 'created_at' )->nullable();
			$table->dateTime( 'updated_at' )->nullable();

			$table->unique( [ 'network', 'external_id' ], 'sm_accounts_network_external_unique' );
			$table->index( 'credential_key', 'sm_accounts_credential_key_index' );
		} );
	}

	/**
	 * Reverses the migration.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function down(): void
	{
		Schema::dropIfExists( Tables::ACCOUNTS );
	}
};
