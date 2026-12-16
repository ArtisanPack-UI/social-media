<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountCredentials;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Events\AccountReconnectRequired;
use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Publishing\PublishingStatus;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->fake      = SocialMedia::fake();
	$this->sibling   = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'shared' ) ] );
	$this->account   = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'old-access', 'old-refresh', 'shared' ) ] );
	$this->rotated   = new FakeAuthPayload( 'new-access', 'new-refresh', 'shared' );
	$this->impatient = new class( app( PublishingGate::class ), app( NetworkRegistry::class ) ) extends AccountCredentials {
		public const LOCK_WAIT_SECONDS = 0;
	};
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

it( 'never puts refreshed credentials back on a disconnected sibling', function (): void {
	$this->sibling->disconnect( revoke: false );

	app( AccountCredentials::class )->refresh( $this->account, $this->fake->client( $this->account ) );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
		->and( $this->account->fresh()->auth->accessToken )->not->toBe( 'old-access' )
		->and( $this->sibling->fresh()->auth )->toBeNull()
		->and( $this->sibling->fresh()->status )->toBe( AccountStatus::Disconnected );
} );

it( 'marks the account and every sibling on the grant for reconnecting when the refresh is refused', function (): void {
	Event::fake( [ AccountReconnectRequired::class ] );

	$this->fake->failOn( FakeSocialNetwork::REFRESH_AUTH, FakeFailure::authentication( 'The grant was revoked.' ) );

	expect( fn () => app( AccountCredentials::class )->refresh( $this->account, $this->fake->client( $this->account ) ) )
		->toThrow( AuthenticationException::class, 'The grant was revoked.' );

	expect( $this->account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( 'The grant was revoked.' );
	expect( $this->sibling->fresh()->status )->toBe( AccountStatus::ReconnectRequired );

	Event::assertDispatchedTimes( AccountReconnectRequired::class, 2 );
	Event::assertDispatched( AccountReconnectRequired::class, fn ( AccountReconnectRequired $event ): bool => $event->account->is( $this->account ) && 'The grant was revoked.' === $event->message );
} );

it( 'fires AccountReconnectRequired only when the account moves', function (): void {
	Event::fake( [ AccountReconnectRequired::class ] );

	$credentials = app( AccountCredentials::class );

	expect( $credentials->markReconnectRequired( $this->account, 'Sign in again.' ) )->toBeTrue()
		->and( $credentials->markReconnectRequired( $this->account, 'Sign in again.' ) )->toBeFalse();

	forceStatus( $this->sibling, AccountStatus::Disconnected );

	expect( $credentials->markReconnectRequired( $this->sibling, 'Sign in again.' ) )->toBeFalse()
		->and( $this->sibling->fresh()->status )->toBe( AccountStatus::Disconnected );

	Event::assertDispatchedTimes( AccountReconnectRequired::class, 1 );
} );

it( 'serializes refreshes on the credential key, so a sibling\'s refresh blocks this one', function (): void {
	$lock = PublishingStatus::cache()->getStore()->lock( 'social-media:refresh:' . $this->sibling->credential_key, 60 );

	expect( $lock->get() )->toBeTrue();

	$exception = null;

	try {
		$this->impatient->refresh( $this->account, $this->fake->client( $this->account ) );
	} catch ( RejectedException $caught ) {
		$exception = $caught;
	}

	expect( $exception )->toBeInstanceOf( RejectedException::class )
		->and( $exception->retryable )->toBeTrue()
		->and( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();

	$lock->release();

	$this->impatient->refresh( $this->account, $this->fake->client( $this->account ) );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 );
} );

it( 'lets the second of two concurrent refreshes take the first one\'s credentials', function (): void {
	$first  = SocialAccount::query()->findOrFail( $this->account->getKey() );
	$second = SocialAccount::query()->findOrFail( $this->account->getKey() );

	app( AccountCredentials::class )->refresh( $first, $this->fake->client( $first ) );
	app( AccountCredentials::class )->refresh( $second, $this->fake->client( $second ) );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( 1 )
		->and( $second->auth->refreshToken )->toBe( $first->auth->refreshToken );
} );

it( 'refreshes before a call only when the access credential expires within five minutes', function ( ?int $minutes, bool $due ): void {
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$expiresAt = null === $minutes ? null : CarbonImmutable::now( 'UTC' )->addMinutes( $minutes );
	$account   = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access', 'refresh', 'solo', $expiresAt ) ] );

	expect( app( AccountCredentials::class )->needsRefresh( $account ) )->toBe( $due );

	app( AccountCredentials::class )->client( $account );

	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toHaveCount( $due ? 1 : 0 )
		->and( 'access' !== $account->fresh()->auth->accessToken )->toBe( $due );

	CarbonImmutable::setTestNow();
} )->with( [
	'no expiry'          => [ null, false ],
	'expired'            => [ -10, true ],
	'in four minutes'    => [ 4, true ],
	'in five minutes'    => [ 5, true ],
	'in ten minutes'     => [ 10, false ],
] );

it( 'does not refresh a due credential while the gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );

	$account = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access', 'refresh', 'solo', CarbonImmutable::now( 'UTC' )->subMinute() ) ] );

	expect( fn () => app( AccountCredentials::class )->client( $account ) )->toThrow( PublishingGateClosedException::class );
	expect( $this->fake->calls( FakeSocialNetwork::REFRESH_AUTH ) )->toBeEmpty();
} );

it( 'asks for a reconnect with a message about the key when the credentials can\'t be decrypted', function (): void {
	Event::fake( [ AccountReconnectRequired::class ] );

	SocialAccount::query()->whereKey( $this->account->getKey() )->toBase()->update( [ 'auth' => 'not-encrypted' ] );
	$account = $this->account->fresh();

	expect( fn () => app( AccountCredentials::class )->client( $account ) )
		->toThrow( AuthenticationException::class, 'app key changed' );

	expect( $account->fresh() )
		->status->toBe( AccountStatus::ReconnectRequired )
		->status_message->toBe( AccountCredentials::unreadableMessage() );

	Event::assertDispatched( AccountReconnectRequired::class );
} );
