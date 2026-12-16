<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Metrics\AccountSummary;
use ArtisanPackUI\SocialMedia\Metrics\FollowerCount;
use ArtisanPackUI\SocialMedia\Metrics\MetricsAggregator;
use ArtisanPackUI\SocialMedia\Metrics\Period;
use ArtisanPackUI\SocialMedia\Metrics\TopPost;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );
	Http::preventStrayRequests();

	$this->metrics  = fn (): MetricsAggregator => SocialMedia::metrics();
	$this->period   = Period::between( '2026-12-01', '2026-12-10' );
	$this->snapshot = function ( SocialAccount $account, string $date, ?int $followers ): void {
		SocialAccountMetric::factory()->create( [
			'social_account_id' => $account->id,
			'date'              => $date,
			'followers'         => $followers,
			'captured_at'       => CarbonImmutable::parse( $date . ' 23:00:00', 'UTC' ),
		] );
	};
	$this->publish = function ( SocialAccount $account, string $at, ?int $likes = 0, array $post = [], int $segments = 1 ): SocialPostTarget {
		$factory = SocialPostTarget::factory();

		if ( $segments > 1 ) {
			$factory = $factory->thread( $segments );
		}

		$target = $factory->published()->create( [
			'social_post_id'    => SocialPost::factory()->published()->create( $post )->id,
			'social_account_id' => $account->id,
		] );

		forceStatus( $target, TargetStatus::Published, [ 'published_at' => CarbonImmutable::parse( $at, 'UTC' ) ] );

		if ( null !== $likes ) {
			SocialTargetMetric::factory()->create( [
				'social_post_target_id' => $target->id,
				'likes'                 => $likes,
				'reposts'               => null,
				'replies'               => null,
				'quotes'                => null,
				'notes'                 => null,
			] );
		}

		return $target->fresh();
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'is reached through the facade', function (): void {
	expect( SocialMedia::metrics() )->toBeInstanceOf( MetricsAggregator::class );
} );

