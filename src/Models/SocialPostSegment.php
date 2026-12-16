<?php

/**
 * SocialPostSegment model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialPostSegmentFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Exceptions\IllegalTransitionException;
use ArtisanPackUI\SocialMedia\Models\Concerns\UsesUtcTimestamps;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

/**
 * One network post within a target: the whole post, or one entry of a thread.
 *
 * Every segment gets a UUIDv7 `idempotency_key` when it's created. The key
 * never changes, so a re-send after an ambiguous failure is deduplicated by
 * the network instead of posting twice.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                                    $id
 * @property int                                    $social_post_target_id
 * @property int                                    $position
 * @property string                                 $body
 * @property list<array<string, mixed>>|null        $media
 * @property string                                 $idempotency_key
 * @property SegmentStatus                          $status
 * @property CarbonImmutable|null                   $first_attempted_at
 * @property string|null                            $external_post_id
 * @property string|null                            $external_url
 * @property array<string, scalar>|null             $external_meta
 * @property CarbonImmutable|null                   $published_at
 * @property CarbonImmutable|null                   $created_at
 * @property CarbonImmutable|null                   $updated_at
 * @property-read SocialPostTarget                  $target
 */
class SocialPostSegment extends Model
{
	/** @use HasFactory<SocialPostSegmentFactory> */
	use HasFactory;

	use UsesUtcTimestamps;

	/**
	 * The table.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $table = Tables::POST_SEGMENTS;

	/**
	 * The mass-assignable attributes. Delivery state goes through the publisher.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $fillable = [
		'position',
		'body',
		'media',
	];

	/**
	 * Default attribute values.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, mixed>
	 */
	protected $attributes = [
		'status' => 'pending',
	];

	/**
	 * The attribute casts. A property, not casts(), which Laravel 10 ignores.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	protected $casts = [
		'position'           => 'integer',
		'media'              => 'array',
		'status'             => SegmentStatus::class,
		'external_meta'      => 'array',
		'first_attempted_at' => UtcDateTime::class,
		'published_at'       => UtcDateTime::class,
		'created_at'         => UtcDateTime::class,
		'updated_at'         => UtcDateTime::class,
	];

	/**
	 * Gets the target.
	 *
	 * @since 1.0.0
	 *
	 * @return BelongsTo<SocialPostTarget, $this> The target.
	 */
	public function target(): BelongsTo
	{
		return $this->belongsTo( SocialPostTarget::class, 'social_post_target_id' );
	}

	/**
	 * Boots the model: sets the idempotency key and keeps it immutable, appends
	 * a segment created without a position, keeps a target's last segment, and
	 * refuses content changes and removals the post's status doesn't allow
	 * (EditGuard). New segments are checked by SocialPostTarget::setSegments().
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException             When the key is changed or a target's last segment is deleted.
	 * @throws IllegalTransitionException When the post's or target's status doesn't allow the change.
	 *
	 * @return void
	 */
	protected static function booted(): void
	{
		static::creating( static function ( self $segment ): void {
			$segment->setAttribute( 'idempotency_key', (string) Str::uuid7() );

			if ( null === $segment->getAttribute( 'position' ) ) {
				$last = static::query()
					->where( 'social_post_target_id', $segment->social_post_target_id )
					->max( 'position' );

				$segment->setAttribute( 'position', null === $last ? 0 : (int) $last + 1 );
			}
		} );

		static::updating( static function ( self $segment ): void {
			if ( $segment->isDirty( 'idempotency_key' ) ) {
				throw new LogicException( 'A segment\'s idempotency key can\'t be changed.' );
			}

			if ( $segment->isDirty( [ 'body', 'media', 'position' ] ) ) {
				$segment->ensureEditable( 'edit', $segment->getOriginal( 'status' ) );
			}
		} );

		static::deleting( static function ( self $segment ): void {
			$segment->ensureEditable( 'edit', $segment->getOriginal( 'status' ) );

			$others = static::query()
				->where( 'social_post_target_id', $segment->social_post_target_id )
				->whereKeyNot( $segment->getKey() )
				->exists();

			if ( ! $others ) {
				throw new LogicException( 'A target\'s last segment can\'t be deleted.' );
			}
		} );
	}

	/**
	 * Refuses a content change the post's and target's current statuses don't allow.
	 *
	 * @since 1.0.0
	 *
	 * @param  string              $action  The attempted action, for the exception.
	 * @param  SegmentStatus|null  $status  The segment's stored status, or null for a new segment.
	 *
	 * @throws IllegalTransitionException When the change isn't allowed.
	 *
	 * @return void
	 */
	protected function ensureEditable( string $action, ?SegmentStatus $status ): void
	{
		$target = SocialPostTarget::query()->findOrFail( $this->social_post_target_id );

		EditGuard::ensureSegmentEditable( SocialPost::query()->findOrFail( $target->social_post_id ), $target, $action, $status );
	}

	/**
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialPostSegmentFactory The factory.
	 */
	protected static function newFactory(): SocialPostSegmentFactory
	{
		return SocialPostSegmentFactory::new();
	}
}
