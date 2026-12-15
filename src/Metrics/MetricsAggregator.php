<?php

/**
 * MetricsAggregator service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Casts\UtcDate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;

/**
 * Read-side rollups for analytics pages and dashboard widgets.
 *
 * Every method reads the package's own tables and nothing else: none calls a
 * network, so a page load never waits on one. The counts are as fresh as the
 * last `social-media:sync-metrics` run. Each method runs a fixed number of
 * queries, whatever the number of accounts, and each query is served by an
 * index from the data model (0002).
 *
 * A target counts as published by its `published_at`, which only the move
 * to the terminal `published` status sets. Filtering on it alone lets the
 * (`social_account_id`, `published_at`) index serve the query; adding the
 * status leads SQLite's planner to the much wider status index.
 *
 * The `$accounts` argument takes accounts or account ids. Null means every
 * account that isn't `disconnected`, which is the package's soft-deleted
 * state.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MetricsAggregator
{
	/**
	 * The most entries a ranking or list returns.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_LIMIT = 100;

	/**
	 * Summarizes each account over a period: its followers, their growth, and the posts it sent.
	 *
	 * Followers come from the latest snapshot on or before the period's last
	 * day that reports them. Growth is measured from the latest such
	 * snapshot before the first day, or, for an account synced only since
	 * the period started, from its earliest one within the period.
	 *
	 * @since 1.0.0
	 *
	 * @param  Period                                $period    The UTC days.
	 * @param  iterable<int|SocialAccount>|null      $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return list<AccountSummary> One summary per account, in id order.
	 */
	public function accountSummaries( Period $period, ?iterable $accounts = null ): array
	{
		$models = $this->accounts( $accounts );

		if ( $models->isEmpty() ) {
			return [];
		}

		$ids        = $models->modelKeys();
		$latest     = $this->followersAt( $ids, 'max', null, $period->end );
		$before     = $this->followersAt( $ids, 'max', null, $period->start->subDay() );
		$firstIn    = $this->followersAt( $ids, 'min', $period->start, $period->end );
		$postsSent  = $this->postsSent( $ids, $period );
		$summaries  = [];

		foreach ( $models as $account ) {
			$id        = (int) $account->getKey();
			$followers = $latest[ $id ]['followers'] ?? null;
			$atStart   = $before[ $id ]['followers'] ?? $firstIn[ $id ]['followers'] ?? null;

			$summaries[] = new AccountSummary(
				account: $account,
				followers: $followers,
				followersOn: $latest[ $id ]['date'] ?? null,
				followersAtStart: $atStart,
				growth: null === $followers || null === $atStart ? null : $followers - $atStart,
				postsSent: $postsSent[ $id ] ?? 0,
			);
		}

		return $summaries;
	}

	/**
	 * Gets each account's follower count per UTC day in a period, for a growth chart.
	 *
	 * A day has a point when the account was synced that day and its network
	 * reported followers. Days without one are left out rather than filled,
	 * so a chart can tell a gap from a flat line.
	 *
	 * @since 1.0.0
	 *
	 * @param  Period                            $period    The UTC days.
	 * @param  iterable<int|SocialAccount>|null  $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return array<int, list<FollowerCount>> The points in date order, keyed by account id. Every account asked about has a key.
	 */
	public function followerSeries( Period $period, ?iterable $accounts = null ): array
	{
		$ids = $this->accountIds( $accounts );

		if ( [] === $ids ) {
			return [];
		}

		$series = array_fill_keys( $ids, [] );
		$rows   = SocialAccountMetric::query()
			->toBase()
			->select( [ 'social_account_id', 'date', 'followers' ] )
			->whereIn( 'social_account_id', $ids )
			->whereBetween( 'date', [ $period->start->format( UtcDate::FORMAT ), $period->end->format( UtcDate::FORMAT ) ] )
			->whereNotNull( 'followers' )
			->orderBy( 'social_account_id' )
			->orderBy( 'date' )
			->get();

		foreach ( $rows as $row ) {
			$series[ (int) $row->social_account_id ][] = new FollowerCount( $this->day( $row->date ), (int) $row->followers );
		}

		return $series;
	}

	/**
	 * Ranks the posts published in a period by their stored engagement.
	 *
	 * Only targets whose metrics have been synced are ranked. Ties go to the
	 * most recently published. A target whose metrics are pruned between
	 * the ranking and loading them is left out.
	 *
	 * @since 1.0.0
	 *
	 * @param  Period                            $period    The UTC days the targets were published on.
	 * @param  int                               $limit     How many to return, from 1 to MAX_LIMIT.
	 * @param  iterable<int|SocialAccount>|null  $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return list<TopPost> The posts, best first.
	 */
	public function topPosts( Period $period, int $limit = 10, ?iterable $accounts = null ): array
	{
		$ids = $this->accountIds( $accounts );

		if ( [] === $ids ) {
			return [];
		}

		$targets = Tables::POST_TARGETS;
		$metrics = Tables::TARGET_METRICS;

		return SocialPostTarget::query()
			->select( $targets . '.*' )
			->join( $metrics, $metrics . '.social_post_target_id', '=', $targets . '.id' )
			->whereIn( $targets . '.social_account_id', $ids )
			->where( $targets . '.published_at', '>=', $period->startsAt() )
			->where( $targets . '.published_at', '<', $period->endsBefore() )
			->orderByDesc( $metrics . '.engagement' )
			->orderByDesc( $targets . '.published_at' )
			->orderByDesc( $targets . '.id' )
			->limit( $this->limit( $limit ) )
			->with( [
				'account',
				'post',
				'metric',
				'segments' => static fn ( $query ) => $query->where( 'position', 0 ),
			] )
			->get()
			->filter( static fn ( SocialPostTarget $target ): bool => null !== $target->metric )
			->map( static function ( SocialPostTarget $target ): TopPost {
				$segment = $target->segments->first();

				return new TopPost(
					target: $target,
					account: $target->account,
					post: $target->post,
					segment: $segment,
					metric: $target->metric,
					engagement: $target->metric->engagement,
					url: SocialAccount::webUrl( $segment?->external_url ),
					sourceType: $target->post->source_type,
					sourceId: $target->post->source_id,
					publishedAt: $target->published_at,
				);
			} )
			->values()
			->all();
	}

	/**
	 * Gets the next scheduled posts, soonest first.
	 *
	 * Each post comes with its targets, their accounts, and their first
	 * segments, which is enough to show its time, networks and an excerpt.
	 *
	 * @since 1.0.0
	 *
	 * @param  int                     $limit  How many to return, from 1 to MAX_LIMIT.
	 * @param  DateTimeInterface|null  $from   The earliest scheduled time to include. Defaults to now.
	 *
	 * @return Collection<int, SocialPost> The posts.
	 */
	public function upcomingPosts( int $limit = 10, ?DateTimeInterface $from = null ): Collection
	{
		$from = null === $from ? CarbonImmutable::now( 'UTC' ) : CarbonImmutable::instance( $from )->utc();

		return SocialPost::query()
			->where( 'status', PostStatus::Scheduled->value )
			->where( 'scheduled_at', '>=', $from )
			->orderBy( 'scheduled_at' )
			->orderBy( 'id' )
			->limit( $this->limit( $limit ) )
			->with( [
				'targets.account',
				'targets.segments' => static fn ( $query ) => $query->where( 'position', 0 ),
			] )
			->get();
	}

	/**
	 * Gets each account's snapshot on the latest or earliest day in a range that reports followers.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<int>             $ids   The account ids.
	 * @param  string                $edge  `max` for the latest day, `min` for the earliest.
	 * @param  CarbonImmutable|null  $from  The first day, or null for no lower bound.
	 * @param  CarbonImmutable       $to    The last day.
	 *
	 * @return array<int, array{date: CarbonImmutable, followers: int}> The snapshots, keyed by account id.
	 */
	protected function followersAt( array $ids, string $edge, ?CarbonImmutable $from, CarbonImmutable $to ): array
	{
		$table = Tables::ACCOUNT_METRICS;
		$query = SocialAccountMetric::query()->toBase();
		$edges = SocialAccountMetric::query()
			->toBase()
			->select( 'social_account_id' )
			->selectRaw( sprintf( '%s(%s) as edge_date', 'min' === $edge ? 'min' : 'max', $query->getGrammar()->wrap( 'date' ) ) )
			->whereIn( 'social_account_id', $ids )
			->when( null !== $from, static fn ( $builder ) => $builder->where( 'date', '>=', $from->format( UtcDate::FORMAT ) ) )
			->where( 'date', '<=', $to->format( UtcDate::FORMAT ) )
			->whereNotNull( 'followers' )
			->groupBy( 'social_account_id' );

		$snapshots = [];

		$rows = $query
			->select( [ $table . '.social_account_id', $table . '.date', $table . '.followers' ] )
			->joinSub( $edges, 'edges', static function ( JoinClause $join ) use ( $table ): void {
				$join->on( $table . '.social_account_id', '=', 'edges.social_account_id' )
					->on( $table . '.date', '=', 'edges.edge_date' );
			} )
			->get();

		foreach ( $rows as $row ) {
			$snapshots[ (int) $row->social_account_id ] = [
				'date'      => $this->day( $row->date ),
				'followers' => (int) $row->followers,
			];
		}

		return $snapshots;
	}

	/**
	 * Counts the targets each account published in a period.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<int>  $ids     The account ids.
	 * @param  Period     $period  The UTC days.
	 *
	 * @return array<int, int> The counts, keyed by account id. Accounts with none are left out.
	 */
	protected function postsSent( array $ids, Period $period ): array
	{
		$counts = [];

		$rows = SocialPostTarget::query()
			->toBase()
			->select( 'social_account_id' )
			->selectRaw( 'count(*) as aggregate' )
			->whereIn( 'social_account_id', $ids )
			->where( 'published_at', '>=', $period->startsAt() )
			->where( 'published_at', '<', $period->endsBefore() )
			->groupBy( 'social_account_id' )
			->get();

		foreach ( $rows as $row ) {
			$counts[ (int) $row->social_account_id ] = (int) $row->aggregate;
		}

		return $counts;
	}

	/**
	 * Loads the accounts to summarize.
	 *
	 * @since 1.0.0
	 *
	 * @param  iterable<int|SocialAccount>|null  $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return Collection<int, SocialAccount> The accounts, in id order.
	 */
	protected function accounts( ?iterable $accounts ): Collection
	{
		if ( null === $accounts ) {
			return $this->activeAccounts()->get();
		}

		$ids = $this->idsOf( $accounts );

		if ( [] === $ids ) {
			return new Collection();
		}

		return SocialAccount::query()->whereKey( $ids )->orderBy( 'id' )->get();
	}

	/**
	 * Gets the ids of the accounts to read.
	 *
	 * @since 1.0.0
	 *
	 * @param  iterable<int|SocialAccount>|null  $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return list<int> The ids.
	 */
	protected function accountIds( ?iterable $accounts ): array
	{
		if ( null === $accounts ) {
			return array_map( 'intval', $this->activeAccounts()->pluck( 'id' )->all() );
		}

		return $this->idsOf( $accounts );
	}

	/**
	 * Queries every account that isn't disconnected, in id order.
	 *
	 * @since 1.0.0
	 *
	 * @return Builder<SocialAccount> The query.
	 */
	protected function activeAccounts(): Builder
	{
		return SocialAccount::query()
			->where( 'status', '!=', AccountStatus::Disconnected->value )
			->orderBy( 'id' );
	}

	/**
	 * Converts accounts and account ids to a list of unique ids.
	 *
	 * @since 1.0.0
	 *
	 * @param  iterable<mixed>  $accounts  The accounts or ids.
	 *
	 * @throws InvalidArgumentException When an item isn't an account or a positive integer id.
	 *
	 * @return list<int> The ids.
	 */
	protected function idsOf( iterable $accounts ): array
	{
		$ids = [];

		foreach ( $accounts as $account ) {
			$id = match ( true ) {
				$account instanceof SocialAccount                                             => $account->getKey(),
				is_int( $account )                                                            => $account,
				is_string( $account ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $account ) => (int) $account,
				default                                                                       => null,
			};

			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( sprintf( 'Accounts must be SocialAccount models or positive integer ids; %s given.', get_debug_type( $account ) ) );
			}

			$ids[ $id ] = $id;
		}

		return array_values( $ids );
	}

	/**
	 * Keeps a requested limit within 1 and MAX_LIMIT.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $limit  The requested limit.
	 *
	 * @return int The limit.
	 */
	protected function limit( int $limit ): int
	{
		return min( static::MAX_LIMIT, max( 1, $limit ) );
	}

	/**
	 * Reads a stored date column as UTC midnight.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $value  The stored value: `Y-m-d`, or `Y-m-d H:i:s` on some drivers.
	 *
	 * @return CarbonImmutable The day.
	 */
	protected function day( mixed $value ): CarbonImmutable
	{
		return CarbonImmutable::createFromFormat( '!' . UtcDate::FORMAT, substr( (string) $value, 0, 10 ), 'UTC' );
	}
}
