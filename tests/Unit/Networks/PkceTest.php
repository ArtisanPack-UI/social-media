<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Support\Pkce;

it( 'matches an S256 challenge computed independently with openssl', function (): void {
	// printf '%s' "$verifier" | openssl dgst -sha256 -binary | openssl base64 | tr '+/' '-_' | tr -d '='
	expect( Pkce::challenge( 'dBjftJeZ4CVP-mJ92K27uhbUJU1p1r_wW1gFWFOEjXk' ) )
		->toBe( 'ngF5GsXcbwljx6u133FFr3Xht9xooA_DuaX_3QwODtc' );
} );

it( 'generates a verifier within the RFC 7636 length and alphabet', function (): void {
	$pair = Pkce::generate();

	expect( $pair )->toHaveKeys( [ 'verifier', 'challenge' ] )
		->and( strlen( $pair['verifier'] ) )->toBeGreaterThanOrEqual( 43 )->toBeLessThanOrEqual( 128 )
		->and( $pair['verifier'] )->toMatch( '/^[A-Za-z0-9\-._~]+$/' );
} );

it( 'pairs the verifier with its S256 challenge, unpadded and URL-safe', function (): void {
	$pair = Pkce::generate();

	expect( $pair['challenge'] )->toBe( Pkce::challenge( $pair['verifier'] ) )
		->and( $pair['challenge'] )->toMatch( '/^[A-Za-z0-9\-_]{43}$/' );
} );

it( 'generates a different verifier every time', function (): void {
	expect( Pkce::generate()['verifier'] )->not->toBe( Pkce::generate()['verifier'] );
} );
