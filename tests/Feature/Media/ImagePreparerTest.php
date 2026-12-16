<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Media\Engines\GdImageEngine;
use ArtisanPackUI\SocialMedia\Media\Engines\ImageEngine;
use ArtisanPackUI\SocialMedia\Media\Engines\ImagickImageEngine;
use ArtisanPackUI\SocialMedia\Media\ImagePreparer;
use ArtisanPackUI\SocialMedia\Media\MediaPreparationException;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;

/**
 * Gets an engine for a test, skipping it when the engine can't handle a type here.
 *
 * @param  string  $name  gd or imagick.
 * @param  string  $mime  The type the test needs.
 *
 * @return ImageEngine The engine.
 */
function engineFor( string $name, string $mime = 'image/png' ): ImageEngine
{
	$engine = 'imagick' === $name ? new ImagickImageEngine() : new GdImageEngine();

	if ( ! $engine->supports( $mime ) ) {
		test()->markTestSkipped( sprintf( '%s can\'t handle %s here.', $name, $mime ) );
	}

	return $engine;
}

/**
 * Builds image limits for a test.
 *
 * @param  int       $maxBytes      The byte ceiling.
 * @param  int|null  $maxPixels     The pixel ceiling.
 * @param  int|null  $maxDimension  The per-side ceiling.
 * @param  int|null  $gifMaxBytes   The GIF byte ceiling.
 * @param  int|null  $gifMaxPixels  The GIF pixel ceiling.
 *
 * @return ImageLimits The limits.
 */
function limits( int $maxBytes = 10_000_000, ?int $maxPixels = null, ?int $maxDimension = null, ?int $gifMaxBytes = null, ?int $gifMaxPixels = null ): ImageLimits
{
	return new ImageLimits( [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ], $maxBytes, $maxPixels, $maxDimension, $gifMaxBytes, $gifMaxPixels );
}

/**
 * Runs the preparer and returns the violation it throws.
 *
 * @param  Closure  $prepare  Calls the preparer.
 *
 * @return Violation The violation.
 */
function preparationViolation( Closure $prepare ): Violation
{
	try {
		$prepare();
	} catch ( MediaPreparationException $exception ) {
		return $exception->violation;
	}

	throw new RuntimeException( 'Expected a MediaPreparationException.' );
}

/**
 * Lists the preparer's temporary files.
 *
 * @return list<string> The paths.
 */
function preparerTemporaryFiles(): array
{
	return glob( sys_get_temp_dir() . '/social-media-*' ) ?: [];
}

/**
 * Adds an EXIF block with an orientation to a JPEG, in place.
 *
 * @param  string  $path         The JPEG.
 * @param  int     $orientation  The EXIF orientation, 1 to 8.
 *
 * @return string The path.
 */
function withExifOrientation( string $path, int $orientation ): string
{
	$tiff = 'MM' . pack( 'n', 42 ) . pack( 'N', 8 )
		. pack( 'n', 1 )
		. pack( 'n', 0x0112 ) . pack( 'n', 3 ) . pack( 'N', 1 ) . pack( 'n', $orientation ) . pack( 'n', 0 )
		. pack( 'N', 0 );
	$app1 = "Exif\0\0" . $tiff;
	$jpeg = (string) file_get_contents( $path );

	file_put_contents( $path, substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 ) );

	return $path;
}

/**
 * Adds an EXIF block with GPS coordinates (and an optional orientation) to a JPEG, in place.
 *
 * @param  string    $path         The JPEG.
 * @param  int|null  $orientation  The EXIF orientation, 1 to 8, or null for none.
 *
 * @return string The path.
 */
function withGpsExif( string $path, ?int $orientation = null ): string
{
	$entries   = null === $orientation ? 1 : 2;
	$gpsOffset = 8 + 2 + 12 * $entries + 4;
	$ifd0      = pack( 'n', $entries )
		. ( null === $orientation ? '' : pack( 'nnNnn', 0x0112, 3, 1, $orientation, 0 ) )
		. pack( 'nnNN', 0x8825, 4, 1, $gpsOffset )
		. pack( 'N', 0 );
	$gps       = pack( 'n', 2 )
		. pack( 'nnN', 0x0001, 2, 2 ) . "N\0\0\0"
		. pack( 'nnNN', 0x0002, 5, 3, $gpsOffset + 2 + 24 + 4 )
		. pack( 'N', 0 )
		. pack( 'NNNNNN', 40, 1, 26, 1, 46, 1 );
	$app1      = "Exif\0\0MM" . pack( 'n', 42 ) . pack( 'N', 8 ) . $ifd0 . $gps;
	$jpeg      = (string) file_get_contents( $path );

	file_put_contents( $path, substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 ) );

	return $path;
}

