<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;

it( 'serializes Bluesky in the documented shape', function (): void {
	expect( BlueskyCapabilities::make()->toArray() )->toBe( [
		'v'       => 1,
		'network' => 'bluesky',
		'text'    => [
			'counter'                  => 'bluesky',
			'unit'                     => 'graphemes',
			'max_length'               => 300,
			'max_bytes'                => 3000,
			'max_block_length'         => null,
			'url_length'               => null,
			'empty_allowed_with_media' => true,
		],
		'media' => [
			'max_items' => 4,
			'images'    => [
				'mime_types'     => [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ],
				'max_bytes'      => 2000000,
				'max_pixels'     => null,
				'max_dimension'  => 4000,
				'gif_max_bytes'  => null,
				'gif_max_pixels' => null,
			],
			'alt_text' => [ 'max_length' => 2000, 'unit' => 'utf16' ],
		],
		'link'     => 'card',
		'features' => [ 'threads', 'alt_text', 'empty_text_with_media' ],
	] );
} );

it( 'serializes the same through json_encode', function (): void {
	$capabilities = TumblrCapabilities::make();

	expect( json_decode( json_encode( $capabilities, JSON_THROW_ON_ERROR ), true ) )->toBe( $capabilities->toArray() );
} );

it( 'round-trips through fromArray', function ( NetworkCapabilities $capabilities ): void {
	expect( NetworkCapabilities::fromArray( $capabilities->toArray() ) )->toEqual( $capabilities );
} )->with( [
	'mastodon' => fn (): NetworkCapabilities => MastodonCapabilities::make(),
	'bluesky'  => fn (): NetworkCapabilities => BlueskyCapabilities::make(),
	'tumblr'   => fn (): NetworkCapabilities => TumblrCapabilities::make(),
] );

it( 'ignores unknown keys in fromArray', function (): void {
	$data                            = BlueskyCapabilities::make()->toArray();
	$data['video']                   = [ 'max_seconds' => 180 ];
	$data['text']['max_lines']       = 10;
	$data['media']['video']          = null;
	$data['media']['images']['avif'] = true;

	expect( NetworkCapabilities::fromArray( $data ) )->toEqual( BlueskyCapabilities::make() );
} );

it( 'defaults optional values in fromArray', function (): void {
	$capabilities = NetworkCapabilities::fromArray( [
		'network' => 'example',
		'text'    => [ 'counter' => 'example', 'unit' => 'code_points' ],
		'media'   => [
			'max_items' => 1,
			'images'    => [ 'max_bytes' => 1000 ],
			'alt_text'  => [ 'max_length' => 100, 'unit' => 'code_points' ],
		],
		'link' => 'unfurled',
	] );

	expect( $capabilities->text->maxLength )->toBeNull()
		->and( $capabilities->text->emptyAllowedWithMedia )->toBeTrue()
		->and( $capabilities->media->images->mimeTypes )->toBe( [] )
		->and( $capabilities->features )->toBe( [] );
} );

it( 'rejects invalid data in fromArray', function ( Closure $change, string $message ): void {
	$data = BlueskyCapabilities::make()->toArray();
	$change( $data );

	NetworkCapabilities::fromArray( $data );
} )->with( [
	'missing network'   => [ function ( array &$data ): void { unset( $data['network'] ); }, '[network]' ],
	'unknown link'      => [ function ( array &$data ): void { $data['link'] = 'embed'; }, '[link]' ],
	'missing text'      => [ function ( array &$data ): void { unset( $data['text'] ); }, '[text]' ],
	'unknown unit'      => [ function ( array &$data ): void { $data['text']['unit'] = 'words'; }, '[text.unit]' ],
	'string length'     => [ function ( array &$data ): void { $data['text']['max_length'] = '300'; }, '[text.max_length]' ],
	'negative items'    => [ function ( array &$data ): void { $data['media']['max_items'] = -1; }, '[media.max_items]' ],
	'mime map'          => [ function ( array &$data ): void { $data['media']['images']['mime_types'] = [ 'a' => 'image/png' ]; }, '[media.images.mime_types]' ],
	'alt unit'          => [ function ( array &$data ): void { $data['media']['alt_text']['unit'] = 'x'; }, '[media.alt_text.unit]' ],
	'feature not text'  => [ function ( array &$data ): void { $data['features'] = [ 1 ]; }, '[features]' ],
	'newer version'     => [ function ( array &$data ): void { $data['v'] = 2; }, 'version' ],
	'version not int'   => [ function ( array &$data ): void { $data['v'] = '1'; }, 'version' ],
	'bool not bool'     => [ function ( array &$data ): void { $data['text']['empty_allowed_with_media'] = 1; }, '[text.empty_allowed_with_media]' ],
] )->throws( InvalidArgumentException::class );

