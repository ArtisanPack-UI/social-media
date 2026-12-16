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
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
	 * The target metric columns topPosts() reads in its ranking query.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected const METRIC_COLUMNS = [ 'id', 'social_post_target_id', 'likes', 'reposts', 'replies', 'quotes', 'notes', 'engagement', 'synced_at' ];

	/**
	 * The prefix of the metric columns' aliases in the ranking query.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const METRIC_PREFIX = 'ranked_metric__';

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

		$scope     = null === $accounts ? $this->accountScope( null ) : array_map( 'intval', $models->modelKeys() );
		$endpoints = $this->followerEndpoints( $scope, $period );
		$postsSent = $this->postsSent( $scope, $period );
		$summaries = [];

		foreach ( $models as $account ) {
			$id        = (int) $account->getKey();
			$endpoint  = $endpoints[ $id ] ?? null;
			$followers = $endpoint['followers'] ?? null;
			$atStart   = $endpoint['before'] ?? $endpoint['first'] ?? null;

			$summaries[] = new AccountSummary(
				account: $account,
				followers: $followers,
				followersOn: $endpoint['date'] ?? null,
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
		$query  = SocialAccountMetric::query()
			->toBase()
			->select( [ 'social_account_id', 'date', 'followers' ] );
		$rows   = $this->whereAccount( $query, 'social_account_id', null === $accounts ? $this->accountScope( null ) : $ids )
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
	 * most recently published. The totals each entry carries are read in the
	 * ranking query itself, so they always match the order.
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
		$scope = $this->accountScope( $accounts );

		if ( [] === $scope ) {
			return [];
		}

		$targets = Tables::POST_TARGETS;
		$metrics = Tables::TARGET_METRICS;
		$query   = SocialPostTarget::query()
			->select( $targets . '.*' )
			->join( $metrics, $metrics . '.social_post_target_id', '=', $targets . '.id' );
		$query   = $this->whereAccount( $query, $targets . '.social_account_id', $scope )
			->where( $targets . '.published_at', '>=', $period->startsAt() )
			->where( $targets . '.published_at', '<', $period->endsBefore() )
			->orderByDesc( $metrics . '.engagement' )
			->orderByDesc( $targets . '.published_at' )
			->orderByDesc( $targets . '.id' )
			->limit( $this->limit( $limit ) )
			->with( [
				'account',
				'post',
				'segments' => static fn ( $query ) => $query->where( 'position', 0 ),
			] );

		foreach ( static::METRIC_COLUMNS as $column ) {
			$query->addSelect( sprintf( '%s.%s as %s%s', $metrics, $column, static::METRIC_PREFIX, $column ) );
		}

		return $query->get()
			->map( function ( SocialPostTarget $target ): TopPost {
				$metric  = $this->takeMetric( $target );
				$segment = $target->segments->first();

				return new TopPost(
					target: $target,
					account: $target->account,
					post: $target->post,
					segment: $segment,
					metric: $metric,
					engagement: $metric->engagement,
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
	 * Reads each account's follower endpoints for a period in one statement.
	 *
	 * Of the snapshots that report followers, it finds the latest on or
	 * before the period's last day, the latest before its first day, and the
	 * earliest within it. One statement reads them all from the same database
	 * state, so a sync rewriting today's row meanwhile can't make the
	 * endpoints describe different versions of it.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure|list<int>  $scope   The account ids, or a subquery that selects them. See accountScope().
	 * @param  Period             $period  The UTC days.
	 *
	 * @return array<int, array{date: CarbonImmutable|null, followers: int|null, before: int|null, first: int|null}> The endpoints, keyed by account id. Accounts without a snapshot are left out.
	 */
	protected function followerEndpoints( Closure|array $scope, Period $period ): array
	{
		$table      = Tables::ACCOUNT_METRICS;
		$connection = ( new SocialAccountMetric() )->getConnection();
		$date       = $connection->getQueryGrammar()->wrap( 'date' );
		$start      = $period->start->format( UtcDate::FORMAT );

		$edges = $connection->query()
			->from( $table )
			->select( 'social_account_id' )
			->selectRaw( sprintf( 'max(%s) as latest_date', $date ) )
			->selectRaw( sprintf( 'max(case when %1$s < ? then %1$s end) as before_date', $date ), [ $start ] )
			->selectRaw( sprintf( 'min(case when %1$s >= ? then %1$s end) as first_date', $date ), [ $start ] );
		$edges = $this->whereAccount( $edges, 'social_account_id', $scope )
			->where( 'date', '<=', $period->end->format( UtcDate::FORMAT ) )
			->whereNotNull( 'followers' )
			->groupBy( 'social_account_id' );

		$join = static fn ( string $alias, string $edge ): Closure => static function ( JoinClause $join ) use ( $alias, $edge ): void {
			$join->on( $alias . '.social_account_id', '=', 'edges.social_account_id' )
				->on( $alias . '.date', '=', 'edges.' . $edge );
		};

		$rows = $connection->query()
			->fromSub( $edges, 'edges' )
			->leftJoin( $table . ' as at_end', $join( 'at_end', 'latest_date' ) )
			->leftJoin( $table . ' as at_before', $join( 'at_before', 'before_date' ) )
			->leftJoin( $table . ' as at_first', $join( 'at_first', 'first_date' ) )
			->select( [
				'edges.social_account_id',
				'edges.latest_date',
				'at_end.followers as end_followers',
				'at_before.followers as before_followers',
				'at_first.followers as first_followers',
			] )
			->get();

		$endpoints = [];

		foreach ( $rows as $row ) {
			$endpoints[ (int) $row->social_account_id ] = [
				'date'      => null === $row->latest_date ? null : $this->day( $row->latest_date ),
				'followers' => null === $row->end_followers ? null : (int) $row->end_followers,
				'before'    => null === $row->before_followers ? null : (int) $row->before_followers,
				'first'     => null === $row->first_followers ? null : (int) $row->first_followers,
			];
		}

		return $endpoints;
	}

	/**
	 * Moves the metric columns the ranking query selected off a target and into its `metric` relation.
	 *
	 * The ranking and the returned totals then come from the same statement,
	 * so a sync or a prune running meanwhile can't make them disagree.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target, with the prefixed metric columns.
	 *
	 * @return SocialTargetMetric The metric, also set as the target's `metric` relation.
	 */
	protected function takeMetric( SocialPostTarget $target ): SocialTargetMetric
	{
		$attributes = $target->getAttributes();
		$values     = [];

		foreach ( static::METRIC_COLUMNS as $column ) {
			$values[ $column ] = $attributes[ static::METRIC_PREFIX . $column ] ?? null;
			unset( $attributes[ static::METRIC_PREFIX . $column ] );
		}

		$target->setRawAttributes( $attributes )->syncOriginal();

		$metric = ( new SocialTargetMetric() )->newFromBuilder( $values, $target->getConnectionName() );
		$target->setRelation( 'metric', $metric );

		return $metric;
	}

	/**
	 * Counts the targets each account published in a period.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure|list<int>  $scope   The account ids, or a subquery that selects them. See accountScope().
	 * @param  Period             $period  The UTC days.
	 *
	 * @return array<int, int> The counts, keyed by account id. Accounts with none are left out.
	 */
	protected function postsSent( Closure|array $scope, Period $period ): array
	{
		$counts = [];

		$query = SocialPostTarget::query()
			->toBase()
			->select( 'social_account_id' )
			->selectRaw( 'count(*) as aggregate' );
		$rows  = $this->whereAccount( $query, 'social_account_id', $scope )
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
	 * Gets the accounts to read as a filter that binds no parameter per account.
	 *
	 * For every account, a subquery that selects the ids of those that aren't
	 * disconnected, so the database never receives a long id list. Otherwise
	 * the validated ids, which whereAccount() inlines as integers.
	 *
	 * @since 1.0.0
	 *
	 * @param  iterable<int|SocialAccount>|null  $accounts  The accounts, or null for every account that isn't disconnected.
	 *
	 * @throws InvalidArgumentException When an account isn't an account or an id.
	 *
	 * @return Closure|list<int> The subquery, or the ids.
	 */
	protected function accountScope( ?iterable $accounts ): Closure|array
	{
		if ( null !== $accounts ) {
			return $this->idsOf( $accounts );
		}

		return static function ( QueryBuilder $query ): void {
			$query->select( 'id' )
				->from( Tables::ACCOUNTS )
				->where( 'status', '!=', AccountStatus::Disconnected->value );
		};
	}

	/**
	 * Limits a query to the accounts in a scope.
	 *
	 * @since 1.0.0
	 *
	 * @template TQuery of Builder|QueryBuilder
	 *
	 * @param  TQuery             $query   The query.
	 * @param  string             $column  The account id column.
	 * @param  Closure|list<int>  $scope   The output of accountScope().
	 *
	 * @return TQuery The query.
	 */
	protected function whereAccount( Builder|QueryBuilder $query, string $column, Closure|array $scope ): Builder|QueryBuilder
	{
		if ( is_array( $scope ) ) {
			return $query->whereIntegerInRaw( $column, $scope );
		}

		return $query->whereIn( $column, $scope );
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
