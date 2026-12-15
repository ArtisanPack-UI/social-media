<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Events\AccountConnected;
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeNetworkDriver;
use ArtisanPackUI\SocialMedia\Testing\FakePost;
use ArtisanPackUI\SocialMedia\Testing\FakeSocialNetwork;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Fixtures\CapableNetworkDriver;
use Tests\Fixtures\HostAuthPayload;

uses( RefreshDatabase::class );

/**
 * Builds a publish request for a segment.
 */
function segment( string $body, int $position = 0, ?string $key = null ): PublishRequest
{
	return new PublishRequest( idempotencyKey: $key ?? (string) Str::uuid7(), body: $body, position: $position );
}

/**
 * Publishes segments as a thread through a client and returns what the network sent back.
 *
 * @param  list<string>  $bodies  The segment bodies.
 *
 * @return list<PostReference> The posts' references.
 */
function publishThread( NetworkClient&SupportsThreads $client, array $bodies ): array
{
	$references = [];

	foreach ( $bodies as $position => $body ) {
		$references[] = 0 === $position
			? $client->publish( segment( $body ) )->reference
			: $client->publishReply( segment( $body, $position ), new ReplyContext( $references[0], $references[ $position - 1 ] ) )->reference;
	}

	return $references;
}

describe( 'swapping', function (): void {
	it( 'replaces any network key in the registry, keeping a real driver\'s payload class', function (): void {
		$fake = FakeSocialNetwork::swap( Network::MASTODON );

		expect( app( NetworkRegistry::class )->driver( Network::MASTODON ) )->toBe( $fake )
			->and( $fake->key() )->toBe( Network::MASTODON )
			->and( $fake->label() )->toBe( 'Mastodon' )
			->and( $fake->authPayloadClass() )->toBe( MastodonAuthPayload::class );
	} );

	it( 'is reachable through the facade', function (): void {
		$fake = SocialMedia::fake( 'example' );

		expect( app( NetworkRegistry::class )->driver( 'example' ) )->toBe( $fake );
	} );

	it( 'keeps the replaced driver\'s label and capabilities', function (): void {
		app( NetworkRegistry::class )->extend( 'capable', fn (): CapableNetworkDriver => new CapableNetworkDriver( 'capable', fn () => TumblrCapabilities::make(), true ) );

		$fake = FakeSocialNetwork::swap( 'capable' );

		expect( $fake->label() )->toBe( 'Capable' )
			->and( $fake->capabilities()->network )->toBe( Network::TUMBLR )
			->and( $fake->client( SocialAccount::factory()->create() ) )->not->toBeInstanceOf( SupportsThreads::class );
	} );

	it( 'keeps reading a replaced driver\'s stored credentials', function (): void {
		app( NetworkRegistry::class )->extend( 'host', fn (): CapableNetworkDriver => new class( 'host', fn () => BlueskyCapabilities::make(), true ) extends CapableNetworkDriver {
			public function authPayloadClass(): string
			{
				return HostAuthPayload::class;
			}
		} );

		$account = SocialAccount::factory()->create( [ 'network' => 'host', 'auth' => new HostAuthPayload( 'host-token' ) ] );
		$fake    = FakeSocialNetwork::swap( 'host' );

		expect( $fake->authPayloadClass() )->toBe( HostAuthPayload::class )
			->and( $account->fresh()->auth )->toEqual( new HostAuthPayload( 'host-token' ) )
			->and( $fake->client( $account->fresh() )->refreshAuth() )->toEqual( new HostAuthPayload( 'host-token' ) )
			->and( fn () => $fake->connection() )->toThrow( InvalidArgumentException::class, HostAuthPayload::class )
			->and( fn () => $fake->connection( auth: new FakeAuthPayload( 'x' ) ) )->toThrow( InvalidArgumentException::class );

		$connected = SocialAccount::connect( $fake->connection( auth: new HostAuthPayload( 'new-token' ) ) );

		expect( $connected->fresh()->auth )->toEqual( new HostAuthPayload( 'new-token' ) );
	} );

	it( 'replaces an earlier fake without stacking', function (): void {
		$first  = FakeSocialNetwork::swap();
		$second = FakeSocialNetwork::swap();

		expect( $second )->not->toBe( $first )
			->and( app( NetworkRegistry::class )->driver( FakeSocialNetwork::DEFAULT_NETWORK ) )->toBe( $second );
	} );

	it( 'starts with each network\'s idempotency guarantee and thread support', function ( string $network, ?int $seconds, bool $threads ): void {
		$fake    = FakeSocialNetwork::swap( $network );
		$account = SocialAccount::factory()->create( [ 'network' => $network ] );

		expect( $fake->idempotencyGuarantee()->seconds )->toBe( $seconds )
			->and( $fake->client( $account ) )->toBeInstanceOf( NetworkClient::class )
			->and( $fake->client( $account ) instanceof SupportsThreads )->toBe( $threads )
			->and( $fake->capabilities( $account )->supports( Feature::THREADS ) )->toBe( $threads )
			->and( $fake->capabilities( $account )->network )->toBe( $network );
	} )->with( [
		'mastodon' => [ Network::MASTODON, 3600, true ],
		'bluesky'  => [ Network::BLUESKY, null, true ],
		'tumblr'   => [ Network::TUMBLR, 0, false ],
		'other'    => [ 'example', null, true ],
	] );

	it( 'keeps the client and the capabilities in step when threads are overridden', function ( string $network, Closure $configure, bool $threads ): void {
		app( NetworkRegistry::class )->extend( 'capable', fn (): CapableNetworkDriver => new CapableNetworkDriver( 'capable', fn () => TumblrCapabilities::make(), false ) );

		$fake    = $configure( FakeSocialNetwork::swap( $network ) );
		$account = SocialAccount::factory()->create( [ 'network' => $network ] );
		$before  = $fake->withThreads( null )->capabilities( $account );

		$configure( $fake );

		$after = $fake->capabilities( $account );

		expect( $fake->client( $account ) instanceof SupportsThreads )->toBe( $threads )
			->and( $after->supports( Feature::THREADS ) )->toBe( $threads )
			->and( array_values( array_diff( $after->features, [ Feature::THREADS ] ) ) )->toBe( array_values( array_diff( $before->features, [ Feature::THREADS ] ) ) )
			->and( $after->text )->toEqual( $before->text )
			->and( $after->media )->toEqual( $before->media )
			->and( $after->link )->toBe( $before->link );
	} )->with( [
		'generic without'         => [ 'example', fn ( FakeSocialNetwork $fake ) => $fake->withoutThreads(), false ],
		'mastodon without'        => [ Network::MASTODON, fn ( FakeSocialNetwork $fake ) => $fake->withoutThreads(), false ],
		'tumblr with'             => [ Network::TUMBLR, fn ( FakeSocialNetwork $fake ) => $fake->withThreads(), true ],
		'wrapped driver with'     => [ 'capable', fn ( FakeSocialNetwork $fake ) => $fake->withThreads(), true ],
		'set capabilities with'   => [ 'example', fn ( FakeSocialNetwork $fake ) => $fake->withCapabilities( TumblrCapabilities::make() )->withThreads(), true ],
		'set capabilities follow' => [ 'example', fn ( FakeSocialNetwork $fake ) => $fake->withCapabilities( fn () => TumblrCapabilities::make() ), false ],
	] );

	it( 'gives factory-made accounts a working client without a swap', function (): void {
		$account = SocialAccount::factory()->create();

		$published = app( NetworkRegistry::class )->driver( $account->network )->client( $account )->publish( segment( 'Hello' ) );

		expect( app( NetworkRegistry::class )->driver( FakeNetworkDriver::KEY ) )->toBeInstanceOf( FakeNetworkDriver::class )
			->and( $published->reference->id )->toBe( 'fake-1' );
	} );
} );