describe( 'account summaries', function (): void {
	it( 'reports followers at the period\'s end, growth since the day before it, and posts sent in it', function (): void {
		$account = SocialAccount::factory()->create();

		( $this->snapshot )( $account, '2026-11-29', 90 );
		( $this->snapshot )( $account, '2026-11-30', 100 );
		( $this->snapshot )( $account, '2026-12-01', 104 );
		( $this->snapshot )( $account, '2026-12-09', 130 );
		( $this->snapshot )( $account, '2026-12-14', 999 );

		( $this->publish )( $account, '2026-11-30 23:59:59' );
		( $this->publish )( $account, '2026-12-01 00:00:00' );
		( $this->publish )( $account, '2026-12-05 12:00:00', segments: 3 );
		( $this->publish )( $account, '2026-12-10 23:59:59' );
		( $this->publish )( $account, '2026-12-11 00:00:00' );

		$summaries = ( $this->metrics )()->accountSummaries( $this->period );

		expect( $summaries )->toHaveCount( 1 )
			->and( $summaries[0] )->toBeInstanceOf( AccountSummary::class )
			->and( $summaries[0]->account->is( $account ) )->toBeTrue()
			->and( $summaries[0] )
			->followers->toBe( 130 )
			->followersAtStart->toBe( 100 )
			->growth->toBe( 30 )
			->postsSent->toBe( 3 )
			->and( $summaries[0]->followersOn->toDateString() )->toBe( '2026-12-09' );
	} );

	it( 'measures growth from the earliest snapshot in the period for an account synced only since it started', function (): void {
		$account = SocialAccount::factory()->create();

		( $this->snapshot )( $account, '2026-12-04', 50 );
		( $this->snapshot )( $account, '2026-12-08', 45 );

		$summary = ( $this->metrics )()->accountSummaries( $this->period )[0];

		expect( $summary )
			->followers->toBe( 45 )
			->followersAtStart->toBe( 50 )
			->growth->toBe( -5 );
	} );

	it( 'reports no growth for a one-day period with a single snapshot', function (): void {
		$account = SocialAccount::factory()->create();

		( $this->snapshot )( $account, '2026-12-05', 100 );

		expect( ( $this->metrics )()->accountSummaries( Period::between( '2026-12-05', '2026-12-05' ) )[0] )
			->followers->toBe( 100 )
			->followersAtStart->toBe( 100 )
			->growth->toBe( 0 );
	} );

	it( 'skips snapshots whose network didn\'t report followers', function (): void {
		$account = SocialAccount::factory()->create();

		( $this->snapshot )( $account, '2026-11-30', null );
		( $this->snapshot )( $account, '2026-12-02', 20 );
		( $this->snapshot )( $account, '2026-12-10', null );

		$summary = ( $this->metrics )()->accountSummaries( $this->period )[0];

		expect( $summary )
			->followers->toBe( 20 )
			->followersAtStart->toBe( 20 )
			->growth->toBe( 0 )
			->and( $summary->followersOn->toDateString() )->toBe( '2026-12-02' );
	} );

	it( 'reports null, not 0, for an account with no follower counts', function (): void {
		SocialAccount::factory()->create();

		$summary = ( $this->metrics )()->accountSummaries( $this->period )[0];

		expect( $summary )
			->followers->toBeNull()
			->followersOn->toBeNull()
			->followersAtStart->toBeNull()
			->growth->toBeNull()
			->postsSent->toBe( 0 );
	} );

	it( 'leaves out disconnected accounts by default, and keeps them when asked for', function (): void {
		$connected    = SocialAccount::factory()->create();
		$reconnect    = SocialAccount::factory()->reconnectRequired()->create();
		$disconnected = SocialAccount::factory()->disconnected()->create();

		$default = array_map( static fn ( AccountSummary $summary ): int => $summary->account->id, ( $this->metrics )()->accountSummaries( $this->period ) );
		$asked   = array_map(
			static fn ( AccountSummary $summary ): int => $summary->account->id,
			( $this->metrics )()->accountSummaries( $this->period, [ (string) $disconnected->id, $connected ] ),
		);

		expect( $default )->toBe( [ $connected->id, $reconnect->id ] )
			->and( $asked )->toBe( [ $connected->id, $disconnected->id ] );
	} );

	it( 'reads only the accounts asked for', function (): void {
		$mine  = SocialAccount::factory()->create();
		$other = SocialAccount::factory()->create();

		( $this->snapshot )( $other, '2026-12-05', 500 );
		( $this->publish )( $other, '2026-12-05 12:00:00' );

		$summaries = ( $this->metrics )()->accountSummaries( $this->period, [ $mine->id, $mine->id ] );

		expect( $summaries )->toHaveCount( 1 )
			->and( $summaries[0] )->followers->toBeNull()->postsSent->toBe( 0 )
			->and( ( $this->metrics )()->accountSummaries( $this->period, [] ) )->toBe( [] );
	} );

	it( 'doesn\'t count targets that weren\'t published', function (): void {
		$account = SocialAccount::factory()->create();

		SocialPostTarget::factory()->pending()->create( [ 'social_account_id' => $account->id ] );
		SocialPostTarget::factory()->failed()->create( [ 'social_account_id' => $account->id ] );

		expect( ( $this->metrics )()->accountSummaries( $this->period )[0]->postsSent )->toBe( 0 );
	} );

	it( 'refuses an account that isn\'t a model or an id', function ( mixed $account ): void {
		( $this->metrics )()->accountSummaries( $this->period, [ $account ] );
	} )->throws( InvalidArgumentException::class, 'SocialAccount models or positive integer ids' )->with( [
		'zero'          => 0,
		'negative'      => -3,
		'float'         => 1.5,
		'non-numeric'   => 'abc',
		'leading zero'  => '01',
		'object'        => new stdClass(),
		'unsaved model' => fn () => new SocialAccount(),
	] );
} );

