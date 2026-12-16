<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyClient;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyDriver;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyLinkCards;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyRecordKey;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\LinkCard;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( Bluesky::HOSTS ) );
	$this->app->instance( TxtResolver::class, new StaticTxtResolver( [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ] ] ) );

	Http::preventStrayRequests();

	$this->account = fn ( ?BlueskyAuthPayload $auth = null ): SocialAccount => SocialAccount::factory()->create( [
		'network'     => Network::BLUESKY,
		'external_id' => Bluesky::DID . '#' . Str::random( 6 ),
		'auth'        => $auth ?? Bluesky::payload(),
	] );

	$this->client = fn ( ?SocialAccount $account = null ): BlueskyClient => app( NetworkRegistry::class )->driver( Network::BLUESKY )->client( $account ?? ( $this->defaultAccount ??= ( $this->account )() ) );

	$this->failure = function ( callable $callback ): NetworkException {
		try {
			$callback();
		} catch ( NetworkException $exception ) {
			return $exception;
		}

		throw new RuntimeException( 'Expected a NetworkException.' );
	};

	$this->key  = (string) Str::uuid7();
	$this->rkey = BlueskyRecordKey::fromIdempotencyKey( $this->key );

	$this->sent = fn ( string $nsid ): array => Http::recorded()
		->map( fn ( array $pair ): Request => $pair[0] )
		->filter( fn ( Request $request ): bool => str_contains( $request->url(), '/xrpc/' . $nsid ) )
		->values()
		->all();

	$this->created = fn ( string $rkey ): array => [ 'uri' => 'at://' . Bluesky::DID . '/app.bsky.feed.post/' . $rkey, 'cid' => 'bafyreicid' . $rkey, 'commit' => [ 'cid' => 'bafycommit', 'rev' => '3l' ] ];

	$this->stored = fn ( string $rkey, string $key ): array => [
		...( $this->created )( $rkey ),
		'value' => [ '$type' => 'app.bsky.feed.post', 'text' => 'Hello', 'createdAt' => '2026-12-15T10:00:00.000Z', BlueskyClient::KEY_FIELD => $key ],
	];

	$this->notFound = Http::response( [ 'error' => 'RecordNotFound', 'message' => 'Could not locate record' ], 400 );

	$this->image = function ( ?string $alt = 'A red square', int $bytes = 16 ): PreparedMedia {
		$path = fixturePath( str_repeat( 'x', $bytes ) );

		return new PreparedMedia( $path, 'image/png', $alt, 40, 30, $bytes );
	};

	$this->blob = fn ( string $link = 'bafkreiblob' ): array => [ 'blob' => [ '$type' => 'blob', 'ref' => [ '$link' => $link ], 'mimeType' => 'image/png', 'size' => 16 ] ];
} );

describe( 'driver', function (): void {
	it( 'is registered for the bluesky key and builds a threaded client', function (): void {
		$driver = app( NetworkRegistry::class )->driver( Network::BLUESKY );

		expect( $driver )->toBeInstanceOf( BlueskyDriver::class )
			->and( $driver->label() )->toBe( 'Bluesky' )
			->and( $driver->authPayloadClass() )->toBe( BlueskyAuthPayload::class )
			->and( $driver->capabilities()->text->maxLength )->toBe( BlueskyCapabilities::MAX_GRAPHEMES )
			->and( ( $this->client )() )->toBeInstanceOf( SupportsThreads::class )
			->and( ( $this->client )()->idempotency()->seconds )->toBeNull();
	} );

	it( 'stores the session and app password encrypted, keyed by DID', function (): void {
		$account = ( $this->account )();
		$fresh   = SocialAccount::query()->findOrFail( $account->getKey() );

		expect( $fresh->auth )->toBeInstanceOf( BlueskyAuthPayload::class )
			->and( $fresh->auth->appPassword )->toBe( 'abcd-efgh-ijkl-mnop' )
			->and( $fresh->auth->credentialKey() )->toBe( 'bluesky:' . Bluesky::DID )
			->and( $fresh->auth->expiresAt() )->not->toBeNull()
			->and( $fresh->getRawOriginal( 'auth' ) )->not->toContain( 'abcd-efgh-ijkl-mnop' );
	} );
} );

