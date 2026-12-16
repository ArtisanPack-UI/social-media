<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;

/**
 * Reads the shipped test vectors.
 *
 * @return array{v: int, unicode: string, cases: list<array<string, mixed>>} The vectors.
 */
function textMeasureVectors(): array
{
	return json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/resources/test-vectors/text-measure.json' ), true, flags: JSON_THROW_ON_ERROR );
}

/**
 * Builds a case's capabilities: the network's stock values with the case's overrides.
 *
 * @param  array<string, mixed>  $case  The case.
 *
 * @return NetworkCapabilities The capabilities.
 */
function vectorCapabilities( array $case ): NetworkCapabilities
{
	$capabilities = match ( $case['network'] ) {
		Network::MASTODON => MastodonCapabilities::make(),
		Network::BLUESKY  => BlueskyCapabilities::make(),
		Network::TUMBLR   => TumblrCapabilities::make(),
	};

	if ( isset( $case['overrides'] ) ) {
		$capabilities = $capabilities->withText( TextLimits::fromArray( [ ...$capabilities->text->toArray(), ...$case['overrides'] ] ) );
	}

	return $capabilities;
}

it( 'ships well-formed vectors with unique ids', function (): void {
	$vectors = textMeasureVectors();
	$ids     = array_column( $vectors['cases'], 'id' );

	expect( $vectors['v'] )->toBe( 1 )
		->and( $vectors['unicode'] )->toBe( '15.0' )
		->and( $ids )->toHaveCount( count( array_unique( $ids ) ) );

	foreach ( $vectors['cases'] as $case ) {
		expect( $case )->toHaveKeys( [ 'id', 'network', 'input', 'expected.length', 'expected.violations' ] )
			->and( $case['network'] )->toBeIn( [ Network::MASTODON, Network::BLUESKY, Network::TUMBLR ] );
	}
} );

it( 'covers every network with the required cases', function ( string $network, array $ids ): void {
	$present = array_column( array_filter( textMeasureVectors()['cases'], static fn ( array $case ): bool => $case['network'] === $network ), 'id' );

	expect( $present )->toContain( ...$ids );
} )->with( [
	'mastodon' => [ Network::MASTODON, [
		'mastodon-empty', 'mastodon-ascii', 'mastodon-emoji-family', 'mastodon-emoji-flags', 'mastodon-emoji-skin-tone',
		'mastodon-combining-mark', 'mastodon-rtl', 'mastodon-url-weight', 'mastodon-http-url', 'mastodon-bare-domain',
		'mastodon-local-mention', 'mastodon-remote-mention', 'mastodon-hashtag', 'mastodon-shortcode', 'mastodon-url-length-override',
	] ],
	'bluesky' => [ Network::BLUESKY, [
		'bluesky-empty', 'bluesky-ascii', 'bluesky-emoji-family', 'bluesky-emoji-flags', 'bluesky-emoji-skin-tone',
		'bluesky-combining-mark', 'bluesky-rtl', 'bluesky-link-kept-whole', 'bluesky-link-shortened', 'bluesky-bare-domain',
		'bluesky-over-byte-limit',
	] ],
	'tumblr' => [ Network::TUMBLR, [
		'tumblr-empty', 'tumblr-ascii', 'tumblr-emoji-family', 'tumblr-emoji-flags', 'tumblr-emoji-skin-tone',
		'tumblr-combining-mark', 'tumblr-rtl', 'tumblr-line-at-limit', 'tumblr-line-over-limit', 'tumblr-one-line-over-limit',
	] ],
] );

it( 'measures and validates every vector', function ( array $case ): void {
	$capabilities = vectorCapabilities( $case );
	$expected     = $case['expected'];
	$codes        = array_map( static fn ( Violation $violation ): string => $violation->code, $capabilities->validateText( $case['input'] ) );

	expect( $capabilities->measure( $case['input'] ) )->toBe( $expected['length'] )
		->and( $codes )->toBe( $expected['violations'] );

	if ( array_key_exists( 'sent_text', $expected ) ) {
		expect( $capabilities->sentText( $case['input'] ) )->toBe( $expected['sent_text'] );
	}

	if ( array_key_exists( 'bytes', $expected ) ) {
		expect( strlen( $capabilities->sentText( $case['input'] ) ) )->toBe( $expected['bytes'] );
	}
} )->with( function (): array {
	$cases = [];

	foreach ( textMeasureVectors()['cases'] as $case ) {
		$cases[ $case['id'] ] = [ $case ];
	}

	return $cases;
} );
