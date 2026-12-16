<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Jobs\PublishToTarget;
use ArtisanPackUI\SocialMedia\Media\ImagePreparer;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	Bus::fake();
	config( [ 'queue.default' => 'database' ] );
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	$this->fake     = SocialMedia::fake()->withCapabilities( BlueskyCapabilities::make() );
	$this->resolved = [];
	$this->asked    = [];

	SocialMedia::resolveMediaUsing( function ( string $mediaId ): ?ResolvedMedia {
		$this->asked[] = $mediaId;

		return ( $this->resolved[ $mediaId ] ?? null )?->call( $this );
	} );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

/**
 * Runs PublishToTarget for a target, moving the clock to its retry time first.
 *
 * @param  SocialPostTarget  $target  The target.
 *
 * @return SocialPostTarget The target, re-read.
 */
function runMediaTarget( SocialPostTarget $target ): SocialPostTarget
{
	$retryAt = $target->fresh()?->retry_at;

	if ( null !== $retryAt && $retryAt->greaterThan( CarbonImmutable::now( 'UTC' ) ) ) {
		CarbonImmutable::setTestNow( $retryAt );
	}

	( new PublishToTarget( $target ) )->handle( app( TargetSender::class ) );

	return $target->fresh();
}

/**
 * Builds an image media item.
 *
 * @param  string       $mediaId  The media id.
 * @param  string|null  $altText  The segment's own alt text.
 *
 * @return array{kind: string, media_id: string, alt_text: string|null} The item.
 */
function imageItem( string $mediaId, ?string $altText = null ): array
{
	return [ 'kind' => 'image', 'media_id' => $mediaId, 'alt_text' => $altText ];
}

it( 'sends each segment\'s images, prepared for the network, and deletes the temporary files afterwards', function (): void {
	$wide = imageFixture( 4100, 10 );
	$kept = imageFixture( 30, 20 );

	$this->resolved = [
		'wide' => fn (): ResolvedMedia => resolvedFixture( $wide, 'The library\'s alt text', temporary: true ),
		'kept' => fn (): ResolvedMedia => resolvedFixture( $kept, 'Unused default' ),
	];

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( 'wide' ), imageItem( 'kept', 'My own alt text' ) ] ] ] ) );

	expect( runMediaTarget( $target )->status )->toBe( TargetStatus::Published );

	$media = $this->fake->posts()[0]->request->media;

	expect( $media )->toHaveCount( 2 )
		->and( $media[0] )
		->toBeInstanceOf( PreparedMedia::class )
		->mime->toBe( 'image/png' )
		->altText->toBe( 'The library\'s alt text' )
		->width->toBe( 4000 )
		->and( $media[0]->path )->not->toBe( $wide )
		->and( $media[1] )
		->path->toBe( $kept )
		->altText->toBe( 'My own alt text' )
		->width->toBe( 30 )
		->height->toBe( 20 )
		->and( file_exists( $media[0]->path ) )->toBeFalse()
		->and( file_exists( $wide ) )->toBeFalse()
		->and( file_exists( $kept ) )->toBeTrue();
} );

it( 'publishes an image without alt text, which validation only reports as advice', function (): void {
	$path           = imageFixture( 10, 10 );
	$this->resolved = [ 'bare' => fn (): ResolvedMedia => resolvedFixture( $path ) ];

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( 'bare' ) ] ] ] ) );

	$violations = SocialMedia::validator()->validateMedia( BlueskyCapabilities::make(), [ [ 'body' => 'Look', 'media' => [ imageItem( 'bare' ) ] ] ] );

	expect( array_map( static fn ( Violation $violation ): string => $violation->code, $violations ) )->toBe( [ Violation::ALT_TEXT_MISSING ] )
		->and( runMediaTarget( $target )->status )->toBe( TargetStatus::Published )
		->and( $this->fake->posts()[0]->request->media[0]->altText )->toBeNull();
} );

it( 'skips a target whose image no longer exists', function (): void {
	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ 'First', [ 'body' => 'Look', 'media' => [ imageItem( 'gone' ) ] ] ] ) );

	expect( runMediaTarget( $target ) )
		->status->toBe( TargetStatus::Skipped )
		->error_kind->toBe( TargetErrorKind::Rejected )
		->error->toBe( 'Post 2: Image 1 can\'t be found. It may have been deleted.' );

	$this->fake->assertNothingPosted();
} );

it( 'names each post of a thread in its skip reason, and keeps the same problem in different posts', function (): void {
	$long   = str_repeat( 'a', 320 );
	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ $long, 'Fine', $long ] ) );

	$error = runMediaTarget( $target )->error;

	expect( $target->fresh()->status )->toBe( TargetStatus::Skipped )
		->and( $error )->toBe( 'Post 1: The text is 320 characters long. The limit is 300. Post 3: The text is 320 characters long. The limit is 300.' );

	$this->fake->assertNothingPosted();
} );

it( 'skips a target whose image can\'t be brought under the limits, and deletes the resolver\'s file', function (): void {
	app()->instance( ImagePreparer::class, new ImagePreparer( [] ) );

	$wide           = imageFixture( 4100, 10 );
	$this->resolved = [ 'wide' => fn (): ResolvedMedia => resolvedFixture( $wide, temporary: true ) ];

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( 'wide' ) ] ] ] ) );

	expect( runMediaTarget( $target ) )
		->status->toBe( TargetStatus::Skipped )
		->error->toBe( 'Image 1 is too large for this network, even after resizing.' )
		->and( file_exists( $wide ) )->toBeFalse();

	$this->fake->assertNothingPosted();
} );