describe( 'publishing', function (): void {
	it( 'checks the derived record key, then creates the post under it', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$account   = ( $this->account )();
		$published = ( $this->client )( $account )->publish( new PublishRequest( $this->key, 'Hello Bluesky' ) );

		expect( $published->reference->id )->toBe( 'at://' . Bluesky::DID . '/app.bsky.feed.post/' . $this->rkey )
			->and( $published->reference->url )->toBe( 'https://bsky.app/profile/' . Bluesky::DID . '/post/' . $this->rkey )
			->and( $published->reference->meta )->toBe( [ 'cid' => 'bafyreicid' . $this->rkey ] );

		$check  = ( $this->sent )( 'com.atproto.repo.getRecord' )[0];
		$create = ( $this->sent )( 'com.atproto.repo.createRecord' )[0];

		expect( $check->url() )->toContain( 'repo=' . rawurlencode( Bluesky::DID ) . '&collection=app.bsky.feed.post&rkey=' . $this->rkey )
			->and( $create->data()['repo'] )->toBe( Bluesky::DID )
			->and( $create->data()['collection'] )->toBe( 'app.bsky.feed.post' )
			->and( $create->data()['rkey'] )->toBe( $this->rkey )
			->and( $create->data()['record']['$type'] )->toBe( 'app.bsky.feed.post' )
			->and( $create->data()['record']['text'] )->toBe( 'Hello Bluesky' )
			->and( $create->data()['record'] )->not->toHaveKeys( [ 'facets', 'embed', 'reply' ] )
			->and( $create->data()['record'][ BlueskyClient::KEY_FIELD ] )->toBe( $this->key )
			->and( $create->hasHeader( 'Authorization', 'Bearer ' . Bluesky::payload()->accessJwt ) )->toBeFalse()
			->and( $create->header( 'Authorization' ) )->toBe( [ 'Bearer ' . $account->auth->accessJwt ] );
	} );

	it( 'returns the record an earlier attempt created instead of sending it again', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*' => Http::response( ( $this->stored )( $this->rkey, $this->key ) ),
		] );

		$published = ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) );

		expect( $published->reference->meta['cid'] )->toBe( 'bafyreicid' . $this->rkey )
			->and( $published->publishedAt->toIso8601ZuluString() )->toBe( '2026-12-15T10:00:00Z' )
			->and( ( $this->sent )( 'com.atproto.repo.createRecord' ) )->toBe( [] );
	} );

	it( 'confirms a duplicate-key 500 with getRecord and returns the existing post', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::sequence()
				->push( [ 'error' => 'RecordNotFound' ], 400 )
				->push( ( $this->stored )( $this->rkey, $this->key ) ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( [ 'error' => 'InternalServerError', 'message' => 'Internal Server Error' ], 500 ),
		] );

		$published = ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) );

		expect( $published->reference->id )->toEndWith( '/' . $this->rkey )
			->and( ( $this->sent )( 'com.atproto.repo.getRecord' ) )->toHaveCount( 2 );
	} );

	it( 'reports a lost write as ambiguous when the record still is not there', function ( Closure $response ): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => $response,
		] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) ) )->toBeInstanceOf( AmbiguousException::class )
			->and( ( $this->sent )( 'com.atproto.repo.getRecord' ) )->toHaveCount( 2 );
	} )->with( [
		'5xx'       => fn () => fn () => Http::response( [ 'error' => 'InternalServerError' ], 502 ),
		'timeout'   => fn () => fn () => throw new ConnectionException( 'timed out' ),
		'no uri'    => fn () => fn () => Http::response( [ 'commit' => [] ] ),
	] );

	it( 'skips a derived record key that holds another segment\'s post, and finds its own on retry', function (): void {
		$first  = '019b2353-4c80-7abc-8def-0123456789ab';
		$second = '019b2353-4c80-7abc-9fff-fffffffff9ab';
		$rkeys  = [ BlueskyRecordKey::fromIdempotencyKey( $second ), BlueskyRecordKey::fromIdempotencyKey( $second, 1 ) ];
		$posts  = [ $rkeys[0] => ( $this->stored )( $rkeys[0], $first ) ];

		expect( $rkeys[0] )->toBe( BlueskyRecordKey::fromIdempotencyKey( $first ) );

		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => function ( Request $request ) use ( &$posts ): mixed {
				parse_str( (string) parse_url( $request->url(), PHP_URL_QUERY ), $query );

				return isset( $posts[ $query['rkey'] ] ) ? Http::response( $posts[ $query['rkey'] ] ) : Http::response( [ 'error' => 'RecordNotFound' ], 400 );
			},
			'pds.example/xrpc/com.atproto.repo.createRecord' => function ( Request $request ) use ( &$posts ): mixed {
				$posts[ $request->data()['rkey'] ] = [ ...( $this->created )( $request->data()['rkey'] ), 'value' => $request->data()['record'] ];

				return Http::response( ( $this->created )( $request->data()['rkey'] ) );
			},
		] );

		$published = ( $this->client )()->publish( new PublishRequest( $second, 'Second' ) );
		$retried   = ( $this->client )()->publish( new PublishRequest( $second, 'Second' ) );

		expect( $published->reference->id )->toEndWith( '/' . $rkeys[1] )
			->and( $retried->reference->id )->toBe( $published->reference->id )
			->and( ( $this->sent )( 'com.atproto.repo.createRecord' ) )->toHaveCount( 1 );
	} );

	it( 'does not take another segment\'s record as confirmation of an ambiguous write', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::sequence()
				->push( [ 'error' => 'RecordNotFound' ], 400 )
				->push( ( $this->stored )( $this->rkey, (string) Str::uuid7() ) ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( [ 'error' => 'InternalServerError' ], 500 ),
		] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) ) )->toBeInstanceOf( AmbiguousException::class );
	} );

	it( 'reports a raw Guzzle transfer failure on the write as ambiguous, as older Laravel 12 releases throw it', function (): void {
		$http = Mockery::mock( SafeHttp::class );
		$http->shouldReceive( 'send' )->andReturnUsing( function ( string $method, string $url ): Illuminate\Http\Client\Response {
			if ( str_contains( $url, 'getRecord' ) ) {
				return new Illuminate\Http\Client\Response( new GuzzleHttp\Psr7\Response( 400, [], '{"error":"RecordNotFound"}' ) );
			}

			throw new GuzzleHttp\Exception\RequestException( 'truncated', new GuzzleHttp\Psr7\Request( $method, $url ) );
		} );

		$this->app->instance( SafeHttp::class, $http );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) ) )->toBeInstanceOf( AmbiguousException::class );
	} );

	it( 'retries a write whose connection was never made', function ( Closure $fake ): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::response( [ 'error' => 'RecordNotFound' ], 400 ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => $fake,
		] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBeTrue();
	} )->with( [
		'connect refused' => fn () => Http::failedConnection( 'cURL error 7: Failed to connect to pds.example port 443' ),
		'connect timeout' => fn () => Http::failedConnection( 'cURL error 28: Connection timed out after 5001 milliseconds' ),
	] );

	it( 'reports a write whose connection was lost after sending as ambiguous', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::response( [ 'error' => 'RecordNotFound' ], 400 ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::failedConnection( 'cURL error 28: Operation timed out after 20000 milliseconds with 0 bytes received' ),
		] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) ) )->toBeInstanceOf( AmbiguousException::class );
	} );

	it( 'retries a write whose raw Guzzle connect failure shows it never left', function (): void {
		$http = Mockery::mock( SafeHttp::class );
		$http->shouldReceive( 'send' )->andReturnUsing( function ( string $method, string $url ): Illuminate\Http\Client\Response {
			if ( str_contains( $url, 'getRecord' ) ) {
				return new Illuminate\Http\Client\Response( new GuzzleHttp\Psr7\Response( 400, [], '{"error":"RecordNotFound"}' ) );
			}

			throw new GuzzleHttp\Exception\ConnectException( 'cURL error 7: Failed to connect', new GuzzleHttp\Psr7\Request( $method, $url ), null, [ 'errno' => 7 ] );
		} );

		$this->app->instance( SafeHttp::class, $http );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'sends nothing when the record key check fails', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.getRecord*' => Http::response( [ 'error' => 'InternalServerError' ], 503 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( ( $this->sent )( 'com.atproto.repo.createRecord' ) )->toBe( [] );
	} );

	it( 'sends the shortened text with link, tag and resolved mention facets', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'           => $this->notFound,
			'pds.example/xrpc/com.atproto.identity.resolveHandle*'   => Http::sequence()
				->push( [ 'did' => 'did:plc:bobbobbobbobbobbobbobbob' ] )
				->push( [ 'error' => 'InvalidRequest', 'message' => 'Unable to resolve handle' ], 400 ),
			'pds.example/xrpc/com.atproto.repo.createRecord'         => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Hi @bob.bsky.social and @ghost.bsky.social #php https://example.com/a/very/long/path' ) );

		$record = ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record'];

		expect( $record['text'] )->toBe( 'Hi @bob.bsky.social and @ghost.bsky.social #php example.com/a/very/long/...' )
			->and( $record['facets'] )->toBe( [
				[ 'index' => [ 'byteStart' => 3, 'byteEnd' => 19 ], 'features' => [ [ '$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:bobbobbobbobbobbobbobbob' ] ] ],
				[ 'index' => [ 'byteStart' => 43, 'byteEnd' => 47 ], 'features' => [ [ '$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'php' ] ] ],
				[ 'index' => [ 'byteStart' => 48, 'byteEnd' => 75 ], 'features' => [ [ '$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://example.com/a/very/long/path' ] ] ],
			] );
	} );

	it( 'resolves at most 20 distinct mentions, leaving the rest as plain text', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'         => $this->notFound,
			'pds.example/xrpc/com.atproto.identity.resolveHandle*' => Http::response( [ 'did' => 'did:plc:bobbobbobbobbobbobbobbob' ] ),
			'pds.example/xrpc/com.atproto.repo.createRecord'       => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$body = implode( ' ', array_map( fn ( int $i ): string => '@u' . $i . '.bsky.social', range( 1, 25 ) ) ) . ' @u1.bsky.social';

		( $this->client )()->publish( new PublishRequest( $this->key, $body ) );

		$facets = ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['facets'];

		expect( ( $this->sent )( 'com.atproto.identity.resolveHandle' ) )->toHaveCount( 20 )
			->and( $facets )->toHaveCount( 21 );
	} );

	it( 'stops resolving mentions when the time budget runs out', function (): void {
		CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'         => $this->notFound,
			'pds.example/xrpc/com.atproto.identity.resolveHandle*' => function (): mixed {
				CarbonImmutable::setTestNow( CarbonImmutable::now()->addSeconds( 4 ) );

				return Http::response( [ 'did' => 'did:plc:bobbobbobbobbobbobbobbob' ] );
			},
			'pds.example/xrpc/com.atproto.repo.createRecord'       => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		( $this->client )()->publish( new PublishRequest( $this->key, '@a.bsky.social @b.bsky.social @c.bsky.social @d.bsky.social @e.bsky.social' ) );

		expect( ( $this->sent )( 'com.atproto.identity.resolveHandle' ) )->toHaveCount( 3 )
			->and( ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['facets'] )->toHaveCount( 3 );

		CarbonImmutable::setTestNow();
	} );

	it( 'replies with both the root and the parent', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$root   = new PostReference( 'at://' . Bluesky::DID . '/app.bsky.feed.post/3root', null, [ 'cid' => 'bafyroot' ] );
		$parent = new PostReference( 'at://' . Bluesky::DID . '/app.bsky.feed.post/3parent', null, [ 'cid' => 'bafyparent' ] );

		( $this->client )()->publishReply( new PublishRequest( $this->key, 'Two', position: 2 ), new ReplyContext( $root, $parent ) );

		expect( ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['reply'] )->toBe( [
			'root'   => [ 'uri' => $root->id, 'cid' => 'bafyroot' ],
			'parent' => [ 'uri' => $parent->id, 'cid' => 'bafyparent' ],
		] );
	} );

	it( 'reads a reply ref\'s missing CID from the record', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord?*rkey=3root*' => Http::response( [ 'uri' => 'at://' . Bluesky::DID . '/app.bsky.feed.post/3root', 'cid' => 'bafylooked' ] ),
			'pds.example/xrpc/com.atproto.repo.getRecord*'             => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord'           => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$root = new PostReference( 'at://' . Bluesky::DID . '/app.bsky.feed.post/3root' );

		( $this->client )()->publishReply( new PublishRequest( $this->key, 'Two', position: 1 ), new ReplyContext( $root, $root ) );

		expect( ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['reply']['parent']['cid'] )->toBe( 'bafylooked' );
	} );

	it( 'uploads images with alt text and aspect ratio, and drops the link card for them', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.uploadBlob'   => Http::sequence()->push( ( $this->blob )( 'bafkone' ) )->push( ( $this->blob )( 'bafktwo' ) ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$longAlt = str_repeat( '😀', 1001 );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Pics', [ ( $this->image )(), ( $this->image )( $longAlt ) ], new LinkCard( 'https://example.com', 'Title' ) ) );

		$uploads = ( $this->sent )( 'com.atproto.repo.uploadBlob' );
		$embed   = ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['embed'];

		expect( $uploads )->toHaveCount( 2 )
			->and( $uploads[0]->body() )->toBe( str_repeat( 'x', 16 ) )
			->and( $uploads[0]->header( 'Content-Type' )[0] )->toBe( 'image/png' )
			->and( $embed['$type'] )->toBe( 'app.bsky.embed.images' )
			->and( $embed['images'][0] )->toBe( [ 'image' => ( $this->blob )( 'bafkone' )['blob'], 'alt' => 'A red square', 'aspectRatio' => [ 'width' => 40, 'height' => 30 ] ] )
			->and( mb_strlen( $embed['images'][1]['alt'] ) )->toBe( 1000 );
	} );

	it( 'refuses an image over the blob limit without uploading it', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.getRecord*' => $this->notFound ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Big', [ ( $this->image )( null, BlueskyCapabilities::IMAGE_MAX_BYTES + 1 ) ] ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( ( $this->sent )( 'com.atproto.repo.uploadBlob' ) )->toBe( [] );
	} );

	it( 'refuses a request whose key is not a UUIDv7', function (): void {
		Http::fake();

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hello' ) ) )->retryable )->toBeFalse();

		Http::assertNothingSent();
	} );

	it( 'explains a UUIDv4 key in a translatable message', function (): void {
		Http::fake();

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( (string) Str::uuid(), 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( $exception->getMessage() )->toBe( __( 'The post could not be given a Bluesky record key. Its idempotency key must be a UUIDv7.' ) )
			->and( $exception->getPrevious() )->toBeInstanceOf( InvalidArgumentException::class );

		Http::assertNothingSent();
	} );
} );