describe( 'publishing', function (): void {
	it( 'records posts and asserts on them', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();

		$published = $fake->client( $account )->publish( segment( 'Hello world' ) );

		expect( $published->reference->id )->toBe( 'fake-1' )
			->and( $published->reference->url )->toBe( 'https://fake.test/posts/1' )
			->and( $fake->posts() )->toHaveCount( 1 );

		$fake->assertPosted()
			->assertPosted( 'Hello world' )
			->assertPosted( 'Hello world', 1 )
			->assertPosted( fn ( FakePost $post ): bool => $post->account->is( $account ) && 0 === $post->position() )
			->assertNotPosted( 'Goodbye' );
	} );

	it( 'fails assertPosted when nothing matches', function (): void {
		$fake = FakeSocialNetwork::swap();
		$fake->client( SocialAccount::factory()->create() )->publish( segment( 'Hello' ) );

		expect( fn () => $fake->assertPosted( 'Goodbye' ) )->toThrow( AssertionFailedError::class )
			->and( fn () => $fake->assertPosted( 'Hello', 2 ) )->toThrow( AssertionFailedError::class )
			->and( fn () => $fake->assertNotPosted( 'Hello' ) )->toThrow( AssertionFailedError::class )
			->and( fn () => $fake->assertNothingPosted() )->toThrow( AssertionFailedError::class );
	} );

	it( 'passes assertNothingPosted on a quiet network', function (): void {
		FakeSocialNetwork::swap()->assertNothingPosted();
	} );

	it( 'records every call', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();
		$client  = $fake->client( $account );

		$client->publish( segment( 'One' ) );
		$client->verifyAuth();

		expect( array_column( $fake->calls(), 'operation' ) )->toBe( [ FakeSocialNetwork::PUBLISH, FakeSocialNetwork::VERIFY_AUTH ] )
			->and( $fake->calls( FakeSocialNetwork::VERIFY_AUTH ) )->toHaveCount( 1 )
			->and( $fake->calls( FakeSocialNetwork::VERIFY_AUTH )[0]['account'] )->toBe( $account );
	} );
} );

