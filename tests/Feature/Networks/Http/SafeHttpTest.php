<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\RequestNotSentException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\SystemHostResolver;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\StaticHostResolver;

beforeEach( function (): void {
	$this->resolver = new StaticHostResolver( [
		'mastodon.example' => [ '203.0.114.10', '2606:4700::10' ],
		'cdn.example'      => [ '198.51.101.20' ],
		'internal.example' => [ '10.0.0.5' ],
		'mixed.example'    => [ '203.0.114.11', '127.0.0.1' ],
		'metadata.example' => [ '169.254.169.254' ],
		'v6only.example'   => [ '2606:4700::30' ],
	] );

	$this->app->instance( HostResolver::class, $this->resolver );

	Http::preventStrayRequests();

	$this->safeHttp = fn (): SafeHttp => app( SafeHttp::class );

	$this->refusal = function ( callable $callback ): UnsafeRequestException {
		try {
			$callback();
		} catch ( UnsafeRequestException $exception ) {
			return $exception;
		}

		throw new RuntimeException( 'Expected an UnsafeRequestException.' );
	};
} );

it( 'binds the system resolver by default', function (): void {
	$this->app->forgetInstance( HostResolver::class );

	expect( app( HostResolver::class ) )->toBeInstanceOf( SystemHostResolver::class );
} );

it( 'accepts an https URL whose host resolves to public addresses and pins the first one', function (): void {
	$url = ( $this->safeHttp )()->check( 'https://Mastodon.Example./api/v1/instance?x=1' );

	expect( $url->url )->toBe( 'https://mastodon.example/api/v1/instance?x=1' )
		->and( ( $this->safeHttp )()->check( 'https://mastodon.example/a#frag' )->url )->toBe( 'https://mastodon.example/a' )
		->and( $url->scheme )->toBe( 'https' )
		->and( $url->host )->toBe( 'mastodon.example' )
		->and( $url->port )->toBe( 443 )
		->and( $url->address )->toBe( '203.0.114.10' )
		->and( $url->origin() )->toBe( 'https://mastodon.example' );
} );

it( 'keeps a non-default port in the origin', function (): void {
	$url = ( $this->safeHttp )()->check( 'https://mastodon.example:8443/' );

	expect( $url->port )->toBe( 8443 )
		->and( $url->origin() )->toBe( 'https://mastodon.example:8443' );
} );

it( 'accepts a public IP literal without resolving it', function (): void {
	$url = ( $this->safeHttp )()->check( 'https://[2606:4700:0::1111]/' );

	expect( $url->host )->toBe( '2606:4700::1111' )
		->and( $url->address )->toBeNull()
		->and( $url->origin() )->toBe( 'https://[2606:4700::1111]' )
		->and( $this->resolver->lookups )->toBe( [] );
} );

it( 'refuses URLs that are not https', function ( string $url ): void {
	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( $url ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::INVALID_URL );
} )->with( [
	'http'              => 'http://mastodon.example',
	'ftp'               => 'ftp://mastodon.example',
	'file'              => 'file:///etc/passwd',
	'gopher'            => 'gopher://mastodon.example',
	'no scheme'         => 'mastodon.example',
	'protocol relative' => '//mastodon.example',
] );

it( 'refuses malformed URLs', function ( string $url ): void {
	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( $url ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::INVALID_URL );
} )->with( [
	'empty'              => '',
	'space in host'      => 'https://masto don.example',
	'backslash'          => 'https://mastodon.example\\@10.0.0.5/',
	'newline'            => "https://mastodon.example/\nHost: internal.example",
	'user info'          => 'https://user:pass@mastodon.example/',
	'user only'          => 'https://admin@mastodon.example/',
	'decimal IPv4'       => 'https://2130706433/',
	'short IPv4'         => 'https://127.1/',
	'hex IPv4'           => 'https://0x7f.0.0.1/',
	'hex label'          => 'https://0x7f000001/',
	'octal IPv4'         => 'https://0177.0.0.1/',
	'percent host'       => 'https://%31%32%37.0.0.1/',
	'underscore host'    => 'https://bad_host.example/',
	'IPv6 zone id'       => 'https://[fe80::1%25eth0]/',
	'missing host'       => 'https:///path',
] );