describe( 'link cards', function (): void {
	beforeEach( function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( ( $this->created )( $this->rkey ) ),
		] );

		$this->embed = fn (): array => ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record']['embed'];
	} );

	it( 'builds the card from the target\'s preview, with its thumbnail', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.uploadBlob' => Http::response( ( $this->blob )( 'bafkthumb' ) ) ] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story', 'A story', 'What happened', ( $this->image )() ) ) );

		expect( ( $this->embed )() )->toBe( [
			'$type'    => 'app.bsky.embed.external',
			'external' => [
				'uri'         => 'https://news.example/story',
				'title'       => 'A story',
				'description' => 'What happened',
				'thumb'       => ( $this->blob )( 'bafkthumb' )['blob'],
			],
		] );

		Http::assertNotSent( fn ( Request $request ): bool => str_contains( $request->url(), 'news.example' ) );
	} );

	it( 'reads a page title in the charset the page declares', function ( string $body, string $contentType, string $title ): void {
		Http::fake( [ 'news.example/*' => Http::response( $body, 200, [ 'Content-Type' => $contentType ] ) ] );

		expect( app( BlueskyLinkCards::class )->page( 'https://news.example/a' )['title'] )->toBe( $title );
	} )->with( [
		'Shift_JIS header and meta' => [ fn () => mb_convert_encoding( '<html><head><meta charset="Shift_JIS"><title>日本語のタイトル</title></head></html>', 'SJIS', 'UTF-8' ), 'text/html; charset=Shift_JIS', '日本語のタイトル' ],
		'Shift_JIS meta only'       => [ fn () => mb_convert_encoding( '<html><head><meta charset="Shift_JIS"><title>日本語のタイトル</title></head></html>', 'SJIS', 'UTF-8' ), 'text/html', '日本語のタイトル' ],
		'Latin-1 http-equiv'        => [ fn () => mb_convert_encoding( '<html><head><meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1"><title>Café</title></head></html>', 'ISO-8859-1', 'UTF-8' ), 'text/html', 'Café' ],
		'Latin-1 header'            => [ fn () => mb_convert_encoding( '<html><head><title>Café</title></head></html>', 'ISO-8859-1', 'UTF-8' ), 'text/html; charset=ISO-8859-1', 'Café' ],
		'UTF-8 with no charset'     => [ fn () => '<html><head><title>Café 日本</title></head></html>', 'text/html', 'Café 日本' ],
		'unknown charset'           => [ fn () => '<html><head><title>Plain</title></head></html>', 'text/html; charset=x-made-up', 'Plain' ],
	] );

	it( 'falls back to the page\'s Open Graph tags and image when there is no preview', function (): void {
		$image = imageFixture( 1200, 630 );

		Http::fake( [
			'news.example/story'                           => Http::response( '<html><head><title>Fallback</title><meta property="og:title" content="OG &amp; title"><meta property="og:description" content="  The   description "><meta property="og:image" content="/img/card.png"></head><body></body></html>', 200, [ 'Content-Type' => 'text/html; charset=utf-8' ] ),
			'news.example/img/card.png'                    => Http::response( (string) file_get_contents( $image ), 200, [ 'Content-Type' => 'image/png' ] ),
			'pds.example/xrpc/com.atproto.repo.uploadBlob' => Http::response( ( $this->blob )( 'bafkog' ) ),
		] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story' ) ) );

		$external = ( $this->embed )()['external'];
		$upload   = ( $this->sent )( 'com.atproto.repo.uploadBlob' )[0];

		expect( $external['title'] )->toBe( 'OG & title' )
			->and( $external['description'] )->toBe( 'The description' )
			->and( $external['thumb'] )->toBe( ( $this->blob )( 'bafkog' )['blob'] )
			->and( strlen( $upload->body() ) )->toBeLessThanOrEqual( 1_000_000 );
	} );

	it( 'posts a card without a thumbnail when the page or image fetch is refused or fails', function ( array $fakes, string $title ): void {
		Http::fake( $fakes );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story' ) ) );

		$external = ( $this->embed )()['external'];

		expect( $external['title'] )->toBe( $title )
			->and( $external )->not->toHaveKey( 'thumb' )
			->and( ( $this->sent )( 'com.atproto.repo.uploadBlob' ) )->toBe( [] );
	} )->with( [
		'page times out'        => [ fn () => [ 'news.example/*' => fn () => throw new ConnectionException( 'timed out' ) ], '' ],
		'page is not HTML'      => [ fn () => [ 'news.example/*' => Http::response( '{}', 200, [ 'Content-Type' => 'application/json' ] ) ], '' ],
		'page errors'           => [ fn () => [ 'news.example/*' => Http::response( 'nope', 500, [ 'Content-Type' => 'text/html' ] ) ], '' ],
		'image on private host' => [ fn () => [ 'news.example/*' => Http::response( '<meta property="og:title" content="T"><meta property="og:image" content="https://internal.example/x.png">', 200, [ 'Content-Type' => 'text/html' ] ) ], 'T' ],
		'image is not an image' => [ fn () => [
			'news.example/story'   => Http::response( '<meta property="og:title" content="T"><meta property="og:image" content="https://cdn.example/x.png">', 200, [ 'Content-Type' => 'text/html' ] ),
			'cdn.example/x.png'    => Http::response( 'not an image', 200, [ 'Content-Type' => 'image/png' ] ),
		], 'T' ],
	] );

	it( 'refuses a page image that declares too many pixels, or is a GIF, before decoding it', function ( string $bytes ): void {
		Http::fake( [
			'news.example/story' => Http::response( '<meta property="og:title" content="T"><meta property="og:image" content="https://cdn.example/x">', 200, [ 'Content-Type' => 'text/html' ] ),
			'cdn.example/x'      => Http::response( $bytes, 200, [ 'Content-Type' => 'image/png' ] ),
		] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story' ) ) );

		expect( ( $this->embed )()['external'] )->toBe( [ 'uri' => 'https://news.example/story', 'title' => 'T', 'description' => '' ] )
			->and( ( $this->sent )( 'com.atproto.repo.uploadBlob' ) )->toBe( [] );
	} )->with( [
		'40000 x 40000 PNG header' => [ fn (): string => "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NN', 40000, 40000 ) . "\x08\x02\x00\x00\x00" . pack( 'N', 0 ) ],
		'GIF'                      => [ fn (): string => (string) file_get_contents( imageFixture( 20, 20, 'image/gif' ) ) ],
	] );

	it( 'drops a card page on a private host without failing the post', function (): void {
		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://internal.example/admin' ) ) );

		expect( ( $this->embed )()['external'] )->toBe( [ 'uri' => 'https://internal.example/admin', 'title' => '', 'description' => '' ] );

		Http::assertNotSent( fn ( Request $request ): bool => str_contains( $request->url(), 'internal.example' ) );
	} );

	it( 'sends no card for a link that is not http(s)', function (): void {
		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'javascript:alert(1)', 'Click' ) ) );

		expect( ( $this->sent )( 'com.atproto.repo.createRecord' )[0]->data()['record'] )->not->toHaveKey( 'embed' );
	} );

	it( 'resolves a relative page image against the URL the page redirected to', function (): void {
		Http::fake( [
			'news.example/old'                             => Http::response( '', 301, [ 'Location' => '/news/story' ] ),
			'news.example/news/story'                      => Http::response( '<meta property="og:title" content="T"><meta property="og:image" content="card.png">', 200, [ 'Content-Type' => 'text/html' ] ),
			'news.example/news/card.png'                   => Http::response( (string) file_get_contents( imageFixture( 400, 200 ) ), 200, [ 'Content-Type' => 'image/png' ] ),
			'pds.example/xrpc/com.atproto.repo.uploadBlob' => Http::response( ( $this->blob )( 'bafkrel' ) ),
		] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/old' ) ) );

		expect( ( $this->embed )()['external']['uri'] )->toBe( 'https://news.example/old' )
			->and( ( $this->embed )()['external']['thumb'] )->toBe( ( $this->blob )( 'bafkrel' )['blob'] );
	} );

	it( 'posts without the thumbnail when its upload is rate limited', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.uploadBlob' => Http::response( [ 'error' => 'RateLimitExceeded' ], 429, [ 'ratelimit-reset' => (string) ( time() + 600 ) ] ) ] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story', 'A story', null, ( $this->image )() ) ) );

		expect( ( $this->embed )()['external'] )->not->toHaveKey( 'thumb' );
	} );

	it( 'drops the thumbnail when its upload fails', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.uploadBlob' => Http::response( [ 'error' => 'BlobTooLarge' ], 400 ) ] );

		( $this->client )()->publish( new PublishRequest( $this->key, 'Read this', [], new LinkCard( 'https://news.example/story', 'A story', null, ( $this->image )() ) ) );

		expect( ( $this->embed )()['external'] )->toBe( [ 'uri' => 'https://news.example/story', 'title' => 'A story', 'description' => '' ] );
	} );
} );

