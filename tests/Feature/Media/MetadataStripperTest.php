<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Media\MetadataStripper;

it( 'returns null for a JPEG with no metadata', function (): void {
	$jpeg = "\xFF\xD8" . "\xFF\xE0" . pack( 'n', 16 ) . "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" . "\xFF\xDA" . pack( 'n', 8 ) . "\x01\x01\x00\x00\x3F\x00" . "\x12\x34\xFF\x00\x56" . "\xFF\xD9";

	expect( ( new MetadataStripper() )->strip( $jpeg, 'image/jpeg' ) )->toBeNull();
} );

it( 'drops metadata segments, keeps the ICC profile and drops data appended after the image', function (): void {
	$segment = static fn ( int $marker, string $data ): string => "\xFF" . chr( $marker ) . pack( 'n', strlen( $data ) + 2 ) . $data;
	$scan    = "\xFF\xDA" . pack( 'n', 8 ) . "\x01\x01\x00\x00\x3F\x00" . "\x12\xFF\x00\xFF\xD0\x34";
	$jpeg    = "\xFF\xD8"
		. $segment( 0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" )
		. $segment( 0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>" )
		. $segment( 0xE2, "ICC_PROFILE\0\x01\x01profile" )
		. $segment( 0xE2, "MPF\0index" )
		. $segment( 0xED, 'Photoshop 3.0 IPTC' )
		. $segment( 0xFE, 'A comment' )
		. $scan . "\xFF\xD9" . "\xFF\xD8appended image with Exif";

	$stripped = ( new MetadataStripper() )->strip( $jpeg, 'image/jpeg' );

	expect( $stripped )
		->toContain( 'ICC_PROFILE' )
		->toContain( 'JFIF' )
		->toContain( $scan )
		->not->toContain( 'xmpmeta' )
		->not->toContain( 'MPF' )
		->not->toContain( 'IPTC' )
		->not->toContain( 'A comment' )
		->not->toContain( 'appended' )
		->toEndWith( "\xFF\xD9" );
} );

it( 'refuses a JPEG whose segments it can\'t read', function ( string $jpeg ): void {
	expect( fn () => ( new MetadataStripper() )->strip( $jpeg, 'image/jpeg' ) )->toThrow( RuntimeException::class );
} )->with( [
	'not a JPEG'          => [ 'GIF89a' ],
	'bad segment length'  => [ "\xFF\xD8\xFF\xE1\xFF\xFF" ],
	'no end-of-image'     => [ "\xFF\xD8\xFF\xDA" . pack( 'n', 8 ) . "\x01\x01\x00\x00\x3F\x00\x12\x34" ],
	'garbage before data' => [ "\xFF\xD8\x00\x00" ],
] );

it( 'refuses a PNG with a damaged chunk', function (): void {
	expect( fn () => ( new MetadataStripper() )->strip( "\x89PNG\r\n\x1A\n" . pack( 'N', 9999 ) . 'IHDR', 'image/png' ) )->toThrow( RuntimeException::class );
} );

it( 'leaves GIFs alone', function (): void {
	expect( ( new MetadataStripper() )->strip( "GIF89a\x01\x00\x01\x00!\xFE\x05hello\x00;", 'image/gif' ) )->toBeNull();
} );
