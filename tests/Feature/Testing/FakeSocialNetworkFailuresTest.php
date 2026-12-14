<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Testing\FakeFailure;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;

uses( RefreshDatabase::class );

/**
 * Builds a publish request with a fixed idempotency key.
 */
function keyedSegment( string $key, int $position = 0, string $body = 'Hello' ): PublishRequest
{
	return new PublishRequest( idempotencyKey: $key, body: $body, position: $position );
}

/**
 * Runs a call and returns the network exception it threw.
 */
function caught( Closure $call ): NetworkException
{
	try {
		$call();
	} catch ( NetworkException $exception ) {
		return $exception;
	}

	throw new LogicException( 'The call did not fail.' );
}

describe( 'scripted failures', function (): void {
	it( 'throws the real exception class for each kind', function ( FakeFailure $failure, string $class, bool $retryable, ?int $status ): void {
		$fake = FakeSocialNetwork::swap()->failSegment( 0, $failure );

		$exception = caught( fn () => $fake->client( SocialAccount::factory()->create() )->publish( keyedSegment( 'k' ) ) );

		expect( $exception )->toBeInstanceOf( $class )
			->and( $exception->network )->toBe( FakeSocialNetwork::DEFAULT_NETWORK )
			->and( $exception->operation )->toBe( FakeSocialNetwork::PUBLISH )
			->and( $exception->httpStatus )->toBe( $status );

		if ( $exception instanceof RejectedException ) {
			expect( $exception->retryable )->toBe( $retryable );
		}

		$fake->assertNothingPosted();
	} )->with( [
		'rejected'           => [ FakeFailure::rejected(), RejectedException::class, false, 422 ],
		'retryable rejected' => [ FakeFailure::rejected( 'Connection refused.', true, null ), RejectedException::class, true, null ],
		'rate limited'       => [ FakeFailure::rateLimited( 30 ), RateLimitedException::class, true, 429 ],
		'authentication'     => [ FakeFailure::authentication(), AuthenticationException::class, false, 401 ],
		'ambiguous'          => [ FakeFailure::ambiguous( httpStatus: 503 ), AmbiguousException::class, false, 503 ],
	] );

	it( 'carries the rate limit wait and reset time', function (): void {
		$this->freezeTime();

		$resetAt = CarbonImmutable::now( 'UTC' )->addHours( 3 );
		$fake    = FakeSocialNetwork::swap()
			->failSegment( 0, FakeFailure::rateLimited( 45 ) )
			->failSegment( 0, FakeFailure::rateLimited( retryAt: $resetAt ) );
		$client = $fake->client( SocialAccount::factory()->create() );

		$first  = caught( fn () => $client->publish( keyedSegment( 'k' ) ) );
		$second = caught( fn () => $client->publish( keyedSegment( 'k' ) ) );

		expect( $first )->toBeInstanceOf( RateLimitedException::class )
			->and( $first->retryAfter )->toBe( 45 )
			->and( $second->retryAfter )->toBe( 3 * 3600 )
			->and( $second->retryAt->equalTo( $resetAt ) )->toBeTrue();
	} );

	it( 'fails only the chosen segment', function (): void {
		$fake   = FakeSocialNetwork::swap()->failSegment( 1, FakeFailure::rejected() );
		$client = $fake->client( SocialAccount::factory()->create() );

		$root = $client->publish( keyedSegment( 'a', 0, 'One' ) )->reference;

		expect( fn () => $client->publishReply( keyedSegment( 'b', 1, 'Two' ), new ReplyContext( $root, $root ) ) )
			->toThrow( RejectedException::class );

		$fake->assertPosted( 'One' )->assertNotPosted( 'Two' );
	} );

	it( 'keeps a landed failure for a reply that can land', function (): void {
		$fake   = FakeSocialNetwork::swap()->failSegment( 1, FakeFailure::ambiguous( landed: true ) );
		$client = $fake->client( SocialAccount::factory()->create() );
		$root   = $client->publish( keyedSegment( 'a', 0, 'One' ) )->reference;
		$ghost  = new PostReference( 'ghost' );

		$missing = caught( fn () => $client->publishReply( keyedSegment( 'b', 1, 'Two' ), new ReplyContext( $ghost, $ghost ) ) );

		expect( $missing )->toBeInstanceOf( RejectedException::class )
			->and( $missing->httpStatus )->toBe( 404 )
			->and( caught( fn () => $client->publishReply( keyedSegment( 'c', 1, 'Two' ), new ReplyContext( $root, $root ) ) ) )
			->toBeInstanceOf( AmbiguousException::class );

		$fake->assertThreadPosted( [ 'One', 'Two' ] );
	} );

	it( 'fails once by default, then answers normally', function (): void {
		$fake   = FakeSocialNetwork::swap()->failSegment( 0, FakeFailure::rejected( retryable: true ) );
		$client = $fake->client( SocialAccount::factory()->create() );

		expect( fn () => $client->publish( keyedSegment( 'k' ) ) )->toThrow( RejectedException::class );

		$client->publish( keyedSegment( 'k' ) );

		$fake->assertPosted( 'Hello', 1 );

		expect( $fake->attempts( 'k' ) )->toBe( 2 );
	} );

	it( 'fails a set number of times, or every time', function (): void {
		$fake   = FakeSocialNetwork::swap()->failSegment( 0, FakeFailure::rejected(), 2 )->failSegment( 1, FakeFailure::rejected(), null );
		$client = $fake->client( SocialAccount::factory()->create() );

		expect( fn () => $client->publish( keyedSegment( 'a' ) ) )->toThrow( RejectedException::class )
			->and( fn () => $client->publish( keyedSegment( 'a' ) ) )->toThrow( RejectedException::class );

		$client->publish( keyedSegment( 'a' ) );

		foreach ( range( 1, 5 ) as $attempt ) {
			expect( fn () => $client->publish( keyedSegment( 'b', 1 ) ) )->toThrow( RejectedException::class );
		}

		expect( $fake->attempts( 'b' ) )->toBe( 5 );
	} );

	it( 'fails only the chosen account', function (): void {
		$failing = SocialAccount::factory()->create();
		$healthy = SocialAccount::factory()->create();
		$fake    = FakeSocialNetwork::swap()->failSegment( 0, FakeFailure::rejected(), null, $failing->getKey() );

		$fake->client( $healthy )->publish( keyedSegment( 'a' ) );

		expect( fn () => $fake->client( SocialAccount::find( $failing->getKey() ) )->publish( keyedSegment( 'b' ) ) )
			->toThrow( RejectedException::class );

		$fake->assertPosted( 'Hello', 1 );
	} );

	it( 'fails other operations', function ( string $operation, Closure $call ): void {
		$fake    = FakeSocialNetwork::swap()->failOn( $operation, FakeFailure::authentication() );
		$account = SocialAccount::factory()->create();

		$exception = caught( fn () => $call( $fake->client( $account ) ) );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->operation )->toBe( $operation );

		$call( $fake->client( $account ) );
	} )->with( [
		'delete'                => [ FakeSocialNetwork::DELETE, fn ( $client ) => $client->delete( new PostReference( 'x' ) ) ],
		'fetchAccountMetrics'   => [ FakeSocialNetwork::FETCH_ACCOUNT_METRICS, fn ( $client ) => $client->fetchAccountMetrics() ],
		'fetchPostMetrics'      => [ FakeSocialNetwork::FETCH_POST_METRICS, fn ( $client ) => $client->fetchPostMetrics( [] ) ],
		'verifyAuth'            => [ FakeSocialNetwork::VERIFY_AUTH, fn ( $client ) => $client->verifyAuth() ],
		'refreshAuth'           => [ FakeSocialNetwork::REFRESH_AUTH, fn ( $client ) => $client->refreshAuth() ],
		'publish, any position' => [ FakeSocialNetwork::PUBLISH, fn ( $client ) => $client->publish( keyedSegment( 'k', 3 ) ) ],
	] );

	it( 'records a failed delete as not deleted', function (): void {
		$fake = FakeSocialNetwork::swap()->failOn( FakeSocialNetwork::DELETE, FakeFailure::rejected() );

		caught( fn () => $fake->client( SocialAccount::factory()->create() )->delete( new PostReference( 'x' ) ) );

		$fake->assertNothingDeleted();
	} );

	it( 'refuses invalid scripts', function ( Closure $script, string $message ): void {
		expect( fn () => $script( FakeSocialNetwork::swap() ) )->toThrow( InvalidArgumentException::class, $message );
	} )->with( [
		'unknown operation'   => [ fn ( FakeSocialNetwork $fake ) => $fake->failOn( 'post', FakeFailure::rejected() ), 'no [post] operation' ],
		'ambiguous delete'    => [ fn ( FakeSocialNetwork $fake ) => $fake->failOn( FakeSocialNetwork::DELETE, FakeFailure::ambiguous() ), 'Only publish' ],
		'zero times'          => [ fn ( FakeSocialNetwork $fake ) => $fake->failSegment( 0, FakeFailure::rejected(), 0 ), 'at least once' ],
		'negative position'   => [ fn ( FakeSocialNetwork $fake ) => $fake->failSegment( -1, FakeFailure::rejected() ), 'cannot be negative' ],
	] );
} );

