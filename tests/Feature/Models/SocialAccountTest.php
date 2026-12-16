<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Events\AccountConnected;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeNetworkDriver;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	FakeNetworkDriver::register( app( NetworkRegistry::class ) );
} );

/**
 * Builds a connection result on the fake network.
 *
 * @param  array<string, mixed>  $overrides  Constructor arguments to replace.
 */
function fakeConnection( array $overrides = [] ): ConnectedAccount
{
	return new ConnectedAccount( ...[
		'network'     => FakeNetworkDriver::KEY,
		'externalId'  => '109@social.example',
		'auth'        => new FakeAuthPayload( accessToken: 'access-one', refreshToken: 'refresh-one', grant: 'grant-one' ),
		'handle'      => 'jacob',
		'displayName' => 'Jacob',
		'avatarUrl'   => 'https://social.example/avatar.png',
		'profileUrl'  => 'https://social.example/@jacob',
		'instanceUrl' => 'https://social.example',
		'metadata'    => [ 'max_characters' => 500 ],
		...$overrides,
	] );
}

it( 'creates an account from a connection and fires AccountConnected', function (): void {
	Event::fake( [ AccountConnected::class ] );

	$account = SocialAccount::connect( fakeConnection() );

	expect( $account->exists )->toBeTrue()
		->and( $account->network )->toBe( 'fake' )
		->and( $account->external_id )->toBe( '109@social.example' )
		->and( $account->handle )->toBe( 'jacob' )
		->and( $account->display_name )->toBe( 'Jacob' )
		->and( $account->instance_url )->toBe( 'https://social.example' )
		->and( $account->metadata )->toBe( [ 'max_characters' => 500 ] )
		->and( $account->status )->toBe( AccountStatus::Connected )
		->and( $account->connected_at )->toBeInstanceOf( CarbonImmutable::class )
		->and( $account->credential_key )->toBe( hash( 'sha256', 'fake:grant-one' ) );

	Event::assertDispatched( AccountConnected::class, fn ( AccountConnected $event ): bool => $event->account->is( $account ) && false === $event->reconnected );
} );

it( 'drops avatar and profile URLs that aren\'t http(s)', function ( string $url ): void {
	$account = SocialAccount::connect( fakeConnection( [ 'avatarUrl' => $url, 'profileUrl' => $url ] ) );

	expect( $account->fresh() )
		->avatar_url->toBeNull()
		->profile_url->toBeNull();
} )->with( [ 'javascript:alert(1)', 'data:image/png;base64,AAAA', '//social.example/@jacob', 'social.example/@jacob', 'https://' ] );

it( 'updates the existing account when the same one connects again', function (): void {
	Event::fake( [ AccountConnected::class ] );

	$first = SocialAccount::connect( fakeConnection() );
	$first->forceFill( [ 'status' => AccountStatus::ReconnectRequired, 'status_message' => 'Token revoked.' ] )->save();

	$second = SocialAccount::connect( fakeConnection( [
		'handle' => 'jacob2',
		'auth'   => new FakeAuthPayload( accessToken: 'access-two', grant: 'grant-two' ),
	] ) );

	$fresh = $second->fresh();

	expect( $second->getKey() )->toBe( $first->getKey() )
		->and( SocialAccount::query()->count() )->toBe( 1 )
		->and( $fresh->handle )->toBe( 'jacob2' )
		->and( $fresh->status )->toBe( AccountStatus::Connected )
		->and( $fresh->status_message )->toBeNull()
		->and( $fresh->auth->accessToken )->toBe( 'access-two' )
		->and( $fresh->credential_key )->toBe( hash( 'sha256', 'fake:grant-two' ) );

	Event::assertDispatched( AccountConnected::class, fn ( AccountConnected $event ): bool => $event->reconnected );
} );

it( 'keeps Mastodon accounts with the same id on different instances apart', function (): void {
	SocialAccount::connect( fakeConnection( [ 'externalId' => '109@one.example' ] ) );
	SocialAccount::connect( fakeConnection( [ 'externalId' => '109@two.example' ] ) );

	expect( SocialAccount::query()->count() )->toBe( 2 );
} );

