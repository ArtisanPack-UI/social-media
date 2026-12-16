<?php

/**
 * NetworkCapabilities value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounters;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\MediaLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Support\ArrayReader;
use InvalidArgumentException;
use JsonSerializable;

/**
 * What a network accepts: its text, media and link limits, and its features.
 *
 * Hosts read this instead of hard-coding limits, and get it from
 * `NetworkDriver::capabilities()`. The same rules run on the server at compose
 * time and again at send time, and the server's answer wins.
 *
 * New limits are added as new nullable properties that serialize as new keys,
 * and new flags join `features`. The serialized `v` goes up only if an
 * existing key changes meaning.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class NetworkCapabilities implements JsonSerializable
{
	/**
	 * The version of the serialized form.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const VERSION = 1;

	/**
	 * Creates the capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $network   The network key.
	 * @param  TextLimits    $text      The text limits.
	 * @param  MediaLimits   $media     The media limits.
	 * @param  LinkBehavior  $link      How the network shows a target's link.
	 * @param  list<string>  $features  The supported features. See Capabilities\Feature.
	 */
	public function __construct(
		public string $network,
		public TextLimits $text,
		public MediaLimits $media,
		public LinkBehavior $link,
		public array $features = [],
	) {
	}

	/**
	 * Rebuilds capabilities from their serialized form. Unknown keys are ignored.
	 *
	 * A `v` newer than VERSION is refused, because it means an existing key changed meaning.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The output of toArray().
	 *
	 * @throws InvalidArgumentException When a value is missing or invalid.
	 *
	 * @return self The capabilities.
	 */
	public static function fromArray( array $data ): self
	{
		if ( isset( $data['v'] ) && ( ! is_int( $data['v'] ) || $data['v'] > self::VERSION ) ) {
			throw new InvalidArgumentException( sprintf( 'Capability version [%s] is not one this package understands.', json_encode( $data['v'] ) ) );
		}

		$link = LinkBehavior::tryFrom( ArrayReader::string( $data, 'link', 'link' ) );

		if ( null === $link ) {
			throw new InvalidArgumentException( 'Capability value [link] is not a known link behavior.' );
		}

		return new self(
			network: ArrayReader::string( $data, 'network', 'network' ),
			text: TextLimits::fromArray( ArrayReader::array( $data, 'text', 'text' ) ),
			media: MediaLimits::fromArray( ArrayReader::array( $data, 'media', 'media' ) ),
			link: $link,
			features: ArrayReader::stringList( $data, 'features', 'features' ),
		);
	}

	/**
	 * Gets a copy with different text limits, such as a Mastodon instance's own.
	 *
	 * @since 1.0.0
	 *
	 * @param  TextLimits  $text  The text limits.
	 *
	 * @return self The copy.
	 */
	public function withText( TextLimits $text ): self
	{
		return new self( $this->network, $text, $this->media, $this->link, $this->features );
	}

	/**
	 * Gets a copy with different media limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  MediaLimits  $media  The media limits.
	 *
	 * @return self The copy.
	 */
	public function withMedia( MediaLimits $media ): self
	{
		return new self( $this->network, $this->text, $media, $this->link, $this->features );
	}

	/**
	 * Measures text the way the network does, for display.
	 *
	 * The length is in the text unit. It doesn't show every limit: Bluesky's
	 * byte limit and Tumblr's per-line limit are only checked by validateText().
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The segment body.
	 *
	 * @return int The length.
	 */
	public function measure( string $text ): int
	{
		return $this->counter()->measure( $text, $this->text );
	}

	/**
	 * Gets the text the client sends for a body, such as Bluesky's text with shortened links.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The segment body.
	 *
	 * @return string The text that's sent.
	 */
	public function sentText( string $text ): string
	{
		return $this->counter()->sentText( $text, $this->text );
	}

	/**
	 * Checks text against every text limit.
	 *
	 * Text that isn't valid UTF-8 is reported as `invalid_encoding`, and nothing
	 * else is checked. Text that's empty or only whitespace is `text_empty`,
	 * unless the post has images and the network accepts that. Whitespace is
	 * still held to the length, byte and line limits.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text      The segment body.
	 * @param  bool    $hasMedia  Whether the segment has media.
	 *
	 * @return list<Violation> The violations, in a stable order.
	 */
	public function validateText( string $text, bool $hasMedia = false ): array
	{
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return [ Violation::make( Violation::INVALID_ENCODING ) ];
		}

		if ( 1 === preg_match( '/\A[[:space:]]*\z/u', $text ) && ! ( $hasMedia && $this->text->emptyAllowedWithMedia ) ) {
			return [ Violation::make( Violation::TEXT_EMPTY ) ];
		}

		$counter    = $this->counter();
		$violations = [];
		$length     = $counter->measure( $text, $this->text );

		if ( null !== $this->text->maxLength && $length > $this->text->maxLength ) {
			$violations[] = Violation::make( Violation::TEXT_TOO_LONG, limit: $this->text->maxLength, actual: $length );
		}

		$sent = $counter->sentText( $text, $this->text );

		if ( null !== $this->text->maxBytes && strlen( $sent ) > $this->text->maxBytes ) {
			$violations[] = Violation::make( Violation::TEXT_TOO_MANY_BYTES, limit: $this->text->maxBytes, actual: strlen( $sent ) );
		}

		if ( null !== $this->text->maxBlockLength ) {
			foreach ( $counter->blocks( $sent ) as $position => $block ) {
				$blockLength = $this->text->unit->measure( $block );

				if ( $blockLength > $this->text->maxBlockLength ) {
					$violations[] = Violation::make( Violation::TEXT_BLOCK_TOO_LONG, index: $position + 1, limit: $this->text->maxBlockLength, actual: $blockLength );
				}
			}
		}

		return $violations;
	}

	/**
	 * Checks whether the network supports a feature.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $feature  The feature, such as `threads`. See Capabilities\Feature.
	 *
	 * @return bool Whether it's supported.
	 */
	public function supports( string $feature ): bool
	{
		return in_array( $feature, $this->features, true );
	}

	/**
	 * Serializes the capabilities into a stable, snake_case structure a host can ship to its frontend.
	 *
	 * @since 1.0.0
	 *
	 * @return array{v: int, network: string, text: array<string, mixed>, media: array<string, mixed>, link: string, features: list<string>} The capabilities.
	 */
	public function toArray(): array
	{
		return [
			'v'        => self::VERSION,
			'network'  => $this->network,
			'text'     => $this->text->toArray(),
			'media'    => $this->media->toArray(),
			'link'     => $this->link->value,
			'features' => array_values( $this->features ),
		];
	}

	/**
	 * Serializes the capabilities for json_encode(). The same as toArray().
	 *
	 * @since 1.0.0
	 *
	 * @return array{v: int, network: string, text: array<string, mixed>, media: array<string, mixed>, link: string, features: list<string>} The capabilities.
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	/**
	 * Gets the counting rule for the text limits.
	 *
	 * @since 1.0.0
	 *
	 * @return TextCounter The counter.
	 */
	private function counter(): TextCounter
	{
		return TextCounters::for( $this->text->counter );
	}
}
