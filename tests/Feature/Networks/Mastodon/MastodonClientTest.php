<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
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
use ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonClient;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonDriver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonMediaUploader;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->resolver = new StaticHostResolver( [
		'mastodon.example' => [ '203.0.114.10' ],
		'internal.example' => [ '10.0.0.5' ],
	] );

	$this->app->instance( HostResolver::class, $this->resolver );

	Http::preventStrayRequests();
	Sleep::fake();

	$this->account = fn ( array $attributes = [], ?MastodonAuthPayload $auth = null ): SocialAccount => SocialAccount::factory()->create( [
		'network'      => Network::MASTODON,
		'instance_url' => 'https://mastodon.example',
		'auth'         => $auth ?? new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token-123', 'Bearer', 'read write' ),
		...$attributes,
	] );

	$this->client = fn ( ?SocialAccount $account = null ): MastodonClient => app( NetworkRegistry::class )->driver( Network::MASTODON )->client( $account ?? ( $this->account )() );

	$this->failure = function ( callable $callback ): NetworkException {
		try {
			$callback();
		} catch ( NetworkException $exception ) {
			return $exception;
		}

		throw new RuntimeException( 'Expected a NetworkException.' );
	};

	$this->image = function ( ?string $alt = 'A red square' ): PreparedMedia {
		$path = tempnam( sys_get_temp_dir(), 'masto' );
		file_put_contents( $path, 'fake-image-bytes' );

		return new PreparedMedia( $path, 'image/png', $alt, 10, 10, 16 );
	};
} );

function mastodonStatus( string $id = '111', array $extra = [] ): array
{
	return [
		'id'         => $id,
		'url'        => 'https://mastodon.example/@jacob/' . $id,
		'uri'        => 'https://mastodon.example/users/jacob/statuses/' . $id,
		'created_at' => '2026-12-15T10:00:00.000Z',
		...$extra,
	];
}

describe( 'driver', function (): void {
	it( 'is registered for the mastodon key and builds a threaded client', function (): void {
		$driver = app( NetworkRegistry::class )->driver( Network::MASTODON );

		expect( $driver )->toBeInstanceOf( MastodonDriver::class )
			->and( $driver->label() )->toBe( 'Mastodon' )
			->and( $driver->authPayloadClass() )->toBe( MastodonAuthPayload::class )
			->and( ( $this->client )() )->toBeInstanceOf( SupportsThreads::class );
	} );

	it( 'reads capabilities from the account\'s cached instance limits', function (): void {
		$driver  = app( NetworkRegistry::class )->driver( Network::MASTODON );
		$account = ( $this->account )( [ 'metadata' => [ 'instance_limits' => [ 'max_characters' => 5000, 'supported_mime_types' => [ 'image/png' ] ] ] ] );

		expect( $driver->capabilities( $account )->text->maxLength )->toBe( 5000 )
			->and( $driver->capabilities( $account )->media->images->mimeTypes )->toBe( [ 'image/png' ] )
			->and( $driver->capabilities()->media->altText->maxLength )->toBe( 1500 );
	} );

	it( 'stores the payload encrypted and keys the grant by instance host and account id', function (): void {
		$account = ( $this->account )();
		$fresh   = SocialAccount::query()->findOrFail( $account->getKey() );

		expect( $fresh->auth )->toBeInstanceOf( MastodonAuthPayload::class )
			->and( $fresh->auth->accessToken )->toBe( 'token-123' )
			->and( $fresh->auth->credentialKey() )->toBe( 'mastodon:mastodon.example:109' )
			->and( $fresh->auth->expiresAt() )->toBeNull()
			->and( $fresh->getRawOriginal( 'auth' ) )->not->toContain( 'token-123' );
	} );
} );

