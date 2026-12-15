<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyRichText;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyTlds;

/**
 * Vectors produced by `@atproto/api` (RichText.detectFacetsWithoutResolution()),
 * followed by the official app's shortenLinks() and toShortUrl(), with the
 * facets sorted by byteStart.
 *
 * @return array<string, array{0: string, 1: string, 2: list<array<string, mixed>>}>
 */
function blueskyRichTextVectors(): array
{
	$vectors = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/Fixtures/bluesky-rich-text-vectors.json' ), true );
	$cases   = [];

	foreach ( $vectors as $index => $vector ) {
		$cases[ '#' . $index ] = [ $vector['input'], $vector['text'], $vector['facets'] ];
	}

	return $cases;
}

it( 'matches @atproto/api\'s facets and the official app\'s shortened text', function ( string $input, string $text, array $facets ): void {
	$built = ( new BlueskyRichText() )->build( $input );

	expect( $built['text'] )->toBe( $text )
		->and( $built['facets'] )->toBe( $facets );
} )->with( blueskyRichTextVectors() );

it( 'sends exactly the text the bluesky counter measures', function ( string $input ): void {
	expect( ( new BlueskyRichText() )->build( $input )['text'] )->toBe( ( new BlueskyTextCounter() )->shorten( $input ) );
} )->with( array_map( static fn ( array $case ): array => [ $case[0] ], blueskyRichTextVectors() ) );

it( 'keeps facet offsets on UTF-8 bytes of the sent text', function (): void {
	$built = ( new BlueskyRichText() )->build( '日本 https://example.com/a/long/path/to/shorten #タグ' );

	foreach ( $built['facets'] as $facet ) {
		$slice = substr( $built['text'], $facet['index']['byteStart'], $facet['index']['byteEnd'] - $facet['index']['byteStart'] );

		expect( mb_check_encoding( $slice, 'UTF-8' ) )->toBeTrue();
	}

	$link = $built['facets'][0]['index'];

	expect( substr( $built['text'], $link['byteStart'], $link['byteEnd'] - $link['byteStart'] ) )->toBe( 'example.com/a/long/path/...' )
		->and( $built['facets'][0]['features'][0]['uri'] )->toBe( 'https://example.com/a/long/path/to/shorten' )
		->and( $built['facets'][1]['features'][0]['tag'] )->toBe( 'タグ' );
} );

it( 'checks bare domains against the TLD list, case-sensitively like @atproto/api', function (): void {
	expect( BlueskyTlds::isValidDomain( 'example.com' ) )->toBeTrue()
		->and( BlueskyTlds::isValidDomain( 'alice.bsky.social' ) )->toBeTrue()
		->and( BlueskyTlds::isValidDomain( 'example.COM' ) )->toBeFalse()
		->and( BlueskyTlds::isValidDomain( 'example.notatld' ) )->toBeFalse()
		->and( BlueskyTlds::isValidDomain( 'com' ) )->toBeFalse();
} );

it( 'skips a hashtag longer than 64 graphemes', function (): void {
	$facets = ( new BlueskyRichText() )->build( '#' . str_repeat( 'a', 64 ) . ' #' . str_repeat( 'b', 65 ) )['facets'];

	expect( $facets )->toHaveCount( 1 )
		->and( $facets[0]['features'][0]['tag'] )->toBe( str_repeat( 'a', 64 ) );
} );

it( 'gives a bare domain that starts with http a scheme, unlike @atproto/api', function (): void {
	$built = ( new BlueskyRichText() )->build( 'try httpbin.org/get' );

	expect( $built['text'] )->toBe( 'try httpbin.org/get' )
		->and( $built['facets'][0]['features'][0]['uri'] )->toBe( 'https://httpbin.org/get' );
} );
