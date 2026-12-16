<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\MediaResolver;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Media\MediaResolvers;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use Tests\Fixtures\ArrayMediaResolver;

beforeEach( function (): void {
	ArrayMediaResolver::$media = [];
	ArrayMediaResolver::$calls = [];
} );

/**
 * Builds one segment with image items.
 *
 * @param  list<array<string, mixed>>  $items  Overrides per item: media_id, alt_text, kind.
 *
 * @return list<array{body: string, media: list<array<string, mixed>>}> The segments.
 */
function imageSegment( array $items ): array
{
	return [ [
		'body'  => 'Look',
		'media' => array_map( static fn ( array $item ): array => $item + [ 'kind' => 'image', 'alt_text' => null ], $items ),
	] ];
}

/**
 * Summarizes violations as [ code, segment, index ].
 *
 * @param  list<Violation>  $violations  The violations.
 *
 * @return list<array{0: string, 1: int|null, 2: int|null}> The summary.
 */
function mediaViolations( array $violations ): array
{
	return array_map( static fn ( Violation $violation ): array => [ $violation->code, $violation->segment, $violation->index ], $violations );
}

it( 'has no resolver until one is configured', function (): void {
	expect( config( 'social-media.media.resolver' ) )->toBeNull()
		->and( app( MediaResolvers::class )->resolver() )->toBeNull();
} );

it( 'fails validation of a target with images when no resolver is configured, naming the config key', function (): void {
	$violations = SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), [
		...imageSegment( [ [ 'media_id' => '1' ] ] ),
		...imageSegment( [ [ 'media_id' => '2' ] ] ),
	] );

	expect( mediaViolations( $violations ) )->toBe( [ [ Violation::MEDIA_RESOLVER_MISSING, 0, null ] ] )
		->and( $violations[0]->message )->toContain( 'social-media.media.resolver' );
} );

it( 'needs no resolver for a target without images', function (): void {
	expect( SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), [ 'Just text', [ 'body' => 'More', 'media' => [] ] ] ) )->toBe( [] );
} );

it( 'makes the resolver from a class string in the config', function (): void {
	config( [ 'social-media.media.resolver' => ArrayMediaResolver::class ] );
	ArrayMediaResolver::$media['42'] = resolvedFixture( imageFixture( 10, 10 ), 'A test image' );

	expect( app( MediaResolvers::class )->resolver() )->toBeInstanceOf( ArrayMediaResolver::class )
		->and( SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), imageSegment( [ [ 'media_id' => '42' ] ] ) ) )->toBe( [] )
		->and( ArrayMediaResolver::$calls )->toBe( [ '42' ] );
} );

it( 'rejects a config value that isn\'t a resolver class', function ( mixed $value ): void {
	config( [ 'social-media.media.resolver' => $value ] );

	$violations = SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), imageSegment( [ [ 'media_id' => '1' ] ] ) );

	expect( mediaViolations( $violations ) )->toBe( [ [ Violation::MEDIA_RESOLVER_MISSING, 0, null ] ] )
		->and( $violations[0]->message )->toContain( 'social-media.media.resolver' )->toContain( MediaResolver::class );
} )->with( [
	'missing class'      => 'App\\Media\\NoSuchResolver',
	'not a resolver'     => stdClass::class,
	'not a class string' => [ [ 'nope' ] ],
] );

it( 'prefers a closure registered at runtime over the config, and can remove it', function (): void {
	config( [ 'social-media.media.resolver' => ArrayMediaResolver::class ] );

	$asked = [];
	$path  = imageFixture( 10, 10 );

	SocialMedia::resolveMediaUsing( function ( int|string $mediaId ) use ( &$asked, $path ): ResolvedMedia {
		$asked[] = $mediaId;

		return resolvedFixture( $path, 'A test image' );
	} );

	expect( SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), imageSegment( [ [ 'media_id' => '7' ], [ 'media_id' => 8 ] ] ) ) )->toBe( [] )
		->and( $asked )->toBe( [ '7', '8' ] )
		->and( ArrayMediaResolver::$calls )->toBe( [] );

	SocialMedia::resolveMediaUsing( null );

	expect( app( MediaResolvers::class )->resolver() )->toBeInstanceOf( ArrayMediaResolver::class );
} );

it( 'rejects a closure that returns something other than ResolvedMedia', function (): void {
	SocialMedia::resolveMediaUsing( fn (): string => '/tmp/image.png' );

	SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), imageSegment( [ [ 'media_id' => '1' ] ] ) );
} )->throws( UnexpectedValueException::class );

it( 'reports media the resolver can\'t find, or items without an id', function (): void {
	$path = imageFixture( 10, 10 );

	SocialMedia::resolveMediaUsing( fn ( string $id ): ?ResolvedMedia => '1' === $id ? resolvedFixture( $path, 'A test image' ) : null );

	$violations = SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), [
		...imageSegment( [ [ 'media_id' => '1' ], [ 'media_id' => 'gone' ] ] ),
		...imageSegment( [ [ 'media_id' => '' ], [] ] ),
	] );

	expect( mediaViolations( $violations ) )->toBe( [
		[ Violation::MEDIA_NOT_FOUND, 0, 1 ],
		[ Violation::MEDIA_NOT_FOUND, 1, 0 ],
		[ Violation::MEDIA_NOT_FOUND, 1, 1 ],
	] )
		->and( $violations[0]->message )->toBe( 'Image 2 can\'t be found. It may have been deleted.' );
} );

