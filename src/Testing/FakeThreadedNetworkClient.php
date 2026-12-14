<?php

/**
 * Fake network client with threads.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;

/**
 * The FakeNetworkClient of a fake network that supports threads.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class FakeThreadedNetworkClient extends FakeNetworkClient implements SupportsThreads
{
	/**
	 * Publishes one segment as a reply. The parent must be a live post on the fake network.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment to publish.
	 * @param  ReplyContext    $replyTo  The thread's root and the post being replied to.
	 *
	 * @return PublishedPost The published reply.
	 */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost
	{
		return $this->network->handlePublish( $this->account, $request, $replyTo );
	}
}
