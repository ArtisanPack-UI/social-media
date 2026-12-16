<?php

/**
 * Violation value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Capabilities;

use JsonSerializable;

/**
 * One way a target's content breaks a network's limits.
 *
 * The code is a stable string a host can switch on. The message is translated
 * and ready to display. Any violation other than `link_card_dropped` and
 * `alt_text_missing` blocks the target at compose time and skips it at send time.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class Violation implements JsonSerializable
{
	/**
	 * The text is longer than the network allows.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TEXT_TOO_LONG = 'text_too_long';

	/**
	 * The text that's sent has more UTF-8 bytes than the network allows.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TEXT_TOO_MANY_BYTES = 'text_too_many_bytes';

	/**
	 * One line (text block) is longer than the network allows. `index` is the 1-based line number.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TEXT_BLOCK_TOO_LONG = 'text_block_too_long';

	/**
	 * The text is empty, and the post has no images that would allow that.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TEXT_EMPTY = 'text_empty';

	/**
	 * The text, or a media item's alt text, isn't valid UTF-8. `index` is the 0-based media index for alt text.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const INVALID_ENCODING = 'invalid_encoding';

	/**
	 * The post has more media items than the network allows.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TOO_MANY_MEDIA = 'too_many_media';

	/**
	 * A media item is a kind or type the network doesn't accept. `index` is the 0-based media index.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MEDIA_TYPE_UNSUPPORTED = 'media_type_unsupported';

	/**
	 * A media item is still too large after it was prepared. `index` is the 0-based media index.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MEDIA_TOO_LARGE = 'media_too_large';

	/**
	 * A media item no longer exists: the media resolver returned null for it, or it has no id. `index` is the 0-based media index.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MEDIA_NOT_FOUND = 'media_not_found';

	/**
	 * The post has images, but no media resolver is configured, or the configured one is invalid.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MEDIA_RESOLVER_MISSING = 'media_resolver_missing';

	/**
	 * A media item's alt text is longer than the network allows. `index` is the 0-based media index.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ALT_TEXT_TOO_LONG = 'alt_text_too_long';

	/**
	 * The target is a thread, and the network doesn't support threads.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const THREAD_UNSUPPORTED = 'thread_unsupported';

	/**
	 * The link preview won't be shown, because the post has images. Informational only.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const LINK_CARD_DROPPED = 'link_card_dropped';

	/**
	 * An image has no alt text, from the segment or the media resolver, on a network that supports it. `index` is the 0-based media index. Informational only.
	 *
	 * Only ContentValidator::validateMedia() reports it, at compose time.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ALT_TEXT_MISSING = 'alt_text_missing';

	/**
	 * Creates the violation.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $code     The stable code.
	 * @param  string    $message  The translated message.
	 * @param  int|null  $segment  The segment position, when the violation belongs to one.
	 * @param  int|null  $index    The 0-based media index, or the 1-based line number for a text block.
	 * @param  int|null  $limit    The limit that was passed.
	 * @param  int|null  $actual   The measured value.
	 */
	public function __construct(
		public string $code,
		public string $message,
		public ?int $segment = null,
		public ?int $index = null,
		public ?int $limit = null,
		public ?int $actual = null,
	) {
	}

	/**
	 * Builds a violation with the package's message for its code.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $code     The stable code.
	 * @param  int|null  $segment  The segment position.
	 * @param  int|null  $index    The media index or line number.
	 * @param  int|null  $limit    The limit that was passed.
	 * @param  int|null  $actual   The measured value.
	 *
	 * @return self The violation.
	 */
	public static function make( string $code, ?int $segment = null, ?int $index = null, ?int $limit = null, ?int $actual = null ): self
	{
		return new self( $code, self::messageFor( $code, $index, $limit, $actual ), $segment, $index, $limit, $actual );
	}

	/**
	 * Gets a copy that belongs to a segment.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $segment  The segment position.
	 *
	 * @return self The copy.
	 */
	public function forSegment( int $segment ): self
	{
		return new self( $this->code, $this->message, $segment, $this->index, $this->limit, $this->actual );
	}

	/**
	 * Gets the message with the post it belongs to, for a thread.
	 *
	 * A violation that belongs to a segment is prefixed with its 1-based post
	 * number ("Post 3: …"), so a thread's messages say which post to fix. A
	 * violation without a segment returns the bare message. Use `message` for a
	 * single post, and this for a thread.
	 *
	 * @since 1.0.0
	 *
	 * @return string The message, translated.
	 */
	public function describe(): string
	{
		if ( null === $this->segment ) {
			return $this->message;
		}

		$described = __( 'Post :number: :message', [ 'number' => $this->segment + 1, 'message' => $this->message ] );

		return is_string( $described ) ? $described : $this->message;
	}

	/**
	 * Checks whether the violation blocks the target. Only `link_card_dropped` and `alt_text_missing` don't.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it blocks.
	 */
	public function isBlocking(): bool
	{
		return self::LINK_CARD_DROPPED !== $this->code && self::ALT_TEXT_MISSING !== $this->code;
	}

	/**
	 * Serializes the violation.
	 *
	 * @since 1.0.0
	 *
	 * @return array{code: string, message: string, segment: int|null, index: int|null, limit: int|null, actual: int|null} The violation.
	 */
	public function toArray(): array
	{
		return [
			'code'    => $this->code,
			'message' => $this->message,
			'segment' => $this->segment,
			'index'   => $this->index,
			'limit'   => $this->limit,
			'actual'  => $this->actual,
		];
	}

	/**
	 * Serializes the violation for json_encode().
	 *
	 * @since 1.0.0
	 *
	 * @return array{code: string, message: string, segment: int|null, index: int|null, limit: int|null, actual: int|null} The violation.
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	/**
	 * Gets the translated message for a code.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $code    The code.
	 * @param  int|null  $index   The media index or line number.
	 * @param  int|null  $limit   The limit.
	 * @param  int|null  $actual  The measured value.
	 *
	 * @return string The message.
	 */
	private static function messageFor( string $code, ?int $index, ?int $limit, ?int $actual ): string
	{
		$replace = array_filter( [
			'limit'  => $limit,
			'actual' => $actual,
			'line'   => $index,
			'item'   => null === $index ? null : $index + 1,
		], static fn ( ?int $value ): bool => null !== $value );

		$message = match ( $code ) {
			self::TEXT_TOO_LONG          => __( 'The text is :actual characters long. The limit is :limit.', $replace ),
			self::TEXT_TOO_MANY_BYTES    => __( 'The text is :actual bytes long. The limit is :limit bytes.', $replace ),
			self::TEXT_BLOCK_TOO_LONG    => __( 'Line :line is :actual characters long. The limit for one line is :limit.', $replace ),
			self::TEXT_EMPTY             => __( 'The post has no text.' ),
			self::INVALID_ENCODING       => null === $index
				? __( 'The text contains characters that can\'t be read.' )
				: __( 'The alt text for image :item contains characters that can\'t be read.', $replace ),
			self::TOO_MANY_MEDIA         => __( 'The post has :actual images. The limit is :limit.', $replace ),
			self::MEDIA_TYPE_UNSUPPORTED => __( 'Media item :item is a type this network doesn\'t accept.', $replace ),
			self::MEDIA_TOO_LARGE        => __( 'Image :item is too large for this network, even after resizing.', $replace ),
			self::MEDIA_NOT_FOUND        => __( 'Image :item can\'t be found. It may have been deleted.', $replace ),
			self::MEDIA_RESOLVER_MISSING => __( 'The post has images, but no media resolver is configured. Set :key.', [ 'key' => 'social-media.media.resolver' ] ),
			self::ALT_TEXT_TOO_LONG      => __( 'The alt text for image :item is :actual characters long. The limit is :limit.', $replace ),
			self::THREAD_UNSUPPORTED     => __( 'This network doesn\'t support threads. Combine the posts into one.' ),
			self::LINK_CARD_DROPPED      => __( 'The link preview won\'t be shown, because the post has images.' ),
			self::ALT_TEXT_MISSING       => __( 'Image :item has no alt text, so people using screen readers won\'t know what it shows.', $replace ),
			default                      => __( 'The post breaks one of this network\'s limits.' ),
		};

		return is_string( $message ) ? $message : $code;
	}
}
