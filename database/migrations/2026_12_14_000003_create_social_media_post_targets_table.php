<?php

/**
 * Creates the social media post targets table.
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
	 * A target cascades with its post, but restricts deleting its account, so
	 * post history survives.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function up(): void
	{
		Schema::create( Tables::POST_TARGETS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->unsignedBigInteger( 'social_post_id' );
			$table->unsignedBigInteger( 'social_account_id' );
			$table->text( 'link' )->nullable();
			$table->json( 'link_preview' )->nullable();
			$table->string( 'status', 32 );
			$table->text( 'error' )->nullable();
			$table->string( 'error_kind', 32 )->nullable();
			$table->unsignedSmallInteger( 'attempts' )->default( 0 );
			$table->dateTime( 'publishing_started_at' )->nullable();
			$table->dateTime( 'retry_at' )->nullable();
			$table->dateTime( 'published_at' )->nullable();
			$table->dateTime( 'created_at' )->nullable();
			$table->dateTime( 'updated_at' )->nullable();

			$table->unique( [ 'social_post_id', 'social_account_id' ], 'sm_targets_post_account_unique' );
			$table->index( [ 'status', 'publishing_started_at' ], 'sm_targets_status_started_index' );
			$table->index( [ 'social_account_id', 'published_at' ], 'sm_targets_account_published_index' );

			$table->foreign( 'social_post_id', 'sm_targets_post_foreign' )
				->references( 'id' )
				->on( Tables::POSTS )
				->cascadeOnDelete();

			$table->foreign( 'social_account_id', 'sm_targets_account_foreign' )
				->references( 'id' )
				->on( Tables::ACCOUNTS )
				->restrictOnDelete();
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
		Schema::dropIfExists( Tables::POST_TARGETS );
	}
};
