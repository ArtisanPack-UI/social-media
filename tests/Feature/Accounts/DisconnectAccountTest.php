<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;
use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Events\AccountDisconnected;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialAccountMetric;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\SwitchablePublishingGate;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->fake = SocialMedia::fake();
	Event::fake( [ AccountDisconnected::class ] );
} );

it( 'revokes access, clears the credentials and marks the account disconnected', function (): void {
	$account = SocialAccount::factory()->reconnectRequired()->create();
	$key     = $account->credential_key;

	$report = $account->disconnect();

	expect( $report->revoked )->toBe( [ $account->getKey() ] )
		->and( $account->fresh() )
		->status->toBe( AccountStatus::Disconnected )
		->status_message->toBeNull()
		->auth->toBeNull()
		->credential_key->toBe( $key )
		->and( $account->fresh()->hasCredentials() )->toBeFalse();

	$this->fake->assertRevoked( $account, 1 );

	Event::assertDispatched( AccountDisconnected::class, fn ( AccountDisconnected $event ): bool => $event->account->is( $account ) && $event->revocation === $report );
} );

it( 'disconnects without revoking when asked', function (): void {
	$account = SocialAccount::factory()->create();

	expect( $account->disconnect( revoke: false ) )->toBeNull()
		->and( $account->fresh()->status )->toBe( AccountStatus::Disconnected );

	$this->fake->assertNothingRevoked();

	Event::assertDispatched( AccountDisconnected::class, fn ( AccountDisconnected $event ): bool => null === $event->revocation );
} );

it( 'still disconnects when the network refuses the revoke', function (): void {
	$account = SocialAccount::factory()->create();
	$this->fake->failOn( FakeSocialNetwork::REVOKE_AUTH, FakeFailure::rejected( 'Refused.' ) );

	$report = $account->disconnect();

	expect( $report->failed )->toBe( [ $account->getKey() => 'Refused.' ] )
		->and( $account->fresh()->status )->toBe( AccountStatus::Disconnected );
} );

it( 'revokes nothing while the publishing gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );
	$account = SocialAccount::factory()->create();

	$report = $account->disconnect();

	expect( $report->gateClosed() )->toBeTrue()
		->and( $report->gateClosedReason )->toBe( 'This is a staging copy.' )
		->and( $account->fresh()->status )->toBe( AccountStatus::Disconnected );

	$this->fake->assertNothingRevoked();
} );

it( 'skips the revoke while another connected account shares the credentials', function (): void {
	$first  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-1', 'refresh', 'shared-grant' ) ] );
	$second = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-2', 'refresh', 'shared-grant' ) ] );

	$report = $first->disconnect();

	expect( $report->skipped )->toBe( [ $first->getKey() => RevocationReport::SKIPPED_SHARED_CREDENTIALS ] );

	$this->fake->assertNothingRevoked();

	$report = $second->disconnect();

	expect( $report->revoked )->toBe( [ $second->getKey() ] );

	$this->fake->assertRevoked( $second, 1 );
} );

it( 'reports nothing to revoke when the credentials are already gone', function (): void {
	$account = SocialAccount::factory()->create();
	$account->disconnect( revoke: false );

	$report = $account->fresh()->disconnect();

	expect( $report->skipped )->toBe( [ $account->getKey() => RevocationReport::SKIPPED_NOTHING_TO_REVOKE ] );
} );

it( 'still revokes a shared grant at teardown when a disconnected sibling comes first', function (): void {
	$first  = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-1', 'refresh', 'shared-grant' ) ] );
	$second = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( 'access-2', 'refresh', 'shared-grant' ) ] );
	$first->disconnect();

	$report = app( AccountRevoker::class )->revokeAll();

	expect( $report->skipped )->toBe( [ $first->getKey() => RevocationReport::SKIPPED_NOTHING_TO_REVOKE ] )
		->and( $report->revoked )->toBe( [ $second->getKey() ] );

	$this->fake->assertRevoked( $second, 1 );
} );

it( 'tells cleared credentials from unreadable ones at teardown', function (): void {
	$cleared = SocialAccount::factory()->create();
	$cleared->disconnect( revoke: false );
	$broken = SocialAccount::factory()->create();
	DB::table( Tables::ACCOUNTS )->where( 'id', $broken->id )->update( [ 'auth' => 'not-encrypted' ] );

	$report = app( AccountRevoker::class )->revokeAll();

	expect( $report->skipped )->toBe( [
		$cleared->getKey() => RevocationReport::SKIPPED_NOTHING_TO_REVOKE,
		$broken->getKey()  => RevocationReport::SKIPPED_UNREADABLE,
	] );
} );

it( 'keeps post history and lets the account connect again', function (): void {
	$post    = postWithTarget( PostStatus::Published );
	$account = $post->targets()->firstOrFail()->account;

	$account->disconnect();

	expect( $post->targets()->firstOrFail()->social_account_id )->toBe( $account->getKey() );

	$again = SocialAccount::connect( $this->fake->connection( externalId: $account->external_id ) );

	expect( $again->is( $account ) )->toBeTrue()
		->and( $again->status )->toBe( AccountStatus::Connected )
		->and( $again->hasCredentials() )->toBeTrue();
} );

it( 'refuses to delete an account with post history', function (): void {
	$account = postWithTarget( PostStatus::Published )->targets()->firstOrFail()->account;

	expect( fn () => $account->delete() )->toThrow( LogicException::class, 'has post history' )
		->and( $account->fresh() )->not->toBeNull();
} );

it( 'deletes an account without post history, with its metrics', function (): void {
	$account = SocialAccount::factory()->create();
	SocialAccountMetric::factory()->create( [ 'social_account_id' => $account->id ] );

	$account->delete();

	expect( SocialAccount::query()->count() )->toBe( 0 )
		->and( SocialAccountMetric::query()->count() )->toBe( 0 );
} );
