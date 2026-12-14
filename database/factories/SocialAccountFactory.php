<?php

/**
 * SocialAccount factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeNetworkDriver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Builds accounts on the `fake` network, which it registers when needed.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialAccount>
 */
class SocialAccountFactory extends Factory
{
	/**
	 * The model.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialAccount>
	 */
	protected $model = SocialAccount::class;

	/**
	 * Defines a connected account with a fake token pair.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		FakeNetworkDriver::register( app( NetworkRegistry::class ) );

		$now = CarbonImmutable::now( 'UTC' );

		return [
			'network'          => FakeNetworkDriver::KEY,
			'external_id'      => (string) Str::uuid(),
			'handle'           => $this->faker->userName(),
			'display_name'     => $this->faker->name(),
			'avatar_url'       => null,
			'profile_url'      => $this->faker->url(),
			'instance_url'     => null,
			'auth'             => new FakeAuthPayload(
				accessToken: Str::random( 40 ),
				refreshToken: Str::random( 40 ),
				grant: (string) Str::uuid(),
			),
			'status'           => AccountStatus::Connected,
			'status_message'   => null,
			'metadata'         => [],
			'connected_at'     => $now,
			'last_verified_at' => $now,
		];
	}

	/**
	 * A connected account.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function connected(): static
	{
		return $this->state( [
			'status'         => AccountStatus::Connected,
			'status_message' => null,
		] );
	}

	/**
	 * An account whose credentials failed and must be connected again.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $message  Why, ready to display.
	 *
	 * @return static The factory.
	 */
	public function reconnectRequired( string $message = 'The account\'s credentials were revoked.' ): static
	{
		return $this->state( [
			'status'         => AccountStatus::ReconnectRequired,
			'status_message' => $message,
		] );
	}

	/**
	 * A disconnected account.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function disconnected(): static
	{
		return $this->state( [
			'status'         => AccountStatus::Disconnected,
			'status_message' => null,
		] );
	}
}