it( 'refuses private, loopback and link-local IP literals', function ( string $url ): void {
	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( $url ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::PRIVATE_ADDRESS );
} )->with( [
	'loopback'        => 'https://127.0.0.1/',
	'private'         => 'https://192.168.0.10/',
	'metadata'        => 'https://169.254.169.254/latest/meta-data/',
	'unspecified'     => 'https://0.0.0.0/',
	'IPv6 loopback'   => 'https://[::1]/',
	'mapped loopback' => 'https://[::ffff:127.0.0.1]/',
	'unique local'    => 'https://[fd12:3456::1]/',
] );

it( 'refuses hosts that resolve to a non-public address', function ( string $host ): void {
	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( 'https://' . $host . '/' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::PRIVATE_ADDRESS )
		->and( $exception->host )->toBe( $host )
		->and( $exception->getMessage() )->toContain( $host );
} )->with( [ 'internal.example', 'metadata.example', 'mixed.example' ] );

it( 'refuses hosts that do not resolve', function (): void {
	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( 'https://nowhere.example/' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::UNRESOLVABLE_HOST );
} );

it( 'converts international host names to ASCII before resolving them', function (): void {
	$this->resolver->hosts['xn--bcher-kva.example'] = [ '203.0.114.40' ];

	$url = ( $this->safeHttp )()->check( 'https://bücher.example/' );

	expect( $url->host )->toBe( 'xn--bcher-kva.example' )
		->and( $url->url )->toBe( 'https://xn--bcher-kva.example/' );
} )->skip( ! function_exists( 'idn_to_ascii' ), 'Needs the intl extension.' );

it( 'pins the request to the checked address and sets its own transport options', function (): void {
	$seen = null;

	Http::fake( function ( Request $request, array $options ) use ( &$seen ) {
		$seen = $options;

		return Http::response( '{"ok":true}', 200, [ 'Content-Type' => 'application/json' ] );
	} );

	config( [ 'social-media.http.connect_timeout' => 2, 'social-media.http.timeout' => 7 ] );

	$response = ( $this->safeHttp )()->get( 'https://mastodon.example/api/v2/instance' );

	expect( $response->json() )->toBe( [ 'ok' => true ] )
		->and( $seen['allow_redirects'] )->toBeFalse()
		->and( $seen['verify'] )->toBeTrue()
		->and( $seen['connect_timeout'] )->toEqual( 2 )
		->and( $seen['timeout'] )->toBeGreaterThan( 6.9 )->toBeLessThanOrEqual( 7 );

	if ( defined( 'CURLOPT_RESOLVE' ) ) {
		expect( $seen['curl'][ CURLOPT_RESOLVE ] )->toBe( [ 'mastodon.example:443:203.0.114.10' ] )
			->and( $seen['proxy'] )->toBe( [ 'no' => [ '*' ] ] );
	}
} );

it( 'brackets an IPv6 pin', function (): void {
	$seen = null;

	Http::fake( function ( Request $request, array $options ) use ( &$seen ) {
		$seen = $options;

		return Http::response( 'ok' );
	} );

	( $this->safeHttp )()->get( 'https://v6only.example:8443/' );

	expect( $seen['curl'][ CURLOPT_RESOLVE ] )->toBe( [ 'v6only.example:8443:[2606:4700::30]' ] );
} )->skip( ! defined( 'CURLOPT_RESOLVE' ), 'Needs the curl extension.' );

it( 'sends query, headers and a JSON body', function (): void {
	Http::fake( [ '*' => Http::response( [ 'id' => '1' ] ) ] );

	( $this->safeHttp )()->send( 'POST', 'https://mastodon.example/api/v1/statuses', [
		'query'   => [ 'a' => 'b' ],
		'headers' => [ 'Authorization' => 'Bearer token', 'Idempotency-Key' => 'key-1' ],
		'json'    => [ 'status' => 'Hello' ],
	] );

	Http::assertSent( fn ( Request $request ): bool => 'POST' === $request->method()
		&& 'https://mastodon.example/api/v1/statuses?a=b' === $request->url()
		&& 'Bearer token' === $request->header( 'Authorization' )[0]
		&& 'key-1' === $request->header( 'Idempotency-Key' )[0]
		&& [ 'status' => 'Hello' ] === $request->data() );
} );