it( 'reports images of a type the network doesn\'t accept, and video', function (): void {
	$png   = imageFixture( 10, 10 );
	$video = fixturePath( 'mp4 bytes' );

	SocialMedia::resolveMediaUsing( fn ( string $id ): ResolvedMedia => 'video' === $id ? resolvedFixture( $video, mime: 'video/mp4' ) : resolvedFixture( $png ) );

	$capabilities = MastodonCapabilities::make( [ 'supported_mime_types' => [ 'image/jpeg' ] ] );
	$violations   = SocialMedia::validator()->validateMedia( $capabilities, imageSegment( [ [ 'media_id' => 'png' ], [ 'media_id' => 'video' ] ] ) );

	expect( mediaViolations( $violations ) )->toBe( [
		[ Violation::MEDIA_TYPE_UNSUPPORTED, 0, 0 ],
		[ Violation::MEDIA_TYPE_UNSUPPORTED, 0, 1 ],
	] );
} );

it( 'leaves items of other kinds to validate(), which rejects them', function (): void {
	SocialMedia::resolveMediaUsing( fn (): ?ResolvedMedia => null );

	$segments = imageSegment( [ [ 'media_id' => '1', 'kind' => 'video' ] ] );

	expect( SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), $segments ) )->toBe( [] )
		->and( mediaViolations( SocialMedia::validator()->validate( MastodonCapabilities::make(), $segments ) ) )->toBe( [ [ Violation::MEDIA_TYPE_UNSUPPORTED, 0, 0 ] ] );
} );

it( 'reports an image that can\'t be brought under the limits', function (): void {
	$path = imageFixture( 100, 100, noisy: true );

	SocialMedia::resolveMediaUsing( fn (): ResolvedMedia => resolvedFixture( $path ) );

	$capabilities = MastodonCapabilities::make( [ 'image_size_limit' => 10 ] );
	$violations   = SocialMedia::validator()->validateMedia( $capabilities, imageSegment( [ [ 'media_id' => '1' ] ] ) );

	expect( mediaViolations( $violations ) )->toBe( [ [ Violation::MEDIA_TOO_LARGE, 0, 0 ] ] )
		->and( $violations[0]->message )->toBe( 'Image 1 is too large for this network, even after resizing.' );
} );

it( 'checks the resolver\'s default alt text, unless the segment has its own', function (): void {
	$path = imageFixture( 10, 10 );

	SocialMedia::resolveMediaUsing( fn (): ResolvedMedia => resolvedFixture( $path, str_repeat( 'a', 2001 ) ) );

	$violations = SocialMedia::validator()->validateMedia( BlueskyCapabilities::make(), imageSegment( [
		[ 'media_id' => '1' ],
		[ 'media_id' => '2', 'alt_text' => '   ' ],
		[ 'media_id' => '3', 'alt_text' => 'A short description' ],
	] ) );

	expect( mediaViolations( $violations ) )->toBe( [
		[ Violation::ALT_TEXT_TOO_LONG, 0, 0 ],
		[ Violation::ALT_TEXT_TOO_LONG, 0, 1 ],
	] )
		->and( $violations[0] )->limit->toBe( 2000 )->actual->toBe( 2001 );
} );

it( 'deletes the resolver\'s temporary files after validating, and keeps the others', function (): void {
	$temporary = imageFixture( 400, 100 );
	$kept      = imageFixture( 400, 100 );

	SocialMedia::resolveMediaUsing( fn ( string $id ): ResolvedMedia => resolvedFixture( 'temp' === $id ? $temporary : $kept, 'A test image', temporary: 'temp' === $id ) );

	$before     = glob( sys_get_temp_dir() . '/social-media-*' ) ?: [];
	$violations = SocialMedia::validator()->validateMedia( BlueskyCapabilities::make(), imageSegment( [ [ 'media_id' => 'temp' ], [ 'media_id' => 'kept' ] ] ) );

	expect( $violations )->toBe( [] )
		->and( file_exists( $temporary ) )->toBeFalse()
		->and( file_exists( $kept ) )->toBeTrue()
		->and( glob( sys_get_temp_dir() . '/social-media-*' ) ?: [] )->toBe( $before );
} );

it( 'reports an image without alt text, without blocking the post', function (): void {
	$path = imageFixture( 10, 10 );

	SocialMedia::resolveMediaUsing( fn ( string $id ): ResolvedMedia => resolvedFixture( $path, 'default' === $id ? 'The library\'s alt text' : null ) );

	$violations = SocialMedia::validator()->validateMedia( MastodonCapabilities::make(), imageSegment( [
		[ 'media_id' => 'bare' ],
		[ 'media_id' => 'bare', 'alt_text' => 'My own alt text' ],
		[ 'media_id' => 'default' ],
		[ 'media_id' => 'bare', 'alt_text' => '  ' ],
	] ) );

	expect( mediaViolations( $violations ) )->toBe( [
		[ Violation::ALT_TEXT_MISSING, 0, 0 ],
		[ Violation::ALT_TEXT_MISSING, 0, 3 ],
	] )
		->and( $violations[0]->isBlocking() )->toBeFalse()
		->and( $violations[0]->message )->toBe( 'Image 1 has no alt text, so people using screen readers won\'t know what it shows.' );
} );

it( 'doesn\'t ask for alt text on a network without it', function (): void {
	SocialMedia::resolveMediaUsing( fn (): ResolvedMedia => resolvedFixture( imageFixture( 10, 10 ) ) );

	$capabilities = MastodonCapabilities::make();
	$capabilities = new NetworkCapabilities(
		$capabilities->network,
		$capabilities->text,
		$capabilities->media,
		$capabilities->link,
		array_values( array_filter( $capabilities->features, static fn ( string $feature ): bool => Feature::ALT_TEXT !== $feature ) ),
	);

	expect( SocialMedia::validator()->validateMedia( $capabilities, imageSegment( [ [ 'media_id' => '1' ] ] ) ) )->toBe( [] );
} );
