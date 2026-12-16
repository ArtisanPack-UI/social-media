<?php

/**
 * MastodonClient.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Publishes to, reads from and deletes on one Mastodon account.
 *
 * The client reads the account's credentials on every call and never writes
 * the account (0001). A missing or unusable payload is an
 * AuthenticationException, so the caller asks the user to reconnect.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MastodonClient implements NetworkClient, SupportsThreads
{
	/**
	 * How long Mastodon keeps an `Idempotency-Key`: "up to 1 hour".
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IDEMPOTENCY_SECONDS = 3600;

	/**
	 * The most ids sent in one `GET /api/v1/statuses?id[]=` call.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const METRICS_BATCH_SIZE = 20;

	/**
	 * Creates the client.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount          $account   The account.
	 * @param  MastodonApi            $api       The API.
	 * @param  MastodonMediaUploader  $uploader  The media uploader.
	 */
	public function __construct(
		protected SocialAccount $account,
		protected MastodonApi $api,
		protected MastodonMediaUploader $uploader,
	) {
	}

	/**
	 * Publishes one segment as a top-level status.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @throws AmbiguousException|RejectedException When the instance refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The status.
	 */
	public function publish( PublishRequest $request ): PublishedPost
	{
		return $this->postStatus( $request, null );
	}

	/**
	 * Publishes one segment as a reply to the previous one.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 * @param  ReplyContext    $replyTo  The thread. Mastodon only needs the parent.
	 *
	 * @throws AmbiguousException|RejectedException When the instance refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The status.
	 */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost
	{
		return $this->postStatus( $request, $replyTo->parent->id );
	}

	/**
	 * Deletes a status. One that's already gone counts as deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The status.
	 *
	 * @throws RejectedException When the instance refuses the delete.
	 */
	public function delete( PostReference $post ): void
	{
		$auth = $this->auth( 'delete' );

		try {
			$this->api->send( 'DELETE', $auth->instanceUrl, '/api/v1/statuses/' . rawurlencode( $post->id ), 'delete', [], $auth->accessToken );
		} catch ( RejectedException $exception ) {
			if ( 404 !== $exception->httpStatus ) {
				throw $exception;
			}
		}
	}

	/**
	 * Reads the account's follower, following and status counts.
	 *
	 * @since 1.0.0
	 *
	 * @throws RejectedException When the instance refuses the read.
	 *
	 * @return AccountMetrics The counts.
	 */
	public function fetchAccountMetrics(): AccountMetrics
	{
		$account = $this->verifyCredentials( $this->auth( 'fetchAccountMetrics' ), 'fetchAccountMetrics' );

		return new AccountMetrics(
			followers: $this->count( $account, 'followers_count' ),
			following: $this->count( $account, 'following_count' ),
			posts: $this->count( $account, 'statuses_count' ),
		);
	}

	/**
	 * Reads favourites, boosts, replies and quotes for statuses.
	 *
	 * Uses `GET /api/v1/statuses?id[]=` (Mastodon 4.3+) in batches. A server
	 * that doesn't have it (404 or 405) is read one status at a time instead.
	 * A batch answered with nothing is read one at a time too, and batching
	 * stops only when that finds statuses the batch left out: Pleroma and
	 * Akkoma answer the path but read `ids[]`, so they return nothing for
	 * `id[]`. A chunk whose statuses are all deleted doesn't stop batching.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The statuses.
	 *
	 * @throws RejectedException When the instance refuses the read.
	 *
	 * @return array<array-key, PostMetrics> Keyed by status id. PHP stores a numeric id, which Mastodon ids are, as an int key, so look metrics up by id rather than comparing keys strictly. Deleted or hidden statuses are left out.
	 */
	public function fetchPostMetrics( array $posts ): array
	{
		$auth = $this->auth( 'fetchPostMetrics' );
		$ids  = array_values( array_unique( array_map( static fn ( PostReference $post ): string => $post->id, $posts ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$metrics = [];
		$batched = true;

		foreach ( array_chunk( $ids, self::METRICS_BATCH_SIZE ) as $chunk ) {
			$statuses = $batched ? $this->statusesBatch( $auth, $chunk ) : null;

			if ( null === $statuses ) {
				$batched  = false;
				$statuses = $this->statusesOneByOne( $auth, $chunk );
			} elseif ( [] === $statuses ) {
				$statuses = $this->statusesOneByOne( $auth, $chunk );
				$batched  = [] === $statuses;
			}

			foreach ( $statuses as $status ) {
				$id = $this->stringField( $status, 'id' );

				if ( null !== $id && in_array( $id, $chunk, true ) ) {
					$metrics[ $id ] = new PostMetrics(
						likes: $this->count( $status, 'favourites_count' ),
						reposts: $this->count( $status, 'reblogs_count' ),
						replies: $this->count( $status, 'replies_count' ),
						quotes: $this->count( $status, 'quotes_count' ),
					);
				}
			}
		}

		return $metrics;
	}

	/**
	 * Proves the token works and returns the profile, with the instance's current limits.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException|RejectedException When the token is refused or the instance can't be read.
	 *
	 * @return AccountProfile The profile. `metadata.instance_limits` holds the limits.
	 */
	public function verifyAuth(): AccountProfile
	{
		$auth     = $this->auth( 'verifyAuth' );
		$account  = $this->verifyCredentials( $auth, 'verifyAuth' );
		$instance = $this->api->instance( $auth->instanceUrl, $auth->accessToken );
		$profile  = MastodonProfile::fromAccount( $account, $auth->instanceUrl, 'verifyAuth', MastodonApi::accountDomain( $instance, $auth->instanceUrl ) );

		return new AccountProfile(
			externalId: $profile->externalId,
			handle: $profile->handle,
			displayName: $profile->displayName,
			avatarUrl: $profile->avatarUrl,
			profileUrl: $profile->profileUrl,
			metadata: [ 'instance_limits' => MastodonApi::extractLimits( $instance ) ],
		);
	}

	/**
	 * Returns the stored payload unchanged: Mastodon tokens don't expire.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException When the account has no usable credentials.
	 *
	 * @return AuthPayload The payload.
	 */
	public function refreshAuth(): AuthPayload
	{
		return $this->auth( 'refreshAuth' );
	}

	/**
	 * Gets how long a repeated publish is deduplicated: one hour.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The guarantee.
	 */
	public function idempotency(): IdempotencyGuarantee
	{
		return IdempotencyGuarantee::forSeconds( self::IDEMPOTENCY_SECONDS );
	}

	/**
	 * Uploads a segment's media and posts it.
	 *
	 * Media is uploaded again on every attempt. A retried status with the same
	 * `Idempotency-Key` returns the original, so the new uploads are just orphans.
	 * The link card is ignored: Mastodon builds its own preview from the URL in the text.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request    The segment.
	 * @param  string|null     $inReplyTo  The parent status id, for a reply.
	 *
	 * @throws AmbiguousException|RejectedException When the instance refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The status.
	 */
	protected function postStatus( PublishRequest $request, ?string $inReplyTo ): PublishedPost
	{
		$operation = null === $inReplyTo ? 'publish' : 'publishReply';
		$auth      = $this->auth( $operation );
		$mediaIds  = [];

		foreach ( $request->media as $media ) {
			$mediaIds[] = $this->uploader->upload( $auth, $media );
		}

		$body = array_filter( [
			'status'         => '' === $request->body ? null : $request->body,
			'media_ids'      => [] === $mediaIds ? null : $mediaIds,
			'in_reply_to_id' => $inReplyTo,
			'language'       => $request->language,
		], static fn ( mixed $value ): bool => null !== $value );

		$response = $this->api->send(
			'POST',
			$auth->instanceUrl,
			'/api/v1/statuses',
			$operation,
			[ 'json' => $body, 'headers' => [ 'Idempotency-Key' => $request->idempotencyKey ] ],
			$auth->accessToken,
			posting: true,
		);

		$status = $this->api->json( $response, $auth->host(), $operation, posting: true );
		$id     = $this->stringField( $status, 'id' );

		if ( null === $id ) {
			throw new AmbiguousException(
				__( ':host accepted the post but did not return its id.', [ 'host' => $auth->host() ] ),
				Network::MASTODON,
				$operation,
				$response->status(),
				[ 'host' => $auth->host() ],
			);
		}

		$url = SocialAccount::webUrl( $this->stringField( $status, 'url' ) ) ?? SocialAccount::webUrl( $this->stringField( $status, 'uri' ) );

		return new PublishedPost(
			reference: new PostReference( $id, $url ),
			publishedAt: $this->timestamp( $status['created_at'] ?? null ),
		);
	}

	/**
	 * Reads a batch of statuses with `GET /api/v1/statuses?id[]=`.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth  The credentials.
	 * @param  list<string>         $ids   The status ids.
	 *
	 * @throws RejectedException When the instance refuses the read.
	 *
	 * @return list<array<array-key, mixed>>|null The statuses, empty when the server returned none, or null when the server has no usable batch endpoint (404, 405 or a body that isn't a list).
	 */
	protected function statusesBatch( MastodonAuthPayload $auth, array $ids ): ?array
	{
		$query = implode( '&', array_map( static fn ( string $id ): string => 'id%5B%5D=' . rawurlencode( $id ), $ids ) );

		try {
			$response = $this->api->send( 'GET', $auth->instanceUrl, '/api/v1/statuses?' . $query, 'fetchPostMetrics', [], $auth->accessToken );
		} catch ( RejectedException $exception ) {
			if ( in_array( $exception->httpStatus, [ 404, 405 ], true ) ) {
				return null;
			}

			throw $exception;
		}

		$statuses = $this->api->json( $response, $auth->host(), 'fetchPostMetrics' );

		if ( ! array_is_list( $statuses ) ) {
			return null;
		}

		return array_values( array_filter( $statuses, 'is_array' ) );
	}

	/**
	 * Reads statuses one `GET /api/v1/statuses/:id` at a time, for servers before 4.3.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth  The credentials.
	 * @param  list<string>         $ids   The status ids.
	 *
	 * @throws RejectedException When the instance refuses a read, other than with 404.
	 *
	 * @return list<array<array-key, mixed>> The statuses that still exist.
	 */
	protected function statusesOneByOne( MastodonAuthPayload $auth, array $ids ): array
	{
		$statuses = [];

		foreach ( $ids as $id ) {
			try {
				$response = $this->api->send( 'GET', $auth->instanceUrl, '/api/v1/statuses/' . rawurlencode( $id ), 'fetchPostMetrics', [], $auth->accessToken );
			} catch ( RejectedException $exception ) {
				if ( 404 === $exception->httpStatus ) {
					continue;
				}

				throw $exception;
			}

			$statuses[] = $this->api->json( $response, $auth->host(), 'fetchPostMetrics' );
		}

		return $statuses;
	}

	/**
	 * Calls `GET /api/v1/accounts/verify_credentials`.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth       The credentials.
	 * @param  string               $operation  The operation, for errors.
	 *
	 * @throws AuthenticationException|RejectedException When the token is refused.
	 *
	 * @return array<array-key, mixed> The account.
	 */
	protected function verifyCredentials( MastodonAuthPayload $auth, string $operation ): array
	{
		$response = $this->api->send( 'GET', $auth->instanceUrl, '/api/v1/accounts/verify_credentials', $operation, [], $auth->accessToken );

		return $this->api->json( $response, $auth->host(), $operation );
	}

	/**
	 * Gets the account's credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $operation  The operation, for the exception.
	 *
	 * @throws AuthenticationException When the account has no usable Mastodon credentials.
	 *
	 * @return MastodonAuthPayload The credentials.
	 */
	protected function auth( string $operation ): MastodonAuthPayload
	{
		$auth = $this->account->auth;

		if ( ! $auth instanceof MastodonAuthPayload || ! $auth->isUsable() ) {
			throw new AuthenticationException(
				__( 'The Mastodon account has no usable credentials. Reconnect it.' ),
				Network::MASTODON,
				$operation,
				null,
			);
		}

		return $auth;
	}

	/**
	 * Reads a count.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The decoded entity.
	 * @param  string                   $key   The field.
	 *
	 * @return int|null The count, or null when the server doesn't report it.
	 */
	protected function count( array $data, string $key ): ?int
	{
		$value = $data[ $key ] ?? null;

		return is_int( $value ) && $value >= 0 ? $value : null;
	}

	/**
	 * Reads an id or URL field.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The decoded entity.
	 * @param  string                   $key   The field.
	 *
	 * @return string|null The value, or null when it's missing or empty.
	 */
	protected function stringField( array $data, string $key ): ?string
	{
		$value = $data[ $key ] ?? null;

		return ( is_string( $value ) && '' !== $value ) || is_int( $value ) ? (string) $value : null;
	}

	/**
	 * Reads a status's `created_at`.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $value  The field.
	 *
	 * @return CarbonImmutable The time, in UTC, or now when it's missing or malformed.
	 */
	protected function timestamp( mixed $value ): CarbonImmutable
	{
		if ( is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			try {
				return CarbonImmutable::parse( $value )->utc();
			} catch ( Throwable ) {
				// Falls through to now.
			}
		}

		return CarbonImmutable::now( 'UTC' );
	}
}
