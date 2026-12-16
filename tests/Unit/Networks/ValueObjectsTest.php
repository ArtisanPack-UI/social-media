<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\LinkCard;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;

it( 'declares every value object final and readonly', function ( string $class ): void {
	$reflection = new ReflectionClass( $class );

	expect( $reflection->isFinal() )->toBeTrue()
		->and( $reflection->isReadOnly() )->toBeTrue();
} )->with( [
	PublishRequest::class,
	PreparedMedia::class,
	LinkCard::class,
	PostReference::class,
	ReplyContext::class,
	PublishedPost::class,
	AccountProfile::class,
	AccountMetrics::class,
	PostMetrics::class,
	ConnectedAccount::class,
	IdempotencyGuarantee::class,
] );

it( 'defines the shipped network keys', function (): void {
	expect( Network::MASTODON )->toBe( 'mastodon' )
		->and( Network::BLUESKY )->toBe( 'bluesky' )
		->and( Network::TUMBLR )->toBe( 'tumblr' );
} );

it( 'defaults a publish request to a plain post at position 0', function (): void {
	$request = new PublishRequest( idempotencyKey: '0193c0b4-0000-7000-8000-000000000000', body: 'Hello' );

	expect( $request->media )->toBe( [] )
		->and( $request->link )->toBeNull()
		->and( $request->position )->toBe( 0 );
} );

it( 'reports unknown metrics as null, never 0', function (): void {
	$account = new AccountMetrics();
	$post    = new PostMetrics( notes: 12 );

	expect( [ $account->followers, $account->following, $account->posts ] )->toBe( [ null, null, null ] )
		->and( [ $post->likes, $post->reposts, $post->replies, $post->quotes, $post->notes ] )->toBe( [ null, null, null, null, 12 ] );
} );

it( 'builds a reply context and published post from references', function (): void {
	$root   = new PostReference( 'at://did:plc:abc/app.bsky.feed.post/1', meta: [ 'cid' => 'bafy1' ] );
	$parent = new PostReference( 'at://did:plc:abc/app.bsky.feed.post/2', 'https://bsky.app/profile/abc/post/2', [ 'cid' => 'bafy2' ] );
	$reply  = new ReplyContext( $root, $parent );
	$post   = new PublishedPost( $parent, CarbonImmutable::parse( '2026-12-14 12:00:00', 'UTC' ) );

	expect( $reply->root->meta )->toBe( [ 'cid' => 'bafy1' ] )
		->and( $reply->parent->url )->toBe( 'https://bsky.app/profile/abc/post/2' )
		->and( $post->reference )->toBe( $parent );
} );

it( 'carries the auth payload on a connected account', function (): void {
	$auth = Mockery::mock( AuthPayload::class );

	$account = new ConnectedAccount(
		network: Network::MASTODON,
		externalId: '109@mastodon.social',
		auth: $auth,
		handle: 'jacob',
		instanceUrl: 'https://mastodon.social',
	);

	expect( $account->auth )->toBe( $auth )
		->and( $account->externalId )->toBe( '109@mastodon.social' )
		->and( $account->displayName )->toBeNull()
		->and( $account->metadata )->toBe( [] );
} );

it( 'cannot be modified after construction', function (): void {
	$reference = new PostReference( '1' );

	expect( fn () => $reference->id = '2' )->toThrow( Error::class );
} );