describe( 'publishing', function (): void {
	it( 'posts a status with the segment\'s idempotency key', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus() ) ] );

		$published = ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hello fediverse' ) );

		expect( $published->reference->id )->toBe( '111' )
			->and( $published->reference->url )->toBe( 'https://mastodon.example/@jacob/111' )
			->and( $published->publishedAt->equalTo( CarbonImmutable::parse( '2026-12-15T10:00:00Z' ) ) )->toBeTrue();

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
			&& 'https://mastodon.example/api/v1/statuses' === $request->url()
			&& 'key-1' === $request->header( 'Idempotency-Key' )[0]
			&& 'Bearer token-123' === $request->header( 'Authorization' )[0]
			&& [ 'status' => 'Hello fediverse' ] === $request->data() );
	} );

	it( 'drops a non-http status url and falls back to an http uri', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'id' => '1', 'url' => 'javascript:alert(1)', 'uri' => 'https://mastodon.example/users/a/statuses/1' ] ) ] );

		$published = ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) );

		expect( $published->reference->url )->toBe( 'https://mastodon.example/users/a/statuses/1' );
	} );

	it( 'leaves the post url empty when neither the status url nor uri is http', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'id' => '1', 'url' => 'javascript:alert(1)', 'uri' => 'tag:mastodon.example,2026:objectId=1' ] ) ] );

		$published = ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) );

		expect( $published->reference->id )->toBe( '1' )
			->and( $published->reference->url )->toBeNull();
	} );

	it( 'replies to the parent status in a thread', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus( '113' ) ) ] );

		$reply = ( $this->client )()->publishReply(
			new PublishRequest( 'key-2', 'Second', position: 2 ),
			new ReplyContext( new PostReference( '111' ), new PostReference( '112' ) ),
		);

		expect( $reply->reference->id )->toBe( '113' );

		Http::assertSent( fn ( Request $request ): bool => '112' === ( $request->data()['in_reply_to_id'] ?? null ) );
	} );

	it( 'ignores the link card, leaving the preview to Mastodon', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus() ) ] );

		( $this->client )()->publish( new PublishRequest( 'key-1', 'Read https://example.com', link: new ArtisanPackUI\SocialMedia\Networks\Data\LinkCard( 'https://example.com', 'Title' ) ) );

		Http::assertSent( fn ( Request $request ): bool => [ 'status' => 'Read https://example.com' ] === $request->data() );
	} );

	it( 'falls back to the status uri and to now when fields are missing', function (): void {
		$this->freezeTime();
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'id' => 7, 'uri' => 'https://mastodon.example/s/7', 'created_at' => 'tomorrow' ] ) ] );

		$published = ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) );

		expect( $published->reference->id )->toBe( '7' )
			->and( $published->reference->url )->toBe( 'https://mastodon.example/s/7' )
			->and( $published->publishedAt->equalTo( CarbonImmutable::now() ) )->toBeTrue();
	} );

	it( 'treats a success without an id as ambiguous', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'ok' => true ] ) ] );

		expect( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) )->toThrow( AmbiguousException::class );
	} );

	it( 'treats an unreadable success body as ambiguous', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( '<html>', 200 ) ] );

		expect( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) )->toThrow( AmbiguousException::class );
	} );
} );