it( 'never serializes an account\'s credentials', function (): void {
	$account = SocialAccount::factory()->create();
	( $this->snapshot )( $account, '2026-12-05', 10 );
	( $this->publish )( $account, '2026-12-05 10:00:00', 1 );

	$json = json_encode( [
		( $this->metrics )()->accountSummaries( $this->period ),
		( $this->metrics )()->topPosts( $this->period ),
	], JSON_THROW_ON_ERROR );

	expect( $json )->toContain( '"followers":10' )
		->toContain( '"engagement":1' )
		->not->toContain( '"auth"' )
		->not->toContain( $account->auth->accessToken );
} );

describe( 'follower series', function (): void {
	it( 'gets each account\'s followers per day in date order, leaving out days without a count', function (): void {
		$first  = SocialAccount::factory()->create();
		$second = SocialAccount::factory()->create();
		$empty  = SocialAccount::factory()->create();

		( $this->snapshot )( $first, '2026-11-30', 1 );
		( $this->snapshot )( $first, '2026-12-03', 12 );
		( $this->snapshot )( $first, '2026-12-01', 10 );
		( $this->snapshot )( $first, '2026-12-02', null );
		( $this->snapshot )( $first, '2026-12-10', 15 );
		( $this->snapshot )( $first, '2026-12-11', 16 );
		( $this->snapshot )( $second, '2026-12-05', 300 );

		$series = ( $this->metrics )()->followerSeries( $this->period );
		$points = static fn ( array $points ): array => array_map(
			static fn ( FollowerCount $point ): array => [ $point->date->toDateString(), $point->followers ],
			$points,
		);

		expect( array_keys( $series ) )->toBe( [ $first->id, $second->id, $empty->id ] )
			->and( $points( $series[ $first->id ] ) )->toBe( [ [ '2026-12-01', 10 ], [ '2026-12-03', 12 ], [ '2026-12-10', 15 ] ] )
			->and( $points( $series[ $second->id ] ) )->toBe( [ [ '2026-12-05', 300 ] ] )
			->and( $series[ $empty->id ] )->toBe( [] )
			->and( $series[ $first->id ][0]->date->timezoneName )->toBe( 'UTC' );
	} );

	it( 'reads only the accounts asked for', function (): void {
		$mine  = SocialAccount::factory()->create();
		$other = SocialAccount::factory()->create();

		( $this->snapshot )( $mine, '2026-12-05', 1 );
		( $this->snapshot )( $other, '2026-12-05', 2 );

		expect( array_keys( ( $this->metrics )()->followerSeries( $this->period, [ $mine ] ) ) )->toBe( [ $mine->id ] )
			->and( ( $this->metrics )()->followerSeries( $this->period, [] ) )->toBe( [] );
	} );
} );