describe( 'threads', function (): void {
	it( 'asserts a thread posted in order', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();

		publishThread( $fake->client( $account ), [ 'One', 'Two', 'Three' ] );

		$fake->assertThreadPosted( [ 'One', 'Two', 'Three' ] )
			->assertThreadPosted( [ 'One', fn ( FakePost $post ): bool => 1 === $post->position(), 'Three' ], $account )
			->assertThreadPosted( [ 'One', 'Two', 'Three' ], $account->getKey() );
	} );

	it( 'fails when the thread differs', function ( array $expected ): void {
		$fake = FakeSocialNetwork::swap();

		publishThread( $fake->client( SocialAccount::factory()->create() ), [ 'One', 'Two', 'Three' ] );

		expect( fn () => $fake->assertThreadPosted( $expected ) )->toThrow( AssertionFailedError::class );
	} )->with( [
		'too short'   => [ [ 'One', 'Two' ] ],
		'too long'    => [ [ 'One', 'Two', 'Three', 'Four' ] ],
		'wrong order' => [ [ 'One', 'Three', 'Two' ] ],
		'wrong root'  => [ [ 'Two', 'Three' ] ],
	] );

	it( 'fails when a reply in the thread is another account\'s', function (): void {
		$fake   = FakeSocialNetwork::swap();
		$author = SocialAccount::factory()->create();
		$root   = $fake->client( $author )->publish( segment( 'One' ) )->reference;

		$fake->client( SocialAccount::factory()->create() )->publishReply( segment( 'Two', 1 ), new ReplyContext( $root, $root ) );

		$fake->assertThreadPosted( [ 'One', 'Two' ] );

		expect( fn () => $fake->assertThreadPosted( [ 'One', 'Two' ], $author ) )->toThrow( AssertionFailedError::class );
	} );

	it( 'fails when the thread branches', function (): void {
		$fake     = FakeSocialNetwork::swap();
		$client   = $fake->client( SocialAccount::factory()->create() );
		[ $root ] = publishThread( $client, [ 'One', 'Two' ] );

		$client->publishReply( segment( 'Sibling', 1 ), new ReplyContext( $root, $root ) );

		expect( fn () => $fake->assertThreadPosted( [ 'One', 'Two' ] ) )->toThrow( AssertionFailedError::class );
	} );

	it( 'fails for another account\'s thread', function (): void {
		$fake = FakeSocialNetwork::swap();

		publishThread( $fake->client( SocialAccount::factory()->create() ), [ 'One', 'Two' ] );

		expect( fn () => $fake->assertThreadPosted( [ 'One', 'Two' ], SocialAccount::factory()->create() ) )
			->toThrow( AssertionFailedError::class );
	} );

	it( 'needs at least one segment', function (): void {
		FakeSocialNetwork::swap()->assertThreadPosted( [] );
	} )->throws( InvalidArgumentException::class );

	it( 'rejects a reply to a post that does not exist', function (): void {
		$fake   = FakeSocialNetwork::swap();
		$client = $fake->client( SocialAccount::factory()->create() );
		$ghost  = new PostReference( 'ghost' );

		try {
			$client->publishReply( segment( 'Reply', 1 ), new ReplyContext( $ghost, $ghost ) );
			$this->fail( 'The reply was accepted.' );
		} catch ( RejectedException $exception ) {
			expect( $exception->retryable )->toBeFalse()
				->and( $exception->httpStatus )->toBe( 404 )
				->and( $exception->operation )->toBe( FakeSocialNetwork::PUBLISH_REPLY );
		}

		$fake->assertNothingPosted();
	} );
} );

