<?php

/**
 * Creates the social media account metrics table.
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
		Schema::create( Tables::ACCOUNT_METRICS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->unsignedBigInteger( 'social_account_id' );
			$table->date( 'date' );
			$table->unsignedBigInteger( 'followers' )->nullable();
			$table->unsignedBigInteger( 'following' )->nullable();
			$table->unsignedBigInteger( 'posts' )->nullable();
			$table->dateTime( 'captured_at' );

			$table->unique( [ 'social_account_id', 'date' ], 'sm_account_metrics_account_date_unique' );
			$table->index( 'date', 'sm_account_metrics_date_index' );

			$table->foreign( 'social_account_id', 'sm_account_metrics_account_foreign' )
				->references( 'id' )
				->on( Tables::ACCOUNTS )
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
		Schema::dropIfExists( Tables::ACCOUNT_METRICS );
	}
};
