<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\SystemTxtResolver;

/**
 * Builds a DNS response to a TXT query for `_atproto.alice.example.com`.
 *
 * @param  int           $id       The query id.
 * @param  list<string>  $answers  Encoded answer records.
 * @param  int           $flags    The header flags.
 *
 * @return string The response.
 */
function dnsResponse( int $id, array $answers, int $flags = 0x8180 ): string
{
	$question = "\x08_atproto\x05alice\x07example\x03com\x00" . pack( 'nn', 16, 1 );

	return pack( 'nnnnnn', $id, $flags, 1, count( $answers ), 0, 0 ) . $question . implode( '', $answers );
}

/**
 * Builds an answer record whose name points back at the question.
 *
 * @param  int     $type  The record type.
 * @param  string  $data  The record data.
 *
 * @return string The record.
 */
function dnsRecord( int $type, string $data ): string
{
	return "\xC0\x0C" . pack( 'nnNn', $type, 1, 300, strlen( $data ) ) . $data;
}

beforeEach( function (): void {
	$this->resolver = new class( [], 1.0 ) extends SystemTxtResolver {
		public function parseResponse( string $packet, int $id ): array|false|null
		{
			return $this->parse( $packet, $id );
		}

		public function encode( string $name ): ?string
		{
			return $this->question( $name );
		}
	};
} );

it( 'reads TXT records, joining split strings and skipping other record types', function (): void {
	$packet = dnsResponse( 42, [
		dnsRecord( 5, "\x05other\x07example\x00" ),
		dnsRecord( 16, "\x08did=did:" . chr( 28 ) . 'plc:ewvi7nxzyoun6zhxrhs64oiz' ),
		dnsRecord( 16, "\x05hello" ),
	] );

	expect( $this->resolver->parseResponse( $packet, 42 ) )->toBe( [ 'did=did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'hello' ] );
} );

it( 'ignores a response for another query', function (): void {
	expect( $this->resolver->parseResponse( dnsResponse( 41, [] ), 42 ) )->toBeFalse()
		->and( $this->resolver->parseResponse( 'short', 42 ) )->toBeFalse();
} );

it( 'finds nothing for a missing name or a truncated answer', function ( int $flags ): void {
	expect( $this->resolver->parseResponse( dnsResponse( 42, [], $flags ), 42 ) )->toBe( [] );
} )->with( [
	'NXDOMAIN'  => [ 0x8183 ],
	'truncated' => [ 0x8380 ],
] );

it( 'treats a server failure or malformed answer as no answer', function ( string $packet ): void {
	expect( $this->resolver->parseResponse( $packet, 42 ) )->toBeNull();
} )->with( [
	'SERVFAIL'          => [ fn () => dnsResponse( 42, [], 0x8182 ) ],
	'overlong record'   => [ fn () => dnsResponse( 42, [ "\xC0\x0C" . pack( 'nnNn', 16, 1, 300, 50 ) . 'abc' ] ) ],
	'overlong string'   => [ fn () => dnsResponse( 42, [ dnsRecord( 16, "\x09abc" ) ] ) ],
	'missing answer'    => [ fn () => substr( dnsResponse( 42, [ dnsRecord( 16, "\x03abc" ) ] ), 0, -8 ) ],
] );

it( 'encodes the question, refusing names DNS cannot carry', function (): void {
	expect( $this->resolver->encode( '_atproto.alice.example.com' ) )->toBe( "\x08_atproto\x05alice\x07example\x03com\x00" . pack( 'nn', 16, 1 ) )
		->and( $this->resolver->encode( 'a..b' ) )->toBeNull()
		->and( $this->resolver->encode( str_repeat( 'a', 64 ) . '.com' ) )->toBeNull()
		->and( $this->resolver->encode( '' ) )->toBeNull();
} );

it( 'gives up within its budget when the nameserver never answers', function (): void {
	$server = stream_socket_server( 'udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND );
	$target = 'udp://' . stream_socket_get_name( $server, false );

	$started = microtime( true );
	$records = ( new SystemTxtResolver( [ $target, $target ], 0.3 ) )->lookup( '_atproto.alice.example.com' );
	$elapsed = microtime( true ) - $started;

	fclose( $server );

	expect( $records )->toBe( [] )
		->and( $elapsed )->toBeLessThan( 1.0 );
} );
