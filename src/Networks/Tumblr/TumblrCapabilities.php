<?php

/**
 * TumblrCapabilities.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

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
 * Tumblr's capabilities. The same for every account.
 *
 * Tumblr has no thread support and no practical limit on a whole post (about
 * 1 MB), only a 4096-code-point limit on each text block.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class TumblrCapabilities
{
	/**
	 * The code-point limit per NPF text block.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_BLOCK_LENGTH = 4096;

	/**
	 * The image block limit per post.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_IMAGES = 30;

	/**
	 * The image size limit. Unverified for the API: the help pages say 20 MB and the legacy API docs say 10 MB.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_BYTES = 10_000_000;

	/**
	 * The pixel limit (100 megapixels).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_PIXELS = 100_000_000;

	/**
	 * The longest image side.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_DIMENSION = 10_000;

	/**
	 * The GIF size limit (the help page's limit for compressed GIFs).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const GIF_MAX_BYTES = 5_000_000;

	/**
	 * The alt-text limit, in code points.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const ALT_TEXT_MAX_LENGTH = 4096;

	/**
	 * The image types Tumblr accepts.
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
			network: Network::TUMBLR,
			text: new TextLimits(
				counter: TumblrTextCounter::KEY,
				unit: TextUnit::CodePoints,
				maxBlockLength: self::MAX_BLOCK_LENGTH,
				emptyAllowedWithMedia: true,
			),
			media: new MediaLimits(
				maxItems: self::MAX_IMAGES,
				images: new ImageLimits(
					mimeTypes: self::IMAGE_MIME_TYPES,
					maxBytes: self::IMAGE_MAX_BYTES,
					maxPixels: self::IMAGE_MAX_PIXELS,
					maxDimension: self::IMAGE_MAX_DIMENSION,
					gifMaxBytes: self::GIF_MAX_BYTES,
				),
				altText: new AltTextLimits( maxLength: self::ALT_TEXT_MAX_LENGTH, unit: TextUnit::CodePoints ),
			),
			link: LinkBehavior::Block,
			features: [ Feature::ALT_TEXT, Feature::LINK_CARD_WITH_MEDIA, Feature::EMPTY_TEXT_WITH_MEDIA ],
		);
	}
}