it( 'deletes the temporary files when the send fails', function (): void {
	$wide           = imageFixture( 4100, 10 );
	$this->resolved = [ 'wide' => fn (): ResolvedMedia => resolvedFixture( $wide, temporary: true ) ];
	$this->fake->failSegment( 0, FakeFailure::rejected( 'Not allowed.' ) );

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( 'wide' ) ] ] ] ) );

	$before = glob( sys_get_temp_dir() . '/social-media-*' ) ?: [];

	expect( runMediaTarget( $target )->status )->toBe( TargetStatus::Failed )
		->and( file_exists( $wide ) )->toBeFalse()
		->and( glob( sys_get_temp_dir() . '/social-media-*' ) ?: [] )->toBe( $before );
} );

it( 'deletes the files prepared so far when the resolver throws', function (): void {
	$first          = imageFixture( 10, 10 );
	$this->resolved = [
		'1' => fn (): ResolvedMedia => resolvedFixture( $first, temporary: true ),
		'2' => fn (): never => throw new RuntimeException( 'The media disk is down.' ),
	];

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( '1' ), imageItem( '2' ) ] ] ] ) );

	expect( fn () => runMediaTarget( $target ) )->toThrow( RuntimeException::class, 'The media disk is down.' )
		->and( file_exists( $first ) )->toBeFalse()
		->and( $target->fresh()->status )->toBe( TargetStatus::Pending );

	$this->fake->assertNothingPosted();
} );

it( 'resolves only the images of segments still to send when a thread is retried', function (): void {
	$this->resolved = [
		'1' => fn (): ResolvedMedia => resolvedFixture( imageFixture( 10, 10 ) ),
		'2' => fn (): ResolvedMedia => resolvedFixture( imageFixture( 10, 10 ) ),
	];
	$this->fake->failSegment( 1, FakeFailure::rejected( 'Try again.', retryable: true ) );

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->setSegments( [
		[ 'body' => 'One', 'media' => [ imageItem( '1' ) ] ],
		[ 'body' => 'Two', 'media' => [ imageItem( '2' ) ] ],
	] ) );

	$target = runMediaTarget( $target );

	expect( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->segments()->get()->pluck( 'status' )->all() )->toBe( [ SegmentStatus::Published, SegmentStatus::Pending ] );

	expect( runMediaTarget( $target )->status )->toBe( TargetStatus::Published )
		->and( $this->asked )->toBe( [ '1', '2', '2' ] )
		->and( $this->fake->posts()[1]->request->media )->toHaveCount( 1 );
} );

it( 'sends a link-card thumbnail prepared to the thumbnail ceiling', function (): void {
	$large          = imageFixture( 700, 700, noisy: true );
	$this->resolved = [ 'thumb' => fn (): ResolvedMedia => resolvedFixture( $large ) ];

	expect( filesize( $large ) )->toBeGreaterThan( ImagePreparer::THUMBNAIL_MAX_BYTES );

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->forceFill( [ 'link' => 'https://example.com/post', 'link_preview' => [ 'title' => 'A post', 'image_media_id' => 'thumb' ] ] )->save() );

	expect( runMediaTarget( $target )->status )->toBe( TargetStatus::Published );

	$card = $this->fake->posts()[0]->request->link;

	expect( $card )
		->url->toBe( 'https://example.com/post' )
		->title->toBe( 'A post' )
		->and( $card->thumbnail )->not->toBeNull()
		->and( $card->thumbnail->bytes )->toBeLessThanOrEqual( ImagePreparer::THUMBNAIL_MAX_BYTES )
		->and( file_exists( $card->thumbnail->path ) )->toBeFalse()
		->and( file_exists( $large ) )->toBeTrue();
} );

it( 'sends the card without a thumbnail when its image can\'t be used', function (): void {
	$target = publishingTarget();
	whileEditable( $target, fn () => $target->forceFill( [ 'link' => 'https://example.com/post', 'link_preview' => [ 'image_media_id' => 'gone' ] ] )->save() );

	expect( runMediaTarget( $target )->status )->toBe( TargetStatus::Published )
		->and( $this->fake->posts()[0]->request->link )
		->url->toBe( 'https://example.com/post' )
		->thumbnail->toBeNull()
		->and( $this->asked )->toBe( [ 'gone' ] );
} );

it( 'prepares no thumbnail when the card would be dropped for the post\'s images, or the network unfurls links itself', function (): void {
	$this->resolved = [ '1' => fn (): ResolvedMedia => resolvedFixture( imageFixture( 10, 10 ) ) ];

	$target = publishingTarget();
	whileEditable( $target, fn () => $target->forceFill( [ 'link' => 'https://example.com/post', 'link_preview' => [ 'image_media_id' => 'thumb' ] ] )->save() );
	whileEditable( $target, fn () => $target->setSegments( [ [ 'body' => 'Look', 'media' => [ imageItem( '1' ) ] ] ] ) );

	runMediaTarget( $target );

	$this->fake->withCapabilities( null );

	$plain = publishingTarget();
	whileEditable( $plain, fn () => $plain->forceFill( [ 'link' => 'https://example.com/other', 'link_preview' => [ 'image_media_id' => 'thumb' ] ] )->save() );

	runMediaTarget( $plain );

	expect( $this->asked )->toBe( [ '1' ] )
		->and( $this->fake->posts()[0]->request->link?->thumbnail )->toBeNull()
		->and( $this->fake->posts()[1]->request->link?->thumbnail )->toBeNull();
} );
