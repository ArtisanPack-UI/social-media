<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Events\MetricsSynced;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Metrics\MetricsSync;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->fake    = SocialMedia::fake();
	$this->account = SocialAccount::factory()->create();
	$this->sync    = fn (): MetricsSync => app( MetricsSync::class );
	$this->publish = function ( ?CarbonImmutable $at = null, int $segments = 1, ?SocialAccount $account = null ): SocialPostTarget {
		$factory = SocialPostTarget::factory();

		if ( $segments > 1 ) {
			$factory = $factory->thread( $segments );
		}

		$target = $factory->published()->create( [ 'social_account_id' => ( $account ?? $this->account )->id ] );

		if ( null !== $at ) {
			forceStatus( $target, $target->status, [ 'published_at' => $at ] );
		}

		return $target->fresh();
	};
	$this->postId  = fn ( SocialPostTarget $target, int $position = 0 ): string => (string) $target->segments()->where( 'position', $position )->value( 'external_post_id' );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

describe( 'account snapshots', function (): void {
	it( 'stores today\'s snapshot and fires MetricsSynced', function (): void {
		Event::fake( [ MetricsSynced::class ] );
		$this->fake->withAccountMetrics( new AccountMetrics( followers: 120, following: 30, posts: null ) );

		$snapshot = ( $this->sync )()->syncAccount( $this->account );

		expect( $snapshot )
			->followers->toBe( 120 )
			->following->toBe( 30 )
			->posts->toBeNull()
			->and( $snapshot->date->toDateString() )->toBe( '2026-12-15' );

		Event::assertDispatched( MetricsSynced::class, fn ( MetricsSynced $event ): bool => $event->account->is( $this->account ) && MetricsSynced::ACCOUNT === $event->scope && 1 === $event->synced );
	} );

	it( 'replaces the day\'s snapshot when synced again', function (): void {
		$this->fake->withAccountMetrics( new AccountMetrics( followers: 1 ) );
		( $this->sync )()->syncAccount( $this->account );

		$this->fake->withAccountMetrics( new AccountMetrics( followers: 2 ) );
		( $this->sync )()->syncAccount( $this->account );

		expect( SocialAccountMetric::query()->pluck( 'followers' )->all() )->toBe( [ 2 ] );
	} );

	it( 'skips accounts that aren\'t connected', function ( AccountStatus $status ): void {
		forceStatus( $this->account, $status );

		expect( ( $this->sync )()->syncAccount( $this->account ) )->toBeNull()
			->and( $this->fake->calls() )->toBeEmpty()
			->and( SocialAccountMetric::query()->count() )->toBe( 0 );
	} )->with( [ AccountStatus::ReconnectRequired, AccountStatus::Disconnected ] );

	it( 'doesn\'t call the network while the publishing gate is closed', function (): void {
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

		expect( fn () => ( $this->sync )()->syncAccount( $this->account ) )->toThrow( PublishingGateClosedException::class );

		expect( $this->fake->calls() )->toBeEmpty()
			->and( SocialAccountMetric::query()->count() )->toBe( 0 );
	} );

	it( 'refreshes refused credentials once and retries', function (): void {
		$this->fake->failOn( FakeSocialNetwork::FETCH_ACCOUNT_METRICS, FakeFailure::authentication() );
		$this->fake->withAccountMetrics( new AccountMetrics( followers: 5 ) );

		expect( ( $this->sync )()->syncAccount( $this->account )->followers )->toBe( 5 )
			->and( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
			->and( $this->account->fresh()->status )->toBe( AccountStatus::Connected );
	} );

	it( 'moves the account to reconnect_required when the network refuses it again', function (): void {
		$this->fake->failOn( FakeSocialNetwork::FETCH_ACCOUNT_METRICS, FakeFailure::authentication( 'Token revoked.' ), times: 2 );

		expect( fn () => ( $this->sync )()->syncAccount( $this->account ) )->toThrow( AuthenticationException::class );

		expect( $this->account->fresh() )
			->status->toBe( AccountStatus::ReconnectRequired )
			->status_message->toBe( 'Token revoked.' );
	} );

	it( 'refreshes credentials that are about to expire before the call', function (): void {
		$account = SocialAccount::factory()->create( [
			'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->addMinute() ),
		] );

		( $this->sync )()->syncAccount( $account );

		expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
			->and( SocialAccountMetric::query()->where( 'social_account_id', $account->id )->exists() )->toBeTrue();
	} );

	it( 'doesn\'t call the network when the gate closes during a due refresh', function (): void {
		$account = SocialAccount::factory()->create( [
			'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'expiring', CarbonImmutable::now( 'UTC' )->addMinute() ),
		] );
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 2 ) );

		expect( fn () => ( $this->sync )()->syncAccount( $account ) )->toThrow( PublishingGateClosedException::class );

		expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
			->and( $this->fake->calls( FakeSocialNetwork::FETCH_ACCOUNT_METRICS ) )->toBeEmpty();
	} );

	it( 'doesn\'t retry the call when the gate closes during the refresh after a refusal', function (): void {
		$this->fake->failOn( FakeSocialNetwork::FETCH_ACCOUNT_METRICS, FakeFailure::authentication() );
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 3 ) );

		expect( fn () => ( $this->sync )()->syncAccount( $this->account ) )->toThrow( PublishingGateClosedException::class );

		expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
			->and( $this->fake->calls( FakeSocialNetwork::FETCH_ACCOUNT_METRICS ) )->toHaveCount( 1 )
			->and( $this->account->fresh()->status )->toBe( AccountStatus::Connected );
	} );
} );

