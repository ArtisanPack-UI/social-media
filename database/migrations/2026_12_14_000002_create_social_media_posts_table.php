<?php

/**
 * Creates the social media posts table.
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
		Schema::create( Tables::POSTS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->string( 'source_type', 100 )->nullable();
			$table->string( 'source_id', 100 )->nullable();
			$table->string( 'status', 32 );
			$table->dateTime( 'scheduled_at' )->nullable();
			$table->string( 'created_by_user_id', 64 )->nullable();
			$table->string( 'language', 35 )->nullable();
			$table->dateTime( 'created_at' )->nullable();
			$table->dateTime( 'updated_at' )->nullable();

			$table->index( [ 'status', 'scheduled_at' ], 'sm_posts_status_scheduled_index' );
			$table->index( 'scheduled_at', 'sm_posts_scheduled_index' );
			$table->index( [ 'source_type', 'source_id' ], 'sm_posts_source_index' );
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
		Schema::dropIfExists( Tables::POSTS );
	}
};
