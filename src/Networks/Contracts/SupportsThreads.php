<?php

/**
 * SupportsThreads contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Contracts;

use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;

/**
 * Implemented by clients whose network supports threads.
 *
 * Replies live on this capability interface rather than as a nullable argument
 * on publish(), so a client without threads can't be handed a reply at all.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface SupportsThreads
{
	/**
	 * Publishes one segment as a reply within a thread.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment to publish.
	 * @param  ReplyContext    $replyTo  The thread's root and the post being replied to.
	 *
	 * @throws AmbiguousException|RejectedException
	 *
	 * @return PublishedPost The published reply.
	 */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost;
}
