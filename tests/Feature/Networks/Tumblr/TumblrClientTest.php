<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\LinkCard;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrApi;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrClient;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrDriver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( [ 'api.tumblr.com' => [ '203.0.114.80' ] ] ) );

	Http::preventStrayRequests();
	CarbonImmutable::setTestNow( CarbonImmutable::parse( '2026-12-15 12:00:00', 'UTC' ) );

	$this->account = fn ( array $attributes = [], ?TumblrAuthPayload $auth = null ): SocialAccount => SocialAccount::factory()->create( [
		'network'     => Network::TUMBLR,
		'external_id' => 't:main',
		'handle'      => 'jacob',
		'metadata'    => [ 'blog_name' => 'jacob', 'user_name' => 'jacob', 'primary' => true ],
		'auth'        => $auth ?? new TumblrAuthPayload( 'consumer-key', 'consumer-secret', 'access-1', 'refresh-1', 1765802520, 'basic write offline_access', 'jacob', grantId: 't:main' ),
		...$attributes,
	] );

	$this->client = fn ( ?SocialAccount $account = null ): TumblrClient => app( NetworkRegistry::class )->driver( Network::TUMBLR )->client( $account ?? ( $this->account )() );

	$this->failure = function ( callable $callback ): NetworkException {
		try {
			$callback();
		} catch ( NetworkException $exception ) {
			return $exception;
		}

		throw new RuntimeException( 'Expected a NetworkException.' );
	};

	$this->image = function ( ?string $alt = 'A red square', string $mime = 'image/png' ): PreparedMedia {
		$path = tempnam( sys_get_temp_dir(), 'tumblr' );
		file_put_contents( $path, 'fake-image-bytes' );

		return new PreparedMedia( $path, $mime, $alt, 640, 480, 16 );
	};
} );

afterEach( function (): void {
	CarbonImmutable::setTestNow();
} );

function tumblrCreated( string $id = '7654321098765432' ): array
{
	return [ 'meta' => [ 'status' => 201, 'msg' => 'Created' ], 'response' => [ 'id' => $id ] ];
}

function tumblrError( int $status, int $code, string $title ): array
{
	return [ 'meta' => [ 'status' => $status, 'msg' => 'Error' ], 'errors' => [ [ 'title' => $title, 'code' => $code ] ] ];
}

function tumblrPosts( array $posts ): array
{
	return [ 'meta' => [ 'status' => 200, 'msg' => 'OK' ], 'response' => [ 'posts' => $posts ] ];
}

/**
 * Splits a recorded multipart request into its parts, keyed by field name.
 *
 * @return array<string, array{headers: string, body: string}>
 */
function tumblrMultipartParts( Request $request ): array
{
	preg_match( '/boundary=("?)([^";]+)\1/', $request->header( 'Content-Type' )[0], $matches );

	$parts = [];

	foreach ( explode( '--' . $matches[2], $request->body() ) as $chunk ) {
		if ( ! str_contains( $chunk, "\r\n\r\n" ) ) {
			continue;
		}

		[ $headers, $body ] = explode( "\r\n\r\n", ltrim( $chunk, "\r\n" ), 2 );
		preg_match( '/name="([^"]+)"/', $headers, $name );

		$parts[ $name[1] ] = [ 'headers' => $headers, 'body' => substr( $body, 0, -2 ) ];
	}

	return $parts;
}

