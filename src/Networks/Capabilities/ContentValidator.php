<?php

/**
 * ContentValidator.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

use ArtisanPackUI\SocialMedia\Media\TargetMediaPreparer;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;

/**
 * Checks a target's content against its network's capabilities.
 *
 * Runs at compose time, on content that may not be saved yet, and again at
 * send time on the saved target. Media is checked as far as it can be without
 * the files: the item count, the kind and the segment's own alt text.
 * validateMedia() adds the checks that need the files, through the media
 * resolver and the image preparer.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class ContentValidator
{
	/**
	 * The only media kind v1.0 accepts.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const IMAGE_KIND = 'image';

	/**
	 * Creates the validator.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkRegistry           $networks  The registry the target's driver comes from.
	 * @param  TargetMediaPreparer|null  $media     Resolves and prepares images for validateMedia(). Null makes one from the container.
	 */
	public function __construct( protected NetworkRegistry $networks, protected ?TargetMediaPreparer $media = null )
	{
	}

	/**
	 * Checks a saved target, with its account's capabilities.
	 *
	 * Violations carry each segment's saved position, which may have gaps.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPostTarget  $target  The target.
	 *
	 * @throws UnknownNetworkException       When the account's network has no driver.
	 * @throws InvalidNetworkDriverException When the registered driver is invalid.
	 *
	 * @return list<Violation> The violations.
	 */
	public function validateTarget( SocialPostTarget $target ): array
	{
		$account      = $target->account;
		$capabilities = $this->networks->driver( $account->network )->capabilities( $account );

		$segments = $target->segments
			->sortBy( 'position' )
			->mapWithKeys( fn ( SocialPostSegment $segment ): array => [
				$segment->position => $this->normalizeSegment( [ 'body' => $segment->body, 'media' => $segment->media ] ),
			] )
			->all();

		return $this->check( $capabilities, $segments, null !== $target->link || null !== $target->link_preview );
	}

	/**
	 * Checks a target's content, saved or not.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                                                       $capabilities  The network's capabilities.
	 * @param  list<array{body: string, media?: list<array<string, mixed>>|null}|string>  $segments      Each segment's body, or its body and media, in order.
	 * @param  bool                                                                      $hasLink       Whether the target has a link to preview.
	 *
	 * @return list<Violation> The violations: thread support first, then each segment's, then the link card. No segments at all is `text_empty`. Segments are numbered by their order in the list.
	 */
	public function validate( NetworkCapabilities $capabilities, array $segments, bool $hasLink = false ): array
	{
		return $this->check( $capabilities, array_values( array_map( [ $this, 'normalizeSegment' ], $segments ) ), $hasLink );
	}

	/**
	 * Checks that every image in a target's content can be resolved and brought under the network's limits.
	 *
	 * This reads the files, so it's slower than validate(): run it when the
	 * composer saves or schedules, not on every keystroke. It reports
	 * `media_resolver_missing`, `media_not_found`, `media_type_unsupported`,
	 * `media_too_large`, and problems with the resolver's default alt text.
	 * It also reports a non-blocking `alt_text_missing` for each image left
	 * without alt text. Items that aren't images are left to validate().
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                                                       $capabilities  The network's capabilities.
	 * @param  list<array{body: string, media?: list<array<string, mixed>>|null}|string>  $segments      Each segment's body, or its body and media, in order.
	 *
	 * @return list<Violation> The violations. Segments are numbered by their order in the list.
	 */
	public function validateMedia( NetworkCapabilities $capabilities, array $segments ): array
	{
		$media = array_map(
			fn ( mixed $segment ): array => $this->normalizeSegment( $segment )['media'],
			array_values( $segments ),
		);

		return ( $this->media ?? app( TargetMediaPreparer::class ) )->validate( $capabilities, $media );
	}

	/**
	 * Checks one segment's text and media.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                $capabilities  The network's capabilities.
	 * @param  string                             $body          The segment body.
	 * @param  list<mixed>|null                   $media         The segment's media items.
	 * @param  int                                $position      The segment position.
	 *
	 * @return list<Violation> The violations, each with the segment position.
	 */
	public function validateSegment( NetworkCapabilities $capabilities, string $body, ?array $media = null, int $position = 0 ): array
	{
		$media      = array_values( $media ?? [] );
		$violations = array_map(
			static fn ( Violation $violation ): Violation => $violation->forSegment( $position ),
			$capabilities->validateText( $body, [] !== $media ),
		);

		if ( count( $media ) > $capabilities->media->maxItems ) {
			$violations[] = Violation::make( Violation::TOO_MANY_MEDIA, segment: $position, limit: $capabilities->media->maxItems, actual: count( $media ) );
		}

		$altText = $capabilities->media->altText;

		foreach ( $media as $index => $item ) {
			if ( ! is_array( $item ) || self::IMAGE_KIND !== ( $item['kind'] ?? null ) ) {
				$violations[] = Violation::make( Violation::MEDIA_TYPE_UNSUPPORTED, segment: $position, index: $index );

				continue;
			}

			$alt = $item['alt_text'] ?? null;

			if ( ! is_string( $alt ) || ! $capabilities->supports( Feature::ALT_TEXT ) ) {
				continue;
			}

			if ( ! mb_check_encoding( $alt, 'UTF-8' ) ) {
				$violations[] = Violation::make( Violation::INVALID_ENCODING, segment: $position, index: $index );

				continue;
			}

			$length = $altText->unit->measure( $alt );

			if ( $length > $altText->maxLength ) {
				$violations[] = Violation::make( Violation::ALT_TEXT_TOO_LONG, segment: $position, index: $index, limit: $altText->maxLength, actual: $length );
			}
		}

		return $violations;
	}

	/**
	 * Checks normalized segments keyed by position.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkCapabilities                                  $capabilities  The network's capabilities.
	 * @param  array<int, array{body: string, media: list<mixed>}>  $segments      The segments, keyed by position, in order.
	 * @param  bool                                                 $hasLink       Whether the target has a link to preview.
	 *
	 * @return list<Violation> The violations.
	 */
	protected function check( NetworkCapabilities $capabilities, array $segments, bool $hasLink ): array
	{
		$violations = [];

		if ( [] === $segments ) {
			return [ Violation::make( Violation::TEXT_EMPTY, segment: 0 ) ];
		}

		if ( count( $segments ) > 1 && ! $capabilities->supports( Feature::THREADS ) ) {
			$violations[] = Violation::make( Violation::THREAD_UNSUPPORTED );
		}

		foreach ( $segments as $position => $segment ) {
			array_push( $violations, ...$this->validateSegment( $capabilities, $segment['body'], $segment['media'], $position ) );
		}

		$first = array_key_first( $segments );

		if ( $hasLink && [] !== $segments[ $first ]['media'] && ! $capabilities->supports( Feature::LINK_CARD_WITH_MEDIA ) ) {
			$violations[] = Violation::make( Violation::LINK_CARD_DROPPED, segment: $first );
		}

		return $violations;
	}

	/**
	 * Normalizes a segment to its body and media.
	 *
	 * A body that isn't a string counts as empty. Media that isn't a list is
	 * treated as one item, so it's reported once rather than per key.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $segment  The segment: a body string, or an array with `body` and `media`.
	 *
	 * @return array{body: string, media: list<mixed>} The segment.
	 */
	protected function normalizeSegment( mixed $segment ): array
	{
		if ( ! is_array( $segment ) ) {
			return [ 'body' => is_string( $segment ) ? $segment : '', 'media' => [] ];
		}

		$body  = $segment['body'] ?? '';
		$media = $segment['media'] ?? [];

		return [
			'body'  => is_string( $body ) ? $body : '',
			'media' => ( is_array( $media ) && array_is_list( $media ) ) ? $media : [ $media ],
		];
	}
}
