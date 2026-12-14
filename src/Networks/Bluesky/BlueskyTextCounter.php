<?php

/**
 * BlueskyTextCounter.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;

/**
 * The `bluesky` counting rule: the text that's sent, after the official app's link shortening.
 *
 * Links are found the way `@atproto/api` `RichText.detectFacets()` finds them.
 * Each http(s) link is shortened with the official app's `toShortUrl` rule:
 * the scheme is dropped, and a path (with query and fragment) longer than 15
 * characters becomes its first 13 characters followed by `...`. Bare domains
 * are links too, but `toShortUrl` leaves them as written. The result is counted
 * in graphemes, and its UTF-8 bytes are checked separately.
 *
 * The Bluesky client sends exactly the text shorten() returns, so the counter
 * and the sender can't drift apart.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyTextCounter implements TextCounter
{
	/**
	 * The counter key.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY = 'bluesky';

	/**
	 * The `URL_REGEX` from `@atproto/api`. JavaScript's `\s` also matches U+FEFF, which PCRE's doesn't.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const LINK_PATTERN = '/(^|[\s\x{FEFF}]|\()((https?:\/\/\S+)|((?<domain>[a-z][a-z0-9]*(\.[a-z0-9]+)+)\S*))/imu';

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
	 * Gets the text with its links shortened.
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
		return $this->shorten( $text );
	}

	/**
	 * Measures the shortened text in the limits' unit.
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
		return $limits->unit->measure( $this->shorten( $text ) );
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
	 * Shortens every http(s) link in the text, the way the official app does before posting.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return string The text with shortened links.
	 */
	public function shorten( string $text ): string
	{
		if ( false === preg_match_all( self::LINK_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $text;
		}

		$result = '';
		$offset = 0;

		foreach ( $matches as $match ) {
			[ $uri, $start ] = $match[2];

			if ( ! str_starts_with( $uri, 'http' ) ) {
				continue;
			}

			if ( 1 === preg_match( '/[.,;:!?]$/', $uri ) ) {
				$uri = substr( $uri, 0, -1 );
			}

			if ( str_ends_with( $uri, ')' ) && ! str_contains( $uri, '(' ) ) {
				$uri = substr( $uri, 0, -1 );
			}

			$result .= substr( $text, $offset, $start - $offset ) . $this->shortUrl( $uri );
			$offset  = $start + strlen( $uri );
		}

		return $result . substr( $text, $offset );
	}

	/**
	 * Shortens one URL with the official app's `toShortUrl` rule. Anything that isn't an http(s) URL is returned unchanged.
	 *
	 * The host is normalized and the path percent-encoded the way a browser's
	 * URL parser does it. Non-ASCII bytes are percent-encoded before parsing,
	 * because parse_url() mangles some of them, and the host is decoded again. Hosts with non-ASCII characters are converted to
	 * punycode only when the `intl` extension is available.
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
