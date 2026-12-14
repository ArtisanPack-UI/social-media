<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use LogicException;

/**
 * A stub client that supports threads.
 *
 * @since 1.0.0
 */
class StubThreadedNetworkClient extends StubNetworkClient implements SupportsThreads
{
	/**
	 * Not used in tests.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 * @param  ReplyContext    $replyTo  The thread.
	 *
	 * @throws LogicException Always.
	 *
	 * @return PublishedPost Never returns.
	 */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost
	{
		throw new LogicException( 'Not used in tests.' );
	}
}
