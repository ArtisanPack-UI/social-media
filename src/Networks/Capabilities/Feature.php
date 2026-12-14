<?php

/**
 * Capability feature constants.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

/**
 * The feature flags a network's capabilities can list.
 *
 * Features are plain strings, so a later version can add flags (such as
 * `image_required` or `video`) without breaking hosts that don't know them.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class Feature
{
	/**
	 * The network supports threads. Agrees with the client implementing SupportsThreads.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const THREADS = 'threads';

	/**
	 * Images can carry alt text.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ALT_TEXT = 'alt_text';

	/**
	 * A link preview is still shown when the post has images.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const LINK_CARD_WITH_MEDIA = 'link_card_with_media';

	/**
	 * A post with images may have no text.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const EMPTY_TEXT_WITH_MEDIA = 'empty_text_with_media';
}
