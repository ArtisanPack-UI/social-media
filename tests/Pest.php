<?php

pest()->extend( Tests\TestCase::class )->in( 'Feature' );

/**
 * Forces a post, target or segment into a status for a test, bypassing the publisher.
 *
 * @since 1.0.0
 *
 * @param  Illuminate\Database\Eloquent\Model  $model       The model.
 * @param  BackedEnum                          $status      The status.
 * @param  array<string, mixed>                $attributes  Other attributes to set.
 *
 * @return Illuminate\Database\Eloquent\Model The model, saved.
 */
function forceStatus( Illuminate\Database\Eloquent\Model $model, BackedEnum $status, array $attributes = [] ): Illuminate\Database\Eloquent\Model
{
	$model->forceFill( [ 'status' => $status ] + $attributes )->saveQuietly();

	return $model;
}

/**
 * Creates a post in a status, with one target on a new account.
 *
 * @since 1.0.0
 *
 * @param  ArtisanPackUI\SocialMedia\Enums\PostStatus  $status    The post's status.
 * @param  list<string>|string                         $segments  The target's content.
 *
 * @return ArtisanPackUI\SocialMedia\Models\SocialPost The post.
 */
function postWithTarget( ArtisanPackUI\SocialMedia\Enums\PostStatus $status = ArtisanPackUI\SocialMedia\Enums\PostStatus::Draft, array|string $segments = 'Hello world' ): ArtisanPackUI\SocialMedia\Models\SocialPost
{
	$post = ArtisanPackUI\SocialMedia\Models\SocialPost::factory()->create();
	$post->addTarget( ArtisanPackUI\SocialMedia\Models\SocialAccount::factory()->create(), $segments );

	return forceStatus( $post, $status );
}

/**
 * Runs a content change on a post that's past editing, as if it were still a draft.
 *
 * Test setup only: real posts can't change content outside the statuses
 * decision record 0003 allows.
 *
 * @since 1.0.0
 *
 * @param  ArtisanPackUI\SocialMedia\Models\SocialPost|ArtisanPackUI\SocialMedia\Models\SocialPostTarget  $model  The post, or one of its targets.
 * @param  Closure  $edit   The change.
 *
 * @return mixed What the change returns.
 */
function whileEditable( ArtisanPackUI\SocialMedia\Models\SocialPost|ArtisanPackUI\SocialMedia\Models\SocialPostTarget $model, Closure $edit ): mixed
{
	$post   = $model instanceof ArtisanPackUI\SocialMedia\Models\SocialPost ? $model : $model->post()->firstOrFail();
	$status = $post->fresh()->status;

	forceStatus( $post, ArtisanPackUI\SocialMedia\Enums\PostStatus::Draft );

	try {
		return $edit();
	} finally {
		forceStatus( $post, $status );
	}
}

/**
 * Gets the first target of a new `publishing` post.
 *
 * @since 1.0.0
 *
 * @param  list<string>|string  $segments  The target's content.
 *
 * @return ArtisanPackUI\SocialMedia\Models\SocialPostTarget The target, `pending`.
 */
function publishingTarget( array|string $segments = 'Hello world' ): ArtisanPackUI\SocialMedia\Models\SocialPostTarget
{
	return postWithTarget( ArtisanPackUI\SocialMedia\Enums\PostStatus::Publishing, $segments )->targets()->firstOrFail();
}

/**
 * Writes an image fixture to a temporary file with GD, skipping the test when GD can't write the type.
 *
 * Noisy images barely compress, so their files are large for their size.
 *
 * @since 1.0.0
 *
 * @param  int     $width   The width.
 * @param  int     $height  The height.
 * @param  string  $mime    The type: image/png (the default), image/gif or image/jpeg.
 * @param  bool    $noisy   Whether to fill it with random pixels instead of a gradient.
 *
 * @return string The file's path. It's deleted when the test run ends.
 */
function imageFixture( int $width, int $height, string $mime = 'image/png', bool $noisy = false ): string
{
	$engine = new ArtisanPackUI\SocialMedia\Media\Engines\GdImageEngine();

	if ( ! $engine->supports( $mime ) ) {
		test()->markTestSkipped( sprintf( 'GD can\'t write %s here.', $mime ) );
	}

	$image = imagecreatetruecolor( $width, $height );

	for ( $y = 0; $y < $height; $y++ ) {
		for ( $x = 0; $x < $width; $x++ ) {
			$color = $noisy
				? random_int( 0, 0xFFFFFF )
				: ( ( (int) ( 255 * $x / max( 1, $width ) ) ) << 16 ) | ( ( (int) ( 255 * $y / max( 1, $height ) ) ) << 8 ) | 128;

			imagesetpixel( $image, $x, $y, $color );
		}
	}

	$path = fixturePath();

	match ( $mime ) {
		'image/gif'  => imagegif( $image, $path ),
		'image/jpeg' => imagejpeg( $image, $path, 95 ),
		default      => imagepng( $image, $path, 9 ),
	};

	return $path;
}

/**
 * Gets a new temporary path for a fixture, deleted when the test run ends.
 *
 * @since 1.0.0
 *
 * @param  string  $contents  What to write to it.
 *
 * @return string The path.
 */
function fixturePath( string $contents = '' ): string
{
	static $paths = null;

	if ( null === $paths ) {
		$paths = new ArrayObject();

		register_shutdown_function( static function () use ( $paths ): void {
			foreach ( $paths as $path ) {
				if ( is_file( $path ) ) {
					@unlink( $path );
				}
			}
		} );
	}

	$path = (string) tempnam( sys_get_temp_dir(), 'sm-fixture-' );
	file_put_contents( $path, $contents );
	$paths[] = $path;

	return $path;
}

/**
 * Resolves a fixture file as a media resolver would.
 *
 * @since 1.0.0
 *
 * @param  string       $path       The file.
 * @param  string|null  $altText    The default alt text.
 * @param  bool         $temporary  Whether the package should delete it after use.
 * @param  string|null  $mime       The MIME type, read from the file when null.
 *
 * @return ArtisanPackUI\SocialMedia\Support\ResolvedMedia The resolved media.
 */
function resolvedFixture( string $path, ?string $altText = null, bool $temporary = false, ?string $mime = null ): ArtisanPackUI\SocialMedia\Support\ResolvedMedia
{
	$info = @getimagesize( $path );

	return new ArtisanPackUI\SocialMedia\Support\ResolvedMedia(
		path: $path,
		mime: $mime ?? ( false === $info ? 'application/octet-stream' : $info['mime'] ),
		altText: $altText,
		width: false === $info ? 0 : $info[0],
		height: false === $info ? 0 : $info[1],
		temporary: $temporary,
	);
}
