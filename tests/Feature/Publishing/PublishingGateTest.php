<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Support\GateDecision;
use ArtisanPackUI\SocialMedia\Support\OpenPublishingGate;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

it( 'binds an always-open gate by default', function (): void {
	$gate = app( PublishingGate::class );

	expect( $gate )->toBeInstanceOf( OpenPublishingGate::class )
		->and( $gate->check()->isOpen() )->toBeTrue();
} );

it( 'binds the gate class named in the config', function (): void {
	config( [ 'social-media.publishing_gate' => SwitchablePublishingGate::class ] );

	expect( app( PublishingGate::class ) )->toBeInstanceOf( SwitchablePublishingGate::class );
} );

it( 'refuses a configured class that isn\'t a gate', function (): void {
	config( [ 'social-media.publishing_gate' => stdClass::class ] );

	app( PublishingGate::class );
} )->throws( InvalidArgumentException::class, 'social-media.publishing_gate' );

it( 'describes an open and a closed decision', function (): void {
	$open   = GateDecision::open();
	$closed = GateDecision::closed( 'This is a staging copy.', 'staging' );

	expect( $open->isOpen() )->toBeTrue()
		->and( $open->reason() )->toBeNull()
		->and( $open->code() )->toBeNull()
		->and( $closed->isOpen() )->toBeFalse()
		->and( $closed->reason() )->toBe( 'This is a staging copy.' )
		->and( $closed->code() )->toBe( 'staging' );
} );

it( 'lets an open decision through', function (): void {
	GateDecision::open()->ensureOpen();

	expect( true )->toBeTrue();
} );

it( 'throws the reason, ready to display, for a closed decision', function (): void {
	$decision = GateDecision::closed( 'This is a staging copy.', 'staging' );

	try {
		$decision->ensureOpen();
	} catch ( PublishingGateClosedException $exception ) {
		expect( $exception->getMessage() )->toBe( 'Publishing is paused: This is a staging copy.' )
			->and( $exception->decision )->toBe( $decision );

		return;
	}

	$this->fail( 'A closed decision did not throw.' );
} );

it( 'refreshes credentials while the gate is open', function (): void {
	$fake    = SocialMedia::fake();
	$account = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh' ) ] );

	app( AccountCredentials::class )->refresh( $account, $fake->client( $account ) );

	expect( $account->fresh()->auth->accessToken )->not->toBe( 'old-access' )
		->and( $fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 );
} );

it( 'refuses to refresh credentials while the gate is closed, without calling the network', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$fake    = SocialMedia::fake();
	$account = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh' ) ] );

	expect( fn () => app( AccountCredentials::class )->refresh( $account, $fake->client( $account ) ) )
		->toThrow( PublishingGateClosedException::class, 'Publishing is paused: This is a staging copy.' );

	expect( $account->fresh()->auth->accessToken )->toBe( 'old-access' )
		->and( $fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();
} );
