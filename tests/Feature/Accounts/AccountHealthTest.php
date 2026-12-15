<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Accounts\AccountHealth;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );
	Event::fake( [ AccountReconnectRequired::class ] );

	$this->fake    = SocialMedia::fake();
	$this->account = SocialAccount::factory()->create( [
		'handle'   => '@old',
		'metadata' => [ 'kept' => 'yes', 'limit' => 1 ],
		'auth'     => new FakeAuthPayload( 'access', 'refresh', 'solo', CarbonImmutable::now( 'UTC' )->addHour() ),
	] );
	$this->check = fn ( ?SocialAccount $account = null ): bool => app( AccountHealth::class )->check( $account ?? $this->account );
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

it( 'stamps last_verified_at and stores the profile the network returned', function (): void {
	forceStatus( $this->account, AccountStatus::Connected, [ 'last_verified_at' => null ] );

	$this->fake->withProfile( new AccountProfile(
		externalId: $this->account->external_id,
		handle: '@new',
		displayName: 'New Name',
		metadata: [ 'limit' => 500 ],
	) );

	expect( ( $this->check )() )->toBeTrue();

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::Connected )
		->handle->toBe( '@new' )
		->display_name->toBe( 'New Name' )
		->metadata->toBe( [ 'kept' => 'yes', 'limit' => 500 ] )
		->and( $this->account->fresh()->last_verified_at->equalTo( CarbonImmutable::now( 'UTC' ) ) )->toBeTrue();

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();
} );

it( 'refreshes credentials about to expire before it verifies them', function (): void {
	$this->account->forceFill( [ 'auth' => new FakeAuthPayload( 'access', 'refresh', 'solo', CarbonImmutable::now( 'UTC' )->addMinutes( 2 ) ) ] )->save();

	expect( ( $this->check )() )->toBeTrue();

	expect( array_column( $this->fake->calls(), 'operation' ) )->toBe( [ FakeSocialNetwork::REFRESH_AUTH, FakeSocialNetwork::VERIFY_AUTH ] )
		->and( $this->account->fresh()->auth->refreshToken )->not->toBe( 'refresh' );
} );

it( 'refreshes once and verifies again when the network refuses the credentials', function (): void {
	$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::authentication() );

	expect( ( $this->check )() )->toBeTrue();

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
		->and( $this->fake->calls( FakeSocialNetwork::VERIFY_AUTH ) )->toHaveCount( 2 )
		->and( $this->account->fresh()->status )->toBe( AccountStatus::Connected );

	Event::assertNotDispatched( AccountReconnectRequired::class );
} );

it( 'asks for a reconnect when the credentials are refused again after a refresh', function (): void {
	forceStatus( $this->account, AccountStatus::Connected, [ 'last_verified_at' => null ] );
	$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, FakeFailure::authentication( 'The token was revoked.' ), times: 2 );

	expect( ( $this->check )() )->toBeFalse();

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( 'The token was revoked.' )
		->last_verified_at->toBeNull();

	Event::assertDispatched( AccountReconnectRequired::class, fn ( AccountReconnectRequired $event ): bool => $event->account->is( $this->account ) && 'The token was revoked.' === $event->message );
} );

it( 'asks for a reconnect when the refresh is refused', function (): void {
	$this->account->forceFill( [ 'auth' => new FakeAuthPayload( 'access', 'refresh', 'solo', CarbonImmutable::now( 'UTC' )->subMinute() ) ] )->save();
	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::authentication( 'The grant has expired.' ) );

	expect( ( $this->check )() )->toBeFalse();

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( 'The grant has expired.' );

	expect( $this->fake->calls( FakeSocialNetwork::VERIFY_AUTH ) )->toBeEmpty();
	Event::assertDispatchedTimes( AccountReconnectRequired::class, 1 );
} );

it( 'asks for a reconnect with a message about the key when the credentials can\'t be decrypted', function (): void {
	SocialAccount::query()->whereKey( $this->account->getKey() )->toBase()->update( [ 'auth' => 'not-encrypted' ] );

	expect( ( $this->check )() )->toBeFalse();

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( AccountCredentials::unreadableMessage() );

	expect( $this->fake->calls() )->toBeEmpty();
} );