describe( 'media', function (): void {
	it( 'uploads media with alt text before posting', function (): void {
		Http::fake( [
			'mastodon.example/api/v2/media'    => Http::response( [ 'id' => 'm1', 'url' => 'https://files.example/m1.png' ] ),
			'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus() ),
		] );

		( $this->client )()->publish( new PublishRequest( 'key-1', '', [ ( $this->image )() ] ) );

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/api/v2/media' )
			&& str_contains( $request->body(), 'name="description"' )
			&& str_contains( $request->body(), 'A red square' )
			&& str_contains( $request->body(), 'fake-image-bytes' )
			&& str_contains( $request->body(), 'Content-Type: image/png' ) );
		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/api/v1/statuses' )
			&& [ 'media_ids' => [ 'm1' ] ] === $request->data() );
		Sleep::assertNeverSlept();
	} );

	it( 'leaves out an empty description', function (): void {
		Http::fake( [
			'mastodon.example/api/v2/media'    => Http::response( [ 'id' => 'm1', 'url' => 'https://files.example/m1.png' ] ),
			'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus() ),
		] );

		( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ ( $this->image )( '  ' ) ] ) );

		Http::assertSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/api/v2/media' ) && ! str_contains( $request->body(), 'name="description"' ) );
	} );

	it( 'polls a 202 upload until it is processed', function (): void {
		Http::fake( [
			'mastodon.example/api/v2/media'    => Http::response( [ 'id' => 'm1', 'url' => null ], 202 ),
			'mastodon.example/api/v1/media/m1' => Http::sequence()
				->push( [ 'id' => 'm1', 'url' => null ], 206 )
				->push( [ 'id' => 'm1', 'url' => null ], 206 )
				->push( [ 'id' => 'm1', 'url' => 'https://files.example/m1.png' ] ),
			'mastodon.example/api/v1/statuses' => Http::response( mastodonStatus() ),
		] );

		( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ ( $this->image )() ] ) );

		Sleep::assertSleptTimes( 3 );
		Http::assertSentCount( 5 );
	} );

	it( 'gives up polling after the bounded wait, as a retryable rejection', function (): void {
		Http::fake( [
			'mastodon.example/api/v2/media'    => Http::response( [ 'id' => 'm1', 'url' => null ], 202 ),
			'mastodon.example/api/v1/media/m1' => Http::response( [ 'id' => 'm1', 'url' => null ], 206 ),
		] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ ( $this->image )() ] ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->operation )->toBe( 'uploadMedia' );

		Sleep::assertSleptTimes( MastodonMediaUploader::MAX_WAIT_SECONDS * 1000 / MastodonMediaUploader::POLL_INTERVAL_MILLISECONDS );
		Http::assertNotSent( fn ( Request $request ): bool => str_ends_with( $request->url(), '/api/v1/statuses' ) );
	} );

	it( 'stops polling at the wall-clock deadline when the instance is slow to answer', function (): void {
		$this->freezeTime();
		Sleep::fake( syncWithCarbon: true );

		$polls = 0;

		Http::fake( [
			'mastodon.example/api/v2/media'    => Http::response( [ 'id' => 'm1', 'url' => null ], 202 ),
			'mastodon.example/api/v1/media/m1' => function () use ( &$polls ) {
				$polls++;
				$this->travel( 12 )->seconds();

				return Http::response( [ 'id' => 'm1', 'url' => null ], 206 );
			},
		] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ ( $this->image )() ] ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $polls )->toBe( 3 );
	} );

	it( 'never treats an upload failure as ambiguous', function ( Closure $response, bool $retryable ): void {
		Http::fake( [ 'mastodon.example/api/v2/media' => $response ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ ( $this->image )() ] ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBe( $retryable );
	} )->with( [
		'server error'      => [ fn () => Http::response( [ 'error' => 'boom' ], 500 ), true ],
		'connection failed' => [ fn () => Http::failedConnection(), true ],
		'unreadable body'   => [ fn () => Http::response( 'nope', 200 ), true ],
		'missing id'        => [ fn () => Http::response( [ 'url' => 'x' ], 200 ), true ],
		'unsupported file'  => [ fn () => Http::response( [ 'error' => 'Validation failed: File content type is invalid' ], 422 ), false ],
	] );

	it( 'refuses a file it cannot read without calling the instance', function (): void {
		Http::fake();

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi', [ new PreparedMedia( '/nonexistent/image.png', 'image/png', null, 1, 1, 1 ) ] ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse();

		Http::assertNothingSent();
	} );
} );

