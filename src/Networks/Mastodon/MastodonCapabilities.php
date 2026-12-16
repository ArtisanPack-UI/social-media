<?php

/**
 * MastodonCapabilities.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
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
 * Mastodon's capabilities: the stock values, overlaid with an instance's own.
 *
 * The Mastodon client caches the instance's limits in the account's
 * `metadata.instance_limits`, under the keys in INSTANCE_LIMIT_KEYS, read from
 * `GET /api/v2/instance` (or `/api/v1/instance` before Mastodon 4.0). Any key
 * that's missing or invalid keeps its stock value.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class MastodonCapabilities
{
	/**
	 * The stock character limit (`StatusLengthValidator::MAX_CHARS`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_CHARACTERS = 500;

	/**
	 * The stock media limit per status (`Status::MEDIA_ATTACHMENTS_LIMIT`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_MEDIA_ATTACHMENTS = 4;

	/**
	 * The stock image size limit, 16 MiB (`MediaAttachment::IMAGE_LIMIT`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_SIZE_LIMIT = 16_777_216;

	/**
	 * The stock pixel limit (`Attachmentable::MAX_MATRIX_LIMIT`).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MATRIX_LIMIT = 33_177_600;

	/**
	 * The GIF pixel limit (`MediaAttachment::GIF_MATRIX_LIMIT`). The API doesn't expose it.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const GIF_MATRIX_LIMIT = 921_600;

	/**
	 * The alt-text limit to assume when the instance doesn't report one.
	 *
	 * Mastodon 5.0 raised the limit to 10,000, but `description_limit` only
	 * reached the API in 4.4, and servers before 5.0 cap alt text at 1500.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DESCRIPTION_LIMIT = 1500;

	/**
	 * The stock image types. HEIC, HEIF and AVIF are never assumed.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const IMAGE_MIME_TYPES = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

	/**
	 * The `metadata.instance_limits` keys, and the instance API field each one caches.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	public const INSTANCE_LIMIT_KEYS = [
		'max_characters'              => 'configuration.statuses.max_characters',
		'characters_reserved_per_url' => 'configuration.statuses.characters_reserved_per_url',
		'max_media_attachments'       => 'configuration.statuses.max_media_attachments',
		'image_size_limit'            => 'configuration.media_attachments.image_size_limit',
		'image_matrix_limit'          => 'configuration.media_attachments.image_matrix_limit',
		'supported_mime_types'        => 'configuration.media_attachments.supported_mime_types',
		'description_limit'           => 'configuration.media_attachments.description_limit',
	];

	/**
	 * Gets an account's capabilities: its instance's cached limits over the stock values.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account, or null for the stock values.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public static function forAccount( ?SocialAccount $account = null ): NetworkCapabilities
	{
		$limits = $account?->metadata['instance_limits'] ?? null;

		return self::make( is_array( $limits ) ? $limits : [] );
	}

	/**
	 * Builds the capabilities from an instance's limits. An empty array gives the stock values.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $instanceLimits  The cached limits, keyed as in INSTANCE_LIMIT_KEYS.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public static function make( array $instanceLimits = [] ): NetworkCapabilities
	{
		return new NetworkCapabilities(
			network: Network::MASTODON,
			text: new TextLimits(
				counter: MastodonTextCounter::KEY,
				unit: TextUnit::Graphemes,
				maxLength: self::positiveInt( $instanceLimits, 'max_characters' ) ?? self::MAX_CHARACTERS,
				urlLength: self::positiveInt( $instanceLimits, 'characters_reserved_per_url' ) ?? MastodonTextCounter::DEFAULT_URL_LENGTH,
				emptyAllowedWithMedia: true,
			),
			media: new MediaLimits(
				maxItems: self::positiveInt( $instanceLimits, 'max_media_attachments' ) ?? self::MAX_MEDIA_ATTACHMENTS,
				images: new ImageLimits(
					mimeTypes: self::imageTypes( $instanceLimits ) ?? self::IMAGE_MIME_TYPES,
					maxBytes: self::positiveInt( $instanceLimits, 'image_size_limit' ) ?? self::IMAGE_SIZE_LIMIT,
					maxPixels: self::positiveInt( $instanceLimits, 'image_matrix_limit' ) ?? self::IMAGE_MATRIX_LIMIT,
					gifMaxPixels: self::GIF_MATRIX_LIMIT,
				),
				altText: new AltTextLimits(
					maxLength: self::positiveInt( $instanceLimits, 'description_limit' ) ?? self::DESCRIPTION_LIMIT,
					unit: TextUnit::CodePoints,
				),
			),
			link: LinkBehavior::Unfurled,
			features: [ Feature::THREADS, Feature::ALT_TEXT, Feature::EMPTY_TEXT_WITH_MEDIA ],
		);
	}

	/**
	 * Reads a positive integer limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $limits  The cached limits.
	 * @param  string                $key     The key.
	 *
	 * @return int|null The limit, or null when it's missing or invalid.
	 */
	private static function positiveInt( array $limits, string $key ): ?int
	{
		$value = $limits[ $key ] ?? null;

		return ( is_int( $value ) && $value > 0 ) ? $value : null;
	}

	/**
	 * Reads the instance's image types: its MIME list, filtered to images.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $limits  The cached limits.
	 *
	 * A well-formed list with no image types gives an empty list: the instance
	 * accepts no images. A missing or malformed list gives null, so the stock
	 * types apply.
	 *
	 * @return list<string>|null The image types, or null when the list is missing or malformed.
	 */
	private static function imageTypes( array $limits ): ?array
	{
		$types = $limits['supported_mime_types'] ?? null;

		if ( ! is_array( $types ) || ! array_is_list( $types ) ) {
			return null;
		}

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) ) {
				return null;
			}
		}

		$images = array_values( array_unique( array_map(
			'strtolower',
			array_filter( $types, static fn ( mixed $type ): bool => is_string( $type ) && str_starts_with( strtolower( $type ), 'image/' ) ),
		) ) );

		return $images;
	}
}