describe( 'top posts', function (): void {
	it( 'ranks the period\'s published targets by stored engagement, ties going to the latest', function (): void {
		$account = SocialAccount::factory()->create();

		$low    = ( $this->publish )( $account, '2026-12-02 10:00:00', 5 );
		$high   = ( $this->publish )( $account, '2026-12-03 10:00:00', 50 );
		$older  = ( $this->publish )( $account, '2026-12-04 10:00:00', 20 );
		$newer  = ( $this->publish )( $account, '2026-12-06 10:00:00', 20 );
		( $this->publish )( $account, '2026-11-30 23:59:59', 999 );
		( $this->publish )( $account, '2026-12-11 00:00:00', 999 );
		( $this->publish )( $account, '2026-12-05 10:00:00', null );

		$ranked = array_map( static fn ( TopPost $post ): int => $post->target->id, ( $this->metrics )()->topPosts( $this->period ) );

		expect( $ranked )->toBe( [ $high->id, $newer->id, $older->id, $low->id ] );
	} );

	it( 'carries the network URL and the source reference', function (): void {
		$account = SocialAccount::factory()->create();
		$target  = ( $this->publish )( $account, '2026-12-05 10:00:00', 7, [ 'source_type' => 'post', 'source_id' => '42' ], segments: 2 );
		$first   = $target->segments()->where( 'position', 0 )->firstOrFail();

		$top = ( $this->metrics )()->topPosts( $this->period )[0];

		expect( $top )
			->engagement->toBe( 7 )
			->url->toBe( $first->external_url )
			->sourceType->toBe( 'post' )
			->sourceId->toBe( '42' )
			->and( $top->segment->id )->toBe( $first->id )
			->and( $top->account->is( $account ) )->toBeTrue()
			->and( $top->post->id )->toBe( $target->social_post_id )
			->and( $top->metric->likes )->toBe( 7 )
			->and( $top->publishedAt->toDateTimeString() )->toBe( '2026-12-05 10:00:00' );
	} );

	it( 'drops a URL that isn\'t http(s)', function (): void {
		$target = ( $this->publish )( SocialAccount::factory()->create(), '2026-12-05 10:00:00', 1 );
		$target->segments()->update( [ 'external_url' => 'javascript:alert(1)' ] );

		expect( ( $this->metrics )()->topPosts( $this->period )[0]->url )->toBeNull();
	} );

	it( 'returns the totals it ranked by, even when a sync or prune changes them before the posts load', function (): void {
		$account = SocialAccount::factory()->create();
		$first   = ( $this->publish )( $account, '2026-12-05 10:00:00', 10 );
		$second  = ( $this->publish )( $account, '2026-12-06 10:00:00', 9 );
		$done    = false;

		DB::listen( function ( $query ) use ( &$done, $first, $second ): void {
			if ( ! $done && str_contains( $query->sql, 'engagement' ) && str_contains( $query->sql, 'order by' ) ) {
				$done = true;
				SocialTargetMetric::query()->where( 'social_post_target_id', $second->id )->update( [ 'likes' => 20, 'engagement' => 20 ] );
				SocialTargetMetric::query()->where( 'social_post_target_id', $first->id )->delete();
			}
		} );

		$top = ( $this->metrics )()->topPosts( $this->period );

		expect( $done )->toBeTrue()
			->and( array_map( static fn ( TopPost $post ): array => [ $post->target->id, $post->engagement, $post->metric->likes ], $top ) )
			->toBe( [ [ $first->id, 10, 10 ], [ $second->id, 9, 9 ] ] )
			->and( $top[0]->target->metric )->toBe( $top[0]->metric )
			->and( $top[0]->metric->exists )->toBeTrue()
			->and( $top[0]->target->getAttributes() )->not->toHaveKey( 'ranked_metric__engagement' )
			->and( $top[0]->target->isDirty() )->toBeFalse()
			->and( $top[0]->metric->synced_at )->toBeInstanceOf( CarbonImmutable::class );
	} );

	it( 'returns at most the limit, kept between 1 and the maximum', function (): void {
		$account = SocialAccount::factory()->create();

		foreach ( range( 1, 4 ) as $day ) {
			( $this->publish )( $account, sprintf( '2026-12-0%d 10:00:00', $day ), $day );
		}

		expect( ( $this->metrics )()->topPosts( $this->period, 2 ) )->toHaveCount( 2 )
			->and( ( $this->metrics )()->topPosts( $this->period, 0 ) )->toHaveCount( 1 )
			->and( ( $this->metrics )()->topPosts( $this->period, 10_000 ) )->toHaveCount( 4 );
	} );

	it( 'reads only the accounts asked for, and none that are disconnected by default', function (): void {
		$mine         = SocialAccount::factory()->create();
		$other        = SocialAccount::factory()->create();
		$disconnected = SocialAccount::factory()->disconnected()->create();

		$kept = ( $this->publish )( $mine, '2026-12-05 10:00:00', 1 );
		( $this->publish )( $other, '2026-12-05 10:00:00', 2 );
		( $this->publish )( $disconnected, '2026-12-05 10:00:00', 3 );

		$top = static fn ( array $posts ): array => array_map( static fn ( TopPost $post ): int => $post->account->id, $posts );

		expect( $top( ( $this->metrics )()->topPosts( $this->period, accounts: [ $kept->social_account_id ] ) ) )->toBe( [ $mine->id ] )
			->and( $top( ( $this->metrics )()->topPosts( $this->period ) ) )->toBe( [ $other->id, $mine->id ] )
			->and( ( $this->metrics )()->topPosts( $this->period, accounts: [] ) )->toBe( [] );
	} );
} );