it( 'sets the v1.0 values for each network', function (): void {
	$mastodon = MastodonCapabilities::make();
	$bluesky  = BlueskyCapabilities::make();
	$tumblr   = TumblrCapabilities::make();

	expect( $mastodon->text->maxLength )->toBe( 500 )
		->and( $mastodon->text->urlLength )->toBe( 23 )
		->and( $mastodon->text->unit )->toBe( TextUnit::Graphemes )
		->and( $mastodon->media->maxItems )->toBe( 4 )
		->and( $mastodon->media->images->maxBytes )->toBe( 16_777_216 )
		->and( $mastodon->media->images->maxPixels )->toBe( 33_177_600 )
		->and( $mastodon->media->images->gifMaxPixels )->toBe( 921_600 )
		->and( $mastodon->media->images->mimeTypes )->toBe( [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ] )
		->and( $mastodon->media->altText->maxLength )->toBe( 1500 )
		->and( $mastodon->media->altText->unit )->toBe( TextUnit::CodePoints )
		->and( $mastodon->link )->toBe( LinkBehavior::Unfurled )
		->and( $mastodon->supports( Feature::THREADS ) )->toBeTrue()
		->and( $mastodon->supports( Feature::LINK_CARD_WITH_MEDIA ) )->toBeFalse()
		->and( $bluesky->supports( Feature::THREADS ) )->toBeTrue()
		->and( $bluesky->supports( Feature::LINK_CARD_WITH_MEDIA ) )->toBeFalse()
		->and( $bluesky->link )->toBe( LinkBehavior::Card )
		->and( $tumblr->text->maxLength )->toBeNull()
		->and( $tumblr->text->maxBlockLength )->toBe( 4096 )
		->and( $tumblr->text->unit )->toBe( TextUnit::CodePoints )
		->and( $tumblr->media->maxItems )->toBe( 30 )
		->and( $tumblr->media->images->maxBytes )->toBe( 10_000_000 )
		->and( $tumblr->media->images->maxPixels )->toBe( 100_000_000 )
		->and( $tumblr->media->images->maxDimension )->toBe( 10_000 )
		->and( $tumblr->media->images->gifMaxBytes )->toBe( 5_000_000 )
		->and( $tumblr->media->altText->maxLength )->toBe( 4096 )
		->and( $tumblr->link )->toBe( LinkBehavior::Block )
		->and( $tumblr->supports( Feature::THREADS ) )->toBeFalse()
		->and( $tumblr->supports( Feature::LINK_CARD_WITH_MEDIA ) )->toBeTrue();

	foreach ( [ $mastodon, $bluesky, $tumblr ] as $capabilities ) {
		expect( $capabilities->text->emptyAllowedWithMedia )->toBeTrue()
			->and( $capabilities->supports( Feature::EMPTY_TEXT_WITH_MEDIA ) )->toBeTrue()
			->and( $capabilities->supports( Feature::ALT_TEXT ) )->toBeTrue();
	}
} );

