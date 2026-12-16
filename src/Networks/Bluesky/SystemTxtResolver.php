<?php

/**
 * SystemTxtResolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

/**
 * Looks up TXT records from the system's nameservers, within a time budget.
 *
 * The nameservers come from `/etc/resolv.conf`, and each is asked over UDP
 * until one answers or `social-media.bluesky.dns_timeout` seconds have
 * passed in all. A lookup that runs out of time finds nothing, so handle
 * resolution moves on to the HTTPS well-known URL. Without a readable
 * `/etc/resolv.conf` (Windows, for example), the lookup falls back to
 * `dns_get_record()`, which PHP can't put a timeout on.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class SystemTxtResolver implements TxtResolver
{
	/**
	 * The time budget for one lookup, in seconds, when none is configured.
	 *
	 * @since 1.0.0
	 *
	 * @var float
	 */
	public const DEFAULT_TIMEOUT = 2.0;

	/**
	 * The file the system's nameservers are read from.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const RESOLV_CONF = '/etc/resolv.conf';

	/**
	 * The most nameservers asked, as libc does.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_NAMESERVERS = 3;

	/**
	 * The TXT record type.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected const TYPE_TXT = 16;

	/**
	 * Creates the resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<string>|null  $nameservers  UDP targets such as `udp://192.0.2.53:53`. Null reads them from `/etc/resolv.conf`.
	 * @param  float|null         $timeout      The time budget for one lookup, in seconds. Null reads `social-media.bluesky.dns_timeout`.
	 */
	public function __construct(
		protected ?array $nameservers = null,
		protected ?float $timeout = null,
	) {
	}

	/**
	 * Gets a name's TXT records.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The DNS name.
	 *
	 * @return list<string> The records' text, with split strings joined. Empty when there are none, or no nameserver answers in time.
	 */
	public function lookup( string $name ): array
	{
		$name    = rtrim( $name, '.' );
		$servers = $this->nameservers ?? $this->systemNameservers();

		if ( [] === $servers ) {
			return $this->systemLookup( $name );
		}

		$question = $this->question( $name );

		if ( null === $question ) {
			return [];
		}

		$deadline = microtime( true ) + $this->timeout();

		foreach ( $servers as $server ) {
			$remaining = $deadline - microtime( true );

			if ( $remaining <= 0 ) {
				break;
			}

			$texts = $this->ask( $server, $question, $remaining );

			if ( null !== $texts ) {
				return $texts;
			}
		}

		return [];
	}

	/**
	 * Gets the time budget for one lookup.
	 *
	 * @since 1.0.0
	 *
	 * @return float The budget, in seconds.
	 */
	protected function timeout(): float
	{
		if ( null !== $this->timeout ) {
			return max( 0.1, $this->timeout );
		}

		$configured = config( 'social-media.bluesky.dns_timeout' );

		return is_numeric( $configured ) && (float) $configured > 0 ? (float) $configured : self::DEFAULT_TIMEOUT;
	}

	/**
	 * Reads the nameservers from `/etc/resolv.conf`.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> UDP targets, at most three. Empty when the file can't be read or lists none.
	 */
	protected function systemNameservers(): array
	{
		$lines = is_readable( static::RESOLV_CONF ) ? @file( static::RESOLV_CONF, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : false;

		if ( false === $lines ) {
			return [];
		}

		$servers = [];

		foreach ( $lines as $line ) {
			if ( 1 !== preg_match( '/^\s*nameserver\s+(\S+)/', $line, $match ) ) {
				continue;
			}

			$address = explode( '%', $match[1], 2 )[0];

			if ( false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$servers[] = 'udp://' . $address . ':53';
			} elseif ( false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				$servers[] = 'udp://[' . $address . ']:53';
			}
		}

		return array_slice( $servers, 0, self::MAX_NAMESERVERS );
	}

	/**
	 * Looks up TXT records with `dns_get_record()`, which has no timeout.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The DNS name.
	 *
	 * @return list<string> The records' text.
	 */
	protected function systemLookup( string $name ): array
	{
		$records = @dns_get_record( $name, DNS_TXT );

		if ( ! is_array( $records ) ) {
			return [];
		}

		$texts = [];

		foreach ( $records as $record ) {
			if ( isset( $record['entries'] ) && is_array( $record['entries'] ) ) {
				$texts[] = implode( '', array_filter( $record['entries'], 'is_string' ) );
			} elseif ( is_string( $record['txt'] ?? null ) ) {
				$texts[] = $record['txt'];
			}
		}

		return $texts;
	}

	/**
	 * Encodes the question section for a TXT query.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The DNS name, without a trailing dot.
	 *
	 * @return string|null The question, or null when the name can't be encoded.
	 */
	protected function question( string $name ): ?string
	{
		if ( '' === $name || strlen( $name ) > 253 ) {
			return null;
		}

		$encoded = '';

		foreach ( explode( '.', $name ) as $label ) {
			if ( '' === $label || strlen( $label ) > 63 ) {
				return null;
			}

			$encoded .= chr( strlen( $label ) ) . $label;
		}

		return $encoded . "\0" . pack( 'nn', self::TYPE_TXT, 1 );
	}

	/**
	 * Asks one nameserver, waiting at most the given time.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $server    The UDP target.
	 * @param  string  $question  The encoded question.
	 * @param  float   $timeout   The seconds left.
	 *
	 * @return list<string>|null The records' text, or null when the server didn't answer usefully in time.
	 */
	protected function ask( string $server, string $question, float $timeout ): ?array
	{
		$socket = @stream_socket_client( $server, $errorCode, $errorMessage, $timeout );

		if ( false === $socket ) {
			return null;
		}

		$id       = random_int( 0, 0xFFFF );
		$deadline = microtime( true ) + $timeout;

		try {
			if ( false === @fwrite( $socket, pack( 'nnnnnn', $id, 0x0100, 1, 0, 0, 0 ) . $question ) ) {
				return null;
			}

			while ( true ) {
				$remaining = $deadline - microtime( true );

				if ( $remaining <= 0 ) {
					return null;
				}

				stream_set_timeout( $socket, (int) $remaining, (int) ( fmod( $remaining, 1 ) * 1_000_000 ) );

				$packet = @fread( $socket, 65535 );

				if ( false === $packet || '' === $packet ) {
					return null;
				}

				$answer = $this->parse( $packet, $id );

				if ( false !== $answer ) {
					return $answer;
				}
			}
		} finally {
			fclose( $socket );
		}
	}

	/**
	 * Reads the TXT records from a response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $packet  The response.
	 * @param  int     $id      The query's id.
	 *
	 * @return false|list<string>|null The records' text (empty for a name with none, or a truncated answer); null when the server failed or the response is malformed; false when the response isn't for this query.
	 */
	protected function parse( string $packet, int $id ): array|false|null
	{
		if ( strlen( $packet ) < 12 ) {
			return false;
		}

		[ 'id' => $responseId, 'flags' => $flags, 'questions' => $questions, 'answers' => $answers ] = unpack( 'nid/nflags/nquestions/nanswers', $packet );

		if ( $responseId !== $id || 0 === ( $flags & 0x8000 ) ) {
			return false;
		}

		$code = $flags & 0x000F;

		if ( 0 !== ( $flags & 0x0200 ) || 3 === $code ) {
			return [];
		}

		if ( 0 !== $code ) {
			return null;
		}

		$offset = 12;
		$length = strlen( $packet );

		for ( $i = 0; $i < $questions; $i++ ) {
			$offset = $this->skipName( $packet, $offset );

			if ( null === $offset || $offset + 4 > $length ) {
				return null;
			}

			$offset += 4;
		}

		$texts = [];

		for ( $i = 0; $i < $answers; $i++ ) {
			$offset = $this->skipName( $packet, $offset );

			if ( null === $offset || $offset + 10 > $length ) {
				return null;
			}

			[ 'type' => $type, 'size' => $size ] = unpack( 'ntype/nclass/Nttl/nsize', $packet, $offset );

			$offset += 10;

			if ( $offset + $size > $length ) {
				return null;
			}

			if ( self::TYPE_TXT === $type ) {
				$text = $this->text( substr( $packet, $offset, $size ) );

				if ( null === $text ) {
					return null;
				}

				$texts[] = $text;
			}

			$offset += $size;
		}

		return $texts;
	}

	/**
	 * Skips over a name, which may end in a compression pointer.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $packet  The response.
	 * @param  int     $offset  Where the name starts.
	 *
	 * @return int|null Where the name ends, or null when it runs past the packet.
	 */
	protected function skipName( string $packet, int $offset ): ?int
	{
		$length = strlen( $packet );

		while ( $offset < $length ) {
			$label = ord( $packet[ $offset ] );

			if ( 0 === $label ) {
				return $offset + 1;
			}

			if ( 0xC0 === ( $label & 0xC0 ) ) {
				return $offset + 2 <= $length ? $offset + 2 : null;
			}

			$offset += $label + 1;
		}

		return null;
	}

	/**
	 * Joins a TXT record's character strings.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $data  The record data.
	 *
	 * @return string|null The text, or null when the data is malformed.
	 */
	protected function text( string $data ): ?string
	{
		$text   = '';
		$offset = 0;
		$length = strlen( $data );

		while ( $offset < $length ) {
			$size = ord( $data[ $offset ] );

			if ( $offset + 1 + $size > $length ) {
				return null;
			}

			$text .= substr( $data, $offset + 1, $size );
			$offset += 1 + $size;
		}

		return $text;
	}
}
