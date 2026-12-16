<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;
use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->fake    = SocialMedia::fake();
	$this->revoker = fn (): AccountRevoker => app( AccountRevoker::class );
} );

it( 'revokes every account\'s credentials', function (): void {
	$first  = SocialAccount::factory()->create();
	$second = SocialAccount::factory()->disconnected()->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->revoked )->toEqualCanonicalizing( [ $first->getKey(), $second->getKey() ] )
		->and( $report->failed )->toBe( [] )
		->and( $report->skipped )->toBe( [] )
		->and( $report->gateClosed() )->toBeFalse();

	$this->fake->assertRevoked( $first, 1 )->assertRevoked( $second, 1 );
} );

it( 'revokes a credential key shared by several accounts once', function (): void {
	$first  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-1', 'refresh', 'shared-grant' ) ] );
	$second = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-2', 'refresh', 'shared-grant' ) ] );

	expect( $first->credential_key )->toBe( $second->credential_key );

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->revoked )->toEqualCanonicalizing( [ $first->getKey(), $second->getKey() ] );

	$this->fake->assertRevoked( times: 1 );
} );

it( 'reports one failed revoke for every account on its credential key', function (): void {
	$first  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-1', 'refresh', 'shared-grant' ) ] );
	$second = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-2', 'refresh', 'shared-grant' ) ] );

	$this->fake->failOn( FakeSocialNetwork::REVOKE_AUTH, FakeFailure::rejected( 'Refused.' ), times: null );

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->failed )->toBe( [ $first->getKey() => 'Refused.', $second->getKey() => 'Refused.' ] )
		->and( $this->fake->calls( FakeSocialNetwork::REVOKE_AUTH ) )->toHaveCount( 1 );
} );

it( 'still revokes a credential key through a readable sibling of an unreadable account', function (): void {
	$unreadable = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-1', 'refresh', 'shared-grant' ) ] );
	$readable   = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-2', 'refresh', 'shared-grant' ) ] );

	DB::table( Tables::ACCOUNTS )->where( 'id', $unreadable->getKey() )->update( [ 'auth' => 'not-encrypted' ] );

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->skipped )->toBe( [ $unreadable->getKey() => RevocationReport::SKIPPED_UNREADABLE ] )
		->and( $report->revoked )->toBe( [ $readable->getKey() ] );

	$this->fake->assertRevoked( $readable, 1 );
} );

it( 'records each account\'s network', function (): void {
	$account = SocialAccount::factory()->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->networks )->toBe( [ $account->getKey() => 'fake' ] )
		->and( $report->revokedOn( 'fake' ) )->toBe( [ $account->getKey() ] )
		->and( $report->revokedOn( 'bluesky' ) )->toBe( [] );
} );

it( 'skips networks with nothing to revoke', function (): void {
	$this->fake->withRevoke( false );
	$account = SocialAccount::factory()->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->skipped )->toBe( [ $account->getKey() => RevocationReport::SKIPPED_NOTHING_TO_REVOKE ] )
		->and( $report->revoked )->toBe( [] );

	$this->fake->assertNothingRevoked();
} );

it( 'skips a fake standing in for Tumblr, which has no revoke', function (): void {
	$tumblr  = FakeSocialNetwork::swap( 'tumblr' );
	$account = SocialAccount::factory()->create( [
		'network' => 'tumblr',
		'auth'    => new TumblrAuthPayload( 'client', 'secret', 'access', 'refresh', time() + 3600, 'basic write', 'jacob', 'bearer', 'uuid' ),
	] );

	expect( ( $this->revoker )()->revokeAll()->skipped )->toBe( [ $account->getKey() => RevocationReport::SKIPPED_NOTHING_TO_REVOKE ] );

	$tumblr->assertNothingRevoked();
} );

it( 'skips accounts whose network is no longer registered', function (): void {
	$account = SocialAccount::factory()->create();

	DB::table( Tables::ACCOUNTS )->where( 'id', $account->getKey() )->update( [ 'network' => 'retired' ] );

	expect( ( $this->revoker )()->revokeAll()->skipped )->toBe( [ $account->getKey() => RevocationReport::SKIPPED_UNKNOWN_NETWORK ] );
} );

it( 'skips accounts whose credentials can\'t be decrypted', function (): void {
	$account = SocialAccount::factory()->create();

	DB::table( Tables::ACCOUNTS )->where( 'id', $account->getKey() )->update( [ 'auth' => 'not-encrypted' ] );

	expect( ( $this->revoker )()->revokeAll()->skipped )->toBe( [ $account->getKey() => RevocationReport::SKIPPED_UNREADABLE ] );

	$this->fake->assertNothingRevoked();
} );

it( 'records a network failure and goes on to the next account', function (): void {
	$failing = SocialAccount::factory()->create();
	$healthy = SocialAccount::factory()->create();

	$this->fake->failOn( FakeSocialNetwork::REVOKE_AUTH, FakeFailure::rejected( 'The instance is down.', retryable: true, httpStatus: 503 ), account: $failing );

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->failed )->toBe( [ $failing->getKey() => 'The instance is down.' ] )
		->and( $report->revoked )->toBe( [ $healthy->getKey() ] );
} );

it( 'records and reports an unexpected exception, and goes on', function (): void {
	Exceptions::fake();

	app( NetworkRegistry::class )->extend( 'fake', fn (): FakeSocialNetwork => new class extends FakeSocialNetwork {
		public function revokeAuth( SocialAccount $account ): bool
		{
			if ( 'broken' === $account->handle ) {
				throw new RuntimeException( 'Something broke.' );
			}

			return parent::revokeAuth( $account );
		}
	} );

	$broken  = SocialAccount::factory()->create( [ 'handle' => 'broken' ] );
	$healthy = SocialAccount::factory()->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->failed )->toBe( [ $broken->getKey() => 'Unexpected RuntimeException; see the application log.' ] )
		->and( $report->revoked )->toBe( [ $healthy->getKey() ] );

	Exceptions::assertReported( RuntimeException::class );
} );

it( 'revokes nothing while the publishing gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );
	SocialAccount::factory()->count( 2 )->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->gateClosed() )->toBeTrue()
		->and( $report->gateClosedReason )->toBe( 'This is a staging copy.' )
		->and( $report->revoked )->toBe( [] )
		->and( $report->failed )->toBe( [] )
		->and( $report->skipped )->toBe( [] );

	$this->fake->assertNothingRevoked();
} );

it( 'stops when the publishing gate closes part way', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 2 ) );
	$first = SocialAccount::factory()->create();
	SocialAccount::factory()->count( 2 )->create();

	$report = ( $this->revoker )()->revokeAll();

	expect( $report->revoked )->toBe( [ $first->getKey() ] )
		->and( $report->gateClosedReason )->toBe( 'This is a staging copy.' );

	$this->fake->assertRevoked( times: 1 );
} );

it( 'does nothing without accounts', function (): void {
	$report = ( $this->revoker )()->revokeAll();

	expect( $report )->toEqual( new RevocationReport() );
} );