describe( 'errors', function (): void {
	it( 'reports an expired access JWT without calling the PDS', function (): void {
		Http::fake();

		$exception = ( $this->failure )( fn () => ( $this->client )( ( $this->account )( Bluesky::payload( ttl: 10 ) ) )->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class );

		Http::assertNothingSent();
	} );

	it( 'reports an account without a session as needing a reconnect', function (): void {
		$account = ( $this->account )( new BlueskyAuthPayload( Bluesky::DID, Bluesky::PDS, '', '', '' ) );

		expect( ( $this->failure )( fn () => ( $this->client )( $account )->publish( new PublishRequest( $this->key, 'Hello' ) ) ) )->toBeInstanceOf( AuthenticationException::class );
	} );

	it( 'maps XRPC errors to the package\'s failures', function ( Closure $response, string $class, ?bool $retryable ): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => $response,
		] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( $class )
			->and( $exception->network )->toBe( Network::BLUESKY );

		if ( null !== $retryable ) {
			expect( $exception->retryable )->toBe( $retryable );
		}
	} )->with( [
		'expired token'   => [ fn () => Http::response( [ 'error' => 'ExpiredToken', 'message' => 'Token has expired' ], 400 ), AuthenticationException::class, false ],
		'401'             => [ fn () => Http::response( [ 'error' => 'AuthenticationRequired' ], 401 ), AuthenticationException::class, false ],
		'rate limited'    => [ fn () => Http::response( [ 'error' => 'RateLimitExceeded' ], 429, [ 'ratelimit-reset' => (string) ( time() + 120 ) ] ), RateLimitedException::class, true ],
		'invalid record'  => [ fn () => Http::response( [ 'error' => 'InvalidRequest', 'message' => 'Invalid app.bsky.feed.post record: Record/text must not be longer than 300 graphemes' ], 400 ), RejectedException::class, false ],
	] );

	it( 'keeps the PDS\'s own error text and the rate-limit reset', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => $this->notFound,
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::sequence()
				->push( [ 'error' => 'InvalidRequest', 'message' => "Record/text\nmust not be longer than 300 graphemes" ], 400 )
				->push( [ 'error' => 'RateLimitExceeded' ], 429, [ 'ratelimit-reset' => (string) ( time() + 120 ) ] ),
		] );

		$invalid = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );
		$limited = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $invalid->getMessage() )->toBe( 'pds.example refused the request (HTTP 400): InvalidRequest: Record/text must not be longer than 300 graphemes' )
			->and( $invalid->context['xrpc_error'] )->toBe( 'InvalidRequest' )
			->and( $limited->retryAfter )->toBeGreaterThan( 110 )->toBeLessThanOrEqual( 120 );
	} );

	it( 'refuses a PDS on a private address as a non-retryable rejection', function (): void {
		Http::fake();

		$payload   = BlueskyAuthPayload::fromSession( Bluesky::DID, 'https://internal.example', 'pw', Bluesky::accessJwt(), Bluesky::refreshJwt() );
		$exception = ( $this->failure )( fn () => ( $this->client )( ( $this->account )( $payload ) )->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( $exception->context['reason'] )->toBe( 'private_address' );

		Http::assertNothingSent();
	} );

	it( 'retries a post when the PDS host does not resolve', function (): void {
		Http::fake();

		$payload   = BlueskyAuthPayload::fromSession( Bluesky::DID, 'https://flaky.example', 'pw', Bluesky::accessJwt(), Bluesky::refreshJwt() );
		$exception = ( $this->failure )( fn () => ( $this->client )( ( $this->account )( $payload ) )->publish( new PublishRequest( $this->key, 'Hello' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->context['reason'] )->toBe( UnsafeRequestException::UNRESOLVABLE_HOST );

		Http::assertNothingSent();
	} );
} );

describe( 'deleting and reading', function (): void {
	it( 'deletes a post by its record key, and treats a missing one as deleted', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.repo.deleteRecord' => Http::sequence()->push( [ 'commit' => [] ] )->push( [ 'error' => 'RecordNotFound' ], 400 ) ] );

		$post = new PostReference( 'at://' . Bluesky::DID . '/app.bsky.feed.post/3kdel' );

		( $this->client )()->delete( $post );
		( $this->client )()->delete( $post );

		expect( ( $this->sent )( 'com.atproto.repo.deleteRecord' )[0]->data() )->toBe( [ 'repo' => Bluesky::DID, 'collection' => 'app.bsky.feed.post', 'rkey' => '3kdel' ] );
	} );

	it( 'refuses to delete a post from another repo', function (): void {
		Http::fake();

		expect( ( $this->failure )( fn () => ( $this->client )()->delete( new PostReference( 'at://did:plc:aaaaaaaaaaaaaaaaaaaaaaaa/app.bsky.feed.post/3k' ) ) ) )->toBeInstanceOf( RejectedException::class );

		Http::assertNothingSent();
	} );

	it( 'reads follower, following and post counts', function (): void {
		Http::fake( [ 'pds.example/xrpc/app.bsky.actor.getProfile*' => Http::response( [ 'did' => Bluesky::DID, 'followersCount' => 120, 'followsCount' => 80, 'postsCount' => 42 ] ) ] );

		$metrics = ( $this->client )()->fetchAccountMetrics();

		expect( [ $metrics->followers, $metrics->following, $metrics->posts ] )->toBe( [ 120, 80, 42 ] )
			->and( ( $this->sent )( 'app.bsky.actor.getProfile' )[0]->url() )->toEndWith( '?actor=' . rawurlencode( Bluesky::DID ) );
	} );

	it( 'reads post metrics 25 URIs a call, leaving out deleted posts', function (): void {
		$uris = array_map( fn ( int $i ): string => 'at://' . Bluesky::DID . '/app.bsky.feed.post/3k' . $i, range( 1, 30 ) );

		Http::fake( [ 'pds.example/xrpc/app.bsky.feed.getPosts*' => function ( Request $request ): mixed {
			parse_str( (string) parse_url( $request->url(), PHP_URL_QUERY ), $query );
			preg_match_all( '/uris=([^&]+)/', $request->url(), $matches );

			$posts = array_map( fn ( string $uri ): array => [ 'uri' => rawurldecode( $uri ), 'likeCount' => 3, 'repostCount' => 2, 'replyCount' => 1, 'quoteCount' => 0 ], array_slice( $matches[1], 1 ) );

			return Http::response( [ 'posts' => $posts ] );
		} ] );

		$metrics = ( $this->client )()->fetchPostMetrics( array_map( fn ( string $uri ): PostReference => new PostReference( $uri ), [ ...$uris, $uris[0], 'not-a-uri' ] ) );
		$calls   = ( $this->sent )( 'app.bsky.feed.getPosts' );

		expect( $calls )->toHaveCount( 2 )
			->and( substr_count( $calls[0]->url(), 'uris=' ) )->toBe( 25 )
			->and( substr_count( $calls[1]->url(), 'uris=' ) )->toBe( 5 )
			->and( $metrics )->toHaveCount( 28 )
			->and( $metrics )->not->toHaveKey( $uris[0] )
			->and( $metrics[ $uris[1] ]->likes )->toBe( 3 )
			->and( $metrics[ $uris[1] ]->quotes )->toBe( 0 )
			->and( $metrics[ $uris[1] ]->notes )->toBeNull();
	} );

	it( 'verifies the session and reads the profile', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.getSession' => Http::response( [ 'did' => Bluesky::DID, 'handle' => Bluesky::HANDLE ] ),
			'pds.example/xrpc/app.bsky.actor.getProfile*'    => Http::response( [ 'did' => Bluesky::DID, 'displayName' => 'Alice', 'avatar' => 'https://cdn.example/a.jpg' ] ),
			'plc.directory/*'                                => Http::response( Bluesky::didDocument() ),
		] );

		$profile = ( $this->client )()->verifyAuth();

		expect( $profile->externalId )->toBe( Bluesky::DID )
			->and( $profile->handle )->toBe( '@alice.example.com' )
			->and( $profile->displayName )->toBe( 'Alice' )
			->and( $profile->profileUrl )->toBe( 'https://bsky.app/profile/alice.example.com' )
			->and( $profile->metadata )->toBe( [ 'did' => Bluesky::DID, 'pds_url' => Bluesky::PDS ] );
	} );

	it( 'reports only a handle verified both ways, not whatever the PDS claims', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.getSession' => Http::response( [ 'did' => Bluesky::DID, 'handle' => 'whitehouse.gov' ] ),
			'pds.example/xrpc/app.bsky.actor.getProfile*'    => Http::response( [ 'did' => Bluesky::DID ] ),
			'plc.directory/*'                                => Http::response( Bluesky::didDocument( handles: [ 'whitehouse.gov' ] ) ),
			'whitehouse.gov/*'                               => Http::response( 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa' ),
		] );

		$this->app->instance( HostResolver::class, new StaticHostResolver( [ ...Bluesky::HOSTS, 'whitehouse.gov' => [ '203.0.114.30' ] ] ) );

		$profile = ( $this->client )()->verifyAuth();

		expect( $profile->handle )->toBeNull()
			->and( $profile->profileUrl )->toBe( 'https://bsky.app/profile/' . Bluesky::DID );
	} );

	it( 'refuses a session for another account', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.getSession' => Http::response( [ 'did' => 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa', 'handle' => 'x.example.com' ] ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->verifyAuth() ) )->toBeInstanceOf( AuthenticationException::class );
	} );

	it( 'refuses a session the PDS reports as not active', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.getSession' => Http::response( [ 'did' => Bluesky::DID, 'handle' => Bluesky::HANDLE, 'active' => false, 'status' => 'suspended' ] ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->verifyAuth() );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->context['xrpc_error'] )->toBe( 'AccountInactive' )
			->and( $exception->context['status'] )->toBe( 'suspended' )
			->and( $exception->getMessage() )->toBe( __( 'The Bluesky account is suspended or taken down on :host.', [ 'host' => 'pds.example' ] ) );
	} );
} );