describe( 'deleting', function (): void {
	it( 'records deletions and asserts on them', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();
		$client  = $fake->client( $account );

		$fake->assertNothingDeleted();

		$reference = $client->publish( segment( 'Hello' ) )->reference;
		$client->delete( $reference );

		expect( $fake->isDeleted( $reference ) )->toBeTrue();

		$fake->assertDeleted( $reference )
			->assertDeleted( $reference->id )
			->assertDeleted( fn ( PostReference $post, SocialAccount $by ): bool => $post->id === $reference->id && $by->is( $account ) );

		expect( fn () => $fake->assertDeleted( 'other' ) )->toThrow( AssertionFailedError::class )
			->and( fn () => $fake->assertNothingDeleted() )->toThrow( AssertionFailedError::class );
	} );

	it( 'never reuses a deleted id for a new post', function (): void {
		$fake   = FakeSocialNetwork::swap();
		$client = $fake->client( SocialAccount::factory()->create() );

		$client->delete( new PostReference( 'fake-1' ) );

		$published = $client->publish( segment( 'Hello' ) );

		expect( $published->reference->id )->toBe( 'fake-2' )
			->and( $client->fetchPostMetrics( [ $published->reference ] ) )->toHaveKey( 'fake-2' );
	} );

	it( 'treats an unknown or repeated delete as success', function (): void {
		$fake   = FakeSocialNetwork::swap();
		$client = $fake->client( SocialAccount::factory()->create() );

		$client->delete( new PostReference( 'never-posted' ) );
		$client->delete( new PostReference( 'never-posted' ) );

		expect( $fake->deletions() )->toHaveCount( 2 );
	} );
} );

describe( 'reads and auth', function (): void {
	it( 'counts live posts as account metrics unless told otherwise', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();
		$client  = $fake->client( $account );

		$first = $client->publish( segment( 'One' ) )->reference;
		$client->publish( segment( 'Two' ) );
		$client->delete( $first );
		$fake->client( SocialAccount::factory()->create() )->publish( segment( 'Elsewhere' ) );

		expect( $client->fetchAccountMetrics() )->toEqual( new AccountMetrics( followers: 0, following: 0, posts: 1 ) );

		$fake->withAccountMetrics( new AccountMetrics( followers: 120 ) );

		expect( $client->fetchAccountMetrics() )->toEqual( new AccountMetrics( followers: 120 ) );
	} );

	it( 'returns post metrics for live and configured posts only', function (): void {
		$fake     = FakeSocialNetwork::swap();
		$client   = $fake->client( SocialAccount::factory()->create() );
		[ $root ] = publishThread( $client, [ 'One', 'Two' ] );
		$deleted  = $client->publish( segment( 'Gone' ) )->reference;
		$client->delete( $deleted );

		$fake->withPostMetrics( 'elsewhere', new PostMetrics( likes: 9 ) )
			->withPostMetrics( $deleted, new PostMetrics( likes: 4 ) );

		$metrics = $client->fetchPostMetrics( [ $root, $deleted, new PostReference( 'elsewhere' ), new PostReference( 'unknown' ) ] );

		expect( array_keys( $metrics ) )->toBe( [ $root->id, 'elsewhere' ] )
			->and( $metrics[ $root->id ] )->toEqual( new PostMetrics( likes: 0, reposts: 0, replies: 1, quotes: 0 ) )
			->and( $metrics['elsewhere']->likes )->toBe( 9 );
	} );

	it( 'builds the profile from the account unless told otherwise', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create( [ 'handle' => 'jacob', 'display_name' => 'Jacob', 'metadata' => [ 'did' => 'did:plc:abc' ] ] );

		$profile = $fake->client( $account )->verifyAuth();

		expect( $profile->externalId )->toBe( $account->external_id )
			->and( $profile->handle )->toBe( 'jacob' )
			->and( $profile->displayName )->toBe( 'Jacob' )
			->and( $profile->metadata )->toBe( [ 'did' => 'did:plc:abc' ] );

		$fake->withProfile( new AccountProfile( externalId: 'set' ) );

		expect( $fake->client( $account )->verifyAuth()->externalId )->toBe( 'set' );
	} );

	it( 'rotates a fake payload on refresh and keeps its grant', function (): void {
		$this->freezeTime();

		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create( [ 'auth' => new FakeAuthPayload( accessToken: 'old', refreshToken: 'old-refresh', grant: 'shared' ) ] );

		$payload = $fake->client( $account )->refreshAuth();

		expect( $payload )->toBeInstanceOf( FakeAuthPayload::class )
			->and( $payload->accessToken )->not->toBe( 'old' )
			->and( $payload->refreshToken )->not->toBe( 'old-refresh' )
			->and( $payload->credentialKey() )->toBe( 'fake:shared' )
			->and( $payload->expiresAt()?->equalTo( CarbonImmutable::now( 'UTC' )->addHour() ) )->toBeTrue()
			->and( $account->fresh()->auth->accessToken )->toBe( 'old' );
	} );

	it( 'refreshes with a callback when given one', function (): void {
		$fake    = FakeSocialNetwork::swap();
		$account = SocialAccount::factory()->create();
		$custom  = new FakeAuthPayload( accessToken: 'custom' );

		$fake->refreshUsing( fn ( SocialAccount $for ): FakeAuthPayload => $for->is( $account ) ? $custom : throw new LogicException() );

		expect( $fake->client( $account )->refreshAuth() )->toBe( $custom );
	} );
} );

