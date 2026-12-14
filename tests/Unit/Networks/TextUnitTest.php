<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;

it( 'measures text in each unit', function ( TextUnit $unit, string $text, int $expected ): void {
	expect( $unit->measure( $text ) )->toBe( $expected );
} )->with( [
	'empty graphemes'          => [ TextUnit::Graphemes, '', 0 ],
	'family graphemes'         => [ TextUnit::Graphemes, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 1 ],
	'family code points'       => [ TextUnit::CodePoints, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 7 ],
	'family utf-16'            => [ TextUnit::Utf16, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 11 ],
	'family utf-8 bytes'       => [ TextUnit::Utf8Bytes, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", 25 ],
	'combining mark graphemes' => [ TextUnit::Graphemes, "cafe\u{0301}", 4 ],
	'combining mark utf-16'    => [ TextUnit::Utf16, "cafe\u{0301}", 5 ],
	'ascii utf-16'             => [ TextUnit::Utf16, 'Hello', 5 ],
	'crlf graphemes'           => [ TextUnit::Graphemes, "a\r\nb", 3 ],
] );

it( 'serializes units as snake_case strings', function (): void {
	expect( array_map( static fn ( TextUnit $unit ): string => $unit->value, TextUnit::cases() ) )
		->toBe( [ 'graphemes', 'code_points', 'utf16', 'utf8_bytes' ] );
} );

it( 'refuses text that is not valid UTF-8', function ( TextUnit $unit ): void {
	$unit->measure( "abc\xFF" );
} )->with( TextUnit::cases() )->throws( InvalidArgumentException::class, 'valid UTF-8' );
