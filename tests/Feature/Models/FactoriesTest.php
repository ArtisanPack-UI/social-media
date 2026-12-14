<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\SegmentStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetErrorKind;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostSegment;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

it( 'builds accounts in each status with readable credentials', function ( string $state, AccountStatus $status ): void {
	$account = SocialAccount::factory()->{$state}()->create()->fresh();

	expect( $account->status )->toBe( $status )
		->and( $account->auth )->toBeInstanceOf( FakeAuthPayload::class )
		->and( $account->credential_key )->toBe( hash( 'sha256', $account->auth->credentialKey() ) );
} )->with( [
	'connected'          => [ 'connected', AccountStatus::Connected ],
	'reconnect required' => [ 'reconnectRequired', AccountStatus::ReconnectRequired ],
	'disconnected'       => [ 'disconnected', AccountStatus::Disconnected ],
] );

it( 'builds posts in each status', function ( string $state, PostStatus $status, bool $hasSchedule ): void {
	$post = SocialPost::factory()->{$state}()->create()->fresh();

	expect( $post->status )->toBe( $status )
		->and( null !== $post->scheduled_at )->toBe( $hasSchedule );
} )->with( [
	'draft'      => [ 'draft', PostStatus::Draft, false ],
	'scheduled'  => [ 'scheduled', PostStatus::Scheduled, true ],
	'held'       => [ 'held', PostStatus::Held, false ],
	'publishing' => [ 'publishing', PostStatus::Publishing, true ],
	'published'  => [ 'published', PostStatus::Published, true ],
	'partial'    => [ 'partial', PostStatus::Partial, true ],
	'failed'     => [ 'failed', PostStatus::Failed, true ],
	'missed'     => [ 'missed', PostStatus::Missed, true ],
	'canceled'   => [ 'canceled', PostStatus::Canceled, false ],
] );

it( 'schedules posts in the future by default', function (): void {
	expect( SocialPost::factory()->scheduled()->create()->scheduled_at->isFuture() )->toBeTrue();
} );

it( 'builds targets in each status, each with a segment', function ( string $state, TargetStatus $status ): void {
	$target = SocialPostTarget::factory()->{$state}()->create()->fresh();

	expect( $target->status )->toBe( $status )
		->and( $target->segments )->toHaveCount( 1 )
		->and( $target->segments->first()->body )->not->toBe( '' );
} )->with( [
	'pending'    => [ 'pending', TargetStatus::Pending ],
	'publishing' => [ 'publishing', TargetStatus::Publishing ],
	'published'  => [ 'published', TargetStatus::Published ],
	'failed'     => [ 'failed', TargetStatus::Failed ],
	'skipped'    => [ 'skipped', TargetStatus::Skipped ],
] );

it( 'marks every segment of a published thread published', function (): void {
	$target = SocialPostTarget::factory()->thread( 3 )->published()->create();

	expect( $target->segments()->pluck( 'status' )->all() )->toBe( array_fill( 0, 3, SegmentStatus::Published ) )
		->and( $target->segments()->whereNull( 'external_post_id' )->count() )->toBe( 0 );
} );

it( 'records why a target failed', function (): void {
	$target = SocialPostTarget::factory()->failed( TargetErrorKind::Ambiguous, 'This may have posted.' )->create()->fresh();

	expect( $target->error_kind )->toBe( TargetErrorKind::Ambiguous )
		->and( $target->error )->toBe( 'This may have posted.' );
} );

it( 'builds segments in each status', function ( string $state, SegmentStatus $status, bool $attempted ): void {
	$segment = SocialPostSegment::factory()->{$state}()->create()->fresh();

	expect( $segment->status )->toBe( $status )
		->and( null !== $segment->first_attempted_at )->toBe( $attempted );
} )->with( [
	'pending'    => [ 'pending', SegmentStatus::Pending, false ],
	'publishing' => [ 'publishing', SegmentStatus::Publishing, true ],
	'published'  => [ 'published', SegmentStatus::Published, true ],
	'failed'     => [ 'failed', SegmentStatus::Failed, true ],
] );

it( 'appends factory segments after the target\'s last one', function (): void {
	$target = SocialPostTarget::factory()->create();

	SocialPostSegment::factory()->count( 2 )->for( $target, 'target' )->create();

	expect( $target->segments()->pluck( 'position' )->all() )->toBe( [ 0, 1, 2 ] );
} );

it( 'builds a post with targets', function (): void {
	$post = SocialPost::factory()->scheduled()->has( SocialPostTarget::factory()->count( 2 ), 'targets' )->create();

	expect( $post->targets )->toHaveCount( 2 )
		->and( $post->segments()->count() )->toBe( 2 );
} );
