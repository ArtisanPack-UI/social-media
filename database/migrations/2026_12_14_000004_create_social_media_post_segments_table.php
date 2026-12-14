<?php

/**
 * Creates the social media post segments table.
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
		Schema::create( Tables::POST_SEGMENTS, function ( Blueprint $table ): void {
			$table->bigIncrements( 'id' );
			$table->unsignedBigInteger( 'social_post_target_id' );
			$table->unsignedSmallInteger( 'position' );
			$table->text( 'body' );
			$table->json( 'media' )->nullable();
			$table->uuid( 'idempotency_key' );
			$table->string( 'status', 32 );
			$table->dateTime( 'first_attempted_at' )->nullable();
			$table->string( 'external_post_id', 512 )->nullable();
			$table->text( 'external_url' )->nullable();
			$table->json( 'external_meta' )->nullable();
			$table->dateTime( 'published_at' )->nullable();
			$table->dateTime( 'created_at' )->nullable();
			$table->dateTime( 'updated_at' )->nullable();

			$table->unique( [ 'social_post_target_id', 'position' ], 'sm_segments_target_position_unique' );
			$table->unique( 'idempotency_key', 'sm_segments_idempotency_unique' );

			$table->foreign( 'social_post_target_id', 'sm_segments_target_foreign' )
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
		Schema::dropIfExists( Tables::POST_SEGMENTS );
	}
};