it( 'is unique on network and external id', function (): void {
	$account = SocialAccount::factory()->create();

	expect( fn () => DB::transaction( fn () => SocialAccount::factory()->create( [ 'external_id' => $account->external_id ] ) ) )
		->toThrow( QueryException::class );
} );

it( 'refuses a connection for an unregistered network', function (): void {
	SocialAccount::connect( fakeConnection( [ 'network' => 'myspace' ] ) );
} )->throws( UnknownNetworkException::class );

it( 'refuses a payload that isn\'t the driver\'s payload class', function (): void {
	app( NetworkRegistry::class )->extend( 'other', fn () => new class extends FakeNetworkDriver {
		public function key(): string
		{
			return 'other';
		}

		public function authPayloadClass(): string
		{
			return stdClass::class;
		}
	} );

	SocialAccount::connect( fakeConnection( [ 'network' => 'other' ] ) );
} )->throws( InvalidArgumentException::class, 'The [other] network stores' );

it( 'stores nothing sensitive in plaintext', function (): void {
	$account = SocialAccount::factory()->create( [
		'auth' => new FakeAuthPayload( accessToken: 'secret-access-token-123', refreshToken: 'secret-refresh-token-456', grant: 'grant-xyz' ),
	] );

	$raw = DB::table( Tables::ACCOUNTS )->where( 'id', $account->getKey() )->first();

	expect( $raw->auth )->not->toContain( 'secret-access-token-123' )
		->and( $raw->auth )->not->toContain( 'secret-refresh-token-456' )
		->and( $raw->auth )->not->toContain( 'grant-xyz' )
		->and( $raw->auth )->not->toContain( 'access_token' )
		->and( $raw->credential_key )->toBe( hash( 'sha256', 'fake:grant-xyz' ) );

	foreach ( (array) $raw as $column => $value ) {
		expect( (string) $value )->not->toContain( 'secret-' );
	}

	expect( json_decode( Crypt::decryptString( $raw->auth ), true ) )->toMatchArray( [
		'v'             => 1,
		'access_token'  => 'secret-access-token-123',
		'refresh_token' => 'secret-refresh-token-456',
	] );
} );

it( 'hydrates the driver\'s payload class', function (): void {
	$account = SocialAccount::factory()->create();

	expect( SocialAccount::query()->find( $account->getKey() )->auth )->toBeInstanceOf( FakeAuthPayload::class );
} );

it( 'never serializes the auth payload', function (): void {
	$account = SocialAccount::factory()->create();

	expect( $account->toArray() )->not->toHaveKey( 'auth' )
		->and( $account->toJson() )->not->toContain( $account->auth->accessToken );
} );

it( 'reads a payload it can\'t decrypt as no credentials', function (): void {
	$account = SocialAccount::factory()->create();
	$oldKey  = config( 'app.key' );

	rotateAppKey( 'base64:' . base64_encode( random_bytes( 32 ) ) );

	$reloaded = SocialAccount::query()->find( $account->getKey() );

	expect( $reloaded->auth )->toBeNull()
		->and( $reloaded->hasCredentials() )->toBeFalse();

	config()->set( 'app.previous_keys', [ $oldKey ] );
	rotateAppKey( config( 'app.key' ) );

	expect( SocialAccount::query()->find( $account->getKey() )->hasCredentials() )->toBeTrue();
} );

it( 'reads a payload that isn\'t JSON as no credentials', function (): void {
	$account = SocialAccount::factory()->create();

	DB::table( Tables::ACCOUNTS )->where( 'id', $account->getKey() )->update( [ 'auth' => Crypt::encryptString( 'not json' ) ] );

	expect( $account->fresh()->auth )->toBeNull();
} );

it( 'rejects an auth value that isn\'t a payload', function (): void {
	SocialAccount::factory()->make( [ 'auth' => [ 'access_token' => 'x' ] ] );
} )->throws( InvalidArgumentException::class );

it( 'has many targets', function (): void {
	$target = SocialPostTarget::factory()->create();

	expect( $target->account->targets->pluck( 'id' )->all() )->toBe( [ $target->getKey() ] );
} );

/**
 * Swaps the app key and forgets the encrypter built from the old one.
 */
function rotateAppKey( string $key ): void
{
	config()->set( 'app.key', $key );
	app()->forgetInstance( 'encrypter' );
	Crypt::clearResolvedInstance( 'encrypter' );
}