/**
 * Removes the comment segment GD writes into its JPEGs, in place, so the fixture carries no metadata at all.
 *
 * @param  string  $path  The JPEG.
 *
 * @return string The path.
 */
function withoutJpegComment( string $path ): string
{
	$jpeg   = (string) file_get_contents( $path );
	$offset = strpos( $jpeg, "\xFF\xFE" );

	if ( false !== $offset ) {
		$length = unpack( 'n', $jpeg, $offset + 2 )[1];
		$jpeg   = substr( $jpeg, 0, $offset ) . substr( $jpeg, $offset + 2 + $length );

		file_put_contents( $path, $jpeg );
	}

	return $path;
}

/**
 * Adds a chunk to a PNG, just before its IEND chunk, in place.
 *
 * @param  string  $path  The PNG.
 * @param  string  $type  The chunk type.
 * @param  string  $data  The chunk data.
 *
 * @return string The path.
 */
function withPngChunk( string $path, string $type, string $data ): string
{
	$png = (string) file_get_contents( $path );
	$end = strrpos( $png, 'IEND' ) - 4;

	file_put_contents( $path, substr( $png, 0, $end ) . pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) ) . substr( $png, $end ) );

	return $path;
}

dataset( 'engines', [ 'gd', 'imagick' ] );

it( 'uses an image that already fits as it is', function (): void {
	$path     = imageFixture( 40, 20 );
	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits(), 'A gradient' );

	expect( $prepared )
		->path->toBe( $path )
		->mime->toBe( 'image/png' )
		->altText->toBe( 'A gradient' )
		->width->toBe( 40 )
		->height->toBe( 20 )
		->bytes->toBe( filesize( $path ) );
} );

