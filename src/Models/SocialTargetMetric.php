<?php

/**
 * SocialTargetMetric model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialTargetMetricFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The latest engagement totals of one published target.
 *
 * There's one row per target, replaced on every sync: it isn't a time
 * series. A thread's totals are those of its first segment, the post people
 * see in their feeds. A value the network doesn't report is `null`, never 0,
 * and `engagement` is the sum of the values that aren't, so hosts can sort
 * top posts without per-network arithmetic.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                    $id
 * @property int                    $social_post_target_id
 * @property int|null               $likes
 * @property int|null               $reposts
 * @property int|null               $replies
 * @property int|null               $quotes
 * @property int|null               $notes
 * @property int                    $engagement
 * @property CarbonImmutable        $synced_at
 * @property-read SocialPostTarget  $target
 */
class SocialTargetMetric extends Model
{
	/** @use HasFactory<SocialTargetMetricFactory> */
	use HasFactory;

	/**
	 * The upsert key.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const UNIQUE_BY = [ 'social_post_target_id' ];

	/**
	 * The columns each sync replaces.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const SYNCED_COLUMNS = [ 'likes', 'reposts', 'replies', 'quotes', 'notes', 'engagement', 'synced_at' ];

	/**
	 * Whether the model has created_at and updated_at columns. It doesn't: `synced_at` says when.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public $timestamps = false;

	/**
	 * The table.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $table = Tables::TARGET_METRICS;

	/**
	 * The mass-assignable attributes. Totals are written by recordMany().
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $fillable = [];

	/**
	 * The attribute casts. A property, not casts(), which Laravel 10 ignores.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	protected $casts = [
		'social_post_target_id' => 'integer',
		'likes'                 => 'integer',
		'reposts'               => 'integer',
		'replies'               => 'integer',
		'quotes'                => 'integer',
		'notes'                 => 'integer',
		'engagement'            => 'integer',
		'synced_at'             => UtcDateTime::class,
	];

	/**
	 * Stores the latest totals of several targets in one upsert on `social_post_target_id`.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<int, PostMetrics>  $metrics   The totals, keyed by target id.
	 * @param  CarbonInterface          $syncedAt  When they were read.
	 *
	 * @return int How many targets were written.
	 */
	public static function recordMany( array $metrics, CarbonInterface $syncedAt ): int
	{
		if ( [] === $metrics ) {
			return 0;
		}

		$rows = [];

		foreach ( $metrics as $targetId => $values ) {
			$rows[] = ( new static() )->forceFill( [
				'social_post_target_id' => $targetId,
				'likes'                 => static::reportedCount( $values->likes ),
				'reposts'               => static::reportedCount( $values->reposts ),
				'replies'               => static::reportedCount( $values->replies ),
				'quotes'                => static::reportedCount( $values->quotes ),
				'notes'                 => static::reportedCount( $values->notes ),
				'engagement'            => static::engagementOf( $values ),
				'synced_at'             => $syncedAt,
			] )->getAttributes();
		}

		static::query()->upsert( $rows, static::UNIQUE_BY, static::SYNCED_COLUMNS );

		return count( $rows );
	}

	/**
	 * Sums the values a network reported, leaving out the ones it didn't.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostMetrics  $metrics  The totals.
	 *
	 * @return int The engagement.
	 */
	public static function engagementOf( PostMetrics $metrics ): int
	{
		return array_sum( array_map(
			static fn ( ?int $value ): int => static::reportedCount( $value ) ?? 0,
			[ $metrics->likes, $metrics->reposts, $metrics->replies, $metrics->quotes, $metrics->notes ],
		) );
	}

	/**
	 * Cleans a reported count: a negative one can't be stored and means nothing, so it's treated as not reported.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null  $value  The count.
	 *
	 * @return int|null The count, or null.
	 */
	public static function reportedCount( ?int $value ): ?int
	{
		return null === $value || $value < 0 ? null : $value;
	}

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
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialTargetMetricFactory The factory.
	 */
	protected static function newFactory(): SocialTargetMetricFactory
	{
		return SocialTargetMetricFactory::new();
	}
}
