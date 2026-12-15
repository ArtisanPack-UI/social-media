<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Http\LimitedStream;

it( 'keeps writes up to the limit', function (): void {
	$stream = new LimitedStream( 10 );

	expect( $stream->write( 'hello' ) )->toBe( 5 )
		->and( $stream->write( 'world' ) )->toBe( 5 )
		->and( (string) $stream )->toBe( 'helloworld' )
		->and( $stream->exceeded )->toBeFalse();
} );

it( 'refuses the write that goes over the limit', function (): void {
	$stream = new LimitedStream( 10 );
	$stream->write( 'hello' );

	expect( fn () => $stream->write( 'world!' ) )->toThrow( RuntimeException::class )
		->and( $stream->exceeded )->toBeTrue()
		->and( (string) $stream )->toBe( 'hello' );
} );

it( 'judges announced lengths against the limit', function ( string $length, bool $tooMuch ): void {
	expect( ( new LimitedStream( 100 ) )->announcesTooMuch( $length ) )->toBe( $tooMuch );
} )->with( [
	'empty'          => [ '', false ],
	'under'          => [ '99', false ],
	'at the limit'   => [ '100', false ],
	'leading zeros'  => [ '000100', false ],
	'over'           => [ '101', true ],
	'past PHP_INT'   => [ '99999999999999999999999999', true ],
	'malformed'      => [ '1e9', false ],
	'negative'       => [ '-5', false ],
] );

it( 'marks the stream when guarding an announced length over the limit', function (): void {
	$stream = new LimitedStream( 100 );

	$stream->guardLength( '100' );
	expect( $stream->exceeded )->toBeFalse();

	expect( fn () => $stream->guardLength( '101' ) )->toThrow( RuntimeException::class )
		->and( $stream->exceeded )->toBeTrue();
} );
