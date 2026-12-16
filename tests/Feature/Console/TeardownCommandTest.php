<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Support\GateDecision;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\SwitchablePublishingGate;

uses( DatabaseMigrations::class );

beforeEach( function (): void {
	$this->fake     = SocialMedia::fake();
	$this->question = 'This deletes every social account, post and metric the package stores. Continue?';
	$this->asks     = fn ( int $accounts, string $credentials ): string => sprintf( 'This deletes every social account, post and metric the package stores. It holds %d %s. %s Continue?', $accounts, 1 === $accounts ? 'account' : 'accounts', $credentials );
} );

it( 'revokes credentials and drops the tables with --force', function (): void {
	SocialAccount::factory()->count( 2 )->create();

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'Revoked credentials for 2 accounts.' )
		->expectsOutputToContain( 'Dropped 6 tables. Deleted 6 migration records.' )
		->assertSuccessful();

	$this->fake->assertRevoked( times: 2 );

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeFalse();
} );

it( 'asks before tearing down', function (): void {
	$this->artisan( 'social-media:teardown' )
		->expectsConfirmation( $this->question, 'yes' )
		->expectsOutputToContain( 'Dropped 6 tables' )
		->assertSuccessful();

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeFalse();
} );

it( 'changes nothing when the confirmation is declined', function (): void {
	SocialAccount::factory()->create();

	$this->artisan( 'social-media:teardown' )
		->expectsConfirmation( ( $this->asks )( 1, 'Credentials will be revoked on the networks that allow it, calling them now. Pass --skip-revoke on a copy of a production database.' ), 'no' )
		->expectsOutputToContain( 'Teardown canceled.' )
		->assertFailed();

	$this->fake->assertNothingRevoked();

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeTrue();
} );

it( 'drops the tables without revoking with --skip-revoke', function (): void {
	SocialAccount::factory()->create();

	$this->artisan( 'social-media:teardown', [ '--force' => true, '--skip-revoke' => true ] )
		->doesntExpectOutputToContain( 'Revoked credentials' )
		->expectsOutputToContain( 'Dropped 6 tables' )
		->assertSuccessful();

	$this->fake->assertNothingRevoked();
} );

it( 'reports the skip while the publishing gate is closed', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );
	SocialAccount::factory()->create();

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'Publishing is paused, so no credentials were revoked: This is a staging copy.' )
		->expectsOutputToContain( 'Dropped 6 tables' )
		->assertSuccessful();

	$this->fake->assertNothingRevoked();
} );

it( 'lists failed revokes and still drops the tables', function (): void {
	$account = SocialAccount::factory()->create();
	$this->fake->failOn( FakeSocialNetwork::REVOKE_AUTH, FakeFailure::rejected( 'The instance is down.' ) );

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( sprintf( 'Account %s could not be revoked: The instance is down.', $account->getKey() ) )
		->expectsOutputToContain( 'Dropped 6 tables' )
		->assertSuccessful();

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeFalse();
} );

it( 'cancels without --force when it can\'t ask', function (): void {
	SocialAccount::factory()->create();

	expect( Artisan::call( 'social-media:teardown', [ '--no-interaction' => true ] ) )->toBe( 1 )
		->and( Artisan::output() )->toContain( 'Teardown canceled.' );

	$this->fake->assertNothingRevoked();

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeTrue();
} );

it( 'says before asking that a closed gate means nothing is revoked', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 0 ) );
	SocialAccount::factory()->count( 2 )->create();

	$this->artisan( 'social-media:teardown' )
		->expectsConfirmation( ( $this->asks )( 2, 'Publishing is paused, so credentials will not be revoked: This is a staging copy.' ), 'no' )
		->assertFailed();
} );

it( 'says before asking that --skip-revoke revokes nothing', function (): void {
	SocialAccount::factory()->create();

	$this->artisan( 'social-media:teardown', [ '--skip-revoke' => true ] )
		->expectsConfirmation( ( $this->asks )( 1, 'Credentials will not be revoked (--skip-revoke).' ), 'no' )
		->assertFailed();
} );