it( 'downscales an image to the per-side ceiling', function ( string $engine ): void {
	$path     = imageFixture( 400, 100 );
	$prepared = ( new ImagePreparer( [ engineFor( $engine ) ] ) )->prepare( resolvedFixture( $path ), limits( maxDimension: 100 ) );

	expect( $prepared )
		->path->not->toBe( $path )
		->mime->toBe( 'image/png' )
		->width->toBe( 100 )
		->height->toBe( 25 )
		->and( array_slice( getimagesize( $prepared->path ), 0, 2 ) )->toBe( [ 100, 25 ] )
		->and( filesize( $prepared->path ) )->toBe( $prepared->bytes );

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'downscales an image to the pixel ceiling', function ( string $engine ): void {
	$path     = imageFixture( 300, 200 );
	$prepared = ( new ImagePreparer( [ engineFor( $engine ) ] ) )->prepare( resolvedFixture( $path ), limits( maxPixels: 6_000 ) );

	expect( $prepared->width * $prepared->height )->toBeLessThanOrEqual( 6_000 )
		->and( $prepared->width * $prepared->height )->toBeGreaterThan( 5_000 )
		->and( round( $prepared->width / $prepared->height, 1 ) )->toBe( 1.5 );

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'shrinks an image until the file fits the byte ceiling', function ( string $engine ): void {
	$path     = imageFixture( 300, 300, noisy: true );
	$ceiling  = (int) ( filesize( $path ) / 3 );
	$prepared = ( new ImagePreparer( [ engineFor( $engine ) ] ) )->prepare( resolvedFixture( $path ), limits( maxBytes: $ceiling ) );

	expect( $prepared->bytes )->toBeLessThanOrEqual( $ceiling )
		->and( filesize( $prepared->path ) )->toBe( $prepared->bytes )
		->and( $prepared->width )->toBeLessThan( 300 )
		->and( $prepared->mime )->toBe( 'image/png' );

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'applies the GIF ceilings to GIFs only', function ( string $engine ): void {
	$gif = imageFixture( 200, 200, 'image/gif' );
	$png = imageFixture( 200, 200 );

	$preparer = new ImagePreparer( [ engineFor( $engine, 'image/gif' ) ] );
	$limits   = limits( maxPixels: 1_000_000, gifMaxPixels: 10_000 );
	$prepared = $preparer->prepare( resolvedFixture( $gif ), $limits );

	expect( $prepared->mime )->toBe( 'image/gif' )
		->and( $prepared->width * $prepared->height )->toBeLessThanOrEqual( 10_000 )
		->and( $preparer->prepare( resolvedFixture( $png ), $limits )->path )->toBe( $png );

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'holds a GIF to the lower of its byte ceilings', function (): void {
	$gif = imageFixture( 50, 50, 'image/gif' );

	$violation = preparationViolation( fn () => ( new ImagePreparer( [] ) )->prepare( resolvedFixture( $gif ), limits( maxBytes: 10_000_000, gifMaxBytes: 10 ) ) );

	expect( $violation )
		->code->toBe( Violation::MEDIA_TOO_LARGE )
		->limit->toBe( 10 );
} );

it( 'keeps every frame of an animated GIF with Imagick', function (): void {
	engineFor( 'imagick', 'image/gif' );

	$animation = new Imagick();

	foreach ( [ 'red', 'green', 'blue' ] as $color ) {
		$frame = new Imagick();
		$frame->newImage( 200, 200, new ImagickPixel( $color ) );
		$frame->setImageFormat( 'gif' );
		$frame->setImageDelay( 10 );
		$animation->addImage( $frame );
	}

	$path = fixturePath();
	$animation->writeImages( 'gif:' . $path, true );

	$prepared = ( new ImagePreparer( [ new ImagickImageEngine() ] ) )->prepare( resolvedFixture( $path ), limits( gifMaxPixels: 10_000 ) );

	$result = new Imagick( $prepared->path );

	expect( $result->getNumberImages() )->toBe( 3 )
		->and( $prepared->width * $prepared->height )->toBeLessThanOrEqual( 10_000 );

	unlink( $prepared->path );
} );

it( 'refuses to flatten an animated GIF with GD', function (): void {
	engineFor( 'imagick', 'image/gif' );

	$animation = new Imagick();

	foreach ( [ 'red', 'blue' ] as $color ) {
		$frame = new Imagick();
		$frame->newImage( 100, 100, new ImagickPixel( $color ) );
		$frame->setImageFormat( 'gif' );
		$animation->addImage( $frame );
	}

	$path = fixturePath();
	$animation->writeImages( 'gif:' . $path, true );

	$preparer = new ImagePreparer( [ engineFor( 'gd', 'image/gif' ) ] );

	expect( preparationViolation( fn () => $preparer->prepare( resolvedFixture( $path ), limits( gifMaxPixels: 1_000 ) ) )->code )->toBe( Violation::MEDIA_TOO_LARGE )
		->and( $preparer->prepare( resolvedFixture( $path ), limits() )->path )->toBe( $path );
} );

it( 're-encodes a rotated JPEG upright, without its metadata', function ( string $engine ): void {
	engineFor( $engine, 'image/jpeg' );

	if ( ! function_exists( 'exif_read_data' ) ) {
		test()->markTestSkipped( 'The exif extension isn\'t installed.' );
	}

	$path = withExifOrientation( imageFixture( 200, 100, 'image/jpeg' ), 6 );

	expect( exif_read_data( $path )['Orientation'] ?? null )->toBe( 6 );

	$prepared = ( new ImagePreparer( [ engineFor( $engine, 'image/jpeg' ) ] ) )->prepare( resolvedFixture( $path ), limits() );
	$exif     = @exif_read_data( $prepared->path );

	expect( $prepared )
		->path->not->toBe( $path )
		->width->toBe( 100 )
		->height->toBe( 200 )
		->and( array_slice( getimagesize( $prepared->path ), 0, 2 ) )->toBe( [ 100, 200 ] )
		->and( is_array( $exif ) ? ( $exif['Orientation'] ?? null ) : null )->toBeNull();

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'uses an upright JPEG that fits and carries no metadata as it is', function (): void {
	$path = withoutJpegComment( imageFixture( 20, 10, 'image/jpeg' ) );

	expect( ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() )->path )->toBe( $path );
} );

it( 'reports an image it can\'t bring under the limits, and leaves no files behind', function ( string $engine ): void {
	$path   = imageFixture( 100, 100, noisy: true );
	$before = preparerTemporaryFiles();

	$violation = preparationViolation( fn () => ( new ImagePreparer( [ engineFor( $engine ) ] ) )->prepare( resolvedFixture( $path ), limits( maxBytes: 10 ) ) );

	expect( $violation )
		->code->toBe( Violation::MEDIA_TOO_LARGE )
		->limit->toBe( 10 )
		->actual->toBe( filesize( $path ) )
		->message->toContain( 'too large' )
		->and( preparerTemporaryFiles() )->toBe( $before );
} )->with( 'engines' );

it( 'uses a fitting image as it is, and reports one that doesn\'t fit, when no image library can handle it', function (): void {
	$path     = imageFixture( 100, 100 );
	$preparer = new ImagePreparer( [] );

	expect( $preparer->prepare( resolvedFixture( $path ), limits() )->path )->toBe( $path )
		->and( preparationViolation( fn () => $preparer->prepare( resolvedFixture( $path ), limits( maxDimension: 50 ) ) )->code )->toBe( Violation::MEDIA_TOO_LARGE );
} );

it( 'rejects types the network doesn\'t accept, without converting them', function (): void {
	$png      = imageFixture( 10, 10 );
	$preparer = new ImagePreparer();
	$jpegOnly = new ImageLimits( [ 'image/jpeg' ], 10_000_000 );

	expect( preparationViolation( fn () => $preparer->prepare( resolvedFixture( $png ), $jpegOnly ) )->code )->toBe( Violation::MEDIA_TYPE_UNSUPPORTED );
} );

it( 'rejects video and files that aren\'t images', function (): void {
	$preparer = new ImagePreparer();
	$video    = fixturePath( 'not really a video' );
	$text     = fixturePath( 'plain text pretending to be a PNG' );

	expect( preparationViolation( fn () => $preparer->prepare( resolvedFixture( $video, mime: 'video/mp4' ), limits() ) )->code )->toBe( Violation::MEDIA_TYPE_UNSUPPORTED )
		->and( preparationViolation( fn () => $preparer->prepare( resolvedFixture( $text, mime: 'image/png' ), limits() ) )->code )->toBe( Violation::MEDIA_TYPE_UNSUPPORTED );
} );

it( 'checks the file\'s real type, not the type the resolver reports', function (): void {
	$png = imageFixture( 10, 10 );

	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $png, mime: 'image/jpeg' ), limits() );

	expect( $prepared->mime )->toBe( 'image/png' );
} );

it( 'reports a file that doesn\'t exist as not found', function (): void {
	expect( preparationViolation( fn () => ( new ImagePreparer() )->prepare( resolvedFixture( '/no/such/file.png', mime: 'image/png' ), limits() ) )->code )
		->toBe( Violation::MEDIA_NOT_FOUND );
} );

it( 'targets Bluesky\'s ceilings, and a smaller one for link-card thumbnails', function (): void {
	$images    = BlueskyCapabilities::make()->media->images;
	$thumbnail = ImagePreparer::thumbnailLimits( $images );

	expect( $images )
		->maxBytes->toBe( 2_000_000 )
		->maxDimension->toBe( 4000 )
		->and( $thumbnail )
		->maxBytes->toBe( 1_000_000 )
		->gifMaxBytes->toBe( 1_000_000 )
		->maxDimension->toBe( 4000 )
		->mimeTypes->toBe( $images->mimeTypes )
		->and( ImagePreparer::thumbnailLimits( limits( maxBytes: 500 ) )->maxBytes )->toBe( 500 );
} );

it( 'brings a GIF under Mastodon\'s GIF pixel limit', function ( string $engine ): void {
	$path     = imageFixture( 1100, 900, 'image/gif' );
	$prepared = ( new ImagePreparer( [ engineFor( $engine, 'image/gif' ) ] ) )->prepare( resolvedFixture( $path ), MastodonCapabilities::make()->media->images );

	expect( $prepared->mime )->toBe( 'image/gif' )
		->and( $prepared->width * $prepared->height )->toBeLessThanOrEqual( 921_600 )
		->and( $prepared->width * $prepared->height )->toBeGreaterThan( 900_000 );

	unlink( $prepared->path );
} )->with( 'engines' );

it( 'refuses to decode an image with GD that would run PHP out of memory', function (): void {
	engineFor( 'gd' );

	$chunk = static fn ( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	$bomb  = fixturePath( "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', 30_000, 30_000, 8, 2, 0, 0, 0 ) ) . $chunk( 'IDAT', (string) gzcompress( '' ) ) . $chunk( 'IEND', '' ) );
	$limit = ini_get( 'memory_limit' );

	ini_set( 'memory_limit', '512M' );

	try {
		$violation = preparationViolation( fn () => ( new ImagePreparer( [ new GdImageEngine() ] ) )->prepare( resolvedFixture( $bomb ), limits( maxDimension: 4000 ) ) );

		expect( fn () => ( new GdImageEngine() )->open( $bomb, 'image/png' ) )->toThrow( RuntimeException::class, 'needs more memory than PHP has left' );
	} finally {
		ini_set( 'memory_limit', (string) $limit );
	}

	expect( $violation->code )->toBe( Violation::MEDIA_TOO_LARGE );
} );

it( 'reads the type from the file, even when the resolver reports a generic one', function (): void {
	$png = imageFixture( 10, 10 );

	expect( ( new ImagePreparer() )->prepare( resolvedFixture( $png, mime: 'application/octet-stream' ), limits() )->mime )->toBe( 'image/png' );
} );

it( 'strips EXIF GPS data from a fitting JPEG without re-encoding it', function (): void {
	if ( ! function_exists( 'exif_read_data' ) ) {
		test()->markTestSkipped( 'The exif extension isn\'t installed.' );
	}

	$path     = withGpsExif( imageFixture( 64, 48, 'image/jpeg', noisy: true ) );
	$original = (string) file_get_contents( $path );

	expect( exif_read_data( $path ) )->toHaveKey( 'GPSLatitude' );

	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() );
	$stripped = (string) file_get_contents( $prepared->path );
	$exif     = @exif_read_data( $prepared->path );

	expect( $prepared )
		->path->not->toBe( $path )
		->mime->toBe( 'image/jpeg' )
		->width->toBe( 64 )
		->height->toBe( 48 )
		->bytes->toBe( strlen( $stripped ) )
		->and( is_array( $exif ) ? $exif : [] )->not->toHaveKey( 'GPSLatitude' )
		->and( $stripped )->not->toContain( 'Exif' )
		->and( $stripped )->not->toContain( 'CREATOR' )
		->and( array_slice( getimagesize( $prepared->path ), 0, 2 ) )->toBe( [ 64, 48 ] )
		->and( substr( $stripped, (int) strpos( $stripped, "\xFF\xDA" ) ) )->toBe( substr( $original, (int) strpos( $original, "\xFF\xDA" ) ) );

	unlink( $prepared->path );
} );

it( 'keeps only the orientation of a turned JPEG it can\'t re-encode', function (): void {
	if ( ! function_exists( 'exif_read_data' ) ) {
		test()->markTestSkipped( 'The exif extension isn\'t installed.' );
	}

	$path     = withGpsExif( imageFixture( 64, 48, 'image/jpeg' ), orientation: 6 );
	$prepared = ( new ImagePreparer( [] ) )->prepare( resolvedFixture( $path ), limits() );
	$exif     = exif_read_data( $prepared->path );

	expect( $prepared->path )->not->toBe( $path )
		->and( $exif['Orientation'] ?? null )->toBe( 6 )
		->and( $exif )->not->toHaveKey( 'GPSLatitude' );

	unlink( $prepared->path );
} );

it( 'strips text chunks from a fitting PNG without re-encoding it', function (): void {
	$path     = withPngChunk( withPngChunk( imageFixture( 40, 20 ), 'tEXt', "Comment\0Taken at home" ), 'eXIf', 'MM' . pack( 'n', 42 ) . pack( 'N', 8 ) );
	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() );
	$stripped = (string) file_get_contents( $prepared->path );

	expect( $prepared )
		->path->not->toBe( $path )
		->width->toBe( 40 )
		->height->toBe( 20 )
		->and( $stripped )->not->toContain( 'tEXt' )
		->and( $stripped )->not->toContain( 'eXIf' )
		->and( $stripped )->toContain( 'IDAT' )
		->and( array_slice( getimagesize( $prepared->path ), 0, 2 ) )->toBe( [ 40, 20 ] );

	unlink( $prepared->path );
} );

it( 'strips EXIF and XMP chunks from a fitting WebP and clears their flags', function (): void {
	if ( ! function_exists( 'imagewebp' ) ) {
		test()->markTestSkipped( 'GD can\'t write WebP here.' );
	}

	$canvas = imagecreatetruecolor( 30, 20 );

	ob_start();
	imagewebp( $canvas, null, 80 );
	$simple = (string) ob_get_clean();

	$chunk  = static fn ( string $type, string $data ): string => $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
	$size   = substr( pack( 'V', 29 ), 0, 3 ) . substr( pack( 'V', 19 ), 0, 3 );
	$body   = $chunk( 'VP8X', chr( 0x08 | 0x04 ) . "\0\0\0" . $size ) . substr( $simple, 12 ) . $chunk( 'EXIF', 'MM' . pack( 'n', 42 ) . pack( 'N', 8 ) . 'GPS' ) . $chunk( 'XMP ', '<x:xmpmeta/>' );
	$path   = fixturePath( 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body );

	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() );
	$stripped = (string) file_get_contents( $prepared->path );

	expect( $prepared->path )->not->toBe( $path )
		->and( $stripped )->not->toContain( 'EXIF' )
		->and( $stripped )->not->toContain( 'xmpmeta' )
		->and( ord( $stripped[20] ) & ( 0x08 | 0x04 ) )->toBe( 0 )
		->and( unpack( 'V', $stripped, 4 )[1] )->toBe( strlen( $stripped ) - 8 )
		->and( array_slice( getimagesize( $prepared->path ), 0, 2 ) )->toBe( [ 30, 20 ] );

	unlink( $prepared->path );
} );

it( 'leaves a GIF that fits as it is', function (): void {
	$path = imageFixture( 20, 20, 'image/gif' );

	expect( ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() )->path )->toBe( $path );
} );

