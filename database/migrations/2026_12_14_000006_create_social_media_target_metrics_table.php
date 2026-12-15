<?php

/**
 * Creates the social media target metrics table.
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
		Schema::create( Tables::TARGET_METRICS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->unsignedBigInteger( 'social_post_target_id' );
			$table->unsignedBigInteger( 'likes' )->nullable();
			$table->unsignedBigInteger( 'reposts' )->nullable();
			$table->unsignedBigInteger( 'replies' )->nullable();
			$table->unsignedBigInteger( 'quotes' )->nullable();
			$table->unsignedBigInteger( 'notes' )->nullable();
			$table->unsignedBigInteger( 'engagement' )->default( 0 );
			$table->dateTime( 'synced_at' );

			$table->unique( 'social_post_target_id', 'sm_target_metrics_target_unique' );
			$table->index( 'synced_at', 'sm_target_metrics_synced_index' );

			$table->foreign( 'social_post_target_id', 'sm_target_metrics_target_foreign' )
				->references( 'id' )
				->on( Tables::POST_TARGETS )
				->cascadeOnDelete();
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
		Schema::dropIfExists( Tables::TARGET_METRICS );
	}
};
