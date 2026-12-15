<?php

/**
 * SocialTargetMetric factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a target's latest totals, with `engagement` summed from the values given.
 *
 * The default target is a published one. `notes` is null, as on Mastodon and
 * Bluesky; use tumblr() for a notes-only row.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialTargetMetric>
 */
class SocialTargetMetricFactory extends Factory
{
	/**
	 * The model the factory builds.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialTargetMetric>
	 */
	protected $model = SocialTargetMetric::class;

	/**
	 * Defines the default attributes.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		return [
			'social_post_target_id' => SocialPostTarget::factory()->published(),
			'likes'                 => $this->faker->numberBetween( 0, 500 ),
			'reposts'               => $this->faker->numberBetween( 0, 100 ),
			'replies'               => $this->faker->numberBetween( 0, 50 ),
			'quotes'                => $this->faker->numberBetween( 0, 20 ),
			'notes'                 => null,
			'synced_at'             => CarbonImmutable::now( 'UTC' ),
		];
	}

	/**
	 * Computes `engagement` from the values the row ends up with.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function configure(): static
	{
		return $this->afterMaking( function ( SocialTargetMetric $metric ): void {
			$metric->engagement = SocialTargetMetric::engagementOf( new PostMetrics(
				likes: $metric->likes,
				reposts: $metric->reposts,
				replies: $metric->replies,
				quotes: $metric->quotes,
				notes: $metric->notes,
			) );
		} );
	}

	/**
	 * Reports notes only, as Tumblr does.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function tumblr(): static
	{
		return $this->state( fn (): array => [
			'likes'   => null,
			'reposts' => null,
			'replies' => null,
			'quotes'  => null,
			'notes'   => $this->faker->numberBetween( 0, 500 ),
		] );
	}
}