describe( 'driver', function (): void {
	it( 'is registered for the tumblr key and builds a client without threads or idempotency', function (): void {
		$driver = app( NetworkRegistry::class )->driver( Network::TUMBLR );
		$client = ( $this->client )();

		expect( $driver )->toBeInstanceOf( TumblrDriver::class )
			->and( $driver->label() )->toBe( 'Tumblr' )
			->and( $driver->authPayloadClass() )->toBe( TumblrAuthPayload::class )
			->and( $driver->capabilities()->supports( Feature::THREADS ) )->toBeFalse()
			->and( $driver->capabilities()->media->maxItems )->toBe( 30 )
			->and( $client )->not->toBeInstanceOf( SupportsThreads::class )
			->and( $client->idempotency()->covers( CarbonImmutable::now(), CarbonImmutable::now() ) )->toBeFalse();
	} );

	it( 'stores the payload encrypted and keys the grant by the primary blog\'s UUID', function (): void {
		$fresh = SocialAccount::query()->findOrFail( ( $this->account )()->getKey() );

		expect( $fresh->auth )->toBeInstanceOf( TumblrAuthPayload::class )
			->and( $fresh->auth->refreshToken )->toBe( 'refresh-1' )
			->and( $fresh->auth->credentialKey() )->toBe( 'tumblr:consumer-key:t:main' )
			->and( $fresh->auth->expiresAt()?->getTimestamp() )->toBe( 1765802520 )
			->and( $fresh->getRawOriginal( 'auth' ) )->not->toContain( 'refresh-1' );
	} );
} );

describe( 'publishing', function (): void {
	it( 'posts one NPF text block per line to the blog by its UUID', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/blog/t:main/posts' => Http::response( tumblrCreated(), 201 ) ] );

		$published = ( $this->client )()->publish( new PublishRequest( 'key-1', "\n\nFirst line\n\nThird line ✨\r\n\n" ) );

		expect( $published->reference->id )->toBe( '7654321098765432' )
			->and( $published->reference->url )->toBe( 'https://www.tumblr.com/jacob/7654321098765432' )
			->and( $published->publishedAt->equalTo( CarbonImmutable::now() ) )->toBeTrue();

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
			&& 'https://api.tumblr.com/v2/blog/t:main/posts' === $request->url()
			&& 'Bearer access-1' === $request->header( 'Authorization' )[0]
			&& 'application/json' === $request->header( 'Content-Type' )[0]
			&& [
				'content' => [
					[ 'type' => 'text', 'text' => 'First line' ],
					[ 'type' => 'text', 'text' => '' ],
					[ 'type' => 'text', 'text' => 'Third line ✨' ],
				],
				'state' => 'published',
			] === json_decode( $request->body(), true ) );
	} );

	it( 'leaves the URL out when the blog name is unknown', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrCreated(), 201 ) ] );

		$published = ( $this->client )( ( $this->account )( [ 'handle' => null, 'metadata' => [] ] ) )->publish( new PublishRequest( 'key-1', 'Hi' ) );

		expect( $published->reference->url )->toBeNull();
	} );

	it( 'sends images in a multipart request after the JSON, with alt text in each image block', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/blog/t:main/posts' => Http::response( tumblrCreated(), 201 ) ] );

		$first  = ( $this->image )();
		$second = ( $this->image )( '  ', 'image/jpeg' );

		( $this->client )()->publish( new PublishRequest( 'key-1', 'Look', [ $first, $second ] ) );

		$request = Http::recorded()[0][0];
		$parts   = tumblrMultipartParts( $request );

		expect( array_keys( $parts ) )->toBe( [ 'json', 'image-0', 'image-1' ] )
			->and( $parts['json']['headers'] )->toContain( 'Content-Type: application/json' )
			->and( $parts['image-0']['headers'] )->toContain( 'Content-Type: image/png' )
			->and( $parts['image-0']['headers'] )->toContain( 'filename="' . basename( $first->path ) . '"' )
			->and( $parts['image-0']['body'] )->toBe( 'fake-image-bytes' )
			->and( $parts['image-1']['headers'] )->toContain( 'Content-Type: image/jpeg' )
			->and( json_decode( $parts['json']['body'], true ) )->toBe( [
				'content' => [
					[ 'type' => 'text', 'text' => 'Look' ],
					[
						'type'     => 'image',
						'media'    => [ [ 'type' => 'image/png', 'identifier' => 'image-0', 'width' => 640, 'height' => 480 ] ],
						'alt_text' => 'A red square',
					],
					[
						'type'  => 'image',
						'media' => [ [ 'type' => 'image/jpeg', 'identifier' => 'image-1', 'width' => 640, 'height' => 480 ] ],
					],
				],
				'state' => 'published',
			] );
	} );

	it( 'posts images alone when the body is empty', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrCreated(), 201 ) ] );

		( $this->client )()->publish( new PublishRequest( 'key-1', '', [ ( $this->image )() ] ) );

		$content = json_decode( tumblrMultipartParts( Http::recorded()[0][0] )['json']['body'], true )['content'];

		expect( array_column( $content, 'type' ) )->toBe( [ 'image' ] );
	} );

	it( 'adds the link card as a link block, leaving out empty fields so Tumblr fills them', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrCreated(), 201 ) ] );

		( $this->client )()->publish( new PublishRequest( 'key-1', 'Read this', [], new LinkCard( 'https://example.com/post', 'A post', null ) ) );

		expect( json_decode( Http::recorded()[0][0]->body(), true )['content'][1] )
			->toBe( [ 'type' => 'link', 'url' => 'https://example.com/post', 'title' => 'A post' ] );
	} );

	it( 'refuses an image it cannot read without calling Tumblr', function (): void {
		$exception = ( $this->failure )( fn () => ( $this->client )()->publish(
			new PublishRequest( 'key-1', 'Hi', [ new PreparedMedia( '/nonexistent/image.png', 'image/png', null, 1, 1, 1 ) ] ),
		) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse();

		Http::assertNothingSent();
	} );

	it( 'treats a success without an id as ambiguous', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 201 ], 'response' => [] ], 201 ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) ) )
			->toBeInstanceOf( AmbiguousException::class );
	} );

	it( 'treats an unreadable success body as ambiguous', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( 'not json', 201 ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) ) )
			->toBeInstanceOf( AmbiguousException::class );
	} );
} );