it( 're-encodes a fitting JPEG whose segments it can\'t read, so its metadata still goes', function (): void {
	if ( ! function_exists( 'exif_read_data' ) ) {
		test()->markTestSkipped( 'The exif extension isn\'t installed.' );
	}

	$path = withGpsExif( imageFixture( 64, 48, 'image/jpeg' ) );
	$jpeg = (string) file_get_contents( $path );

	file_put_contents( $path, substr( $jpeg, 0, -2 ) );

	$prepared = ( new ImagePreparer() )->prepare( resolvedFixture( $path ), limits() );
	$exif     = @exif_read_data( $prepared->path );

	expect( $prepared->path )->not->toBe( $path )
		->and( is_array( $exif ) ? $exif : [] )->not->toHaveKey( 'GPSLatitude' );

	unlink( $prepared->path );
} );

/**
 * Builds an engine that records whether it was asked to open an image, and never decodes anything.
 *
 * @return ImageEngine The engine. Its `$opened` property counts the open() calls.
 */
function recordingEngine(): ImageEngine
{
	return new class () implements ImageEngine {
		public int $opened = 0;

		public function available(): bool
		{
			return true;
		}

		public function supports( string $mime ): bool
		{
			return true;
		}

		public function keepsAnimation(): bool
		{
			return true;
		}

		public function open( string $path, string $mime ): ArtisanPackUI\SocialMedia\Media\Engines\EditableImage
		{
			$this->opened++;

			throw new RuntimeException( 'The test engine never decodes.' );
		}
	};
}

