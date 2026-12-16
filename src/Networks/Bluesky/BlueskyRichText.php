<?php

/**
 * BlueskyRichText.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Support\GraphemeCounter;

/**
 * Turns a segment body into the text and facets of a Bluesky post.
 *
 * Detection mirrors `@atproto/api` `RichText.detectFacets()`: mentions, links
 * (bare domains included), hashtags and cashtags. Then each link is shortened
 * with the official app's `toShortUrl` rule, as its `shortenLinks()` does: the
 * scheme is dropped, and a path (with query and fragment) longer than 15
 * characters becomes its first 13 characters followed by `...`. The link facet
 * keeps the full URL. Facet offsets are UTF-8 byte offsets into the sent text.
 *
 * The `bluesky` text counter measures shorten(), which is build()'s text, so
 * the measured text and the sent text can't drift apart.
 *
 * One deliberate difference: `@atproto/api` leaves a bare domain that starts
 * with `http`, such as `httpbin.org`, without a scheme, which isn't a valid
 * facet URI. Here it gets `https://` like any other bare domain.
 *
 * JavaScript's `\s` also matches U+FEFF, which PCRE's doesn't, so the patterns
 * add it. Its `\b` and `\d` are ASCII-only, so the patterns spell those out.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class BlueskyRichText
{
	/**
	 * The facet feature type for a mention.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const MENTION = 'app.bsky.richtext.facet#mention';

	/**
	 * The facet feature type for a link.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const LINK = 'app.bsky.richtext.facet#link';

	/**
	 * The facet feature type for a hashtag or cashtag.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TAG = 'app.bsky.richtext.facet#tag';

	/**
	 * The longest hashtag, in graphemes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_TAG_LENGTH = 64;

	/**
	 * `MENTION_REGEX` from `@atproto/api`, with JavaScript's ASCII `\b`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const MENTION_PATTERN = '/(^|[\s\x{FEFF}]|\()(@)([a-zA-Z0-9.-]+)(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))/u';

	/**
	 * `URL_REGEX` from `@atproto/api`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const LINK_PATTERN = '/(^|[\s\x{FEFF}]|\()((https?:\/\/[^\s\x{FEFF}]+)|((?<domain>[a-z][a-z0-9]*(\.[a-z0-9]+)+)[^\s\x{FEFF}]*))/imu';

	/**
	 * `TAG_REGEX` from `@atproto/api`, with JavaScript's ASCII `\d`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const TAG_PATTERN = '/(^|[\s\x{FEFF}])[#\x{FF03}]((?!\x{FE0F})[^\s\x{FEFF}\x{00AD}\x{2060}\x{200A}\x{200B}\x{200C}\x{200D}\x{20E2}]*[^0-9\s\x{FEFF}\p{P}\x{00AD}\x{2060}\x{200A}\x{200B}\x{200C}\x{200D}\x{20E2}]+[^\s\x{FEFF}\x{00AD}\x{2060}\x{200A}\x{200B}\x{200C}\x{200D}\x{20E2}]*)?/u';

	/**
	 * `CASHTAG_REGEX` from `@atproto/api`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const CASHTAG_PATTERN = '/(^|[\s\x{FEFF}]|\()\$([A-Za-z][A-Za-z0-9]{0,4})(?=[\s\x{FEFF}]|\z|[.,;:!?)"\'\x{2019}])/u';

	/**
	 * Characters the URL standard percent-encodes in a path, besides controls, spaces and non-ASCII.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const PATH_ENCODE = '"#<>?`{}';

	/**
	 * Characters the URL standard percent-encodes in an http(s) query.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const QUERY_ENCODE = '"#<>\'';

	/**
	 * Characters the URL standard percent-encodes in a fragment.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const FRAGMENT_ENCODE = '"<>`';

	/**
	 * Builds the text and facets to send.
	 *
	 * A mention's feature carries the handle in its `did` field, as
	 * `detectFacets()` leaves it: the client resolves it to a DID, or drops the
	 * facet. A facet that overlaps an earlier one is dropped.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The segment body.
	 *
	 * @return array{text: string, facets: list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}>} The sent text and its facets, in text order.
	 */
	public function build( string $text ): array
	{
		$facets = $this->withoutOverlaps( array_merge(
			$this->mentions( $text ),
			$this->links( $text ),
			$this->tags( $text ),
			$this->cashtags( $text ),
		) );

		$sent  = '';
		$shift = 0;
		$last  = 0;

		foreach ( $facets as $position => $facet ) {
			$start = $facet['index']['byteStart'];
			$end   = $facet['index']['byteEnd'];

			if ( self::LINK === $facet['features'][0]['$type'] ) {
				$short = $this->shortUrl( substr( $text, $start, $end - $start ) );
				$sent .= substr( $text, $last, $start - $last ) . $short;
				$last  = $end;

				$facets[ $position ]['index'] = [ 'byteStart' => $start + $shift, 'byteEnd' => $start + $shift + strlen( $short ) ];
				$shift += strlen( $short ) - ( $end - $start );

				continue;
			}

			$facets[ $position ]['index'] = [ 'byteStart' => $start + $shift, 'byteEnd' => $end + $shift ];
		}

		return [ 'text' => $sent . substr( $text, $last ), 'facets' => $facets ];
	}

	/**
	 * Shortens every link in the text, the way the official app does before posting.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return string The text with shortened links.
	 */
	public function shorten( string $text ): string
	{
		return $this->build( $text )['text'];
	}

	/**
	 * Shortens one URL with the official app's `toShortUrl` rule. Anything that isn't an http(s) URL is returned unchanged.
	 *
	 * The host is normalized and the path percent-encoded the way a browser's
	 * URL parser does it. Non-ASCII bytes are percent-encoded before parsing,
	 * because parse_url() mangles some of them, and the host is decoded again.
	 * Hosts with non-ASCII characters are converted to punycode only when the
	 * `intl` extension is available.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The URL.
	 *
	 * @return string The short form.
	 */
	public function shortUrl( string $url ): string
	{
		$parts = parse_url( $this->encode( $this->normalizeSlashes( $url ), '' ) );

		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || '' === $parts['host'] ) {
			return $url;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return $url;
		}

		$host = $this->normalizeHost( rawurldecode( $parts['host'] ) );
		$port = $parts['port'] ?? null;

		if ( null !== $port && ! ( 'http' === $scheme && 80 === $port ) && ! ( 'https' === $scheme && 443 === $port ) ) {
			$host .= ':' . $port;
		}

		$path = $this->encode( $this->removeDotSegments( $parts['path'] ?? '' ), self::PATH_ENCODE );
		$path = ( '' === $path || '/' === $path ) ? '' : $path;

		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$path .= '?' . $this->encode( $parts['query'], self::QUERY_ENCODE );
		}

		if ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] ) {
			$path .= '#' . $this->encode( $parts['fragment'], self::FRAGMENT_ENCODE );
		}

		if ( strlen( $path ) > 15 ) {
			return $host . substr( $path, 0, 13 ) . '...';
		}

		return $host . $path;
	}

	/**
	 * Finds mentions of handles that end in a known TLD (or `.test`).
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets.
	 */
	protected function mentions( string $text ): array
	{
		$facets = [];

		foreach ( $this->matches( self::MENTION_PATTERN, $text ) as $match ) {
			[ $handle, $offset ] = $match[3];

			if ( ! BlueskyTlds::isValidDomain( $handle ) && ! str_ends_with( $handle, '.test' ) ) {
				continue;
			}

			$facets[] = $this->facet( $offset - 1, $offset + strlen( $handle ), [ '$type' => self::MENTION, 'did' => $handle ] );
		}

		return $facets;
	}

	/**
	 * Finds links: http(s) URLs, and bare domains that end in a known TLD.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets.
	 */
	protected function links( string $text ): array
	{
		$facets = [];

		foreach ( $this->matches( self::LINK_PATTERN, $text ) as $match ) {
			[ $uri, $start ] = $match[2];

			if ( ! str_starts_with( $uri, 'http://' ) && ! str_starts_with( $uri, 'https://' ) ) {
				$domain = $match['domain'][0] ?? '';

				if ( '' === $domain || ! BlueskyTlds::isValidDomain( $domain ) ) {
					continue;
				}

				$uri = 'https://' . $uri;
			}

			$end = $start + strlen( $match[2][0] );

			if ( 1 === preg_match( '/[.,;:!?]$/', $uri ) ) {
				$uri = substr( $uri, 0, -1 );
				$end--;
			}

			if ( str_ends_with( $uri, ')' ) && ! str_contains( $uri, '(' ) ) {
				$uri = substr( $uri, 0, -1 );
				$end--;
			}

			$facets[] = $this->facet( $start, $end, [ '$type' => self::LINK, 'uri' => $uri ] );
		}

		return $facets;
	}

	/**
	 * Finds hashtags of 1 to 64 graphemes, without trailing punctuation.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets.
	 */
	protected function tags( string $text ): array
	{
		$facets = [];

		foreach ( $this->matches( self::TAG_PATTERN, $text ) as $match ) {
			$tag = $match[2][0] ?? '';

			if ( '' === $tag ) {
				continue;
			}

			$tag = (string) preg_replace( '/\p{P}+\z/u', '', $tag );

			if ( '' === $tag || GraphemeCounter::count( $tag ) > self::MAX_TAG_LENGTH ) {
				continue;
			}

			$start = $match[0][1] + strlen( $match[1][0] );
			$hash  = str_starts_with( substr( $text, $start ), '#' ) ? 1 : strlen( "\u{FF03}" );

			$facets[] = $this->facet( $start, $start + $hash + strlen( $tag ), [ '$type' => self::TAG, 'tag' => $tag ] );
		}

		return $facets;
	}

	/**
	 * Finds cashtags such as `$AAPL`, stored upper-cased with their `$`.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets.
	 */
	protected function cashtags( string $text ): array
	{
		$facets = [];

		foreach ( $this->matches( self::CASHTAG_PATTERN, $text ) as $match ) {
			$ticker = $match[2][0];
			$start  = $match[0][1] + strlen( $match[1][0] );

			$facets[] = $this->facet( $start, $start + 1 + strlen( $ticker ), [ '$type' => self::TAG, 'tag' => '$' . strtoupper( $ticker ) ] );
		}

		return $facets;
	}

	/**
	 * Runs a pattern over the text.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $pattern  The pattern.
	 * @param  string  $text     The text.
	 *
	 * @return list<array<array-key, array{0: string, 1: int}>> The matches, with byte offsets. Groups that didn't take part have an offset of -1.
	 */
	protected function matches( string $pattern, string $text ): array
	{
		if ( false === preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [];
		}

		return $matches;
	}

	/**
	 * Builds a facet.
	 *
	 * @since 1.0.0
	 *
	 * @param  int                    $start    The first byte.
	 * @param  int                    $end      The byte after the last.
	 * @param  array<string, string>  $feature  The feature.
	 *
	 * @return array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>} The facet.
	 */
	protected function facet( int $start, int $end, array $feature ): array
	{
		return [ 'index' => [ 'byteStart' => $start, 'byteEnd' => $end ], 'features' => [ $feature ] ];
	}

	/**
	 * Sorts facets into text order and drops any that overlap an earlier one.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}>  $facets  The facets.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets that don't overlap.
	 */
	protected function withoutOverlaps( array $facets ): array
	{
		usort( $facets, static fn ( array $a, array $b ): int => $a['index']['byteStart'] <=> $b['index']['byteStart'] );

		$kept = [];
		$end  = 0;

		foreach ( $facets as $facet ) {
			if ( $facet['index']['byteStart'] < $end || $facet['index']['byteEnd'] <= $facet['index']['byteStart'] ) {
				continue;
			}

			$kept[] = $facet;
			$end    = $facet['index']['byteEnd'];
		}

		return $kept;
	}

	/**
	 * Normalizes slashes the way the URL standard does for http(s), before the URL is parsed.
	 *
	 * Backslashes before the query or fragment become slashes. Without this,
	 * `https://evil.example\\@bank.com/` would parse with the host `bank.com`,
	 * while a browser, and the link facet, go to `evil.example`. Any number of
	 * slashes after the scheme becomes `//`, so `https:///example.com` has the
	 * host `example.com`, as it does in a browser.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The URL.
	 *
	 * @return string The URL.
	 */
	protected function normalizeSlashes( string $url ): string
	{
		$end = strcspn( $url, '?#' );

		$before = str_replace( '\\', '/', substr( $url, 0, $end ) );

		return (string) preg_replace( '#^(https?:)/*#i', '$1//', $before ) . substr( $url, $end );
	}

	/**
	 * Resolves `.` and `..` path segments, as the URL standard does.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The path.
	 *
	 * @return string The path.
	 */
	protected function removeDotSegments( string $path ): string
	{
		if ( ! str_contains( $path, '.' ) && false === stripos( $path, '%2e' ) ) {
			return $path;
		}

		$output   = [];
		$segments = explode( '/', $path );
		$last     = count( $segments ) - 1;

		foreach ( $segments as $position => $segment ) {
			$dots = strtolower( str_replace( [ '%2e', '%2E' ], '.', $segment ) );

			if ( '..' === $dots ) {
				if ( count( $output ) > 1 ) {
					array_pop( $output );
				}

				if ( $position === $last ) {
					$output[] = '';
				}

				continue;
			}

			if ( '.' === $dots ) {
				if ( $position === $last ) {
					$output[] = '';
				}

				continue;
			}

			$output[] = $segment;
		}

		return implode( '/', $output );
	}

	/**
	 * Lowercases a host, and converts a non-ASCII host to punycode when `intl` is available.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $host  The host.
	 *
	 * @return string The normalized host.
	 */
	protected function normalizeHost( string $host ): string
	{
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );

			if ( false !== $ascii ) {
				return $ascii;
			}
		}

		return strtolower( $host );
	}

	/**
	 * Percent-encodes controls, spaces, non-ASCII bytes and the given characters.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $value       The URL part.
	 * @param  string  $characters  The extra characters to encode.
	 *
	 * @return string The encoded part, which is all ASCII.
	 */
	protected function encode( string $value, string $characters ): string
	{
		return (string) preg_replace_callback(
			'/[\x00-\x20\x7F-\xFF' . preg_quote( $characters, '/' ) . ']/',
			static fn ( array $byte ): string => '%' . strtoupper( bin2hex( $byte[0] ) ),
			$value,
		);
	}
}