describe( 'error mapping', function (): void {
	it( 'treats a connection that was never made as a retryable rejection, even for a post', function ( Closure $fake ): void {
		Http::fake( [ 'api.tumblr.com/*' => $fake ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->network )->toBe( Network::TUMBLR );
	} )->with( [
		'resolve failure (message)' => fn () => Http::failedConnection(),
		'connect refused'           => fn () => Http::failedConnection( 'cURL error 7: Failed to connect to api.tumblr.com port 443' ),
		'tls handshake'             => fn () => Http::failedConnection( 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' ),
		'connect timeout'           => fn () => Http::failedConnection( 'cURL error 28: Connection timed out after 5001 milliseconds' ),
	] );

	it( 'retries a post whose deadline ran out before it was sent', function (): void {
		$this->app->instance( SafeHttp::class, new class( app( HttpFactory::class ), app( HostResolver::class ) ) extends SafeHttp {
			public function send( string $method, string $url, array $options = [] ): Response
			{
				throw new RequestNotSentException( 'The request to api.tumblr.com timed out before it was sent.' );
			}
		} );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'treats a lost connection after sending a post as ambiguous', function ( Closure $fake ): void {
		Http::fake( [ 'api.tumblr.com/*' => $fake ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( AmbiguousException::class )
			->and( $exception->operation )->toBe( 'publish' );
	} )->with( [
		'read timeout' => fn () => Http::failedConnection( 'cURL error 28: Operation timed out after 20000 milliseconds with 0 bytes received' ),
		'reset'        => fn () => Http::failedConnection( 'cURL error 56: Recv failure: Connection reset by peer' ),
		'unknown'      => fn () => Http::failedConnection( 'Something broke' ),
	] );

	it( 'treats a lost connection on a read as a retryable rejection', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::failedConnection( 'cURL error 28: Operation timed out' ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->fetchAccountMetrics() );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'maps a server error on a post to ambiguous and on a read to retryable', function ( int $status ): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrError( $status, 8006, 'Upload error' ), $status ) ] );

		$client = ( $this->client )();
		$post   = ( $this->failure )( fn () => $client->publish( new PublishRequest( 'key-1', 'Hi' ) ) );
		$read   = ( $this->failure )( fn () => $client->fetchAccountMetrics() );

		expect( $post )->toBeInstanceOf( AmbiguousException::class )
			->and( $read )->toBeInstanceOf( RejectedException::class )
			->and( $read->retryable )->toBeTrue();
	} )->with( [ 408, 500, 502, 504 ] );

	it( 'treats 503, posting switched off, as retryable and never ambiguous', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 503, 'msg' => 'Service Unavailable' ] ], 503 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception )->not->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryable )->toBeTrue()
			->and( $exception->getMessage() )->toContain( 'Service Unavailable' );
	} );

	it( 'maps validation and permission errors to non-retryable rejections with Tumblr\'s text and code', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrError( 400, 8001, "'content' must be an array'" ), 400 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeFalse()
			->and( $exception->httpStatus )->toBe( 400 )
			->and( $exception->context )->toBe( [ 'error' => "'content' must be an array'", 'code' => 8001 ] )
			->and( $exception->getMessage() )->toBe( "Tumblr refused the request (HTTP 400): 'content' must be an array'" );
	} );

	it( 'maps the daily post and image caps to a rate limit until Tumblr\'s next midnight', function ( int $code, string $message ): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrError( 403, $code, 'Limit reached' ), 403 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryAt->toIso8601String() )->toBe( '2026-12-16T05:00:00+00:00' )
			->and( $exception->retryAfter )->toBe( 17 * 3600 )
			->and( $exception->context['code'] )->toBe( $code )
			->and( $exception->getMessage() )->toContain( $message );
	} )->with( [
		'posts'  => [ 8023, 'daily posting limit' ],
		'images' => [ 8004, 'daily image upload limit' ],
	] );

	it( 'resets the daily cap at midnight Eastern across daylight saving time', function (): void {
		expect( TumblrApi::nextDailyReset( CarbonImmutable::parse( '2026-07-01 03:00:00', 'UTC' ) )->toIso8601String() )->toBe( '2026-07-01T04:00:00+00:00' )
			->and( TumblrApi::nextDailyReset( CarbonImmutable::parse( '2026-07-01 05:00:00', 'UTC' ) )->toIso8601String() )->toBe( '2026-07-02T04:00:00+00:00' );
	} );

	it( 'keeps other 403s as non-retryable rejections', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrError( 403, 8022, 'Queue full' ), 403 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->not->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryable )->toBeFalse();
	} );

	it( 'maps a 429 to a rate limit timed from Retry-After', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 429, 'msg' => 'Limit Exceeded' ] ], 429, [ 'Retry-After' => '120' ] ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) );

		expect( $exception )->toBeInstanceOf( RateLimitedException::class )
			->and( $exception->retryAfter )->toBe( 120 );
	} );

	it( 'maps a 401 to an authentication failure', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 401, 'msg' => 'Unauthorized' ] ], 401 ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) ) )
			->toBeInstanceOf( AuthenticationException::class );
	} );

	it( 'keeps Tumblr\'s error text on one line and short', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'errors' => [ [ 'title' => 'Bad', 'detail' => "Line one\n\tline two " . str_repeat( 'x', 400 ) ] ] ], 400 ) ] );

		$error = ( $this->failure )( fn () => ( $this->client )()->publish( new PublishRequest( 'key-1', 'Hi' ) ) )->context['error'];

		expect( $error )->toStartWith( 'Line one line two x' )
			->and( mb_strlen( $error ) )->toBeLessThanOrEqual( TumblrApi::MAX_ERROR_LENGTH + 3 );
	} );

	it( 'refuses an account without usable credentials as an authentication failure', function (): void {
		$account = ( $this->account )( [], new TumblrAuthPayload( 'consumer-key', 'consumer-secret', '', '', null, '', 'jacob' ) );

		$client = ( $this->client )( $account );

		expect( ( $this->failure )( fn () => $client->publish( new PublishRequest( 'key-1', 'Hi' ) ) ) )
			->toBeInstanceOf( AuthenticationException::class )
			->and( ( $this->failure )( fn () => $client->refreshAuth() ) )
			->toBeInstanceOf( AuthenticationException::class );

		Http::assertNothingSent();
	} );
} );