it( 'refuses a URL before sending anything', function (): void {
	Http::fake();

	expect( fn () => ( $this->safeHttp )()->get( 'https://internal.example/' ) )
		->toThrow( UnsafeRequestException::class );

	Http::assertNothingSent();
} );

it( 'refuses options that would loosen the guard', function ( string $option ): void {
	Http::fake();

	expect( fn () => ( $this->safeHttp )()->send( 'GET', 'https://mastodon.example/', [ $option => false ] ) )
		->toThrow( InvalidArgumentException::class, $option );

	Http::assertNothingSent();
} )->with( [ 'allow_redirects', 'verify', 'curl', 'proxy', 'stream' ] );

it( 'follows a GET redirect to another public host', function (): void {
	Http::fake( [
		'https://mastodon.example/*' => Http::response( '', 302, [ 'Location' => 'https://cdn.example/final' ] ),
		'https://cdn.example/*'      => Http::response( 'done' ),
	] );

	$response = ( $this->safeHttp )()->get( 'https://mastodon.example/start' );

	expect( $response->body() )->toBe( 'done' );

	Http::assertSentCount( 2 );
} );

it( 'resolves a relative Location against the URL that sent it', function (): void {
	Http::fake( [
		'https://mastodon.example/a/b' => Http::response( '', 301, [ 'Location' => '../c?d=1' ] ),
		'https://mastodon.example/c*'  => Http::response( 'done' ),
	] );

	expect( ( $this->safeHttp )()->get( 'https://mastodon.example/a/b' )->body() )->toBe( 'done' );

	Http::assertSent( fn ( Request $request ): bool => 'https://mastodon.example/c?d=1' === $request->url() );
} );

it( 'refuses a redirect to a disallowed host', function ( string $location, string $reason ): void {
	Http::fake( [
		'https://mastodon.example/*' => Http::response( '', 302, [ 'Location' => $location ] ),
		'*'                          => Http::response( 'should not be reached' ),
	] );

	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/start' ) );

	expect( $exception->reason )->toBe( $reason );

	Http::assertSentCount( 1 );
} )->with( [
	'private name'    => [ 'https://internal.example/', UnsafeRequestException::PRIVATE_ADDRESS ],
	'metadata IP'     => [ 'https://169.254.169.254/latest/meta-data/', UnsafeRequestException::PRIVATE_ADDRESS ],
	'loopback IP'     => [ 'https://127.0.0.1:6379/', UnsafeRequestException::PRIVATE_ADDRESS ],
	'downgrade'       => [ 'http://cdn.example/', UnsafeRequestException::INVALID_URL ],
	'file scheme'     => [ 'file:///etc/passwd', UnsafeRequestException::INVALID_URL ],
	'unresolvable'    => [ 'https://nowhere.example/', UnsafeRequestException::UNRESOLVABLE_HOST ],
] );

it( 'stops after the redirect limit', function (): void {
	config( [ 'social-media.http.max_redirects' => 2 ] );

	Http::fake( [ '*' => Http::response( '', 302, [ 'Location' => 'https://mastodon.example/loop' ] ) ] );

	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/loop' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::TOO_MANY_REDIRECTS )
		->and( $exception->getMessage() )->toContain( '2 times' );

	Http::assertSentCount( 3 );
} );

it( 'counts the timeout across redirects, not per hop', function (): void {
	Http::fake( function ( Request $request ) {
		usleep( 60000 );

		return Http::response( '', 302, [ 'Location' => 'https://mastodon.example/next' ] );
	} );

	expect( fn () => ( $this->safeHttp )()->send( 'GET', 'https://mastodon.example/', [ 'timeout' => 0.1 ] ) )
		->toThrow( ConnectionException::class, 'timed out while following redirects' );

	Http::assertSentCount( 2 );
} );

it( 'reports a deadline spent before the first hop as a request that was never sent', function (): void {
	Http::fake();

	expect( fn () => ( $this->safeHttp )()->send( 'POST', 'https://mastodon.example/', [ 'timeout' => 0.0001 ] ) )
		->toThrow( RequestNotSentException::class, 'timed out before it was sent' );

	Http::assertNothingSent();
} );

