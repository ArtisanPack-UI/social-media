<?php

/**
 * TargetMediaPreparer.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use InvalidArgumentException;
use Throwable;

/**
 * Resolves and prepares a target's images: at compose time to validate them, at send time to upload them.
 *
 * Reads segment media items shaped `{ "kind": "image", "media_id": "42",
 * "alt_text": ?string }`. Unknown keys are ignored. Items of any other kind
 * are left to ContentValidator, which rejects them. A segment's own alt text
 * wins; when it's null or blank, the resolver's default applies, and is
 * checked against the network's alt-text limit like a segment's own.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class TargetMediaPreparer
{
	/**
	 * Creates the preparer.
	 *
	 * @since 1.0.0
	 *
	 * @param  MediaResolvers  $resolvers  Finds the host's media resolver.
	 * @param  ImagePreparer   $images     Brings each image under the network's limits.
	 */
	public function __construct(
		protected MediaResolvers $resolvers,
		protected ImagePreparer $images,
	) {
	}

	/**
	 * Prepares a target's images for sending.
	 *
	 * On failure, any files made so far are deleted before the exception is thrown.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                $capabilities      The network's capabilities.
	 * @param  array<int|string, array{position: int, media: list<mixed>}>  $segments  Each segment to send, by key, with its position and media items.
	 * @param  string|null                        $thumbnailMediaId  The link-card image's media id, when a thumbnail should be sent.
	 *
	 * @throws MediaPreparationException When an image can't be used. Its violation says which and why.
	 * @throws Throwable                 Whatever the host's resolver throws, after the files made so far are deleted.
	 *
	 * @return PreparedTargetMedia The prepared images. Call cleanup() once the send is over.
	 */
	public function prepare( NetworkCapabilities $capabilities, array $segments, ?string $thumbnailMediaId = null ): PreparedTargetMedia
	{
		$prepared = new PreparedTargetMedia();

		try {
			foreach ( $segments as $key => $segment ) {
				foreach ( array_values( $segment['media'] ) as $index => $item ) {
					$prepared->add( $key, $this->prepareItem( $capabilities, $item, $segment['position'], $index, $prepared ) );
				}
			}

			if ( null !== $thumbnailMediaId && '' !== $thumbnailMediaId ) {
				$prepared->setThumbnail( $this->prepareThumbnail( $capabilities, $thumbnailMediaId, $prepared ) );
			}
		} catch ( Throwable $exception ) {
			$prepared->cleanup();

			throw $exception;
		}

		return $prepared;
	}

	/**
	 * Checks that every image in a target's content can be resolved and brought under the network's limits.
	 *
	 * Runs the resolver and the preparer for real, so it reads the files, and
	 * deletes whatever it made before returning. Call it at compose time
	 * alongside ContentValidator::validate().
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                $capabilities  The network's capabilities.
	 * @param  array<int, list<mixed>>            $segments      Each segment's media items, by position.
	 *
	 * @return list<Violation> One violation per image that can't be used, and a non-blocking `alt_text_missing` per usable image without alt text on a network that supports it. Without a resolver, a single `media_resolver_missing`.
	 */
	public function validate( NetworkCapabilities $capabilities, array $segments ): array
	{
		$violations = [];

		foreach ( $segments as $position => $media ) {
			foreach ( array_values( $media ) as $index => $item ) {
				if ( ! $this->isImage( $item ) ) {
					continue;
				}

				$scratch = new PreparedTargetMedia();

				try {
					$media = $this->prepareItem( $capabilities, $item, $position, $index, $scratch );

					if ( $capabilities->supports( Feature::ALT_TEXT ) && ( null === $media->altText || '' === trim( $media->altText ) ) ) {
						$violations[] = Violation::make( Violation::ALT_TEXT_MISSING, $position, $index );
					}
				} catch ( MediaPreparationException $exception ) {
					$violations[] = $exception->violation;

					if ( Violation::MEDIA_RESOLVER_MISSING === $exception->violation->code ) {
						return $violations;
					}
				} finally {
					$scratch->cleanup();
				}
			}
		}

		return $violations;
	}

	/**
	 * Resolves and prepares one media item.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities  $capabilities  The network's capabilities.
	 * @param  mixed                $item          The media item.
	 * @param  int                  $position      The segment position, for the violation.
	 * @param  int                  $index         The 0-based media index, for the violation.
	 * @param  PreparedTargetMedia  $prepared      Collects the files to delete.
	 *
	 * @throws MediaPreparationException When the item can't be used.
	 *
	 * @return PreparedMedia The prepared image.
	 */
	protected function prepareItem( NetworkCapabilities $capabilities, mixed $item, int $position, int $index, PreparedTargetMedia $prepared ): PreparedMedia
	{
		if ( ! $this->isImage( $item ) ) {
			throw MediaPreparationException::make( Violation::MEDIA_TYPE_UNSUPPORTED, $position, $index );
		}

		$resolved = $this->resolver( $position )->resolve( $this->mediaId( $item, $position, $index ) );

		if ( null === $resolved ) {
			throw MediaPreparationException::make( Violation::MEDIA_NOT_FOUND, $position, $index );
		}

		if ( $resolved->temporary ) {
			$prepared->deleteLater( $resolved->path );
		}

		$altText = $this->altText( $capabilities, $item['alt_text'] ?? null, $resolved->altText, $position, $index );

		try {
			$media = $this->images->prepare( $resolved, $capabilities->media->images, $altText );
		} catch ( MediaPreparationException $exception ) {
			throw $exception->forItem( $position, $index );
		}

		if ( $media->path !== $resolved->path ) {
			$prepared->deleteLater( $media->path );
		}

		return $media;
	}

	/**
	 * Prepares the link-card thumbnail. A thumbnail that can't be used is left off the card.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities  $capabilities  The network's capabilities.
	 * @param  string               $mediaId       The image's media id.
	 * @param  PreparedTargetMedia  $prepared      Collects the files to delete.
	 *
	 * @return PreparedMedia|null The thumbnail, or null.
	 */
	protected function prepareThumbnail( NetworkCapabilities $capabilities, string $mediaId, PreparedTargetMedia $prepared ): ?PreparedMedia
	{
		try {
			$resolved = $this->resolvers->resolver()?->resolve( $mediaId );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		if ( null === $resolved ) {
			return null;
		}

		if ( $resolved->temporary ) {
			$prepared->deleteLater( $resolved->path );
		}

		try {
			$media = $this->images->prepare( $resolved, ImagePreparer::thumbnailLimits( $capabilities->media->images ) );
		} catch ( MediaPreparationException ) {
			return null;
		}

		if ( $media->path !== $resolved->path ) {
			$prepared->deleteLater( $media->path );
		}

		return $media;
	}

	/**
	 * Gets the host's resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $position  The segment position, for the violation.
	 *
	 * @throws MediaPreparationException When none is configured, or the config names something that isn't a resolver.
	 *
	 * @return MediaResolver The resolver.
	 */
	protected function resolver( int $position ): MediaResolver
	{
		try {
			$resolver = $this->resolvers->resolver();
		} catch ( InvalidArgumentException $exception ) {
			throw new MediaPreparationException( new Violation( Violation::MEDIA_RESOLVER_MISSING, $exception->getMessage(), $position ) );
		}

		if ( null === $resolver ) {
			throw MediaPreparationException::make( Violation::MEDIA_RESOLVER_MISSING, $position );
		}

		return $resolver;
	}

	/**
	 * Reads a media item's id. It's stored as a string, but an integer is accepted.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $item      The media item.
	 * @param  int                   $position  The segment position, for the violation.
	 * @param  int                   $index     The 0-based media index, for the violation.
	 *
	 * @throws MediaPreparationException When the item has no id.
	 *
	 * @return string The id.
	 */
	protected function mediaId( array $item, int $position, int $index ): string
	{
		$mediaId = $item['media_id'] ?? null;

		if ( is_int( $mediaId ) ) {
			return (string) $mediaId;
		}

		if ( ! is_string( $mediaId ) || '' === $mediaId ) {
			throw MediaPreparationException::make( Violation::MEDIA_NOT_FOUND, $position, $index );
		}

		return $mediaId;
	}

	/**
	 * Picks the alt text: the segment's own, else the resolver's default, which is checked against the network's limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities  $capabilities  The network's capabilities.
	 * @param  mixed                $own           The segment's alt text. Null or blank falls back to the default.
	 * @param  string|null          $default       The resolver's alt text.
	 * @param  int                  $position      The segment position, for the violation.
	 * @param  int                  $index         The 0-based media index, for the violation.
	 *
	 * @throws MediaPreparationException When the default is too long or isn't valid UTF-8.
	 *
	 * @return string|null The alt text.
	 */
	protected function altText( NetworkCapabilities $capabilities, mixed $own, ?string $default, int $position, int $index ): ?string
	{
		if ( is_string( $own ) && '' !== trim( $own ) ) {
			return $own;
		}

		if ( null === $default || '' === trim( $default ) ) {
			return null;
		}

		if ( ! $capabilities->supports( Feature::ALT_TEXT ) ) {
			return $default;
		}

		if ( ! mb_check_encoding( $default, 'UTF-8' ) ) {
			throw MediaPreparationException::make( Violation::INVALID_ENCODING, $position, $index );
		}

		$limits = $capabilities->media->altText;
		$length = $limits->unit->measure( $default );

		if ( $length > $limits->maxLength ) {
			throw MediaPreparationException::make( Violation::ALT_TEXT_TOO_LONG, $position, $index, $limits->maxLength, $length );
		}

		return $default;
	}

	/**
	 * Checks whether a media item is an image, the only kind v1.0 accepts.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $item  The media item.
	 *
	 * @return bool Whether it is.
	 *
	 * @phpstan-assert-if-true array<string, mixed> $item
	 */
	protected function isImage( mixed $item ): bool
	{
		return is_array( $item ) && ContentValidator::IMAGE_KIND === ( $item['kind'] ?? null );
	}
}
