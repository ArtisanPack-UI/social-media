<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use LogicException;

/**
 * A client whose network calls all throw, for tests that only check its type.
 *
 * @since 1.0.0
 */
class StubNetworkClient implements NetworkClient
{
	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @throws LogicException Always.
	 *
	 * @return PublishedPost Never returns.
	 */
	public function publish( PublishRequest $request ): PublishedPost
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The post.
	 *
	 * @throws LogicException Always.
	 *
	 * @return void
	 */
	public function delete( PostReference $post ): void
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException Always.
	 *
	 * @return AccountMetrics Never returns.
	 */
	public function fetchAccountMetrics(): AccountMetrics
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The posts.
	 *
	 * @throws LogicException Always.
	 *
	 * @return array<string, never> Never returns.
	 */
	public function fetchPostMetrics( array $posts ): array
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException Always.
	 *
	 * @return AccountProfile Never returns.
	 */
	public function verifyAuth(): AccountProfile
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException Always.
	 *
	 * @return AuthPayload Never returns.
	 */
	public function refreshAuth(): AuthPayload
	{
		throw new LogicException( 'Not used in tests.' );
	}

	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException Always.
	 *
	 * @return IdempotencyGuarantee Never returns.
	 */
	public function idempotency(): IdempotencyGuarantee
	{
		throw new LogicException( 'Not used in tests.' );
	}
}
