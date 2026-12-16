<?php

/**
 * SocialPostTarget model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialPostTargetFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

/**
 * A post's target on one account.
 *
 * A target always has at least one segment: a single post is one segment at
 * position 0, and a thread is several. A target created without segments gets
 * an empty segment 0, and setSegments() replaces the content in place.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                       $id
 * @property int                       $social_post_id
 * @property int                       $social_account_id
 * @property string|null               $link
 * @property array<string, mixed>|null $link_preview
 * @property TargetStatus              $status
 * @property string|null               $error
 * @property TargetErrorKind|null      $error_kind
 * @property int                       $attempts
 * @property CarbonImmutable|null      $publishing_started_at
 * @property CarbonImmutable|null      $retry_at
 * @property CarbonImmutable|null      $published_at
 * @property CarbonImmutable|null      $created_at
 * @property CarbonImmutable|null      $updated_at
 * @property-read SocialPost                          $post
 * @property-read SocialAccount                       $account
 * @property-read Collection<int, SocialPostSegment>  $segments
 * @property-read SocialTargetMetric|null             $metric
 */
class SocialPostTarget extends Model
{
	/** @use HasFactory<SocialPostTargetFactory> */
	use HasFactory;

	use UsesUtcTimestamps;

	/**
	 * The table.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $table = Tables::POST_TARGETS;

	/**
	 * The mass-assignable attributes. Status and delivery state go through the publisher.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $fillable = [
		'social_account_id',
		'link',
		'link_preview',
	];

	/**
	 * Default attribute values.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, mixed>
	 */
	protected $attributes = [
		'status'   => 'pending',
		'attempts' => 0,
	];

	/**
	 * The attribute casts. A property, not casts(), which Laravel 10 ignores.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	protected $casts = [
		'link_preview'          => 'array',
		'status'                => TargetStatus::class,
		'error_kind'            => TargetErrorKind::class,
		'attempts'              => 'integer',
		'publishing_started_at' => UtcDateTime::class,
		'retry_at'              => UtcDateTime::class,
		'published_at'          => UtcDateTime::class,
		'created_at'            => UtcDateTime::class,
		'updated_at'            => UtcDateTime::class,
	];

	/**
	 * Gets the post.
	 *
	 * @since 1.0.0
	 *
	 * @return BelongsTo<SocialPost, $this> The post.
	 */
	public function post(): BelongsTo
	{
		return $this->belongsTo( SocialPost::class, 'social_post_id' );
	}

	/**
	 * Gets the account.
	 *
	 * @since 1.0.0
	 *
	 * @return BelongsTo<SocialAccount, $this> The account.
	 */
	public function account(): BelongsTo
	{
		return $this->belongsTo( SocialAccount::class, 'social_account_id' );
	}

	/**
	 * Gets the segments in position order.
	 *
	 * @since 1.0.0
	 *
	 * @return HasMany<SocialPostSegment, $this> The segments.
	 */
	public function segments(): HasMany
	{
		return $this->hasMany( SocialPostSegment::class, 'social_post_target_id' )->orderBy( 'position' );
	}

	/**
	 * Gets the target's latest engagement totals, once metrics have been synced.
	 *
	 * @since 1.0.0
	 *
	 * @return HasOne<SocialTargetMetric, $this> The totals.
	 */
	public function metric(): HasOne
	{
		return $this->hasOne( SocialTargetMetric::class, 'social_post_target_id' );
	}

