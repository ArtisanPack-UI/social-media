<?php

/**
 * SocialAccountMetric factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds daily account snapshots, for today's UTC day unless a date is given.
 *
 * Use a sequence of dates to build a follower series, since an account has
 * one snapshot per day.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialAccountMetric>
 */
class SocialAccountMetricFactory extends Factory
{
	/**
	 * The model the factory builds.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialAccountMetric>
	 */
	protected $model = SocialAccountMetric::class;

	/**
	 * Defines the default attributes.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		$now = CarbonImmutable::now( 'UTC' );

		return [
			'social_account_id' => SocialAccount::factory(),
			'date'              => $now,
			'followers'         => $this->faker->numberBetween( 0, 5000 ),
			'following'         => $this->faker->numberBetween( 0, 1000 ),
			'posts'             => $this->faker->numberBetween( 0, 2000 ),
			'captured_at'       => $now,
		];
	}
}
