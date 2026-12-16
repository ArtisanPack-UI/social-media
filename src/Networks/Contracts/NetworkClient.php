<?php

/**
 * NetworkClient contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Contracts;

use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;

/**
 * Talks to one network on behalf of one connected account.
 *
 * A client reads the account's decrypted auth payload and metadata but never
 * writes the account. Persisting a refreshed payload is the caller's job.
 * Clients classify failures; the jobs decide what to retry.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface NetworkClient
{
	/**
	 * Publishes one segment as a top-level post.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment to publish.
	 *
	 * @throws AmbiguousException|RejectedException
	 *
	 * @return PublishedPost The published post.
	 */
	public function publish( PublishRequest $request ): PublishedPost;

	/**
	 * Deletes a post. Idempotent: a post that's already gone counts as success.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The post to delete.
	 *
	 * @throws RejectedException
	 *
	 * @return void
	 */
	public function delete( PostReference $post ): void;

	/**
	 * Reads the account's follower, following and post counts.
	 *
	 * @since 1.0.0
	 *
	 * @throws RejectedException
	 *
	 * @return AccountMetrics The account metrics.
	 */
	public function fetchAccountMetrics(): AccountMetrics;

	/**
	 * Reads metrics for several posts. The client chooses the batching strategy.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The posts to read.
	 *
	 * @throws RejectedException
	 *
	 * @return array<string, PostMetrics> Keyed by PostReference::$id. A missing key means
	 *                                    the post is deleted or no longer visible.
	 */
	public function fetchPostMetrics( array $posts ): array;

	/**
	 * Proves the stored credentials work and returns the current profile.
	 *
	 * Read-only: never rotates a token.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException|RejectedException
	 *
	 * @return AccountProfile The current profile.
	 */
	public function verifyAuth(): AccountProfile;

	/**
	 * Exchanges the stored credentials for fresh ones and returns the new payload.
	 *
	 * It doesn't persist anything.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException|RejectedException
	 *
	 * @return AuthPayload The new payload.
	 */
	public function refreshAuth(): AuthPayload;

	/**
	 * Gets how long a repeated publish with the same idempotency key is safe.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The network's guarantee.
	 */
	public function idempotency(): IdempotencyGuarantee;
}