describe( 'upcoming posts', function (): void {
	it( 'gets the next scheduled posts, soonest first, with their targets loaded', function (): void {
		$later = SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-12-20 09:00:00', 'UTC' ) )->create();
		$soon  = SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-12-15 12:30:00', 'UTC' ) )->create();
		$now   = SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) )->create();
		SocialPost::factory()->scheduled( CarbonImmutable::parse( '2026-12-15 11:59:59', 'UTC' ) )->create();
		SocialPost::factory()->draft()->create();
		SocialPost::factory()->held()->create();
		SocialPost::factory()->canceled()->create();

		$soon->addTarget( SocialAccount::factory()->create(), [ 'First', 'Second' ] );

		$upcoming = ( $this->metrics )()->upcomingPosts();
		$first    = $upcoming->firstWhere( 'id', $soon->id );

		expect( $upcoming->modelKeys() )->toBe( [ $now->id, $soon->id, $later->id ] )
			->and( $first->relationLoaded( 'targets' ) )->toBeTrue()
			->and( $first->targets[0]->relationLoaded( 'account' ) )->toBeTrue()
			->and( $first->targets[0]->segments->pluck( 'body' )->all() )->toBe( [ 'First' ] );
	} );

	it( 'starts from a given time, and returns at most the limit', function (): void {
		foreach ( [ '2026-12-16', '2026-12-17', '2026-12-18' ] as $day ) {
			SocialPost::factory()->scheduled( CarbonImmutable::parse( $day . ' 09:00:00', 'UTC' ) )->create();
		}

		$from = CarbonImmutable::parse( '2026-12-17 04:00:00', 'America/New_York' );
		$days = static fn ( $posts ): array => $posts->pluck( 'scheduled_at' )->map->toDateString()->all();

		expect( $days( ( $this->metrics )()->upcomingPosts( 10, $from ) ) )->toBe( [ '2026-12-17', '2026-12-18' ] )
			->and( $days( ( $this->metrics )()->upcomingPosts( 10, $from->addSecond() ) ) )->toBe( [ '2026-12-18' ] )
			->and( ( $this->metrics )()->upcomingPosts( 2 ) )->toHaveCount( 2 )
			->and( ( $this->metrics )()->upcomingPosts( -1 ) )->toHaveCount( 1 );
	} );
} );

