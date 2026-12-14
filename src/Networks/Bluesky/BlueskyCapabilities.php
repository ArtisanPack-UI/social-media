<?php

/**
 * BlueskyCapabilities.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\AltTextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\MediaLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * Bluesky's capabilities. The same for every account.
 *
 * A Bluesky post has exactly one embed, so a post with images gets no link
 * card: `link_card_with_media` isn't a feature, and the link stays clickable
 * in the text.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class BlueskyCapabilities
{
	/**
	 * The grapheme limit (`app.bsky.feed.post` `maxGraphemes`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_GRAPHEMES = 300;

	/**
	 * The UTF-8 byte limit (`app.bsky.feed.post` `maxLength`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_BYTES = 3000;

	/**
	 * The image limit per post (`app.bsky.embed.images`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_IMAGES = 4;

	/**
	 * The image blob limit (`app.bsky.embed.images` `maxSize`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_BYTES = 2_000_000;

	/**
	 * The official app's longest image side, used as the image preparer's target.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_DIMENSION = 4000;

	/**
	 * The official app's alt-text cap, in UTF-16 code units. The lexicon has none.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const ALT_TEXT_MAX_LENGTH = 2000;

	/**
	 * The image types Bluesky accepts.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const IMAGE_MIME_TYPES = [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ];

	/**
	 * Builds the capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public static function make(): NetworkCapabilities
	{
		return new NetworkCapabilities(
			network: Network::BLUESKY,
			text: new TextLimits(
				counter: BlueskyTextCounter::KEY,
				unit: TextUnit::Graphemes,
				maxLength: self::MAX_GRAPHEMES,
				maxBytes: self::MAX_BYTES,
				emptyAllowedWithMedia: true,
			),
			media: new MediaLimits(
				maxItems: self::MAX_IMAGES,
				images: new ImageLimits(
					mimeTypes: self::IMAGE_MIME_TYPES,
					maxBytes: self::IMAGE_MAX_BYTES,
					maxDimension: self::IMAGE_MAX_DIMENSION,
				),
				altText: new AltTextLimits( maxLength: self::ALT_TEXT_MAX_LENGTH, unit: TextUnit::Utf16 ),
			),
			link: LinkBehavior::Card,
			features: [ Feature::THREADS, Feature::ALT_TEXT, Feature::EMPTY_TEXT_WITH_MEDIA ],
		);
	}
}