it( 'overlays a Mastodon instance\'s cached limits', function (): void {
	$account = ( new SocialAccount() )->forceFill( [
		'network'  => 'mastodon',
		'metadata' => [ 'instance_limits' => [
			'max_characters'              => 5000,
			'characters_reserved_per_url' => 30,
			'max_media_attachments'       => 8,
			'image_size_limit'            => 10_485_760,
			'image_matrix_limit'          => 16_777_216,
			'supported_mime_types'        => [ 'image/jpeg', 'IMAGE/PNG', 'image/avif', 'video/mp4', 'audio/mpeg', 'image/png' ],
			'description_limit'           => 10_000,
		] ],
	] );

	$capabilities = MastodonCapabilities::forAccount( $account );

	expect( $capabilities->text->maxLength )->toBe( 5000 )
		->and( $capabilities->text->urlLength )->toBe( 30 )
		->and( $capabilities->media->maxItems )->toBe( 8 )
		->and( $capabilities->media->images->maxBytes )->toBe( 10_485_760 )
		->and( $capabilities->media->images->maxPixels )->toBe( 16_777_216 )
		->and( $capabilities->media->images->mimeTypes )->toBe( [ 'image/jpeg', 'image/png', 'image/avif' ] )
		->and( $capabilities->media->altText->maxLength )->toBe( 10_000 )
		->and( $capabilities->media->images->gifMaxPixels )->toBe( 921_600 )
		->and( $capabilities->measure( 'https://example.com' ) )->toBe( 30 );
} );

it( 'keeps Mastodon stock values for missing or invalid instance limits', function ( mixed $instanceLimits ): void {
	$account = ( new SocialAccount() )->forceFill( [ 'network' => 'mastodon', 'metadata' => [ 'instance_limits' => $instanceLimits ] ] );

	expect( MastodonCapabilities::forAccount( $account ) )->toEqual( MastodonCapabilities::make() );
} )->with( [
	'none'          => [ null ],
	'not an array'  => [ 'limits' ],
	'empty'         => [ [] ],
	'invalid types' => [ [
		'max_characters'        => '5000',
		'max_media_attachments' => 0,
		'image_size_limit'      => -1,
		'description_limit'     => 1.5,
		'supported_mime_types'  => 'image/png',
	] ],
	'malformed types' => [ [ 'supported_mime_types' => [ 'image/png', 42 ] ] ],
	'types as a map'  => [ [ 'supported_mime_types' => [ 'a' => 'image/png' ] ] ],
] );

it( 'gives Mastodon stock values without an account', function (): void {
	expect( MastodonCapabilities::forAccount() )->toEqual( MastodonCapabilities::make() )
		->and( MastodonCapabilities::forAccount( new SocialAccount() ) )->toEqual( MastodonCapabilities::make() );
} );

it( 'allows empty text only with media, where the network allows it', function (): void {
	$capabilities = BlueskyCapabilities::make();
	$strict       = $capabilities->withText( new ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits(
		counter: 'bluesky',
		unit: TextUnit::Graphemes,
		maxLength: 300,
		emptyAllowedWithMedia: false,
	) );

	expect( $capabilities->validateText( '', true ) )->toBe( [] )
		->and( $capabilities->validateText( " \n", true ) )->toBe( [] )
		->and( $capabilities->validateText( '' )[0]->code )->toBe( Violation::TEXT_EMPTY )
		->and( $strict->validateText( '', true )[0]->code )->toBe( Violation::TEXT_EMPTY );
} );

it( 'reports the limit, the measured value and the line number', function (): void {
	$tooLong = BlueskyCapabilities::make()->validateText( str_repeat( 'a', 301 ) )[0];
	$block   = TumblrCapabilities::make()->validateText( "short\n" . str_repeat( 'a', 4097 ) . "\n" . str_repeat( 'b', 5000 ) );

	expect( $tooLong )->toEqual( new Violation( 'text_too_long', 'The text is 301 characters long. The limit is 300.', null, null, 300, 301 ) )
		->and( $block )->toHaveCount( 2 )
		->and( $block[0]->index )->toBe( 2 )
		->and( $block[0]->actual )->toBe( 4097 )
		->and( $block[1]->index )->toBe( 3 )
		->and( $block[1]->message )->toBe( 'Line 3 is 5000 characters long. The limit for one line is 4096.' );
} );