/**
 * Writes a PNG that declares a size but holds almost no data.
 *
 * @param  int  $width   The declared width.
 * @param  int  $height  The declared height.
 *
 * @return string The path.
 */
function pngHeaderFixture( int $width, int $height ): string
{
	$chunk = static fn ( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );

	return fixturePath( "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) ) . $chunk( 'IDAT', (string) gzcompress( '' ) ) . $chunk( 'IEND', '' ) );
}

/**
 * Writes a GIF whose canvas holds many tiny frames, with no graphic control extensions.
 *
 * @param  int  $width   The canvas width.
 * @param  int  $height  The canvas height.
 * @param  int  $frames  How many frames.
 *
 * @return string The path.
 */
function gifFramesFixture( int $width, int $height, int $frames ): string
{
	$frame = "\x2C" . pack( 'vvvv', 0, 0, 1, 1 ) . "\x00" . "\x02\x02\x44\x01\x00";

	return fixturePath( 'GIF89a' . pack( 'vv', $width, $height ) . "\x80\x00\x00" . "\x00\x00\x00\xFF\xFF\xFF" . str_repeat( $frame, $frames ) . "\x3B" );
}

it( 'refuses to decode an image whose header declares more than MAX_DECODE_PIXELS', function (): void {
	$engine = recordingEngine();
	$path   = pngHeaderFixture( 50_000, 50_000 );

	$violation = preparationViolation( fn () => ( new ImagePreparer( [ $engine ] ) )->prepare( resolvedFixture( $path ), limits( maxPixels: 1_000_000 ) ) );

	expect( $violation->code )->toBe( Violation::MEDIA_TOO_LARGE )
		->and( $engine->opened )->toBe( 0 );
} );

it( 'refuses to decode a GIF whose frames add up to more than MAX_DECODE_FRAME_PIXELS', function (): void {
	$engine = recordingEngine();
	$path   = gifFramesFixture( 1000, 1000, 500 );

	expect( getimagesize( $path ) )->not->toBeFalse()
		->and( filesize( $path ) )->toBeLessThan( 10_000 );

	$violation = preparationViolation( fn () => ( new ImagePreparer( [ $engine ] ) )->prepare( resolvedFixture( $path ), limits( maxPixels: 10_000 ) ) );

	expect( $violation->code )->toBe( Violation::MEDIA_TOO_LARGE )
		->and( $engine->opened )->toBe( 0 );
} );

it( 'still decodes a GIF whose frames stay under the ceiling', function (): void {
	$engine = recordingEngine();
	$path   = gifFramesFixture( 1000, 1000, 300 );

	preparationViolation( fn () => ( new ImagePreparer( [ $engine ] ) )->prepare( resolvedFixture( $path ), limits( maxPixels: 10_000 ) ) );

	expect( $engine->opened )->toBe( 1 );
} );

it( 'refuses with GD a decode over the fixed cap when PHP has no memory limit', function (): void {
	engineFor( 'gd' );

	$path  = pngHeaderFixture( 50_000, 50_000 );
	$limit = ini_get( 'memory_limit' );

	ini_set( 'memory_limit', '-1' );

	try {
		expect( fn () => ( new GdImageEngine() )->open( $path, 'image/png' ) )->toThrow( RuntimeException::class, 'needs more memory than PHP has left' );
	} finally {
		ini_set( 'memory_limit', (string) $limit );
	}
} );

it( 'refuses with Imagick an image too large to decode, before decoding it', function (): void {
	engineFor( 'imagick' );

	expect( fn () => ( new ImagickImageEngine() )->open( pngHeaderFixture( 50_000, 50_000 ), 'image/png' ) )->toThrow( RuntimeException::class, 'too large to decode' )
		->and( fn () => ( new ImagickImageEngine() )->open( gifFramesFixture( 1000, 1000, 500 ), 'image/gif' ) )->toThrow( RuntimeException::class, 'too large to decode' );
} );

it( 'decodes with Imagick only the type that was checked', function (): void {
	engineFor( 'imagick', 'image/jpeg' );

	$png  = imageFixture( 20, 20 );
	$jpeg = imageFixture( 20, 20, 'image/jpeg' );

	expect( fn () => ( new ImagickImageEngine() )->open( $png, 'image/jpeg' ) )->toThrow( RuntimeException::class, 'is not a image/jpeg file' );

	$image = ( new ImagickImageEngine() )->open( $jpeg, 'image/jpeg' );

	expect( $image->width() )->toBe( 20 );

	$image->close();
} );
