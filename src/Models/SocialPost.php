<?php

/**
 * SocialPost model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialPostFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Events\PostCreated;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

/**
 * One piece of content shared to one or more accounts.
 *
 * A post has one target per account, and each target has one segment for a
 * single post or several for a thread. Status transitions belong to the
 * publisher (decision record 0003), so `status` isn't mass-assignable.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                  $id
 * @property string|null          $source_type
 * @property string|null          $source_id
 * @property PostStatus           $status
 * @property CarbonImmutable|null $scheduled_at
 * @property string|null          $created_by_user_id
 * @property string|null          $language
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SocialPost extends Model
{
	/** @use HasFactory<SocialPostFactory> */
	use HasFactory;

	use UsesUtcTimestamps;

	/**
	 * The statuses in which the post's content, targets and links can change (decision record 0003).
	 *
	 * In `partial` and `failed`, only the unpublished segments of a failed or
	 * skipped target can change; everything else is fixed.
	 *
	 * @since 1.0.0
	 *
	 * @var list<PostStatus>
	 */
	public const EDITABLE_STATUSES = [
		PostStatus::Draft,
		PostStatus::Scheduled,
		PostStatus::Held,
		PostStatus::Missed,
	];

	/**
	 * The table.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $table = Tables::POSTS;

	/**
	 * The mass-assignable attributes. Status and schedule changes go through the publisher.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $fillable = [
		'source_type',
		'source_id',
		'created_by_user_id',
		'language',
	];

	/**
	 * Default attribute values.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, mixed>
	 */
	protected $attributes = [
		'status' => 'draft',
	];

	/**
	 * The attribute casts. A property, not casts(), which Laravel 10 ignores.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	protected $casts = [
		'status'       => PostStatus::class,
		'scheduled_at' => UtcDateTime::class,
		'created_at'   => UtcDateTime::class,
		'updated_at'   => UtcDateTime::class,
	];

	/**
	 * Gets the post's targets, one per account.
	 *
	 * @since 1.0.0
	 *
	 * @return HasMany<SocialPostTarget, $this> The targets.
	 */
	public function targets(): HasMany
	{
		return $this->hasMany( SocialPostTarget::class, 'social_post_id' );
	}

	/**
	 * Gets the segments of every target.
	 *
	 * @since 1.0.0
	 *
	 * @return HasManyThrough<SocialPostSegment, SocialPostTarget, $this> The segments.
	 */
	public function segments(): HasManyThrough
	{
		return $this->hasManyThrough(
			SocialPostSegment::class,
			SocialPostTarget::class,
			'social_post_id',
			'social_post_target_id',
		);
	}

	/**
	 * Checks whether the post's content, targets and links can change in its current status.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's `draft`, `scheduled`, `held` or `missed`.
	 */
	public function isEditable(): bool
	{
		return in_array( $this->status, static::EDITABLE_STATUSES, true );
	}

	/**
	 * Sets the post's language: a BCP-47 tag such as `en` or `pt-BR`, sent to networks that take one.
	 *
	 * Validated loosely: the tag is trimmed, and an empty one is stored as
	 * null. Its format isn't checked, so a network may refuse a tag it
	 * doesn't know.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $value  The tag, or null for none.
	 *
	 * @throws InvalidArgumentException When the tag is longer than 35 characters.
	 *
	 * @return void
	 */
	public function setLanguageAttribute( ?string $value ): void
	{
		$value = null === $value ? '' : trim( $value );

		if ( strlen( $value ) > 35 ) {
			throw new InvalidArgumentException( 'A post\'s language must be a BCP-47 tag of at most 35 characters.' );
		}

		$this->attributes['language'] = '' === $value ? null : $value;
	}

	/**
	 * Adds a target for an account, with its segments, in one transaction.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount                                                     $account      The account to post to.
	 * @param  list<array{body: string, media?: list<array<string, mixed>>|null}|string>|string  $segments     One body for a single post, or a list for a thread.
	 * @param  string|null                                                       $link         The link to share.
	 * @param  array{title?: string|null, description?: string|null, image_media_id?: string|null}|null  $linkPreview  The link preview.
	 *
	 * @throws InvalidArgumentException   When no segment is given.
	 * @throws IllegalTransitionException When the post isn't `draft`, `scheduled`, `held` or `missed`.
	 *
	 * @return SocialPostTarget The target, with its segments loaded.
	 */
	public function addTarget( SocialAccount $account, string|array $segments, ?string $link = null, ?array $linkPreview = null ): SocialPostTarget
	{
		return $this->getConnection()->transaction( function () use ( $account, $segments, $link, $linkPreview ): SocialPostTarget {
			EditGuard::ensurePostEditable( EditGuard::lockPost( $this->getKey() ), 'addTarget' );

			/** @var SocialPostTarget $target */
			$target = $this->targets()->create( [
				'social_account_id' => $account->getKey(),
				'link'              => $link,
				'link_preview'      => $linkPreview,
			] );

			$target->setSegments( is_string( $segments ) ? [ $segments ] : $segments );

			return $target;
		} );
	}

	/**
	 * Boots the model: fires PostCreated for every new post, refuses to change
	 * its language once its content can't change, and refuses to delete a
	 * post while it's `publishing`.
	 *
	 * The status is read fresh, so a stale in-memory copy can't let a delete
	 * through while a send is in flight.
	 *
	 * @since 1.0.0
	 *
	 * @throws IllegalTransitionException When the language changes outside the editable statuses, or the post is deleted while it's `publishing`.
	 *
	 * @return void
	 */
	protected static function booted(): void
	{
		static::created( static function ( self $post ): void {
			Event::dispatch( new PostCreated( $post ) );
		} );

		static::updating( static function ( self $post ): void {
			if ( $post->isDirty( 'language' ) ) {
				EditGuard::ensurePostEditable( static::query()->findOrFail( $post->getKey() ), 'edit' );
			}
		} );

		static::deleting( static function ( self $post ): void {
			if ( PostStatus::Publishing === $post->fresh()?->status ) {
				throw new IllegalTransitionException( $post, PostStatus::Publishing, 'delete', 'a send is in flight' );
			}
		} );
	}

	/**
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialPostFactory The factory.
	 */
	protected static function newFactory(): SocialPostFactory
	{
		return SocialPostFactory::new();
	}
}
