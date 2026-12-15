<?php

/**
 * MetricsSync service.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Metrics;

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Events\MetricsSynced;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Models\SocialTargetMetric;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;

/**
 * Copies an account's follower counts and its recent posts' engagement into the package's tables.
 *
 * Pages read the stored rows, so no page load calls a network. Both syncs
 * check the publishing gate before calling the network, skip accounts that
 * aren't `connected`, and are safe to repeat: every write is an upsert.
 *
 * An authentication failure refreshes the credentials once and retries. When
 * the network refuses again, the account moves to `reconnect_required`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MetricsSync
{
	/**
	 * Creates the service.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishingGate      $gate         The host's publishing gate.
	 * @param  AccountCredentials  $credentials  Gives clients bound to fresh credentials.
	 * @param  MetricsSettings     $settings     The metrics config.
	 */
	public function __construct(
		protected PublishingGate $gate,
		protected AccountCredentials $credentials,
		protected MetricsSettings $settings,
	) {
	}

	/**
	 * Stores an account's counts as its snapshot for today's UTC day.
	 *
	 * Fires MetricsSynced with the ACCOUNT scope.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws PublishingGateClosedException                         When the publishing gate is closed.
	 * @throws InvalidNetworkDriverException|UnknownNetworkException When the account's network can't be used.
	 * @throws AuthenticationException                               When the network refuses the credentials. The account now needs reconnecting.
	 * @throws RateLimitedException|RejectedException                When the network can't answer right now.
	 *
	 * @return SocialAccountMetric|null The day's snapshot, or null when the account isn't `connected`.
	 */
	public function syncAccount( SocialAccount $account ): ?SocialAccountMetric
	{
		$client = $this->clientFor( $account );

		if ( null === $client ) {
			return null;
		}

		$metrics  = $this->call( $account, $client, static fn ( NetworkClient $client ) => $client->fetchAccountMetrics() );
		$snapshot = SocialAccountMetric::record( $account, $metrics, CarbonImmutable::now( 'UTC' ) );

		Event::dispatch( new MetricsSynced( $account, MetricsSynced::ACCOUNT, 1 ) );

		return $snapshot;
	}

	/**
	 * Stores the latest totals of the account's posts published within the sync window.
	 *
	 * Targets are read in batches of MetricsSettings::batchSize(), and each
	 * batch is written before the next is fetched, so a failure part-way
	 * keeps what was synced. A thread's totals are those of its first
	 * segment. A post the network no longer returns, because it was deleted
	 * or hidden, keeps its last stored totals. Fires MetricsSynced with the
	 * TARGETS scope.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws PublishingGateClosedException                         When the publishing gate is closed.
	 * @throws InvalidNetworkDriverException|UnknownNetworkException When the account's network can't be used.
	 * @throws AuthenticationException                               When the network refuses the credentials. The account now needs reconnecting.
	 * @throws RateLimitedException|RejectedException                When the network can't answer right now.
	 *
	 * @return int|null How many targets were written, or null when the account isn't `connected`.
	 */
	public function syncTargets( SocialAccount $account ): ?int
	{
		$client = $this->clientFor( $account );

		if ( null === $client ) {
			return null;
		}

		$synced = 0;

		$this->windowTargets( $account )->chunkById(
			$this->settings->batchSize(),
			function ( Collection $targets ) use ( $account, &$client, &$synced ): void {
				$synced += $this->syncBatch( $account, $client, $targets );
			},
		);

		Event::dispatch( new MetricsSynced( $account, MetricsSynced::TARGETS, $synced ) );

		return $synced;
	}

	/**
	 * Builds the query for an account's targets published within the sync window.
	 *
	 * It's served by `sm_targets_account_published_index`.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return Builder<SocialPostTarget> The query, with each target's first segment loaded.
	 */
	public function windowTargets( SocialAccount $account ): Builder
	{
		return SocialPostTarget::query()
			->where( 'social_account_id', $account->getKey() )
			->where( 'published_at', '>=', CarbonImmutable::now( 'UTC' )->subDays( $this->settings->windowDays() ) )
			->where( 'status', TargetStatus::Published->value )
			->with( [ 'segments' => static fn ( $query ) => $query->where( 'position', 0 ) ] );
	}

	/**
	 * Checks the gate and the account, and gets a client bound to fresh credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws PublishingGateClosedException                         When the publishing gate is closed.
	 * @throws InvalidNetworkDriverException|UnknownNetworkException When the account's network can't be used.
	 * @throws AuthenticationException                               When the credentials can't be read or refreshed.
	 * @throws RateLimitedException|RejectedException                When a due refresh can't happen right now.
	 *
	 * @return NetworkClient|null The client, or null when the account isn't `connected`.
	 */
	protected function clientFor( SocialAccount $account ): ?NetworkClient
	{
		$this->gate->check()->ensureOpen();

		$account->refresh();

		if ( AccountStatus::Connected !== $account->status ) {
			return null;
		}

		return $this->credentials->client( $account );
	}

	/**
	 * Fetches and stores the totals of one batch of targets.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount                      $account  The account.
	 * @param  NetworkClient                      $client   A client bound to it, replaced when its credentials are refreshed.
	 * @param  Collection<int, SocialPostTarget>  $targets  The batch, with first segments loaded.
	 *
	 * @throws PublishingGateClosedException                                  When the publishing gate closes before the batch is fetched.
	 * @throws AuthenticationException|RateLimitedException|RejectedException When the network refuses or can't answer.
	 *
	 * @return int How many targets were written.
	 */
	protected function syncBatch( SocialAccount $account, NetworkClient &$client, Collection $targets ): int
	{
		$references = [];
		$targetIds  = [];

		foreach ( $targets as $target ) {
			$segment = $target->segments->first();
			$id      = $segment?->external_post_id;

			if ( null === $id || '' === $id ) {
				continue;
			}

			$references[ $id ] ??= new PostReference( id: $id, url: $segment->external_url, meta: $segment->external_meta ?? [] );
			$targetIds[ $id ][]   = (int) $target->getKey();
		}

		if ( [] === $references ) {
			return 0;
		}

		/** @var array<string, PostMetrics> $metrics */
		$metrics = $this->call( $account, $client, static fn ( NetworkClient $client ): array => $client->fetchPostMetrics( array_values( $references ) ) );
		$rows    = [];

		foreach ( $targetIds as $id => $ids ) {
			$values = $metrics[ (string) $id ] ?? null;

			if ( ! $values instanceof PostMetrics ) {
				continue;
			}

			foreach ( $ids as $targetId ) {
				$rows[ $targetId ] = $values;
			}
		}

		return SocialTargetMetric::recordMany( $rows, CarbonImmutable::now( 'UTC' ) );
	}

	/**
	 * Calls the network, refreshing the credentials once if it refuses them.
	 *
	 * The publishing gate is checked right before each call, including the
	 * retry after a refresh, so a gate that closes while a refresh is in
	 * flight stops the call.
	 *
	 * @since 1.0.0
	 *
	 * @template TResult
	 *
	 * @param  SocialAccount                         $account  The account.
	 * @param  NetworkClient                         $client   A client bound to it, replaced when its credentials are refreshed.
	 * @param  Closure( NetworkClient ): TResult     $call     The call.
	 *
	 * @throws PublishingGateClosedException          When the publishing gate is closed.
	 * @throws AuthenticationException                When the network refuses the refreshed credentials too, or the refresh. The account now needs reconnecting.
	 * @throws RateLimitedException|RejectedException When the network can't answer right now.
	 *
	 * @return TResult What the call returned.
	 */
	protected function call( SocialAccount $account, NetworkClient &$client, Closure $call ): mixed
	{
		$this->gate->check()->ensureOpen();

		try {
			return $call( $client );
		} catch ( AuthenticationException $exception ) {
			if ( AccountStatus::Connected !== $account->status ) {
				throw $exception;
			}
		}

		$this->credentials->refresh( $account, $client );
		$client = $this->credentials->client( $account );

		$this->gate->check()->ensureOpen();

		try {
			return $call( $client );
		} catch ( AuthenticationException $exception ) {
			$this->credentials->markReconnectRequired( $account, $exception->getMessage() );

			throw $exception;
		}
	}
}