describe( 'error mapping', function (): void {
	it( 'treats a lost connection while posting as ambiguous', function ( Closure $fake ): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => $fake ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->network )->toBe( Network::MASTODON )
			->and( $exception->operation )->toBe( 'publish' );
	} )->with( [
		'read timeout' => fn () => Http::failedConnection( 'cURL error 28: Operation timed out after 20000 milliseconds with 0 bytes received' ),
		'reset'        => fn () => Http::failedConnection( 'cURL error 56: Recv failure: Connection reset by peer' ),
		'unknown'      => fn () => Http::failedConnection( 'Something broke' ),
	] );

	it( 'retries a post whose connection was never made', function ( Closure $fake ): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => $fake ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->network )->toBe( Network::MASTODON );
	} )->with( [
		'resolve failure' => fn () => Http::failedConnection(),
		'connect refused' => fn () => Http::failedConnection( 'cURL error 7: Failed to connect to mastodon.example port 443' ),
		'tls handshake'   => fn () => Http::failedConnection( 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' ),
		'connect timeout' => fn () => Http::failedConnection( 'cURL error 28: Connection timed out after 5001 milliseconds' ),
	] );

	it( 'retries a post whose deadline ran out before it was sent', function (): void {
		$this->app->instance( SafeHttp::class, new class( app( HttpFactory::class ), app( HostResolver::class ) ) extends SafeHttp {
			public function send( string $method, string $url, array $options = [] ): Response
			{
				throw new RequestNotSentException( 'The request to mastodon.example timed out before it was sent.' );
			}
		} );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'treats a lost connection on a read as a retryable rejection', function (): void {
		Http::fake( [ 'mastodon.example/*' => Http::failedConnection() ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->fetchAccountMetrics() );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'maps a server error on a post to ambiguous and on a read to retryable', function ( int $status ): void {
		Http::fake( [ 'mastodon.example/*' => Http::response( [ 'error' => 'Unavailable' ], $status ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) ) )->toBeInstanceOf( AmbiguousException::class );

		$read = ( $this->failure )( fn () => ( $this->client )()->verifyAuth() );

		expect( $read )->toBeInstanceOf( RejectedException::class )
			->and( $read->retryable )->toBeTrue()
			->and( $read->httpStatus )->toBe( $status );
	} )->with( [ 408, 500, 502, 503 ] );

	it( 'maps validation and permission errors to non-retryable rejections with the server\'s text', function ( int $status ): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'error' => 'Validation failed: Text character limit of 500 exceeded' ], $status ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( $exception->httpStatus )->toBe( $status )
			->and( $exception->getMessage() )->toContain( 'mastodon.example' )
			->and( $exception->getMessage() )->toContain( 'Text character limit of 500 exceeded' );
	} )->with( [ 400, 403, 404, 422 ] );

	it( 'treats an oversized response to a status post as ambiguous, since the post was sent', function (): void {
		config( [ 'social-media.http.max_response_bytes' => 100 ] );
		Http::fake( [ 'mastodon.example/*' => Http::response( mastodonStatus( '1', [ 'content' => str_repeat( 'x', 500 ) ] ) ) ] );

		$post = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );
		$read = ( $this->failure )( fn () => ( $this->client )()->fetchAccountMetrics() );

		expect( $post )->toBeInstanceOf( AmbiguousException::class )
			->and( $post->context['reason'] )->toBe( UnsafeRequestException::RESPONSE_TOO_LARGE )
			->and( $read )->toBeInstanceOf( RejectedException::class )
			->and( $read->retryable )->toBeFalse();
	} );

	it( 'keeps server error text on one line without control characters', function (): void {
		Http::fake( [ 'mastodon.example/*' => Http::response( [ 'error' => "Bad\n\tthing\u{0007} happened" ], 422 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception->context['error'] )->toBe( 'Bad thing happened' );
	} );

	it( 'maps a 401 to an authentication failure', function (): void {
		Http::fake( [ 'mastodon.example/*' => Http::response( [ 'error' => 'The access token is invalid' ], 401 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( AuthenticationException::class )
			->and( $exception->retryable )->toBeFalse();
	} );

	it( 'maps a 429 to a rate limit timed from X-RateLimit-Reset', function (): void {
		$this->freezeTime();
		CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15T10:00:00Z' ) );

		Http::fake( [ 'mastodon.example/*' => Http::response( [ 'error' => 'Too many requests' ], 429, [ 'X-RateLimit-Reset' => '2026-12-15T10:05:00.123456Z' ] ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryAfter )->toBe( 301 );
	} );

	it( 'refuses an instance on a private address with a non-retryable rejection naming only the host', function (): void {
		Http::fake();

		$account   = ( $this->account )( [ 'external_id' => '1@internal.example' ], new MastodonAuthPayload( 'https://internal.example', '1', 'c', 's', 't' ) );
		$exception = ( $this->failure )( fn () => ( $this->client )( $account )->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( $exception->getPrevious() )->toBeInstanceOf( UnsafeRequestException::class )
			->and( $exception->context['reason'] )->toBe( UnsafeRequestException::PRIVATE_ADDRESS )
			->and( $exception->getMessage() )->toContain( 'internal.example' )
			->and( $exception->getMessage() )->not->toContain( '/api/' );

		Http::assertNothingSent();
	} );

	it( 'retries a post when the instance host does not resolve', function (): void {
		Http::fake();

		$account   = ( $this->account )( [ 'external_id' => '1@flaky.example' ], new MastodonAuthPayload( 'https://flaky.example', '1', 'c', 's', 't' ) );
		$exception = ( $this->failure )( fn () => ( $this->client )( $account )->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->context['reason'] )->toBe( UnsafeRequestException::UNRESOLVABLE_HOST );

		Http::assertNothingSent();
	} );

	it( 'refuses an account without usable credentials as an authentication failure', function (): void {
		Http::fake();

		$account = ( $this->account )( [], new MastodonAuthPayload( 'https://mastodon.example', '109', 'c', 's', '' ) );

		expect( fn () => ( $this->client )( $account )->publish( new PublishRequest( 'key-1', 'Hi' ) ) )->toThrow( AuthenticationException::class )
			->and( fn () => ( $this->client )( $account )->refreshAuth() )->toThrow( AuthenticationException::class );

		Http::assertNothingSent();
	} );
} );

describe( 'other operations', function (): void {
	it( 'deletes a status, counting one that is already gone as deleted', function ( int $status ): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses/111' => Http::response( [], $status ) ] );

		( $this->client )()->delete( new PostReference( '111' ) );

		Http::assertSent( fn ( Request $request ): bool => 'DELETE' === $request->method() && str_ends_with( $request->url(), '/api/v1/statuses/111' ) );
	} )->with( [ 200, 404 ] );

	it( 'reports a failed delete as a rejection, never ambiguous', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses/111' => Http::response( [], 500 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->delete( new PostReference( '111' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'reads account metrics from verify_credentials', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'followers_count' => 42, 'following_count' => 7, 'statuses_count' => 1000 ] ) ] );

		$metrics = ( $this->client )()->fetchAccountMetrics();

		expect( $metrics->followers )->toBe( 42 )
			->and( $metrics->following )->toBe( 7 )
			->and( $metrics->posts )->toBe( 1000 );
	} );

	it( 'leaves counts the server does not report as null', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'followers_count' => 'many' ] ) ] );

		$metrics = ( $this->client )()->fetchAccountMetrics();

		expect( $metrics->followers )->toBeNull()
			->and( $metrics->following )->toBeNull();
	} );

	it( 'reads post metrics in one batch call, leaving out missing statuses', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses?*' => Http::response( [
			mastodonStatus( '1', [ 'favourites_count' => 5, 'reblogs_count' => 2, 'replies_count' => 1, 'quotes_count' => 3 ] ),
			mastodonStatus( '2', [ 'favourites_count' => 0, 'reblogs_count' => 0, 'replies_count' => 0 ] ),
		] ) ] );

		$metrics = ( $this->client )()->fetchPostMetrics( [ new PostReference( '1' ), new PostReference( '2' ), new PostReference( '3' ) ] );

		expect( array_map( 'strval', array_keys( $metrics ) ) )->toBe( [ '1', '2' ] )
			->and( $metrics['1']->likes )->toBe( 5 )
			->and( $metrics['1']->reposts )->toBe( 2 )
			->and( $metrics['1']->replies )->toBe( 1 )
			->and( $metrics['1']->quotes )->toBe( 3 )
			->and( $metrics['1']->notes )->toBeNull()
			->and( $metrics['2']->quotes )->toBeNull();

		Http::assertSentCount( 1 );
		Http::assertSent( fn ( Request $request ): bool => 'id[]=1&id[]=2&id[]=3' === urldecode( (string) parse_url( $request->url(), PHP_URL_QUERY ) ) );
	} );

	it( 'batches post metrics in chunks', function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses?*' => Http::response( [ mastodonStatus( '1' ) ] ) ] );

		$posts = array_map( fn ( int $id ): PostReference => new PostReference( (string) $id ), range( 1, MastodonClient::METRICS_BATCH_SIZE + 1 ) );

		expect( ( $this->client )()->fetchPostMetrics( $posts ) )->toHaveCount( 1 );

		Http::assertSentCount( 2 );
	} );

	it( 'falls back to one call per status when a batch comes back empty, as on Pleroma', function (): void {
		Http::fake( [
			'mastodon.example/api/v1/statuses?*' => Http::response( [] ),
			'mastodon.example/api/v1/statuses/1' => Http::response( mastodonStatus( '1', [ 'favourites_count' => 4 ] ) ),
		] );

		$metrics = ( $this->client )()->fetchPostMetrics( [ new PostReference( '1' ) ] );

		expect( $metrics['1']->likes )->toBe( 4 );
	} );

	it( 'keeps batching after a chunk whose statuses are all gone', function (): void {
		$size = MastodonClient::METRICS_BATCH_SIZE;

		Http::fake( function ( Request $request ) use ( $size ) {
			if ( 'id[]=' . ( $size + 1 ) === urldecode( (string) parse_url( $request->url(), PHP_URL_QUERY ) ) ) {
				return Http::response( [ mastodonStatus( (string) ( $size + 1 ), [ 'favourites_count' => 7 ] ) ] );
			}

			return str_contains( $request->url(), '?' ) ? Http::response( [] ) : Http::response( [ 'error' => 'Record not found' ], 404 );
		} );

		$posts   = array_map( fn ( int $id ): PostReference => new PostReference( (string) $id ), range( 1, $size + 1 ) );
		$metrics = ( $this->client )()->fetchPostMetrics( $posts );

		expect( array_map( 'strval', array_keys( $metrics ) ) )->toBe( [ (string) ( $size + 1 ) ] )
			->and( $metrics[ $size + 1 ]->likes )->toBe( 7 );

		Http::assertSent( fn ( Request $request ): bool => 'id[]=' . ( $size + 1 ) === urldecode( (string) parse_url( $request->url(), PHP_URL_QUERY ) ) );
		Http::assertSentCount( 1 + $size + 1 );
	} );

	it( 'stops batching once one-by-one reads find statuses an empty batch left out', function (): void {
		$size = MastodonClient::METRICS_BATCH_SIZE;

		Http::fake( function ( Request $request ) {
			return str_contains( $request->url(), '?' ) ? Http::response( [] ) : Http::response( mastodonStatus( basename( $request->url() ) ) );
		} );

		$posts   = array_map( fn ( int $id ): PostReference => new PostReference( (string) $id ), range( 1, $size + 1 ) );
		$metrics = ( $this->client )()->fetchPostMetrics( $posts );

		expect( $metrics )->toHaveCount( $size + 1 );

		Http::assertSentCount( 1 + $size + 1 );
		Http::assertNotSent( fn ( Request $request ): bool => str_contains( urldecode( $request->url() ), 'id[]=' . ( $size + 1 ) ) );
	} );

	it( 'falls back to one call per status on servers before 4.3', function (): void {
		Http::fake( [
			'mastodon.example/api/v1/statuses?*' => Http::response( [ 'error' => 'Record not found' ], 404 ),
			'mastodon.example/api/v1/statuses/1' => Http::response( mastodonStatus( '1', [ 'favourites_count' => 9 ] ) ),
			'mastodon.example/api/v1/statuses/2' => Http::response( [ 'error' => 'Record not found' ], 404 ),
		] );

		$metrics = ( $this->client )()->fetchPostMetrics( [ new PostReference( '1' ), new PostReference( '2' ) ] );

		expect( array_map( 'strval', array_keys( $metrics ) ) )->toBe( [ '1' ] )
			->and( $metrics['1']->likes )->toBe( 9 );
	} );

	it( 'makes no call for an empty metrics request', function (): void {
		Http::fake();

		expect( ( $this->client )()->fetchPostMetrics( [] ) )->toBe( [] );

		Http::assertNothingSent();
	} );

	it( 'verifies the token and returns the profile with fresh instance limits', function (): void {
		Http::fake( [
			'mastodon.example/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'username' => 'jacob', 'display_name' => 'Jacob', 'avatar' => 'https://files.example/a.png', 'url' => 'https://mastodon.example/@jacob' ] ),
			'mastodon.example/api/v2/instance'                    => Http::response( [ 'configuration' => [ 'statuses' => [ 'max_characters' => 1000 ] ] ] ),
		] );

		$profile = ( $this->client )()->verifyAuth();

		expect( $profile->externalId )->toBe( '109@mastodon.example' )
			->and( $profile->handle )->toBe( '@jacob@mastodon.example' )
			->and( $profile->displayName )->toBe( 'Jacob' )
			->and( $profile->avatarUrl )->toBe( 'https://files.example/a.png' )
			->and( $profile->profileUrl )->toBe( 'https://mastodon.example/@jacob' )
			->and( $profile->metadata )->toBe( [ 'instance_limits' => [ 'max_characters' => 1000 ] ] );
	} );

	it( 'builds the verified handle from the instance domain on split-domain instances', function (): void {
		$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'social.example.com' => [ '203.0.114.11' ] ] ) );

		Http::fake( [
			'social.example.com/api/v1/accounts/verify_credentials' => Http::response( [ 'id' => '109', 'username' => 'jacob' ] ),
			'social.example.com/api/v2/instance'                    => Http::response( [ 'domain' => 'example.com' ] ),
		] );

		$account = ( $this->account )( [ 'external_id' => '109@social.example.com', 'instance_url' => 'https://social.example.com' ], new MastodonAuthPayload( 'https://social.example.com', '109', 'c', 's', 't' ) );
		$profile = ( $this->client )( $account )->verifyAuth();

		expect( $profile->handle )->toBe( '@jacob@example.com' )
			->and( $profile->externalId )->toBe( '109@social.example.com' );
	} );

	it( 'returns the stored payload unchanged on refresh, since tokens do not expire', function (): void {
		Http::fake();

		$account = ( $this->account )();

		expect( ( $this->client )( $account )->refreshAuth() )->toEqual( $account->auth );

		Http::assertNothingSent();
	} );

	it( 'deduplicates retries for an hour', function (): void {
		$client = ( $this->client )();
		$first  = CarbonImmutable::parse( '2026-12-15T10:00:00Z' );

		expect( $client->idempotency()->seconds )->toBe( 3600 )
			->and( $client->idempotency()->covers( $first, $first->addMinutes( 59 ) ) )->toBeTrue()
			->and( $client->idempotency()->covers( $first, $first->addMinutes( 60 ) ) )->toBeFalse();
	} );
} );
