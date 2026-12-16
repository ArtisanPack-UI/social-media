<?php

/**
 * SocialAccountMetric model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Casts\UtcDate;
use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialAccountMetricFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account's follower, following and post counts on one UTC day.
 *
 * `social-media:sync-metrics` writes the day's row with record(), so a day
 * holds the counts from its latest sync that reported them. A count the network doesn't report
 * is `null`, never 0.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                   $id
 * @property int                   $social_account_id
 * @property CarbonImmutable       $date
 * @property int|null              $followers
 * @property int|null              $following
 * @property int|null              $posts
 * @property CarbonImmutable       $captured_at
 * @property-read SocialAccount    $account
 */
class SocialAccountMetric extends Model
{
	/** @use HasFactory<SocialAccountMetricFactory> */
	use HasFactory;

	/**
	 * The upsert key.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const UNIQUE_BY = [ 'social_account_id', 'date' ];

	/**
	 * Whether the model has created_at and updated_at columns. It doesn't: `captured_at` says when.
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
	protected $table = Tables::ACCOUNT_METRICS;

	/**
	 * The mass-assignable attributes. Snapshots are written by record().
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
		'social_account_id' => 'integer',
		'date'              => UtcDate::class,
		'followers'         => 'integer',
		'following'         => 'integer',
		'posts'             => 'integer',
		'captured_at'       => UtcDateTime::class,
	];

	/**
	 * Stores an account's counts as its snapshot for the UTC day they were captured on.
	 *
	 * Upserts on (`social_account_id`, `date`), so syncing again the same day
	 * replaces the day's counts instead of adding a row. A count the network
	 * doesn't report keeps the value already stored for that day. The row is read back
	 * from the write connection, so a lagging replica can't return a stale one.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount    $account     The account.
	 * @param  AccountMetrics   $metrics     The counts the network reported.
	 * @param  CarbonInterface  $capturedAt  When they were read.
	 *
	 * @return static The day's snapshot.
	 */
	public static function record( SocialAccount $account, AccountMetrics $metrics, CarbonInterface $capturedAt ): static
	{
		$snapshot = ( new static() )->forceFill( [
			'social_account_id' => $account->getKey(),
			'date'              => $capturedAt,
			'followers'         => SocialTargetMetric::reportedCount( $metrics->followers ),
			'following'         => SocialTargetMetric::reportedCount( $metrics->following ),
			'posts'             => SocialTargetMetric::reportedCount( $metrics->posts ),
			'captured_at'       => $capturedAt,
		] );

		$reported = array_keys( array_filter(
			[
				'followers' => $snapshot->getAttributes()['followers'],
				'following' => $snapshot->getAttributes()['following'],
				'posts'     => $snapshot->getAttributes()['posts'],
			],
			static fn ( mixed $value ): bool => null !== $value,
		) );

		static::query()->upsert(
			[ $snapshot->getAttributes() ],
			static::UNIQUE_BY,
			[ ...$reported, 'captured_at' ],
		);

		return static::query()
			->useWritePdo()
			->where( 'social_account_id', $account->getKey() )
			->where( 'date', $snapshot->getAttributes()['date'] )
			->firstOrFail();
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
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialAccountMetricFactory The factory.
	 */
	protected static function newFactory(): SocialAccountMetricFactory
	{
		return SocialAccountMetricFactory::new();
	}
}