	/**
	 * Replaces the target's content with one segment per item, in order.
	 *
	 * Segments that already exist at a position are updated in place, so they
	 * keep their idempotency keys. Segments past the new count are deleted.
	 *
	 * Content can change while the post is `draft`, `scheduled`, `held` or
	 * `missed`. After a `partial` or `failed` post, only a failed or skipped
	 * target's unpublished segments can change, ready for a retry: its
	 * published segments must stay as they are, at the same positions, body
	 * and media alike (pass a published segment's media back too). The
	 * target's row and then the post's are locked for the edit, in the order
	 * the publisher writes them, so a send can't start halfway through it.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<array{body: string, media?: list<array<string, mixed>>|null}|string>  $segments  Each segment's body, or its body and media.
	 *
	 * @throws InvalidArgumentException   When the list is empty or an item has no body.
	 * @throws IllegalTransitionException When the post's or target's status doesn't allow the change.
	 *
	 * @return $this
	 */
	public function setSegments( array $segments ): static
	{
		if ( [] === $segments ) {
			throw new InvalidArgumentException( 'A target needs at least one segment.' );
		}

		$items = array_map( static function ( mixed $segment ): array {
			if ( is_string( $segment ) ) {
				return [ 'body' => $segment, 'media' => null ];
			}

			if ( ! is_array( $segment ) || ! isset( $segment['body'] ) || ! is_string( $segment['body'] ) ) {
				throw new InvalidArgumentException( 'Each segment must be a body string or an array with a body string.' );
			}

			return [ 'body' => $segment['body'], 'media' => $segment['media'] ?? null ];
		}, array_values( $segments ) );

		$this->getConnection()->transaction( function () use ( $items ): void {
			$target   = static::query()->whereKey( $this->getKey() )->lockForUpdate()->firstOrFail();
			$post     = EditGuard::lockPost( $this->social_post_id );
			$existing = $this->segments()->get()->keyBy( 'position' );

			foreach ( $existing as $position => $segment ) {
				if ( $position >= count( $items ) ) {
					EditGuard::ensureSegmentEditable( $post, $target, 'edit', $segment->status );
				}
			}

			if ( count( $items ) > $existing->count() ) {
				EditGuard::ensureSegmentEditable( $post, $target, 'edit', null );
			}

			foreach ( $items as $position => $item ) {
				$segment = $existing->get( $position ) ?? $this->segments()->make( [ 'position' => $position ] );

				$segment->fill( $item )->save();
			}

			$this->segments()->where( 'position', '>=', count( $items ) )->delete();
		} );

		$this->unsetRelation( 'segments' );

		return $this;
	}

	/**
	 * Checks whether the target is a thread of more than one segment.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's a thread.
	 */
	public function isThread(): bool
	{
		$count = $this->relationLoaded( 'segments' ) ? $this->segments->count() : $this->segments()->count();

		return $count > 1;
	}

	/**
	 * Checks whether the target is a single post of one segment.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's a single post.
	 */
	public function isSinglePost(): bool
	{
		return ! $this->isThread();
	}

	/**
	 * Boots the model: gives every new target its segment 0, and refuses
	 * removing a target, or changing its post, account or link, once the post
	 * can't be edited. Adding one is checked by SocialPost::addTarget(), and
	 * new segments by setSegments(): creating rows directly isn't guarded, so
	 * the factories can build posts in any status. A `scheduled`, `held` or
	 * `missed` post's last target can't be removed, because the post would
	 * have nothing to send. These hooks read the post without a lock;
	 * setSegments() and addTarget() lock it.
	 *
	 * @since 1.0.0
	 *
	 * @throws IllegalTransitionException When the post isn't `draft`, `scheduled`, `held` or `missed`, or the last target of a post that isn't a draft is removed.
	 *
	 * @return void
	 */
	protected static function booted(): void
	{
		static::created( static function ( self $target ): void {
			$target->segments()->create( [ 'position' => 0, 'body' => '' ] );
		} );

		static::updating( static function ( self $target ): void {
			if ( $target->isDirty( [ 'social_post_id', 'social_account_id', 'link', 'link_preview' ] ) ) {
				EditGuard::ensurePostEditable( SocialPost::query()->findOrFail( $target->getOriginal( 'social_post_id' ) ), 'edit' );
			}

			if ( $target->isDirty( 'social_post_id' ) ) {
				EditGuard::ensurePostEditable( SocialPost::query()->findOrFail( $target->social_post_id ), 'addTarget' );
			}
		} );

		static::deleting( static function ( self $target ): void {
			$post = SocialPost::query()->findOrFail( $target->social_post_id );

			EditGuard::ensurePostEditable( $post, 'removeTarget' );

			$last = ! static::query()
				->where( 'social_post_id', $target->social_post_id )
				->whereKeyNot( $target->getKey() )
				->exists();

			if ( PostStatus::Draft !== $post->status && $last ) {
				throw new IllegalTransitionException( $post, $post->status, 'removeTarget', 'a scheduled, held or missed post needs at least one target' );
			}
		} );
	}

	/**
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialPostTargetFactory The factory.
	 */
	protected static function newFactory(): SocialPostTargetFactory
	{
		return SocialPostTargetFactory::new();
	}
}
