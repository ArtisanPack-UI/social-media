<?php

/**
 * SocialPostSegment factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Builds segments appended after a target's last one, with a state for each status.
 *
 * No position is set, so each segment takes the next one when it's saved.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialPostSegment>
 */
class SocialPostSegmentFactory extends Factory
{
	/**
	 * The model.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialPostSegment>
	 */
	protected $model = SocialPostSegment::class;

	/**
	 * Defines a pending segment at the end of a target, a new one by default.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		return [
			'social_post_target_id' => SocialPostTarget::factory(),
			'body'                  => $this->faker->sentence(),
			'media'                 => null,
			'status'                => SegmentStatus::Pending,
		];
	}

	/**
	 * A pending segment.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function pending(): static
	{
		return $this->state( [ 'status' => SegmentStatus::Pending ] );
	}

	/**
	 * A segment with a send in flight, or one that ended ambiguously.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function publishing(): static
	{
		return $this->state( [
			'status'             => SegmentStatus::Publishing,
			'first_attempted_at' => CarbonImmutable::now( 'UTC' ),
		] );
	}

	/**
	 * A published segment.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function published(): static
	{
		return $this->state( function (): array {
			$id  = (string) Str::uuid();
			$now = CarbonImmutable::now( 'UTC' );

			return [
				'status'             => SegmentStatus::Published,
				'first_attempted_at' => $now,
				'external_post_id'   => $id,
				'external_url'       => 'https://example.test/posts/' . $id,
				'external_meta'      => [],
				'published_at'       => $now,
			];
		} );
	}

	/**
	 * A segment the package gave up on.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function failed(): static
	{
		return $this->state( [
			'status'             => SegmentStatus::Failed,
			'first_attempted_at' => CarbonImmutable::now( 'UTC' ),
		] );
	}
}