describe( 'at realistic volumes', function (): void {
	beforeEach( function (): void {
		$accounts = SocialAccount::factory()->count( 25 )->create();
		$start    = CarbonImmutable::parse( '2025-01-01', 'UTC' );
		$stamp    = CarbonImmutable::now( 'UTC' )->format( 'Y-m-d H:i:s' );

		$snapshots = [];

		foreach ( $accounts as $account ) {
			for ( $day = 0; $day < 714; $day++ ) {
				$date        = $start->addDays( $day );
				$snapshots[] = [
					'social_account_id' => $account->id,
					'date'              => $date->format( 'Y-m-d' ),
					'followers'         => 1000 + $day,
					'following'         => null,
					'posts'             => null,
					'captured_at'       => $date->format( 'Y-m-d H:i:s' ),
				];
			}
		}

		foreach ( array_chunk( $snapshots, 500 ) as $chunk ) {
			DB::table( Tables::ACCOUNT_METRICS )->insert( $chunk );
		}

		DB::table( Tables::POSTS )->insert( array_map( static fn (): array => [
			'status'       => PostStatus::Published->value,
			'scheduled_at' => $stamp,
			'created_at'   => $stamp,
			'updated_at'   => $stamp,
		], range( 1, 200 ) ) );

		$postIds = DB::table( Tables::POSTS )->orderBy( 'id' )->pluck( 'id' )->all();
		$targets = [];

		foreach ( $accounts as $index => $account ) {
			foreach ( $postIds as $position => $postId ) {
				$publishedAt = CarbonImmutable::now( 'UTC' )->subHours( ( $position * 25 + $index ) % 4000 )->format( 'Y-m-d H:i:s' );
				$targets[]   = [
					'social_post_id'    => $postId,
					'social_account_id' => $account->id,
					'status'            => TargetStatus::Published->value,
					'attempts'          => 1,
					'published_at'      => $publishedAt,
					'created_at'        => $publishedAt,
					'updated_at'        => $publishedAt,
				];
			}
		}

		foreach ( array_chunk( $targets, 500 ) as $chunk ) {
			DB::table( Tables::POST_TARGETS )->insert( $chunk );
		}

		$metrics = DB::table( Tables::POST_TARGETS )->orderBy( 'id' )->pluck( 'id' )->map( static fn ( mixed $id ): array => [
			'social_post_target_id' => $id,
			'likes'                 => ( (int) $id * 7919 ) % 1000,
			'engagement'            => ( (int) $id * 7919 ) % 1000,
			'synced_at'             => $stamp,
		] )->all();

		foreach ( array_chunk( $metrics, 500 ) as $chunk ) {
			DB::table( Tables::TARGET_METRICS )->insert( $chunk );
		}

		SocialPost::factory()->count( 30 )->scheduled( CarbonImmutable::now( 'UTC' )->addDay() )->create()
			->each( static fn ( SocialPost $post, int $index ) => $post->addTarget( $accounts[ $index % 25 ], [ 'First', 'Second' ] ) );
		SocialPost::factory()->count( 30 )->scheduled( CarbonImmutable::now( 'UTC' )->subDay() )->create();

		$this->queries = [];

		DB::listen( function ( $query ): void {
			$this->queries[] = [ 'sql' => $query->sql, 'bindings' => $query->bindings ];
		} );
	} );

	it( 'runs a fixed number of queries, whatever the number of accounts', function (): void {
		$period = Period::lastDays( 30 );
		$run    = function ( Closure $call ): int {
			$this->queries = [];
			$call();

			return count( $this->queries );
		};

		expect( $run( fn () => ( $this->metrics )()->accountSummaries( $period ) ) )->toBe( 3 )
			->and( $run( fn () => ( $this->metrics )()->followerSeries( $period ) ) )->toBe( 2 )
			->and( $run( fn () => ( $this->metrics )()->topPosts( $period ) ) )->toBe( 4 )
			->and( $run( fn () => ( $this->metrics )()->upcomingPosts() ) )->toBe( 4 );
	} );

	it( 'binds no parameter per account when reading every account', function (): void {
		$period   = Period::lastDays( 30 );
		$bindings = function () use ( $period ): array {
			$counts = [];

			foreach ( [
				'summaries' => fn () => ( $this->metrics )()->accountSummaries( $period ),
				'series'    => fn () => ( $this->metrics )()->followerSeries( $period ),
				'top'       => fn () => ( $this->metrics )()->topPosts( $period ),
			] as $name => $call ) {
				$this->queries = [];
				$results       = $call();

				$counts[ $name ] = [
					'bindings' => array_map( static fn ( array $query ): int => count( $query['bindings'] ), $this->queries ),
					'results'  => count( $results ),
				];
			}

			return $counts;
		};

		$before = $bindings();

		SocialAccount::factory()->count( 30 )->create();

		$after = $bindings();

		expect( $after['summaries']['bindings'] )->toBe( $before['summaries']['bindings'] )
			->and( $after['series']['bindings'] )->toBe( $before['series']['bindings'] )
			->and( $after['top'] )->toBe( $before['top'] )
			->and( $after['summaries']['results'] )->toBe( $before['summaries']['results'] + 30 )
			->and( $after['series']['results'] )->toBe( $before['series']['results'] + 30 );
	} );

	it( 'returns correct rollups over two years of snapshots and 5,000 targets', function (): void {
		$period    = Period::lastDays( 30 );
		$summaries = ( $this->metrics )()->accountSummaries( $period );
		$series    = ( $this->metrics )()->followerSeries( $period );
		$top       = ( $this->metrics )()->topPosts( $period, 25 );
		$inPeriod  = SocialPostTarget::query()->where( 'published_at', '>=', $period->startsAt() )->count();

		expect( $summaries )->toHaveCount( 25 )
			->and( $summaries[0] )->followers->toBe( 1713 )->growth->toBe( 30 )
			->and( array_sum( array_map( static fn ( AccountSummary $summary ): int => $summary->postsSent, $summaries ) ) )->toBe( $inPeriod )
			->and( $series )->toHaveCount( 25 )
			->and( $series[ $summaries[0]->account->id ] )->toHaveCount( 30 )
			->and( $top )->toHaveCount( 25 )
			->and( collect( $top )->pluck( 'engagement' )->all() )->toBe( collect( $top )->pluck( 'engagement' )->sortDesc()->values()->all() )
			->and( $top[0]->engagement )->toBe( (int) SocialTargetMetric::query()
				->whereIn( 'social_post_target_id', SocialPostTarget::query()->where( 'published_at', '>=', $period->startsAt() )->select( 'id' ) )
				->max( 'engagement' ) )
			->and( ( $this->metrics )()->upcomingPosts( 100 ) )->toHaveCount( 30 )
			->and( $inPeriod )->toBeGreaterThan( MetricsAggregator::MAX_LIMIT )
			->and( ( $this->metrics )()->topPosts( $period, 10_000 ) )->toHaveCount( MetricsAggregator::MAX_LIMIT );
	} );

	it( 'serves every query of the metric, target and post tables from an index', function (): void {
		if ( 'sqlite' !== DB::connection()->getDriverName() ) {
			$this->markTestSkipped( 'Reads SQLite query plans.' );
		}

		$period = Period::lastDays( 30 );

		( $this->metrics )()->accountSummaries( $period );
		( $this->metrics )()->followerSeries( $period );
		( $this->metrics )()->topPosts( $period );
		( $this->metrics )()->upcomingPosts();

		$watched = [ Tables::ACCOUNT_METRICS, Tables::TARGET_METRICS, Tables::POST_TARGETS, Tables::POSTS, Tables::POST_SEGMENTS ];
		$plans   = [];

		foreach ( $this->queries as $query ) {
			$plan = collect( DB::select( 'EXPLAIN QUERY PLAN ' . $query['sql'], $query['bindings'] ) )->pluck( 'detail' )->implode( "\n" );

			foreach ( $watched as $table ) {
				expect( $plan )->not->toMatch( '/^SCAN ' . $table . '$/m', "A full scan of {$table}:\n{$query['sql']}\n{$plan}" );
			}

			$plans[] = $plan;
		}

		expect( implode( "\n", $plans ) )
			->toContain( 'sm_account_metrics_account_date_unique' )
			->toContain( 'sm_targets_account_published_index' )
			->toContain( 'sm_target_metrics_target_unique' )
			->toContain( 'sm_posts_status_scheduled_index' );
	} );

	it( 'never calls a network', function (): void {
		Http::fake();
		$period = Period::lastDays( 30 );

		( $this->metrics )()->accountSummaries( $period );
		( $this->metrics )()->followerSeries( $period );
		( $this->metrics )()->topPosts( $period );
		( $this->metrics )()->upcomingPosts();

		Http::assertNothingSent();
	} );
} );
