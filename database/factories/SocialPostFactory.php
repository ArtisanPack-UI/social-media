<?php

/**
 * SocialPost factory.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database\Factories;

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds posts, with a state for each status.
 *
 * Posts have no targets unless given some, for example with
 * `->has( SocialPostTarget::factory(), 'targets' )`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @extends Factory<SocialPost>
 */
class SocialPostFactory extends Factory
{
	/**
	 * The model.
	 *
	 * @since 1.0.0
	 *
	 * @var class-string<SocialPost>
	 */
	protected $model = SocialPost::class;

	/**
	 * Defines a draft post.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The attributes.
	 */
	public function definition(): array
	{
		return [
			'source_type'        => null,
			'source_id'          => null,
			'status'             => PostStatus::Draft,
			'scheduled_at'       => null,
			'created_by_user_id' => null,
			'language'           => null,
		];
	}

	/**
	 * A post in a language.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $language  A BCP-47 tag, such as `en` or `pt-BR`.
	 *
	 * @return static The factory.
	 */
	public function inLanguage( string $language ): static
	{
		return $this->state( [ 'language' => $language ] );
	}

	/**
	 * A draft post.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function draft(): static
	{
		return $this->state( [ 'status' => PostStatus::Draft, 'scheduled_at' => null ] );
	}

	/**
	 * A post scheduled for a time, a day from now by default.
	 *
	 * @since 1.0.0
	 *
	 * @param  DateTimeInterface|null  $at  When it's due.
	 *
	 * @return static The factory.
	 */
	public function scheduled( ?DateTimeInterface $at = null ): static
	{
		return $this->state( [
			'status'       => PostStatus::Scheduled,
			'scheduled_at' => $at ?? CarbonImmutable::now( 'UTC' )->addDay(),
		] );
	}

	/**
	 * A post held for its content, for a source record.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $sourceType  The host's source type.
	 * @param  string  $sourceId    The host's record id.
	 *
	 * @return static The factory.
	 */
	public function held( string $sourceType = 'post', string $sourceId = '1' ): static
	{
		return $this->state( [
			'status'       => PostStatus::Held,
			'scheduled_at' => null,
			'source_type'  => $sourceType,
			'source_id'    => $sourceId,
		] );
	}

	/**
	 * A post being published.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function publishing(): static
	{
		return $this->due( PostStatus::Publishing, 1 );
	}

	/**
	 * A post whose every target published.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function published(): static
	{
		return $this->due( PostStatus::Published, 10 );
	}

	/**
	 * A post that published on some targets only.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function partial(): static
	{
		return $this->due( PostStatus::Partial, 10 );
	}

	/**
	 * A post that published nowhere.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function failed(): static
	{
		return $this->due( PostStatus::Failed, 10 );
	}

	/**
	 * A post that wasn't sent within the grace window.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function missed(): static
	{
		return $this->due( PostStatus::Missed, 180 );
	}

	/**
	 * A canceled post.
	 *
	 * @since 1.0.0
	 *
	 * @return static The factory.
	 */
	public function canceled(): static
	{
		return $this->state( [ 'status' => PostStatus::Canceled ] );
	}

	/**
	 * A post in a status reached after it was due.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostStatus  $status      The status.
	 * @param  int         $minutesAgo  How long ago it was due.
	 *
	 * @return static The factory.
	 */
	protected function due( PostStatus $status, int $minutesAgo ): static
	{
		return $this->state( [
			'status'       => $status,
			'scheduled_at' => CarbonImmutable::now( 'UTC' )->subMinutes( $minutesAgo ),
		] );
	}
}
