<?php

/**
 * Fake network client.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;

/**
 * A client bound to one account on a FakeSocialNetwork.
 *
 * It holds no state of its own: every call is answered and recorded by the
 * network, so all clients of one fake share its posts and scripted failures.
 * Networks with threads hand out FakeThreadedNetworkClient instead.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class FakeNetworkClient implements NetworkClient
{
	/**
	 * Creates the client.
	 *
	 * @since 1.0.0
	 *
	 * @param  FakeSocialNetwork  $network  The fake network.
	 * @param  SocialAccount      $account  The account the client acts for.
	 */
	public function __construct(
		protected FakeSocialNetwork $network,
		protected SocialAccount $account,
	) {
	}

	/**
	 * Publishes one segment as a top-level post.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment to publish.
	 *
	 * @return PublishedPost The published post.
	 */
	public function publish( PublishRequest $request ): PublishedPost
	{
		return $this->network->handlePublish( $this->account, $request );
	}

	/**
	 * Deletes a post. A post that's already gone counts as success.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The post to delete.
	 *
	 * @return void
	 */
	public function delete( PostReference $post ): void
	{
		$this->network->handleDelete( $this->account, $post );
	}

	/**
	 * Reads the account's metrics.
	 *
	 * @since 1.0.0
	 *
	 * @return AccountMetrics The account metrics.
	 */
	public function fetchAccountMetrics(): AccountMetrics
	{
		return $this->network->handleAccountMetrics( $this->account );
	}

	/**
	 * Reads metrics for several posts.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The posts to read.
	 *
	 * @return array<string, PostMetrics> Keyed by post id.
	 */
	public function fetchPostMetrics( array $posts ): array
	{
		return $this->network->handlePostMetrics( $this->account, $posts );
	}

	/**
	 * Returns the account's current profile.
	 *
	 * @since 1.0.0
	 *
	 * @return AccountProfile The profile.
	 */
	public function verifyAuth(): AccountProfile
	{
		return $this->network->handleVerifyAuth( $this->account );
	}

	/**
	 * Returns fresh credentials without persisting them.
	 *
	 * @since 1.0.0
	 *
	 * @return AuthPayload The new payload.
	 */
	public function refreshAuth(): AuthPayload
	{
		return $this->network->handleRefreshAuth( $this->account );
	}

	/**
	 * Gets the fake network's idempotency guarantee.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The guarantee.
	 */
	public function idempotency(): IdempotencyGuarantee
	{
		return $this->network->idempotencyGuarantee();
	}
}
