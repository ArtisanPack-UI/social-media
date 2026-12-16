<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;

it( 'builds a translated message for every code', function ( string $code, array $arguments, string $message ): void {
	expect( Violation::make( $code, ...$arguments )->message )->toBe( $message );
} )->with( [
	'text too long'       => [ Violation::TEXT_TOO_LONG, [ 'limit' => 500, 'actual' => 512 ], 'The text is 512 characters long. The limit is 500.' ],
	'too many bytes'      => [ Violation::TEXT_TOO_MANY_BYTES, [ 'limit' => 3000, 'actual' => 3025 ], 'The text is 3025 bytes long. The limit is 3000 bytes.' ],
	'block too long'      => [ Violation::TEXT_BLOCK_TOO_LONG, [ 'index' => 2, 'limit' => 4096, 'actual' => 4097 ], 'Line 2 is 4097 characters long. The limit for one line is 4096.' ],
	'empty'               => [ Violation::TEXT_EMPTY, [], 'The post has no text.' ],
	'too many media'      => [ Violation::TOO_MANY_MEDIA, [ 'limit' => 4, 'actual' => 5 ], 'The post has 5 images. The limit is 4.' ],
	'unsupported media'   => [ Violation::MEDIA_TYPE_UNSUPPORTED, [ 'index' => 0 ], 'Media item 1 is a type this network doesn\'t accept.' ],
	'media too large'     => [ Violation::MEDIA_TOO_LARGE, [ 'index' => 2 ], 'Image 3 is too large for this network, even after resizing.' ],
	'alt text too long'   => [ Violation::ALT_TEXT_TOO_LONG, [ 'index' => 1, 'limit' => 1500, 'actual' => 1600 ], 'The alt text for image 2 is 1600 characters long. The limit is 1500.' ],
	'thread unsupported'  => [ Violation::THREAD_UNSUPPORTED, [], 'This network doesn\'t support threads. Combine the posts into one.' ],
	'link card dropped'   => [ Violation::LINK_CARD_DROPPED, [ 'segment' => 0 ], 'The link preview won\'t be shown, because the post has images.' ],
	'alt text missing'    => [ Violation::ALT_TEXT_MISSING, [ 'index' => 1 ], 'Image 2 has no alt text, so people using screen readers won\'t know what it shows.' ],
	'unknown code'        => [ 'something_new', [], 'The post breaks one of this network\'s limits.' ],
] );

it( 'uses the host\'s translations', function (): void {
	$directory = sys_get_temp_dir() . '/social-media-lang-' . bin2hex( random_bytes( 4 ) );
	mkdir( $directory );
	file_put_contents( $directory . '/es.json', json_encode( [ 'The post has :actual images. The limit is :limit.' => 'El mensaje tiene :actual imágenes. El límite es :limit.' ] ) );

	try {
		app( 'translator' )->addJsonPath( $directory );
		app()->setLocale( 'es' );

		expect( Violation::make( Violation::TOO_MANY_MEDIA, limit: 4, actual: 5 )->message )->toBe( 'El mensaje tiene 5 imágenes. El límite es 4.' );
	} finally {
		unlink( $directory . '/es.json' );
		rmdir( $directory );
	}
} );

it( 'blocks for every code but link_card_dropped and alt_text_missing', function (): void {
	expect( Violation::make( Violation::TEXT_TOO_LONG )->isBlocking() )->toBeTrue()
		->and( Violation::make( Violation::THREAD_UNSUPPORTED )->isBlocking() )->toBeTrue()
		->and( Violation::make( Violation::LINK_CARD_DROPPED )->isBlocking() )->toBeFalse()
		->and( Violation::make( Violation::ALT_TEXT_MISSING )->isBlocking() )->toBeFalse();
} );

it( 'moves a violation to a segment', function (): void {
	$violation = Violation::make( Violation::TEXT_TOO_LONG, limit: 300, actual: 301 );
	$moved     = $violation->forSegment( 2 );

	expect( $violation->segment )->toBeNull()
		->and( $moved->segment )->toBe( 2 )
		->and( $moved->toArray() )->toBe( [
			'code'    => 'text_too_long',
			'message' => $violation->message,
			'segment' => 2,
			'index'   => null,
			'limit'   => 300,
			'actual'  => 301,
		] )
		->and( json_encode( $moved ) )->toBe( json_encode( $moved->toArray() ) );
} );

it( 'names the post a violation belongs to', function (): void {
	expect( Violation::make( Violation::TEXT_TOO_LONG, segment: 2, limit: 300, actual: 320 )->describe() )
		->toBe( 'Post 3: The text is 320 characters long. The limit is 300.' )
		->and( Violation::make( Violation::TEXT_TOO_LONG, limit: 300, actual: 320 )->describe() )
		->toBe( 'The text is 320 characters long. The limit is 300.' );
} );
