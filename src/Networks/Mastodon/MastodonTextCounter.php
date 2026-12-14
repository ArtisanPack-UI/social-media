<?php

/**
 * MastodonTextCounter.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use Generator;

/**
 * The `mastodon` counting rule, mirroring Mastodon's StatusLengthValidator.
 *
 * 1. Every http(s) URL counts as `urlLength` characters. Bare domains such as
 *    `example.com` aren't URLs here, and count literally.
 * 2. Every mention `@user@domain` counts as `@user`.
 * 3. The result is counted in extended grapheme clusters.
 *
 * Mastodon finds URLs with the `uts58` extractor. The pattern here approximates
 * it, and the test vectors pin the cases the package commits to. The text is
 * sent unchanged: the rewrite is only for counting.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MastodonTextCounter implements TextCounter
{
	/**
	 * The counter key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = 'mastodon';

	/**
	 * The URL weight when the limits don't set one: Mastodon's `URL_PLACEHOLDER_CHARS`.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DEFAULT_URL_LENGTH = 23;

	/**
	 * The one-character stand-in for a URL in the countable text.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const URL_PLACEHOLDER = 'x';

	/**
	 * An http(s) URL that isn't glued to a preceding word. Trailing punctuation is trimmed after matching.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const URL_PATTERN = '~(?<![\w@$#])https?://[^\s<>"]+~iu';

	/**
	 * Mastodon's `Account::MENTION_RE`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const MENTION_PATTERN = '~(?<![=/\w])@((?i:[a-z0-9_]+(?:[.-]+[a-z0-9_]+)*)(?:@[\wßς۽۾་〇]+(?:[.-]+[\wßς۽۾་〇]+)*)?)~u';

	/**
	 * Mastodon's `END_MENTION_MATCH`: text that, right after a mention, means it wasn't one.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const END_MENTION_PATTERN = '~\G(?:[@＠]|[\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}\x{0100}-\x{024F}\x{0253}-\x{0254}\x{0256}-\x{0257}\x{0259}\x{025B}\x{0263}\x{0268}\x{026F}\x{0272}\x{0289}\x{028B}\x{02BB}\x{0300}-\x{036F}\x{1E00}-\x{1EFF}]+|://)~u';

	/**
	 * Gets the text unchanged. Mastodon receives the text as written.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return string The text that's sent.
	 */
	public function sentText( string $text, TextLimits $limits ): string
	{
		return $text;
	}

	/**
	 * Measures the text with URLs and remote mentions rewritten.
	 *
	 * A count too large for an integer, from an absurd URL weight, saturates
	 * at PHP_INT_MAX, which is still over any length limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string      $text    The segment body.
	 * @param  TextLimits  $limits  The network's text limits.
	 *
	 * @return int The length.
	 */
	public function measure( string $text, TextLimits $limits ): int
	{
		$countable = $this->countableText( $text );
		$urlLength = $limits->urlLength ?? self::DEFAULT_URL_LENGTH;

		$length = $limits->unit->measure( $countable['text'] );
		$extra  = max( 0, $urlLength - 1 );

		if ( 0 === $countable['urls'] || 0 === $extra ) {
			return $length;
		}

		if ( $extra > intdiv( PHP_INT_MAX - $length, $countable['urls'] ) ) {
			return PHP_INT_MAX;
		}

		return $length + $countable['urls'] * $extra;
	}

	/**
	 * Treats the whole text as one block.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $sentText  The text that's sent.
	 *
	 * @return list<string> The blocks.
	 */
	public function blocks( string $sentText ): array
	{
		return [ $sentText ];
	}

	/**
	 * Gets the text Mastodon counts, with each URL as a one-character `x` placeholder.
	 *
	 * Blank text counts as empty and mentions lose their domain. Each URL is
	 * one `x` here, and measure() adds the rest of its weight arithmetically,
	 * so a large `urlLength` never builds a large string. A run of `x`s and a
	 * single `x` group into graphemes the same way with their neighbors.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The segment body.
	 *
	 * @return array{text: string, urls: int} The countable text and the number of URLs in it.
	 */
	public function countableText( string $text ): array
	{
		if ( 1 === preg_match( '/\A[[:space:]]*\z/u', $text ) ) {
			return [ 'text' => '', 'urls' => 0 ];
		}

		$result = '';
		$offset = 0;
		$urls   = 0;

		foreach ( $this->entities( $text ) as $entity ) {
			$result .= substr( $text, $offset, $entity['start'] - $offset ) . $entity['replacement'];
			$offset  = $entity['end'];

			if ( $entity['url'] ) {
				++$urls;
			}
		}

		return [ 'text' => $result . substr( $text, $offset ), 'urls' => $urls ];
	}

	/**
	 * Yields the URLs and mentions in order, skipping any that overlap an earlier one.
	 *
	 * Both lists are streamed and merged, so memory stays flat however many
	 * entities the text has. A URL wins over a mention that starts at the same place.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return Generator<int, array{start: int, end: int, replacement: string, url: bool}> The entities.
	 */
	protected function entities( string $text ): Generator
	{
		$urls     = $this->urls( $text );
		$mentions = $this->mentions( $text );
		$end      = 0;

		while ( $urls->valid() || $mentions->valid() ) {
			$url     = $urls->valid() ? $urls->current() : null;
			$mention = $mentions->valid() ? $mentions->current() : null;

			if ( null !== $url && ( null === $mention || $url['start'] <= $mention['start'] ) ) {
				$entity = $url;
				$urls->next();
			} else {
				$entity = $mention;
				$mentions->next();
			}

			if ( null === $entity || $entity['start'] < $end ) {
				continue;
			}

			$end = $entity['end'];

			yield $entity;
		}
	}

	/**
	 * Finds the http(s) URLs, trimming trailing punctuation and unbalanced closing brackets.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return Generator<int, array{start: int, end: int, replacement: string, url: bool}> Byte ranges and their replacements, in order.
	 */
	protected function urls( string $text ): Generator
	{
		$offset = 0;

		while ( 1 === preg_match( self::URL_PATTERN, $text, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			[ $url, $start ] = $match[0];

			$offset = $start + strlen( $url );
			$url    = $this->trimUrl( $url );

			if ( 1 !== preg_match( '~^https?://[^/?#]+~i', $url ) ) {
				continue;
			}

			yield [
				'start'       => $start,
				'end'         => $start + strlen( $url ),
				'replacement' => self::URL_PLACEHOLDER,
				'url'         => true,
			];
		}
	}

	/**
	 * Finds the mentions, mirroring Mastodon's extractor.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return Generator<int, array{start: int, end: int, replacement: string, url: bool}> Byte ranges and their replacements, in order.
	 */
	protected function mentions( string $text ): Generator
	{
		if ( ! str_contains( $text, '@' ) ) {
			return;
		}

		$offset = 0;

		while ( 1 === preg_match( self::MENTION_PATTERN, $text, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			[ $screenName, $nameStart ] = $match[1];

			$end    = $nameStart + strlen( $screenName );
			$offset = $end;

			if ( 1 === preg_match( self::END_MENTION_PATTERN, $text, $following, 0, $end ) ) {
				continue;
			}

			yield [
				'start'       => $nameStart - 1,
				'end'         => $end,
				'replacement' => '@' . explode( '@', $screenName, 2 )[0],
				'url'         => false,
			];
		}
	}

	/**
	 * Strips trailing punctuation and unbalanced closing brackets from a URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The matched URL.
	 *
	 * @return string The trimmed URL.
	 */
	protected function trimUrl( string $url ): string
	{
		$pairs  = [ ')' => '(', ']' => '[', '}' => '{' ];
		$counts = count_chars( $url, 1 );
		$length = strlen( $url );

		while ( $length > 0 ) {
			$last = $url[ $length - 1 ];

			if ( str_contains( '.,:;!?\'*', $last ) ) {
				--$length;

				continue;
			}

			if ( isset( $pairs[ $last ] ) && ( $counts[ ord( $last ) ] ?? 0 ) > ( $counts[ ord( $pairs[ $last ] ) ] ?? 0 ) ) {
				--$counts[ ord( $last ) ];
				--$length;

				continue;
			}

			break;
		}

		return substr( $url, 0, $length );
	}
}
