<?php

/**
 * Size-limited response sink.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A response body sink that refuses writes past a byte limit.
 *
 * Guzzle's curl handler writes the body into it as it arrives. A write over
 * the limit throws, which makes curl abort the transfer, and sets `exceeded`
 * so SafeHttp can tell this failure from a dropped connection.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class LimitedStream implements StreamInterface
{
	use StreamDecoratorTrait;

	/**
	 * Whether the body went, or was announced to go, over the limit.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public bool $exceeded = false;

	/**
	 * The stream the body is kept in.
	 *
	 * @since 1.0.0
	 *
	 * @var StreamInterface
	 */
	private StreamInterface $stream;

	/**
	 * Bytes written so far.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	private int $written = 0;

	/**
	 * Creates the sink.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $maxBytes  The most bytes it accepts.
	 */
	public function __construct( private readonly int $maxBytes )
	{
		$this->stream = Utils::streamFor( Utils::tryFopen( 'php://temp', 'w+' ) );
	}

	/**
	 * Writes a chunk of the body.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $string  The chunk.
	 *
	 * @throws RuntimeException When the chunk takes the body over the limit.
	 *
	 * @return int Bytes written.
	 */
	public function write( string $string ): int
	{
		$this->written += strlen( $string );

		if ( $this->written > $this->maxBytes ) {
			$this->exceeded = true;

			throw new RuntimeException( 'The response body is over the size limit.' );
		}

		return $this->stream->write( $string );
	}

	/**
	 * Refuses a body whose announced length is over the limit, before any of it arrives.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $contentLength  The Content-Length header, possibly empty.
	 *
	 * @throws RuntimeException When the length is over the limit.
	 */
	public function guardLength( string $contentLength ): void
	{
		if ( $this->announcesTooMuch( $contentLength ) ) {
			$this->exceeded = true;

			throw new RuntimeException( 'The response body is over the size limit.' );
		}
	}

	/**
	 * Checks whether a Content-Length header announces more than the limit.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $contentLength  The header, possibly empty.
	 *
	 * @return bool Whether it's a length over the limit. False for an empty or malformed header.
	 */
	public function announcesTooMuch( string $contentLength ): bool
	{
		return ctype_digit( $contentLength ) && $this->overLimit( $contentLength );
	}

	/**
	 * Compares a decimal length to the limit without integer overflow.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $length  A string of digits.
	 *
	 * @return bool Whether it's over the limit.
	 */
	private function overLimit( string $length ): bool
	{
		$length = ltrim( $length, '0' );
		$limit  = (string) $this->maxBytes;

		if ( strlen( $length ) !== strlen( $limit ) ) {
			return strlen( $length ) > strlen( $limit );
		}

		return strcmp( $length, $limit ) > 0;
	}
}
