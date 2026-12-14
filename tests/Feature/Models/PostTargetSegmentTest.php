<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses( RefreshDatabase::class );

it( 'gives a new target an empty segment 0', function (): void {
	$post    = SocialPost::factory()->create();
	$account = SocialAccount::factory()->create();

	$target = $post->targets()->create( [ 'social_account_id' => $account->getKey() ] );

	expect( $target->segments )->toHaveCount( 1 )
		->and( $target->segments->first()->position )->toBe( 0 )
		->and( $target->segments->first()->body )->toBe( '' )
		->and( $target->status )->toBe( TargetStatus::Pending )
		->and( $target->attempts )->toBe( 0 )
		->and( $target->isSinglePost() )->toBeTrue();
} );

it( 'adds a single-post target', function (): void {
	$post    = SocialPost::factory()->create();
	$account = SocialAccount::factory()->create();

	$target = $post->addTarget( $account, 'Hello world', 'https://example.com', [ 'title' => 'Example' ] );

	expect( $target->segments->pluck( 'body' )->all() )->toBe( [ 'Hello world' ] )
		->and( $target->link )->toBe( 'https://example.com' )
		->and( $target->link_preview )->toBe( [ 'title' => 'Example' ] )
		->and( $target->isThread() )->toBeFalse()
		->and( $target->post->is( $post ) )->toBeTrue()
		->and( $target->account->is( $account ) )->toBeTrue();
} );

it( 'adds a thread target with segments in order', function (): void {
	$post    = SocialPost::factory()->create();
	$account = SocialAccount::factory()->create();
	$media   = [ [ 'kind' => 'image', 'media_id' => '42', 'alt_text' => 'A red bicycle' ] ];

	$target = $post->addTarget( $account, [ 'One', [ 'body' => 'Two', 'media' => $media ], 'Three' ] );

	expect( $target->segments->pluck( 'body' )->all() )->toBe( [ 'One', 'Two', 'Three' ] )
		->and( $target->segments->pluck( 'position' )->all() )->toBe( [ 0, 1, 2 ] )
		->and( $target->segments[1]->media )->toEqual( $media )
		->and( $target->isThread() )->toBeTrue()
		->and( $target->isSinglePost() )->toBeFalse()
		->and( $post->segments()->count() )->toBe( 3 );
} );

it( 'keeps idempotency keys when segments are edited, and drops extra ones', function (): void {
	$target = SocialPost::factory()->create()->addTarget( SocialAccount::factory()->create(), [ 'One', 'Two', 'Three' ] );
	$keys   = $target->segments->pluck( 'idempotency_key' )->all();

	$target->setSegments( [ 'Uno', 'Dos' ] );

	expect( $target->segments->pluck( 'body' )->all() )->toBe( [ 'Uno', 'Dos' ] )
		->and( $target->segments->pluck( 'idempotency_key' )->all() )->toBe( array_slice( $keys, 0, 2 ) );

	$target->setSegments( [ 'Only' ] );

	expect( $target->isSinglePost() )->toBeTrue()
		->and( $target->segments->first()->idempotency_key )->toBe( $keys[0] );
} );

it( 'refuses an empty segment list', function (): void {
	SocialPostTarget::factory()->create()->setSegments( [] );
} )->throws( InvalidArgumentException::class, 'at least one segment' );

it( 'refuses a segment without a body', function (): void {
	SocialPostTarget::factory()->create()->setSegments( [ [ 'media' => [] ] ] );
} )->throws( InvalidArgumentException::class );

it( 'rolls back a whole addTarget when a segment is invalid', function (): void {
	$post = SocialPost::factory()->create();

	expect( fn () => $post->addTarget( SocialAccount::factory()->create(), [ 'One', 7 ] ) )
		->toThrow( InvalidArgumentException::class );

	expect( $post->targets()->count() )->toBe( 0 );
} );

it( 'refuses to delete a target\'s last segment', function (): void {
	$target = SocialPostTarget::factory()->create();

	$target->segments->first()->delete();
} )->throws( LogicException::class, 'last segment' );

it( 'deletes a segment that isn\'t the last', function (): void {
	$target = SocialPostTarget::factory()->thread( 2 )->create();

	$target->segments->last()->delete();

	expect( $target->segments()->count() )->toBe( 1 );
} );

it( 'sets a UUIDv7 idempotency key when a segment is created', function (): void {
	$segment = SocialPostSegment::factory()->create();

	expect( Str::isUuid( $segment->idempotency_key ) )->toBeTrue()
		->and( $segment->idempotency_key[14] )->toBe( '7' )
		->and( $segment->status )->toBe( SegmentStatus::Pending );
} );

it( 'ignores an idempotency key passed in on create', function (): void {
	$target  = SocialPostTarget::factory()->create();
	$segment = new SocialPostSegment( [ 'position' => 1, 'body' => 'x' ] );

	$segment->forceFill( [ 'social_post_target_id' => $target->getKey(), 'idempotency_key' => 'chosen' ] )->save();

	expect( $segment->idempotency_key )->not->toBe( 'chosen' )
		->and( Str::isUuid( $segment->idempotency_key ) )->toBeTrue();
} );

it( 'refuses to change an idempotency key', function (): void {
	$segment = SocialPostSegment::factory()->create();

	$segment->forceFill( [ 'idempotency_key' => (string) Str::uuid7() ] )->save();
} )->throws( LogicException::class, 'idempotency key' );

it( 'gives every segment a unique key', function (): void {
	SocialPostTarget::factory()->thread( 5 )->count( 3 )->create();

	expect( DB::table( Tables::POST_SEGMENTS )->distinct()->count( 'idempotency_key' ) )->toBe( 15 );
} );

it( 'casts statuses to enums', function (): void {
	$post = SocialPost::factory()->create();

	DB::table( Tables::POSTS )->where( 'id', $post->getKey() )->update( [ 'status' => 'partial' ] );

	expect( $post->fresh()->status )->toBe( PostStatus::Partial )
		->and( $post->fresh()->getRawOriginal( 'status' ) )->toBe( 'partial' );
} );

it( 'keeps statuses out of mass assignment', function (): void {
	$post = new SocialPost( [ 'status' => 'published', 'source_type' => 'post', 'source_id' => '9' ] );

	expect( $post->status )->toBe( PostStatus::Draft )
		->and( $post->source_id )->toBe( '9' );
} );

it( 'appends a segment created without a position', function (): void {
	$target = SocialPostTarget::factory()->create();

	$segment = $target->segments()->create( [ 'body' => 'Next' ] );

	expect( $segment->position )->toBe( 1 )
		->and( $target->isThread() )->toBeTrue();
} );