it( 'reports a gate that closes part way', function (): void {
	app()->instance( PublishingGate::class, new SwitchablePublishingGate( openChecks: 3 ) );
	SocialAccount::factory()->count( 2 )->create();

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'Publishing is paused, so not all credentials were revoked: This is a staging copy.' )
		->expectsOutputToContain( 'Revoked credentials for 1 account.' )
		->assertSuccessful();
} );

it( 'warns about access it could not revoke', function (): void {
	$this->fake->withRevoke( false );
	SocialAccount::factory()->count( 2 )->create();

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'Skipped 2 accounts with nothing the package could revoke' )
		->expectsOutputToContain( 'Their access may still be live' )
		->assertSuccessful();
} );

it( 'reminds the host that Bluesky app passwords stay valid', function (): void {
	$bluesky = FakeSocialNetwork::swap( 'bluesky' );
	SocialAccount::factory()->create( [ 'network' => 'bluesky', 'auth' => Bluesky::payload() ] );

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'app passwords stay valid until deleted in Bluesky\'s settings' )
		->assertSuccessful();

	$bluesky->assertRevoked( times: 1 );
} );

it( 'tells the host to delete published migrations', function (): void {
	$file = database_path( 'migrations/2027_03_01_120000_create_social_media_posts_table.php' );

	file_put_contents( $file, '<?php' );

	try {
		$this->artisan( 'social-media:teardown', [ '--force' => true ] )
			->expectsOutputToContain( 'Delete these published migrations before removing the package' )
			->expectsOutputToContain( '2027_03_01_120000_create_social_media_posts_table.php' )
			->assertSuccessful();
	} finally {
		unlink( $file );
	}
} );

it( 'keeps revocation off for the run when the gate was closed at the prompt', function (): void {
	app()->instance( PublishingGate::class, new class implements PublishingGate {
		public int $checks = 0;

		public function check(): GateDecision
		{
			return 1 === ++$this->checks ? GateDecision::closed( 'This is a staging copy.' ) : GateDecision::open();
		}
	} );
	SocialAccount::factory()->create();

	$this->artisan( 'social-media:teardown' )
		->expectsConfirmation( ( $this->asks )( 1, 'Publishing is paused, so credentials will not be revoked: This is a staging copy.' ), 'yes' )
		->expectsOutputToContain( 'Publishing is paused, so no credentials were revoked: This is a staging copy.' )
		->doesntExpectOutputToContain( 'Revoked credentials' )
		->assertSuccessful();

	$this->fake->assertNothingRevoked();
} );

it( 'reports the revocation before a drop that fails', function (): void {
	$account = SocialAccount::factory()->create();
	$post    = ArtisanPackUI\SocialMedia\Models\SocialPost::factory()->create();

	Schema::create( 'host_post_links', function ( Blueprint $table ): void {
		$table->id();
		$table->foreignId( 'social_post_id' )->constrained( Tables::POSTS );
	} );
	DB::table( 'host_post_links' )->insert( [ 'social_post_id' => $post->getKey() ] );

	$this->fake->failOn( FakeSocialNetwork::REVOKE_AUTH, FakeFailure::rejected( 'The instance is down.' ) );

	try {
		expect( fn () => Artisan::call( 'social-media:teardown', [ '--force' => true ] ) )->toThrow( Illuminate\Database\QueryException::class )
			->and( Artisan::output() )->toContain( sprintf( 'Account %s could not be revoked: The instance is down.', $account->getKey() ) );
	} finally {
		Schema::dropIfExists( 'host_post_links' );
	}
} );

it( 'finishes revoking and dropping under a broken published override', function (): void {
	SocialAccount::factory()->count( 2 )->create();

	app()->setLocale( 'es' );
	app( 'translator' )->setLoaded( [ '*' => [ '*' => [ 'es' => [
		'Revoked credentials for :count account.|Revoked credentials for :count accounts.' => [ 'not', 'a', 'string' ],
		'Dropped :count table.|Dropped :count tables.'                                     => [ 'not', 'a', 'string' ],
	] ] ] ] );

	$this->artisan( 'social-media:teardown', [ '--force' => true ] )
		->expectsOutputToContain( 'Revoked credentials for 2 accounts.' )
		->expectsOutputToContain( 'Dropped 6 tables.' )
		->assertSuccessful();

	$this->fake->assertRevoked( times: 2 );

	expect( Schema::hasTable( Tables::ACCOUNTS ) )->toBeFalse();
} );
