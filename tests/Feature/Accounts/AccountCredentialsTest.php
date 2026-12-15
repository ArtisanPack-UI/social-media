<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->fake     = SocialMedia::fake();
	$this->sibling  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'shared' ) ] );
	$this->account  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'shared' ) ] );
	$this->rotated  = new FakeAuthPayload( 'new-access', 'new-refresh', 'shared' );
	$this->rotateTo = function ( FakeAuthPayload $payload ): void {
		foreach ( [ $this->sibling, $this->account ] as $account ) {
			SocialAccount::query()->findOrFail( $account->getKey() )->forceFill( [ 'auth' => $payload ] )->save();
		}
	};
} );

it( 'takes the credentials a sibling already refreshed instead of spending a stale refresh token', function (): void {
	( $this->rotateTo )( $this->rotated );

	$account = app( AccountCredentials::class )->refresh( $this->account, $this->fake->client( $this->account ) );

	expect( $account->auth->refreshToken )->toBe( 'new-refresh' )
		->and( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();
} );

it( 'takes the stored credentials when a sibling refreshed while its own refresh was refused', function (): void {
	$client = Mockery::mock( NetworkClient::class );
	$client->shouldReceive( 'refreshAuth' )->once()->andReturnUsing( function (): never {
		( $this->rotateTo )( $this->rotated );

		throw new AuthenticationException( 'invalid_grant', Network::TUMBLR, 'refreshAuth' );
	} );

	$account = app( AccountCredentials::class )->refresh( $this->account, $client );

	expect( $account->auth->accessToken )->toBe( 'new-access' );
} );

it( 'rethrows a refused refresh when the stored credentials are the ones it sent', function (): void {
	$client = Mockery::mock( NetworkClient::class );
	$client->shouldReceive( 'refreshAuth' )->once()->andThrow( new AuthenticationException( 'invalid_grant', Network::TUMBLR, 'refreshAuth' ) );

	expect( fn () => app( AccountCredentials::class )->refresh( $this->account, $client ) )
		->toThrow( AuthenticationException::class, 'invalid_grant' );

	expect( $this->account->fresh()->auth->accessToken )->toBe( 'old-access' );
} );

it( 'refreshes and writes the new payload to every sibling when nothing changed', function (): void {
	app( AccountCredentials::class )->refresh( $this->account, $this->fake->client( $this->account ) );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
		->and( $this->sibling->fresh()->auth->accessToken )->toBe( $this->account->fresh()->auth->accessToken )
		->and( $this->account->fresh()->auth->accessToken )->not->toBe( 'old-access' );
} );