it( 'asks for a reconnect when the credentials now belong to a different account', function (): void {
	$this->fake->withProfile( new AccountProfile( externalId: 'someone-else' ) );

	expect( ( $this->check )() )->toBeFalse();

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toContain( 'different account' );
} );

it( 'leaves the account as it was when the network can\'t answer', function ( FakeFailure $failure, string $exception ): void {
	forceStatus( $this->account, AccountStatus::Connected, [ 'last_verified_at' => null ] );
	$this->fake->failOn( FakeSocialNetwork::VERIFY_AUTH, $failure );

	expect( fn () => ( $this->check )() )->toThrow( $exception );

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::Connected )
		->last_verified_at->toBeNull();
} )->with( [
	'retryable rejection' => [ FakeFailure::rejected( 'Bad gateway.', retryable: true, httpStatus: 502 ), RejectedException::class ],
	'rate limit'          => [ FakeFailure::rateLimited( retryAfter: 60 ), RateLimitedException::class ],
] );

it( 'does nothing to an account that isn\'t connected', function ( AccountStatus $status ): void {
	forceStatus( $this->account, $status );

	expect( ( $this->check )() )->toBeFalse();
	expect( $this->fake->calls() )->toBeEmpty();
} )->with( [ AccountStatus::ReconnectRequired, AccountStatus::Disconnected ] );

it( 'calls nothing while the publishing gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$this->account->forceFill( [ 'auth' => new FakeAuthPayload( 'access', 'refresh', 'solo', CarbonImmutable::now( 'UTC' )->subMinute() ) ] )->save();

	expect( fn () => ( $this->check )() )->toThrow( PublishingGateClosedException::class );
	expect( $this->fake->calls() )->toBeEmpty();
} );

it( 'recovers a Bluesky account whose refresh JWT has lapsed through the stored app password', function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( Bluesky::HOSTS ) );
	$this->app->instance( TxtResolver::class, new StaticTxtResolver( [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ] ] ) );

	Http::preventStrayRequests();
	Http::fake( [
		'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ),
		'plc.directory/*'                                    => Http::response( Bluesky::didDocument() ),
		'pds.example/xrpc/com.atproto.server.createSession'  => Http::response( Bluesky::session() ),
		'pds.example/xrpc/com.atproto.server.getSession'     => Http::response( [ 'did' => Bluesky::DID, 'handle' => Bluesky::HANDLE ] ),
		'pds.example/xrpc/app.bsky.actor.getProfile*'        => Http::response( [ 'did' => Bluesky::DID, 'displayName' => 'Alice' ] ),
	] );

	$account = SocialAccount::factory()->create( [
		'network'     => Network::BLUESKY,
		'external_id' => Bluesky::DID,
		'auth'        => Bluesky::payload( ttl: 60 ),
	] );

	expect( ( $this->check )( $account ) )->toBeTrue();

	expect( $account->fresh() )
		->status->toBe( AccountStatus::Connected )
		->display_name->toBe( 'Alice' );

	Http::assertSent( fn ( Request $request ): bool => str_contains( $request->url(), 'com.atproto.server.createSession' ) );
	Event::assertNotDispatched( AccountReconnectRequired::class );
} );

it( 'keeps the stored profile URLs when the network reports ones that aren\'t http(s)', function (): void {
	forceStatus( $this->account, AccountStatus::Connected, [ 'avatar_url' => 'https://cdn.example/a.png', 'profile_url' => 'https://social.example/@old' ] );

	$this->fake->withProfile( new AccountProfile(
		externalId: $this->account->external_id,
		avatarUrl: 'javascript:alert(1)',
		profileUrl: '//social.example/@new',
	) );

	expect( ( $this->check )() )->toBeTrue();

	expect( $this->account->fresh() )
		->avatar_url->toBe( 'https://cdn.example/a.png' )
		->profile_url->toBe( 'https://social.example/@old' );
} );