describe( 'delete', function (): void {
	it( 'percent-encodes a blog id that is not a UUID, dots included', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 200 ] ] ) ] );

		( $this->client )( ( $this->account )( [ 'external_id' => '../user/info' ] ) )->delete( new PostReference( '1' ) );

		Http::assertSent( fn ( Request $request ): bool => 'https://api.tumblr.com/v2/blog/%2E%2E%2Fuser%2Finfo/post/delete' === $request->url() );
	} );

	it( 'deletes a post, counting one that is already gone as deleted', function ( int $status ): void {
		Http::fake( [ 'api.tumblr.com/v2/blog/t:main/post/delete' => Http::response( [ 'meta' => [ 'status' => $status ] ], $status ) ] );

		( $this->client )()->delete( new PostReference( '7654321098765432' ) );

		Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method() && [ 'id' => '7654321098765432' ] === $request->data() );
	} )->with( [ 200, 404 ] );

	it( 'reports a failed delete as a rejection, never ambiguous', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [], 500 ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->delete( new PostReference( '1' ) ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );
} );

describe( 'metrics', function (): void {
	it( 'reads the blog\'s follower count, leaving what Tumblr does not report as null', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/blog/t:main/followers*' => Http::response( [ 'meta' => [ 'status' => 200 ], 'response' => [ 'total_users' => 2684, 'users' => [] ] ] ) ] );

		$metrics = ( $this->client )()->fetchAccountMetrics();

		expect( $metrics->followers )->toBe( 2684 )
			->and( $metrics->following )->toBeNull()
			->and( $metrics->posts )->toBeNull();

		Http::assertSent( fn ( Request $request ): bool => 'https://api.tumblr.com/v2/blog/t:main/followers?limit=1' === $request->url() );
	} );

	it( 'matches note counts from recent pages, then looks up the rest one at a time', function (): void {
		$page = array_map( fn ( int $n ): array => [ 'id' => 1000 + $n, 'id_string' => (string) ( 1000 + $n ), 'note_count' => $n ], range( 0, 19 ) );

		Http::fake( function ( Request $request ) use ( $page ) {
			parse_str( (string) parse_url( $request->url(), PHP_URL_QUERY ), $query );

			return match ( true ) {
				'0' === ( $query['offset'] ?? null )  => Http::response( tumblrPosts( $page ) ),
				'20' === ( $query['offset'] ?? null ) => Http::response( tumblrPosts( [ [ 'id_string' => '2000', 'note_count' => 7 ] ] ) ),
				'9000' === ( $query['id'] ?? null )   => Http::response( tumblrPosts( [ [ 'id' => 9000, 'note_count' => 42 ] ] ) ),
				default                               => Http::response( tumblrError( 404, 0, 'Not Found' ), 404 ),
			};
		} );

		$metrics = ( $this->client )()->fetchPostMetrics( [
			new PostReference( '1003' ),
			new PostReference( '2000' ),
			new PostReference( '9000' ),
			new PostReference( '9999' ),
		] );

		expect( array_map( 'strval', array_keys( $metrics ) ) )->toEqualCanonicalizing( [ '1003', '2000', '9000' ] )
			->and( $metrics['1003']->notes )->toBe( 3 )
			->and( $metrics['1003']->likes )->toBeNull()
			->and( $metrics['2000']->notes )->toBe( 7 )
			->and( $metrics['9000']->notes )->toBe( 42 );

		Http::assertSentCount( 4 );
		Http::assertSent( fn ( Request $request ): bool => str_contains( $request->url(), 'api_key=consumer-key' ) );
	} );

	it( 'stops paging once every post is found', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( tumblrPosts( array_map( fn ( int $n ): array => [ 'id' => $n, 'note_count' => 1 ], range( 1, 20 ) ) ) ) ] );

		$metrics = ( $this->client )()->fetchPostMetrics( [ new PostReference( '5' ) ] );

		expect( $metrics )->toHaveCount( 1 );

		Http::assertSentCount( 1 );
	} );

	it( 'reads at most the page cap before looking posts up one at a time', function (): void {
		Http::fake( function ( Request $request ) {
			parse_str( (string) parse_url( $request->url(), PHP_URL_QUERY ), $query );

			return isset( $query['id'] )
				? Http::response( tumblrError( 404, 0, 'Not Found' ), 404 )
				: Http::response( tumblrPosts( array_map( fn ( int $n ): array => [ 'id' => (int) $query['offset'] + $n, 'note_count' => 1 ], range( 1, 20 ) ) ) );
		} );

		expect( ( $this->client )()->fetchPostMetrics( [ new PostReference( '999999' ) ] ) )->toBe( [] );

		Http::assertSentCount( TumblrClient::METRICS_MAX_PAGES + 1 );
	} );

	it( 'refuses a posts response it cannot read as retryable, rather than reporting the posts deleted', function (): void {
		Http::fake( [ 'api.tumblr.com/*' => Http::response( [ 'meta' => [ 'status' => 200 ], 'response' => [] ] ) ] );

		$exception = ( $this->failure )( fn () => ( $this->client )()->fetchPostMetrics( [ new PostReference( '1' ) ] ) );

		expect( $exception )->toBeInstanceOf( RejectedException::class )
			->and( $exception->retryable )->toBeTrue();
	} );

	it( 'makes no call for an empty metrics request', function (): void {
		expect( ( $this->client )()->fetchPostMetrics( [] ) )->toBe( [] );

		Http::assertNothingSent();
	} );
} );

