<?php

/**
 * SafeUrl value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

/**
 * A URL that passed SafeHttp's checks, with the address it's pinned to.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class SafeUrl
{
	/**
	 * Creates the URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $url      The normalized URL: lowercase scheme and host, the host in ASCII, no fragment.
	 * @param  string       $scheme   `https`, or `http` when private hosts are allowed.
	 * @param  string       $host     The ASCII host, without brackets or a trailing dot.
	 * @param  int          $port     The port, filled in from the scheme when the URL has none.
	 * @param  string|null  $address  The checked address the request must connect to. Null for an IP literal, or when private hosts are allowed.
	 */
	public function __construct(
		public string $url,
		public string $scheme,
		public string $host,
		public int $port,
		public ?string $address = null,
	) {
	}

	/**
	 * Gets the URL's origin, such as `https://mastodon.social`.
	 *
	 * The port is left out when it's the scheme's default.
	 *
	 * @since 1.0.0
	 *
	 * @return string The scheme, host and port, with no path or trailing slash.
	 */
	public function origin(): string
	{
		$host = str_contains( $this->host, ':' ) ? '[' . $this->host . ']' : $this->host;
		$port = ( 'https' === $this->scheme && 443 === $this->port ) || ( 'http' === $this->scheme && 80 === $this->port ) ? '' : ':' . $this->port;

		return $this->scheme . '://' . $host . $port;
	}
}
