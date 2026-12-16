<?php

/**
 * A post on a fake network.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;

/**
 * One post that a FakeSocialNetwork created, as the request that created it.
 *
 * A retried request the network deduplicated doesn't create a second FakePost,
 * so the posts list is what a reader of the account would see.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class FakePost
{
	/**
	 * Creates the post.
	 *
	 * @since 1.0.0
	 *
	 * @param  string             $network    The network key.
	 * @param  SocialAccount      $account    The account that posted.
	 * @param  PublishRequest     $request    The request that created the post.
	 * @param  ReplyContext|null  $replyTo    The thread position, or null for a top-level post.
	 * @param  PublishedPost      $published  What the network returned.
	 */
	public function __construct(
		public string $network,
		public SocialAccount $account,
		public PublishRequest $request,
		public ?ReplyContext $replyTo,
		public PublishedPost $published,
	) {
	}

	/**
	 * Gets the post's network id.
	 *
	 * @since 1.0.0
	 *
	 * @return string The id.
	 */
	public function id(): string
	{
		return $this->published->reference->id;
	}

	/**
	 * Gets the reference the network returned.
	 *
	 * @since 1.0.0
	 *
	 * @return PostReference The reference.
	 */
	public function reference(): PostReference
	{
		return $this->published->reference;
	}

	/**
	 * Gets the posted text.
	 *
	 * @since 1.0.0
	 *
	 * @return string The body.
	 */
	public function body(): string
	{
		return $this->request->body;
	}

	/**
	 * Gets the segment's position in its target.
	 *
	 * @since 1.0.0
	 *
	 * @return int The position, from 0.
	 */
	public function position(): int
	{
		return $this->request->position;
	}

	/**
	 * Gets the language the post was sent with.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null The BCP-47 tag, or null when none was sent.
	 */
	public function language(): ?string
	{
		return $this->request->language;
	}

	/**
	 * Gets the idempotency key the post was sent with.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function idempotencyKey(): string
	{
		return $this->request->idempotencyKey;
	}

	/**
	 * Checks whether the post is a reply within a thread.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it is a reply.
	 */
	public function isReply(): bool
	{
		return null !== $this->replyTo;
	}
}
