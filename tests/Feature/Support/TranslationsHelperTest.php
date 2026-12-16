<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Support\Translations;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;

uses( RefreshDatabase::class );

/**
 * Switches to Spanish with `$key` overridden by a list, as a broken published catalogue would.
 */
function socialMediaBreakLine( string $key ): void
{
	app()->setLocale( 'es' );
	app( 'translator' )->setLoaded( [ '*' => [ '*' => [ 'es' => [ $key => [ 'not', 'a', 'string' ] ] ] ] ] );
}

it( 'translates a line with its placeholders', function (): void {
	app()->setLocale( 'es' );

	expect( Translations::line( 'No social network driver is registered for [:network].', [ 'network' => 'myspace' ] ) )
		->toContain( '[myspace]' )
		->not->toBe( 'No social network driver is registered for [myspace].' );
} );

it( 'falls back to the English line when the override is not a string', function (): void {
	socialMediaBreakLine( 'Unexpected :exception; see the application log.' );

	expect( Translations::line( 'Unexpected :exception; see the application log.', [ 'exception' => 'RuntimeException' ] ) )
		->toBe( 'Unexpected RuntimeException; see the application log.' );
} );

it( 'replaces longer placeholders before shorter ones in the fallback', function (): void {
	socialMediaBreakLine( ':count of :c' );

	expect( Translations::line( ':count of :c', [ 'c' => 'x', 'count' => 3 ] ) )->toBe( '3 of x' );
} );

it( 'picks the English plural form when the override is not a string', function (): void {
	socialMediaBreakLine( 'Dropped :count table.|Dropped :count tables.' );

	expect( Translations::choice( 'Dropped :count table.|Dropped :count tables.', 1 ) )->toBe( 'Dropped 1 table.' )
		->and( Translations::choice( 'Dropped :count table.|Dropped :count tables.', 0 ) )->toBe( 'Dropped 0 tables.' )
		->and( Translations::choice( 'Dropped :count table.|Dropped :count tables.', 6 ) )->toBe( 'Dropped 6 tables.' );
} );

it( 'translates a plural form with its placeholders', function (): void {
	app()->setLocale( 'es' );

	expect( Translations::choice( 'Skipped :count account (:reason).|Skipped :count accounts (:reason).', 3, [ 'reason' => 'x' ] ) )
		->toContain( '3' )
		->toContain( '(x)' )
		->not->toContain( 'Skipped' );
} );

it( 'still raises the missing-driver exception under a broken override', function (): void {
	socialMediaBreakLine( 'No social network driver is registered for [:network].' );

	expect( fn () => app( NetworkRegistry::class )->driver( 'myspace' ) )
		->toThrow( UnknownNetworkException::class, 'No social network driver is registered for [myspace].' );
} );

it( 'keeps revoking past an unexpected exception under a broken override', function (): void {
	SocialMedia::fake();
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

	socialMediaBreakLine( 'Unexpected :exception; see the application log.' );

	$report = app( AccountRevoker::class )->revokeAll();

	expect( $report->failed )->toBe( [ $broken->getKey() => 'Unexpected RuntimeException; see the application log.' ] )
		->and( $report->revoked )->toBe( [ $healthy->getKey() ] );
} );

it( 'still warns and logs about retry_after under a broken override', function (): void {
	config( [
		'social-media.queue.connection' => 'short',
		'queue.connections.short'       => [ 'driver' => 'database', 'table' => 'jobs', 'retry_after' => 90 ],
	] );
	Bus::fake();
	SocialMedia::fake();
	Log::spy();

	socialMediaBreakLine( 'The queue connection\'s retry_after (:current seconds) is shorter than a social media send can take. Set it to at least :minimum seconds in config/queue.php, or a long send is handed to a second worker and wastes an attempt.' );

	$this->artisan( 'social-media:publish-due' )
		->expectsOutputToContain( 'retry_after (90 seconds) is shorter than a social media send can take' )
		->assertSuccessful();

	Log::shouldHaveReceived( 'warning' )->once();
} );