describe( 'refreshing', function (): void {
	it( 'refreshes the session with the refresh JWT', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( Bluesky::session() ) ] );

		$stored = Bluesky::payload();
		$fresh  = ( $this->client )( ( $this->account )( $stored ) )->refreshAuth();

		expect( $fresh )->toBeInstanceOf( BlueskyAuthPayload::class )
			->and( $fresh->refreshJwt )->not->toBe( $stored->refreshJwt )
			->and( $fresh->appPassword )->toBe( $stored->appPassword );

		Http::assertSentCount( 1 );
	} );

	it( 'starts a new session from the app password when the refresh JWT has lapsed, on the PDS the DID now names', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ),
			'plc.directory/*'                                    => Http::response( Bluesky::didDocument( pds: 'https://pds2.example' ) ),
			'pds2.example/xrpc/com.atproto.server.createSession' => Http::response( Bluesky::session() ),
		] );

		$fresh = ( $this->client )()->refreshAuth();

		expect( $fresh->pdsUrl )->toBe( 'https://pds2.example' )
			->and( $fresh->appPassword )->toBe( 'abcd-efgh-ijkl-mnop' );

		Http::assertSent( fn ( Request $request ): bool => str_contains( $request->url(), 'pds2.example/xrpc/com.atproto.server.createSession' ) && 'abcd-efgh-ijkl-mnop' === $request->data()['password'] );
	} );

	it( 'follows a did:plc account to its new PDS when the old PDS reports it inactive', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ ...Bluesky::session(), 'active' => false, 'status' => 'deactivated' ] ),
			'pds.example/xrpc/com.atproto.server.deleteSession'  => Http::response( [] ),
			'plc.directory/*'                                    => Http::response( Bluesky::didDocument( pds: 'https://pds2.example' ) ),
			'pds2.example/xrpc/com.atproto.server.createSession' => Http::response( Bluesky::session() ),
		] );

		$fresh = ( $this->client )()->refreshAuth();

		expect( $fresh->pdsUrl )->toBe( 'https://pds2.example' );
	} );

	it( 'asks for a reconnect when the account is inactive and has not moved', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ ...Bluesky::session(), 'active' => false, 'status' => 'deactivated' ] ),
			'pds.example/xrpc/com.atproto.server.createSession'  => Http::response( [ ...Bluesky::session(), 'active' => false, 'status' => 'deactivated' ] ),
			'pds.example/xrpc/com.atproto.server.deleteSession'  => Http::response( [] ),
			'plc.directory/*'                                    => Http::response( Bluesky::didDocument() ),
		] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->refreshAuth() );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->operation )->toBe( 'refreshAuth' )
			->and( $exception->context['status'] )->toBe( 'deactivated' );
	} );

	it( 'does not send the app password to a new PDS named by a did:web document', function (): void {
		Http::fake( [
			'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ),
			'web.example/.well-known/did.json'                   => Http::response( Bluesky::didDocument( 'did:web:web.example', pds: 'https://pds2.example' ) ),
			'alice.example.com/*'                                => Http::response( '', 404 ),
		] );

		$payload   = BlueskyAuthPayload::fromSession( 'did:web:web.example', Bluesky::PDS, 'abcd-efgh-ijkl-mnop', Bluesky::accessJwt(), Bluesky::refreshJwt() );
		$exception = ( $this->failure )( fn () => ( $this->client )( ( $this->account )( $payload ) )->refreshAuth() );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->getMessage() )->toContain( 'Reconnect' );

		Http::assertNotSent( fn ( Request $request ): bool => str_contains( $request->url(), 'createSession' ) );
	} );

	it( 'gives up when the refresh JWT has lapsed and there is no app password', function (): void {
		Http::fake( [ 'pds.example/xrpc/com.atproto.server.refreshSession' => Http::response( [ 'error' => 'ExpiredToken' ], 400 ) ] );

		$account = ( $this->account )( Bluesky::payload( appPassword: '' ) );

		expect( ( $this->failure )( fn () => ( $this->client )( $account )->refreshAuth() ) )->toBeInstanceOf( AuthenticationException::class );

		Http::assertSentCount( 1 );
	} );
} );