describe( 'target totals', function (): void {
	it( 'stores the latest totals of recently published posts and fires MetricsSynced', function (): void {
		Event::fake( [ MetricsSynced::class ] );
		$first  = ( $this->publish )();
		$second = ( $this->publish )();
		$this->fake->withPostMetrics( ( $this->postId )( $first ), new PostMetrics( likes: 4, reposts: 1, replies: 2, quotes: 0 ) );
		$this->fake->withPostMetrics( ( $this->postId )( $second ), new PostMetrics( notes: 9 ) );

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 2 )
			->and( $first->metric )->likes->toBe( 4 )->engagement->toBe( 7 )->notes->toBeNull()
			->and( $second->metric )->notes->toBe( 9 )->likes->toBeNull()->engagement->toBe( 9 );

		Event::assertDispatched( MetricsSynced::class, fn ( MetricsSynced $event ): bool => MetricsSynced::TARGETS === $event->scope && 2 === $event->synced );
	} );

	it( 'is idempotent: syncing again updates the rows instead of adding more', function (): void {
		$target = ( $this->publish )();
		$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 1 ) );
		( $this->sync )()->syncTargets( $this->account );

		$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 3 ) );
		( $this->sync )()->syncTargets( $this->account );

		expect( SocialTargetMetric::query()->count() )->toBe( 1 )
			->and( $target->metric->likes )->toBe( 3 );
	} );

	it( 'uses a thread\'s first segment', function (): void {
		$thread = ( $this->publish )( segments: 3 );
		$this->fake->withPostMetrics( ( $this->postId )( $thread, 0 ), new PostMetrics( likes: 10 ) );
		$this->fake->withPostMetrics( ( $this->postId )( $thread, 1 ), new PostMetrics( likes: 99 ) );

		( $this->sync )()->syncTargets( $this->account );

		expect( $thread->metric->likes )->toBe( 10 );
	} );

	it( 'only syncs posts published within the window', function (): void {
		config( [ 'social-media.metrics.window_days' => 7 ] );
		$recent = ( $this->publish )( CarbonImmutable::now( 'UTC' )->subDays( 7 ) );
		$old    = ( $this->publish )( CarbonImmutable::now( 'UTC' )->subDays( 7 )->subSecond() );

		foreach ( [ $recent, $old ] as $target ) {
			$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 1 ) );
		}

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 1 )
			->and( $recent->metric )->not->toBeNull()
			->and( $old->metric )->toBeNull();
	} );

	it( 'defaults to a 30-day window', function (): void {
		$inside  = ( $this->publish )( CarbonImmutable::now( 'UTC' )->subDays( 29 ) );
		$outside = ( $this->publish )( CarbonImmutable::now( 'UTC' )->subDays( 31 ) );

		foreach ( [ $inside, $outside ] as $target ) {
			$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 1 ) );
		}

		( $this->sync )()->syncTargets( $this->account );

		expect( $inside->metric )->not->toBeNull()
			->and( $outside->metric )->toBeNull();
	} );

	it( 'only syncs this account\'s published targets', function (): void {
		$other   = ( $this->publish )( account: SocialAccount::factory()->create() );
		$pending = SocialPostTarget::factory()->create( [ 'social_account_id' => $this->account->id ] );
		$this->fake->withPostMetrics( ( $this->postId )( $other ), new PostMetrics( likes: 1 ) );

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 0 )
			->and( $this->fake->calls( FakeSocialNetwork::FETCH_POST_METRICS ) )->toBeEmpty()
			->and( $other->metric )->toBeNull()
			->and( $pending->metric )->toBeNull();
	} );

	it( 'keeps the last totals of a post the network no longer returns', function (): void {
		$target = ( $this->publish )();
		$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 6 ) );
		( $this->sync )()->syncTargets( $this->account );

		$this->fake = SocialMedia::fake();

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 0 )
			->and( $target->metric->likes )->toBe( 6 )
			->and( $target->metric->synced_at->toDateTimeString() )->toBe( '2026-12-15 12:00:00' );
	} );

	it( 'leaves a post the network doesn\'t return without totals', function (): void {
		$returned = ( $this->publish )();
		$deleted  = ( $this->publish )();
		$this->fake->withPostMetrics( ( $this->postId )( $returned ), new PostMetrics( likes: 1 ) );

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 1 )
			->and( $deleted->metric )->toBeNull();
	} );

	it( 'asks for the posts in batches', function (): void {
		config( [ 'social-media.metrics.batch_size' => 2 ] );

		foreach ( range( 1, 5 ) as $ignored ) {
			$target = ( $this->publish )();
			$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 1 ) );
		}

		expect( ( $this->sync )()->syncTargets( $this->account ) )->toBe( 5 )
			->and( $this->fake->calls( FakeSocialNetwork::FETCH_POST_METRICS ) )->toHaveCount( 3 );
	} );

	it( 'doesn\'t call the network while the publishing gate is closed', function (): void {
		( $this->publish )();
		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

		expect( fn () => ( $this->sync )()->syncTargets( $this->account ) )->toThrow( PublishingGateClosedException::class );

		expect( $this->fake->calls() )->toBeEmpty();
	} );

	it( 'stops before the next batch when the gate closes part-way, keeping the batches stored', function (): void {
		config( [ 'social-media.metrics.batch_size' => 1 ] );
		$first  = ( $this->publish )();
		$second = ( $this->publish )();

		foreach ( [ $first, $second ] as $target ) {
			$this->fake->withPostMetrics( ( $this->postId )( $target ), new PostMetrics( likes: 2 ) );
		}

		app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 2 ) );

		expect( fn () => ( $this->sync )()->syncTargets( $this->account ) )->toThrow( PublishingGateClosedException::class );

		expect( $this->fake->calls( FakeSocialNetwork::FETCH_POST_METRICS ) )->toHaveCount( 1 )
			->and( $first->metric->likes )->toBe( 2 )
			->and( $second->metric )->toBeNull();
	} );

	it( 'lets a rate limit through to the caller', function (): void {
		( $this->publish )();
		$this->fake->failOn( FakeSocialNetwork::FETCH_POST_METRICS, FakeFailure::rateLimited( retryAfter: 60 ) );

		expect( fn () => ( $this->sync )()->syncTargets( $this->account ) )->toThrow( RateLimitedException::class );
	} );

	it( 'moves the account to reconnect_required when the network refuses it twice', function (): void {
		( $this->publish )();
		$this->fake->failOn( FakeSocialNetwork::FETCH_POST_METRICS, FakeFailure::authentication(), times: 2 );

		expect( fn () => ( $this->sync )()->syncTargets( $this->account ) )->toThrow( AuthenticationException::class );

		expect( $this->account->fresh()->status )->toBe( AccountStatus::ReconnectRequired );
	} );
} );
