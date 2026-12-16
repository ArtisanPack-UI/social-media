<?php

/**
 * PublishRequest value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Data;

/**
 * One segment to publish. The job sends the same request unchanged on every retry.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class PublishRequest
{
	/**
	 * Creates the publish request.
	 *
	 * @since 1.0.0
	 *
	 * @param  string               $idempotencyKey  The segment's UUIDv7 idempotency key.
	 * @param  string               $body            The post text.
	 * @param  list<PreparedMedia>  $media           Images to attach, in order.
	 * @param  LinkCard|null        $link            Link preview, on segment 0 only.
	 * @param  int                  $position        The segment's 0-based position in its thread.
	 * @param  string|null          $language        The post's language, a BCP-47 tag such as `en` or `pt-BR`, or null when it isn't set. Bluesky sends it as `langs` and Mastodon as `language`; networks without one ignore it.
	 */
	public function __construct(
		public string $idempotencyKey,
		public string $body,
		public array $media = [],
		public ?LinkCard $link = null,
		public int $position = 0,
		public ?string $language = null,
	) {
	}
}