it( 'refuses every redirect when the limit is zero', function (): void {
	config( [ 'social-media.http.max_redirects' => 0 ] );

	Http::fake( [ '*' => Http::response( '', 302, [ 'Location' => 'https://mastodon.example/next' ] ) ] );

	expect( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/' ) )
		->toThrow( UnsafeRequestException::class );

	Http::assertSentCount( 1 );
} );

it( 'drops credentials when a redirect leaves the origin, and keeps them on the same origin', function (): void {
	Http::fake( [
		'https://mastodon.example/one' => Http::response( '', 302, [ 'Location' => '/two' ] ),
		'https://mastodon.example/two' => Http::response( '', 307, [ 'Location' => 'https://cdn.example/three' ] ),
		'https://cdn.example/three'    => Http::response( 'done' ),
	] );

	( $this->safeHttp )()->get( 'https://mastodon.example/one', [], [
		'Authorization' => 'Bearer secret',
		'cookie'        => 'session=1',
		'Accept'        => 'application/json',
	] );

	$recorded = Http::recorded()->map( fn ( array $pair ): Request => $pair[0] )->values();

	expect( $recorded[1]->url() )->toBe( 'https://mastodon.example/two' )
		->and( $recorded[1]->hasHeader( 'Authorization' ) )->toBeTrue()
		->and( $recorded[2]->url() )->toBe( 'https://cdn.example/three' )
		->and( $recorded[2]->hasHeader( 'Authorization' ) )->toBeFalse()
		->and( $recorded[2]->hasHeader( 'Cookie' ) )->toBeFalse()
		->and( $recorded[2]->header( 'Accept' ) )->toBe( [ 'application/json' ] );
} );

it( 'does not carry the original query to a redirect', function (): void {
	Http::fake( [
		'https://mastodon.example/*' => Http::response( '', 302, [ 'Location' => 'https://cdn.example/next' ] ),
		'https://cdn.example/*'      => Http::response( 'done' ),
	] );

	( $this->safeHttp )()->get( 'https://mastodon.example/', [ 'token' => 'abc' ] );

	Http::assertSent( fn ( Request $request ): bool => 'https://cdn.example/next' === $request->url() );
} );

it( 'returns a redirect to a POST without following it', function (): void {
	Http::fake( [ '*' => Http::response( '', 307, [ 'Location' => 'https://internal.example/' ] ) ] );

	$response = ( $this->safeHttp )()->send( 'POST', 'https://mastodon.example/api/v1/apps', [ 'form_params' => [ 'a' => 'b' ] ] );

	expect( $response->status() )->toBe( 307 );

	Http::assertSentCount( 1 );
} );

it( 'returns error statuses instead of throwing', function (): void {
	Http::fake( [ '*' => Http::response( [ 'error' => 'nope' ], 422 ) ] );

	$response = ( $this->safeHttp )()->get( 'https://mastodon.example/' );

	expect( $response->status() )->toBe( 422 )
		->and( $response->json( 'error' ) )->toBe( 'nope' );
} );

it( 'refuses a body whose Content-Length is over the limit', function (): void {
	config( [ 'social-media.http.max_response_bytes' => 100 ] );

	Http::fake( [ '*' => Http::response( str_repeat( 'a', 50 ), 200, [ 'Content-Length' => '5000' ] ) ] );

	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::RESPONSE_TOO_LARGE )
		->and( $exception->getMessage() )->toContain( '100 byte' );
} );