describe( 'idempotency', function (): void {
	it( 'creates nothing for an ambiguous failure that did not land', function (): void {
		$fake   = FakeSocialNetwork::swap()->failSegment( 0, FakeFailure::ambiguous() );
		$client = $fake->client( SocialAccount::factory()->create() );

		caught( fn () => $client->publish( keyedSegment( 'k' ) ) );

		$fake->assertNothingPosted();

		$client->publish( keyedSegment( 'k' ) );

		$fake->assertPosted( 'Hello', 1 )->assertNotDoublePosted();
	} );

	it( 'returns the original post to a retry the guarantee covers', function ( string $network, int $minutesLater ): void {
		$this->freezeTime();

		$fake   = FakeSocialNetwork::swap( $network )->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
		$client = $fake->client( SocialAccount::factory()->create( [ 'network' => $network ] ) );

		expect( fn () => $client->publish( keyedSegment( 'k' ) ) )->toThrow( AmbiguousException::class );

		$fake->assertPosted( 'Hello', 1 );

		$this->travel( $minutesLater )->minutes();

		$retried = $client->publish( keyedSegment( 'k' ) );

		expect( $retried->reference->id )->toBe( $fake->posts()[0]->id() )
			->and( $fake->attempts( 'k' ) )->toBe( 2 )
			->and( $fake->idempotencyKeys() )->toBe( [ 'k' ] );

		$fake->assertPosted( 'Hello', 1 )->assertNotDoublePosted();
	} )->with( [
		'mastodon within the hour' => [ Network::MASTODON, 59 ],
		'bluesky days later'       => [ Network::BLUESKY, 60 * 24 * 3 ],
	] );

	it( 'double-posts a retry the guarantee does not cover', function ( string $network, int $minutesLater ): void {
		$this->freezeTime();

		$fake   = FakeSocialNetwork::swap( $network )->failSegment( 0, FakeFailure::ambiguous( landed: true ) );
		$client = $fake->client( SocialAccount::factory()->create( [ 'network' => $network ] ) );

		caught( fn () => $client->publish( keyedSegment( 'k' ) ) );

		$this->travel( $minutesLater )->minutes();

		$client->publish( keyedSegment( 'k' ) );

		$fake->assertPosted( 'Hello', 2 );

		expect( fn () => $fake->assertNotDoublePosted() )->toThrow( AssertionFailedError::class, 'k' );
	} )->with( [
		'mastodon after the hour' => [ Network::MASTODON, 60 ],
		'tumblr at once'          => [ Network::TUMBLR, 0 ],
	] );

	it( 'uses a configured guarantee', function (): void {
		$this->freezeTime();

		$fake   = FakeSocialNetwork::swap()->withIdempotency( IdempotencyGuarantee::forSeconds( 10 ) );
		$client = $fake->client( SocialAccount::factory()->create() );

		$client->publish( keyedSegment( 'k' ) );
		$this->travel( 5 )->seconds();
		$client->publish( keyedSegment( 'k' ) );

		$fake->assertNotDoublePosted();

		$this->travel( 10 )->seconds();
		$client->publish( keyedSegment( 'k' ) );

		expect( $client->idempotency()->seconds )->toBe( 10 )
			->and( fn () => $fake->assertNotDoublePosted() )->toThrow( AssertionFailedError::class );
	} );

	it( 'deduplicates against the newest post once an older one expires', function (): void {
		$this->freezeTime();

		$fake   = FakeSocialNetwork::swap( Network::MASTODON );
		$client = $fake->client( SocialAccount::factory()->create( [ 'network' => Network::MASTODON ] ) );

		$client->publish( keyedSegment( 'k' ) );
		$this->travel( 2 )->hours();
		$second = $client->publish( keyedSegment( 'k' ) );
		$this->travel( 10 )->minutes();
		$third = $client->publish( keyedSegment( 'k' ) );

		expect( $third->reference->id )->toBe( $second->reference->id );

		$fake->assertPosted( 'Hello', 2 );
	} );

	it( 'returns a covered reply even after its parent is deleted', function (): void {
		$fake   = FakeSocialNetwork::swap( Network::BLUESKY )->failSegment( 1, FakeFailure::ambiguous( landed: true ) );
		$client = $fake->client( SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] ) );
		$root   = $client->publish( keyedSegment( 'a', 0, 'One' ) )->reference;
		$thread = new ReplyContext( $root, $root );

		caught( fn () => $client->publishReply( keyedSegment( 'b', 1, 'Two' ), $thread ) );
		$client->delete( $root );

		$retried = $client->publishReply( keyedSegment( 'b', 1, 'Two' ), $thread );

		expect( $retried->reference->id )->toBe( $fake->posts()[1]->id() )
			->and( fn () => $client->publishReply( keyedSegment( 'c', 1, 'Three' ), $thread ) )->toThrow( RejectedException::class );
	} );

	it( 'keeps idempotency keys separate per account', function (): void {
		$fake = FakeSocialNetwork::swap( Network::BLUESKY );

		$fake->client( SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] ) )->publish( keyedSegment( 'k' ) );
		$fake->client( SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] ) )->publish( keyedSegment( 'k' ) );

		$fake->assertPosted( 'Hello', 2 )->assertNotDoublePosted();
	} );

	it( 'matches an account across model instances', function (): void {
		$fake    = FakeSocialNetwork::swap( Network::TUMBLR );
		$account = SocialAccount::factory()->create( [ 'network' => Network::TUMBLR ] );

		$fake->client( $account )->publish( keyedSegment( 'k' ) );
		$fake->client( SocialAccount::find( $account->getKey() ) )->publish( keyedSegment( 'k' ) );

		expect( fn () => $fake->assertNotDoublePosted() )->toThrow( AssertionFailedError::class );
	} );
} );