it( 'checks Bluesky bytes on the shortened text', function (): void {
	$capabilities = BlueskyCapabilities::make();
	$fam          = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}";
	$text         = str_repeat( $fam, 119 ) . ' https://example.com/' . str_repeat( 'x', 100 );
	$violations   = $capabilities->validateText( $text );

	expect( strlen( $text ) )->toBeGreaterThan( 3000 )
		->and( strlen( $capabilities->sentText( $text ) ) )->toBe( 2975 + 1 + 27 )
		->and( $violations )->toHaveCount( 1 )
		->and( $violations[0]->code )->toBe( Violation::TEXT_TOO_MANY_BYTES )
		->and( $violations[0]->actual )->toBe( 3003 );
} );

it( 'checks features by name', function (): void {
	expect( TumblrCapabilities::make()->supports( 'alt_text' ) )->toBeTrue()
		->and( TumblrCapabilities::make()->supports( 'video' ) )->toBeFalse();
} );

it( 'accepts a payload without a version', function (): void {
	$data = BlueskyCapabilities::make()->toArray();
	unset( $data['v'] );

	expect( NetworkCapabilities::fromArray( $data ) )->toEqual( BlueskyCapabilities::make() );
} );

it( 'reports text that is not valid UTF-8 instead of throwing', function ( NetworkCapabilities $capabilities ): void {
	$violations = $capabilities->validateText( "abc\xFF" );

	expect( $violations )->toHaveCount( 1 )
		->and( $violations[0]->code )->toBe( Violation::INVALID_ENCODING )
		->and( $violations[0]->message )->toBe( 'The text contains characters that can\'t be read.' );
} )->with( [
	'mastodon' => fn (): NetworkCapabilities => MastodonCapabilities::make(),
	'bluesky'  => fn (): NetworkCapabilities => BlueskyCapabilities::make(),
	'tumblr'   => fn (): NetworkCapabilities => TumblrCapabilities::make(),
] );

it( 'compares image types without regard to case', function (): void {
	$images = new ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits( [ 'IMAGE/JPEG' ], 1000 );

	expect( $images->accepts( 'image/jpeg' ) )->toBeTrue()
		->and( $images->accepts( 'Image/Jpeg' ) )->toBeTrue()
		->and( $images->accepts( 'image/png' ) )->toBeFalse();
} );

it( 'accepts no images from an instance that lists none', function (): void {
	$capabilities = MastodonCapabilities::make( [ 'supported_mime_types' => [ 'video/mp4', 'audio/mpeg' ] ] );

	expect( $capabilities->media->images->mimeTypes )->toBe( [] )
		->and( $capabilities->media->images->accepts( 'image/jpeg' ) )->toBeFalse();
} );

it( 'reports an absurd Mastodon URL weight as too long rather than failing', function (): void {
	$capabilities = MastodonCapabilities::make( [ 'characters_reserved_per_url' => PHP_INT_MAX ] );
	$violations   = $capabilities->validateText( 'https://a.com https://b.com' );

	expect( $violations )->toHaveCount( 1 )
		->and( $violations[0]->code )->toBe( Violation::TEXT_TOO_LONG )
		->and( $violations[0]->actual )->toBe( PHP_INT_MAX );
} );

it( 'holds whitespace-only text with media to the length limits', function (): void {
	$bluesky = BlueskyCapabilities::make()->validateText( str_repeat( ' ', 3001 ), true );
	$tumblr  = TumblrCapabilities::make()->validateText( str_repeat( ' ', 4097 ), true );

	expect( array_map( fn ( Violation $violation ): string => $violation->code, $bluesky ) )->toBe( [ Violation::TEXT_TOO_LONG, Violation::TEXT_TOO_MANY_BYTES ] )
		->and( array_map( fn ( Violation $violation ): string => $violation->code, $tumblr ) )->toBe( [ Violation::TEXT_BLOCK_TOO_LONG ] )
		->and( BlueskyCapabilities::make()->validateText( '   ', true ) )->toBe( [] );
} );