describe( 'auth', function (): void {
	it( 'verifies the token and returns the blog\'s current profile', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/user/info' => Http::response( [
			'meta'     => [ 'status' => 200 ],
			'response' => [ 'user' => [ 'name' => 'jacob', 'blogs' => [
				[ 'name' => 'other', 'uuid' => 't:other' ],
				[ 'name' => 'jacob-renamed', 'title' => 'New Title', 'uuid' => 't:main', 'url' => 'https://jacob-renamed.tumblr.com/', 'primary' => true ],
			] ] ],
		] ) ] );

		$profile = ( $this->client )()->verifyAuth();

		expect( $profile->externalId )->toBe( 't:main' )
			->and( $profile->handle )->toBe( 'jacob-renamed' )
			->and( $profile->displayName )->toBe( 'New Title' )
			->and( $profile->profileUrl )->toBe( 'https://jacob-renamed.tumblr.com/' )
			->and( $profile->metadata )->toBe( [ 'blog_name' => 'jacob-renamed', 'user_name' => 'jacob', 'primary' => true ] );
	} );

	it( 'asks for a reconnect when the user can no longer post to the blog', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/user/info' => Http::response( [ 'meta' => [ 'status' => 200 ], 'response' => [ 'user' => [ 'name' => 'jacob', 'blogs' => [ [ 'name' => 'other', 'uuid' => 't:other' ] ] ] ] ] ) ] );

		expect( ( $this->failure )( fn () => ( $this->client )()->verifyAuth() ) )->toBeInstanceOf( AuthenticationException::class );
	} );

	it( 'refreshes with the app credentials copied into the payload', function (): void {
		Http::fake( [ 'api.tumblr.com/v2/oauth2/token' => Http::response( [ 'access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 2520 ] ) ] );

		$fresh = ( $this->client )()->refreshAuth();

		expect( $fresh )->toBeInstanceOf( TumblrAuthPayload::class )
			->and( $fresh->accessToken )->toBe( 'access-2' )
			->and( $fresh->refreshToken )->toBe( 'refresh-2' )
			->and( $fresh->grantId )->toBe( 't:main' )
			->and( $fresh->credentialKey() )->toBe( 'tumblr:consumer-key:t:main' );

		Http::assertSent( fn ( Request $request ): bool => 'consumer-key' === $request->data()['client_id'] && 'consumer-secret' === $request->data()['client_secret'] );
	} );
} );