describe( 'connecting', function (): void {
	it( 'builds connections a host can store without HTTP', function (): void {
		Event::fake( [ AccountConnected::class ] );

		$fake = FakeSocialNetwork::swap( Network::MASTODON );

		$account = SocialAccount::connect( $fake->connection(
			externalId: '109@mastodon.example',
			handle: 'jacob',
			auth: new MastodonAuthPayload( 'https://mastodon.example', '109', 'client', 'secret', 'token' ),
			instanceUrl: 'https://mastodon.example',
			metadata: [ 'instance_limits' => [ 'max_characters' => 1000 ] ],
		) );

		expect( $account->network )->toBe( Network::MASTODON )
			->and( $account->external_id )->toBe( '109@mastodon.example' )
			->and( $account->fresh()->auth )->toBeInstanceOf( MastodonAuthPayload::class )
			->and( $fake->capabilities( $account )->text->maxLength )->toBe( 1000 );

		Event::assertDispatched( AccountConnected::class );
	} );

	it( 'gives each connection its own credentials', function (): void {
		$fake = FakeSocialNetwork::swap();

		expect( $fake->connection()->auth->credentialKey() )->not->toBe( $fake->connection()->auth->credentialKey() )
			->and( $fake->connection()->externalId )->not->toBe( $fake->connection()->externalId );
	} );
} );

describe( 'scheduling', function (): void {
	it( 'asserts a scheduled post for the network', function (): void {
		$fake = FakeSocialNetwork::swap( Network::BLUESKY );
		$at   = CarbonImmutable::parse( '2030-01-02 03:04:05', 'UTC' );
		$post = SocialPost::factory()->scheduled( $at )->create();

		$post->addTarget( SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] ), 'Hello' );

		$fake->assertScheduled()
			->assertScheduled( $at )
			->assertScheduled( fn ( SocialPost $scheduled ): bool => $scheduled->is( $post ) );

		expect( fn () => $fake->assertScheduled( $at->addMinute() ) )->toThrow( AssertionFailedError::class );
	} );

	it( 'ignores drafts and other networks', function (): void {
		$fake = FakeSocialNetwork::swap( Network::BLUESKY );

		SocialPost::factory()->create()->addTarget( SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] ), 'Draft' );
		SocialPost::factory()->scheduled()->create()->addTarget( SocialAccount::factory()->create(), 'Other network' );

		expect( fn () => $fake->assertScheduled() )->toThrow( AssertionFailedError::class );
	} );
} );