it( 'refuses a body that grows past the limit without a Content-Length', function (): void {
	config( [ 'social-media.http.max_response_bytes' => 100 ] );

	Http::fake( [ '*' => Http::response( str_repeat( 'a', 101 ) ) ] );

	expect( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/' ) )
		->toThrow( UnsafeRequestException::class );
} );

it( 'accepts a body exactly at the limit', function (): void {
	config( [ 'social-media.http.max_response_bytes' => 100 ] );

	Http::fake( [ '*' => Http::response( str_repeat( 'a', 100 ) ) ] );

	expect( ( $this->safeHttp )()->get( 'https://mastodon.example/' )->body() )->toBe( str_repeat( 'a', 100 ) );
} );

it( 'lets a call set its own body limit and timeout', function (): void {
	$seen = null;

	Http::fake( function ( Request $request, array $options ) use ( &$seen ) {
		$seen = $options;

		return Http::response( str_repeat( 'a', 20 ) );
	} );

	expect( fn () => ( $this->safeHttp )()->send( 'GET', 'https://mastodon.example/', [ 'max_bytes' => 10, 'timeout' => 3 ] ) )
		->toThrow( UnsafeRequestException::class );

	expect( $seen['timeout'] )->toBeGreaterThan( 2.9 )->toBeLessThanOrEqual( 3 )
		->and( $seen['connect_timeout'] )->toBe( $seen['timeout'] );
} );

it( 'skips the body of a HEAD request', function (): void {
	config( [ 'social-media.http.max_response_bytes' => 1 ] );

	Http::fake( [ '*' => Http::response( '', 200, [ 'Content-Length' => '5000', 'Content-Type' => 'text/html' ] ) ] );

	$response = ( $this->safeHttp )()->send( 'HEAD', 'https://mastodon.example/' );

	expect( $response->header( 'Content-Type' ) )->toBe( 'text/html' )
		->and( $response->body() )->toBe( '' );
} );

it( 'lets connection failures through as ConnectionException', function (): void {
	Http::fake( [ '*' => Http::failedConnection() ] );

	expect( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/' ) )
		->toThrow( ConnectionException::class );
} );

it( 'falls back to defaults for unusable settings', function (): void {
	config( [
		'social-media.http.connect_timeout'    => 'soon',
		'social-media.http.timeout'            => -1,
		'social-media.http.max_redirects'      => -5,
		'social-media.http.max_response_bytes' => 0,
	] );

	$safeHttp = ( $this->safeHttp )();

	expect( $safeHttp->connectTimeout() )->toBe( 5.0 )
		->and( $safeHttp->timeout() )->toBe( 20.0 )
		->and( $safeHttp->maxRedirects() )->toBe( 3 )
		->and( $safeHttp->maxResponseBytes() )->toBe( 5242880 )
		->and( $safeHttp->allowsPrivateHosts() )->toBeFalse();
} );

describe( 'with private hosts allowed for local development', function (): void {
	beforeEach( function (): void {
		config( [ 'social-media.http.allow_private_hosts' => true ] );
	} );

	it( 'allows http and private hosts without resolving or pinning', function ( string $url ): void {
		$checked = ( $this->safeHttp )()->check( $url );

		expect( $checked->address )->toBeNull()
			->and( $this->resolver->lookups )->toBe( [] );
	} )->with( [
		'http localhost'    => 'http://localhost:3000/',
		'https private'     => 'https://internal.example/',
		'loopback literal'  => 'http://127.0.0.1:8080/',
	] );

	it( 'sends without a pin', function (): void {
		$seen = null;

		Http::fake( function ( Request $request, array $options ) use ( &$seen ) {
			$seen = $options;

			return Http::response( 'ok' );
		} );

		( $this->safeHttp )()->get( 'http://localhost:3000/' );

		expect( $seen )->not->toHaveKey( 'curl' );
	} );

	it( 'still refuses other schemes and user info', function ( string $url ): void {
		expect( fn () => ( $this->safeHttp )()->check( $url ) )->toThrow( UnsafeRequestException::class );
	} )->with( [ 'ftp://localhost/', 'http://user:pass@localhost/' ] );
} );

it( 'reads the escape hatch as a boolean', function ( mixed $value, bool $expected ): void {
	config( [ 'social-media.http.allow_private_hosts' => $value ] );

	expect( ( $this->safeHttp )()->allowsPrivateHosts() )->toBe( $expected );
} )->with( [
	[ true, true ],
	[ 'true', true ],
	[ '1', true ],
	[ false, false ],
	[ 'false', false ],
	[ null, false ],
	[ 'yes please', false ],
] );

it( 'resolves through the system resolver', function (): void {
	$resolver = new SystemHostResolver();

	expect( $resolver->resolve( 'localhost' ) )->toContain( '127.0.0.1' )
		->and( $resolver->resolve( 'no-such-host.invalid' ) )->toBe( [] );
} );

it( 'refuses localhost end to end with the system resolver', function (): void {
	$this->app->instance( HostResolver::class, new SystemHostResolver() );

	$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->check( 'https://localhost/' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::PRIVATE_ADDRESS );
} );

it( 'parses the escape hatch from the environment through the config file', function ( string $value, bool $expected ): void {
	$name     = 'SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS';
	$previous = [ getenv( $name ), $_ENV[ $name ] ?? null, $_SERVER[ $name ] ?? null ];

	putenv( $name . '=' . $value );
	$_ENV[ $name ]    = $value;
	$_SERVER[ $name ] = $value;

	try {
		$config = require dirname( __DIR__, 4 ) . '/config/social-media.php';
	} finally {
		false === $previous[0] ? putenv( $name ) : putenv( $name . '=' . $previous[0] );

		if ( null === $previous[1] ) {
			unset( $_ENV[ $name ] );
		} else {
			$_ENV[ $name ] = $previous[1];
		}

		if ( null === $previous[2] ) {
			unset( $_SERVER[ $name ] );
		} else {
			$_SERVER[ $name ] = $previous[2];
		}
	}

	config( [ 'social-media.http.allow_private_hosts' => $config['http']['allow_private_hosts'] ] );

	expect( ( $this->safeHttp )()->allowsPrivateHosts() )->toBe( $expected );
} )->with( [
	[ 'off', false ],
	[ 'no', false ],
	[ 'false', false ],
	[ '0', false ],
	[ 'true', true ],
	[ 'on', true ],
	[ '1', true ],
] );

it( 'keeps the URL\'s own query when get() has no query', function (): void {
	Http::fake( [ '*' => Http::response( 'ok' ) ] );

	( $this->safeHttp )()->get( 'https://mastodon.example/items?page=2' );

	Http::assertSent( fn ( Request $request ): bool => 'https://mastodon.example/items?page=2' === $request->url() );
} );

it( 'resolves a relative redirect against the URL with its query option applied', function (): void {
	Http::fake( [
		'https://mastodon.example/items?page=2' => Http::sequence()
			->push( '', 302, [ 'Location' => '#results' ] )
			->push( 'done' ),
	] );

	$response = ( $this->safeHttp )()->get( 'https://mastodon.example/items', [ 'page' => 2 ] );

	expect( $response->body() )->toBe( 'done' );

	Http::assertSentCount( 2 );
	Http::assertSent( fn ( Request $request ): bool => 'https://mastodon.example/items?page=2' === $request->url() );
} );

it( 'checks the query option as part of the URL', function (): void {
	Http::fake();

	expect( fn () => ( $this->safeHttp )()->get( 'https://internal.example/', [ 'a' => 'b' ] ) )
		->toThrow( UnsafeRequestException::class );

	Http::assertNothingSent();
} );

it( 'times out before a hop with less than a millisecond left', function (): void {
	Http::fake();

	expect( fn () => ( $this->safeHttp )()->send( 'GET', 'https://mastodon.example/', [ 'timeout' => 0.0001 ] ) )
		->toThrow( ConnectionException::class );

	Http::assertNothingSent();
} );

it( 'strips credentials the application sets as defaults, keeping the caller\'s own', function (): void {
	$seen = [];

	Http::globalOptions( [ 'headers' => [ 'Authorization' => 'Bearer app-wide', 'Cookie' => 'app=1', 'X-App' => 'kept' ] ] );
	Http::globalRequestMiddleware( fn ( $request ) => $request->withHeader( 'Proxy-Authorization', 'Basic app' ) );

	Http::fake( function ( Request $request ) use ( &$seen ) {
		$seen[] = $request;

		return Http::response( 'ok' );
	} );

	( $this->safeHttp )()->get( 'https://mastodon.example/' );
	( $this->safeHttp )()->get( 'https://mastodon.example/', [], [ 'Authorization' => 'Bearer caller' ] );

	expect( $seen[0]->hasHeader( 'Authorization' ) )->toBeFalse()
		->and( $seen[0]->hasHeader( 'Cookie' ) )->toBeFalse()
		->and( $seen[0]->hasHeader( 'Proxy-Authorization' ) )->toBeFalse()
		->and( $seen[0]->header( 'X-App' ) )->toBe( [ 'kept' ] )
		->and( $seen[1]->header( 'Authorization' ) )->toBe( [ 'Bearer caller' ] );
} );

it( 'turns off a factory-wide stream option', function (): void {
	$seen = null;

	Http::globalOptions( [ 'stream' => true ] );
	Http::fake( function ( Request $request, array $options ) use ( &$seen ) {
		$seen = $options;

		return Http::response( 'ok' );
	} );

	( $this->safeHttp )()->get( 'https://mastodon.example/' );

	expect( $seen['stream'] )->toBeFalse();
} );

it( 'refuses a resolved host when the connection cannot be pinned', function (): void {
	Http::fake( [ '*' => Http::response( 'ok' ) ] );

	$safeHttp = new class( app( Illuminate\Http\Client\Factory::class ), $this->resolver ) extends SafeHttp {
		protected function canPin(): bool
		{
			return false;
		}
	};

	$exception = ( $this->refusal )( fn () => $safeHttp->get( 'https://mastodon.example/' ) );

	expect( $exception->reason )->toBe( UnsafeRequestException::PIN_UNAVAILABLE );

	Http::assertNothingSent();

	expect( $safeHttp->get( 'https://[2606:4700::1111]/' )->body() )->toBe( 'ok' );
} );

it( 'accepts a bodyless 304 whose Content-Length is over the limit', function (): void {
	config( [ 'social-media.http.max_response_bytes' => 100 ] );

	Http::fake( [ '*' => Http::response( '', 304, [ 'Content-Length' => '5000' ] ) ] );

	expect( ( $this->safeHttp )()->get( 'https://mastodon.example/' )->status() )->toBe( 304 );
} );

it( 'drops a trailing ideographic full stop after converting an international host', function (): void {
	$this->resolver->hosts['xn--bcher-kva.example'] = [ '203.0.114.40' ];

	expect( ( $this->safeHttp )()->check( 'https://bücher.example。/' )->host )->toBe( 'xn--bcher-kva.example' );
} )->skip( ! function_exists( 'idn_to_ascii' ), 'Needs the intl extension.' );

describe( 'pin verification', function (): void {
	beforeEach( function (): void {
		Http::preventStrayRequests( false );

		$this->transport = function ( array $handlerStats, ?float $transferTime = 0.01, bool $reportStats = true ): void {
			Http::globalMiddleware( static fn ( callable $next ): Closure => static function ( Psr\Http\Message\RequestInterface $request, array $options ) use ( $handlerStats, $transferTime, $reportStats ): GuzzleHttp\Promise\PromiseInterface {
				$response = new GuzzleHttp\Psr7\Response( 200, [], 'ok' );

				if ( $reportStats && isset( $options['on_stats'] ) ) {
					$options['on_stats']( new GuzzleHttp\TransferStats( $request, $response, $transferTime, null, $handlerStats ) );
				}

				return GuzzleHttp\Promise\Create::promiseFor( $response );
			} );
		};
	} );

	it( 'refuses a pinned request whose transport connected elsewhere', function (): void {
		( $this->transport )( [ 'primary_ip' => '10.0.0.5' ] );

		$exception = ( $this->refusal )( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/api/v1/instance' ) );

		expect( $exception->reason )->toBe( UnsafeRequestException::PIN_UNAVAILABLE )
			->and( $exception->host )->toBe( 'mastodon.example' )
			->and( $exception->getMessage() )->toContain( 'didn\'t connect to the checked address' );
	} );

	it( 'accepts a pinned request that connected to the checked address', function ( string $host, string $primaryIp ): void {
		( $this->transport )( [ 'primary_ip' => $primaryIp ] );

		expect( ( $this->safeHttp )()->get( 'https://' . $host . '/api/v1/instance' )->body() )->toBe( 'ok' );
	} )->with( [
		'IPv4'           => [ 'mastodon.example', '203.0.114.10' ],
		'IPv6, expanded' => [ 'v6only.example', '2606:4700:0000:0000:0000:0000:0000:0030' ],
	] );

	it( 'refuses a pinned request whose transport can\'t say where it connected', function ( ?float $transferTime, bool $reportStats ): void {
		( $this->transport )( [], $transferTime, $reportStats );

		expect( ( $this->refusal )( fn () => ( $this->safeHttp )()->get( 'https://mastodon.example/' ) )->reason )->toBe( UnsafeRequestException::PIN_UNAVAILABLE );
	} )->with( [
		'stats without an address' => [ 0.01, true ],
		'no stats at all'          => [ null, false ],
	] );

	it( 'still accepts faked responses, which never touch the network', function (): void {
		Http::fake( [ 'mastodon.example/*' => Http::response( 'faked' ) ] );

		expect( ( $this->safeHttp )()->get( 'https://mastodon.example/api/v1/instance' )->body() )->toBe( 'faked' );
	} );
} );
