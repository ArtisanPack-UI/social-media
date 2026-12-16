<?php

/**
 * SocialPostTarget factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Builds targets, with a state for each status.
 *
 * A created target has a single segment with a fake body. Use thread() for
 * several, and apply it before published() so every segment is marked.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialPostTarget>
 */
class SocialPostTargetFactory extends Factory
{
	/**
	 * The model.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialPostTarget>
	 */
	protected $model = SocialPostTarget::class;

	/**
	 * Defines a pending target on a new post and account.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		return [
			'social_post_id'        => SocialPost::factory(),
			'social_account_id'     => SocialAccount::factory(),
			'link'                  => null,
			'link_preview'          => null,
			'status'                => TargetStatus::Pending,
			'error'                 => null,
			'error_kind'            => null,
			'attempts'              => 0,
			'publishing_started_at' => null,
			'published_at'          => null,
		];
	}

	/**
	 * Gives segment 0 a body once the target is created.
	 *
	 * Factory content is written quietly, so a target can be made for a post
	 * in any status without tripping the editing rule.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function configure(): static
	{
		return $this->afterCreating( function ( SocialPostTarget $target ): void {
			$target->segments()->where( 'position', 0 )->where( 'body', '' )->first()
				?->fill( [ 'body' => $this->faker->sentence() ] )
				->saveQuietly();
		} );
	}

	/**
	 * A target posted as a thread.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $segments  How many segments.
	 *
	 * @return static The factory.
	 */
	public function thread( int $segments = 3 ): static
	{
		return $this->afterCreating( function ( SocialPostTarget $target ) use ( $segments ): void {
			foreach ( range( 0, max( 1, $segments ) - 1 ) as $position ) {
				$segment = $target->segments()->firstOrNew( [ 'position' => $position ] );

				$segment->forceFill( [ 'body' => $this->faker->sentence() ] );

				$segment->exists ? $segment->saveQuietly() : $segment->save();
			}

			$target->unsetRelation( 'segments' );
		} );
	}

	/**
	 * A pending target.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function pending(): static
	{
		return $this->state( [
			'status'                => TargetStatus::Pending,
			'publishing_started_at' => null,
		] );
	}

	/**
	 * A target with a send in flight.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function publishing(): static
	{
		return $this->state( [
			'status'                => TargetStatus::Publishing,
			'attempts'              => 1,
			'publishing_started_at' => CarbonImmutable::now( 'UTC' ),
		] );
	}

	/**
	 * A published target, whose segments are all published.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function published(): static
	{
		return $this->state( [
			'status'                => TargetStatus::Published,
			'attempts'              => 1,
			'publishing_started_at' => null,
			'published_at'          => CarbonImmutable::now( 'UTC' ),
		] )->afterCreating( function ( SocialPostTarget $target ): void {
			foreach ( $target->segments()->get() as $segment ) {
				$id = (string) Str::uuid();

				$segment->forceFill( [
					'status'             => SegmentStatus::Published,
					'first_attempted_at' => $target->published_at,
					'external_post_id'   => $id,
					'external_url'       => 'https://example.test/posts/' . $id,
					'external_meta'      => [],
					'published_at'       => $target->published_at,
				] )->save();
			}
		} );
	}

	/**
	 * A failed target.
	 *
	 * @since 1.0.0
	 *
	 * @param  TargetErrorKind  $kind     Why it failed.
	 * @param  string           $message  The error, ready to display.
	 *
	 * @return static The factory.
	 */
	public function failed( TargetErrorKind $kind = TargetErrorKind::Rejected, string $message = 'The network rejected the post.' ): static
	{
		return $this->state( [
			'status'                => TargetStatus::Failed,
			'attempts'              => 1,
			'publishing_started_at' => null,
			'error'                 => $message,
			'error_kind'            => $kind,
		] );
	}

	/**
	 * A target skipped by send-time validation.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $message  Why, ready to display.
	 *
	 * @return static The factory.
	 */
	public function skipped( string $message = 'The account is disconnected.' ): static
	{
		return $this->state( [
			'status'     => TargetStatus::Skipped,
			'error'      => $message,
			'error_kind' => TargetErrorKind::Rejected,
		] );
	}
}
