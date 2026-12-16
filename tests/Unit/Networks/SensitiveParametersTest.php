<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyApi;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuth;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyJwt;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonApi;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAppRegistration;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuth;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Support\Pkce;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrApi;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAppCredentials;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuth;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrAuthPayload;
use ArtisanPackUI\SocialMedia\Testing\FakeAuthPayload;

/**
 * Dumps a value with print_r() and var_dump(), the way Xdebug and plain PHP debugging do.
 *
 * @since 1.0.0
 *
 * @param  mixed  $value  The value.
 *
 * @return list<string> The dumps.
 */
function dumped( mixed $value ): array
{
	ob_start();
	var_dump( $value ); // phpcs:ignore ArtisanPackUI.Functions.DisallowedFunctions.Found

	return [ print_r( $value, true ), (string) ob_get_clean() ]; // phpcs:ignore ArtisanPackUI.Functions.DisallowedFunctions.Found
}

it( 'marks every secret parameter as sensitive', function ( string $class, string $method, string $parameter ): void {
	$attributes = ( new ReflectionParameter( [ $class, $method ], $parameter ) )->getAttributes( SensitiveParameter::class );

	expect( $attributes )->not->toBeEmpty();
} )->with( [
	[ BlueskyAuth::class, 'createSession', 'appPassword' ],
	[ BlueskyAuth::class, 'startSession', 'appPassword' ],
	[ BlueskyAuth::class, 'payloadFrom', 'appPassword' ],
	[ BlueskyAuth::class, 'payloadFrom', 'session' ],
	[ BlueskyAuthPayload::class, 'fromSession', 'appPassword' ],
	[ BlueskyAuthPayload::class, 'fromSession', 'accessJwt' ],
	[ BlueskyAuthPayload::class, 'fromSession', 'refreshJwt' ],
	[ BlueskyAuthPayload::class, '__construct', 'appPassword' ],
	[ BlueskyAuthPayload::class, '__construct', 'accessJwt' ],
	[ BlueskyAuthPayload::class, '__construct', 'refreshJwt' ],
	[ BlueskyApi::class, 'call', 'options' ],
	[ BlueskyApi::class, 'call', 'token' ],
	[ BlueskyJwt::class, 'claims', 'jwt' ],
	[ BlueskyJwt::class, 'expiry', 'jwt' ],
	[ BlueskyJwt::class, 'scope', 'jwt' ],
	[ MastodonApi::class, 'send', 'options' ],
	[ MastodonApi::class, 'send', 'token' ],
	[ MastodonApi::class, 'instanceLimits', 'token' ],
	[ MastodonAuth::class, 'exchangeCode', 'code' ],
	[ MastodonAuth::class, 'exchangeCode', 'codeVerifier' ],
	[ MastodonAuth::class, 'revoke', 'accessToken' ],
	[ MastodonAuth::class, 'revokeQuietly', 'accessToken' ],
	[ MastodonAuthPayload::class, '__construct', 'clientSecret' ],
	[ MastodonAuthPayload::class, '__construct', 'accessToken' ],
	[ MastodonAppRegistration::class, '__construct', 'clientSecret' ],
	[ TumblrApi::class, 'send', 'options' ],
	[ TumblrApi::class, 'send', 'token' ],
	[ TumblrAuth::class, 'exchangeCode', 'code' ],
	[ TumblrAuth::class, 'user', 'accessToken' ],
	[ TumblrAuth::class, 'payload', 'token' ],
	[ TumblrAuth::class, 'payload', 'access' ],
	[ TumblrAuth::class, 'payload', 'refresh' ],
	[ TumblrAuth::class, 'tokenString', 'token' ],
	[ TumblrAuthPayload::class, '__construct', 'clientSecret' ],
	[ TumblrAuthPayload::class, '__construct', 'accessToken' ],
	[ TumblrAuthPayload::class, '__construct', 'refreshToken' ],
	[ TumblrAppCredentials::class, '__construct', 'clientSecret' ],
	[ FakeAuthPayload::class, '__construct', 'accessToken' ],
	[ FakeAuthPayload::class, '__construct', 'refreshToken' ],
	[ Pkce::class, 'challenge', 'verifier' ],
	[ SafeHttp::class, 'get', 'headers' ],
	[ SafeHttp::class, 'send', 'options' ],
	[ SafeHttp::class, 'dispatch', 'options' ],
] );

it( 'redacts secrets when an object is dumped', function ( object $subject, array $secrets, array $kept ): void {
	$dumps = dumped( $subject );

	foreach ( $dumps as $dump ) {
		foreach ( $secrets as $secret ) {
			expect( $dump )->not->toContain( $secret );
		}

		foreach ( $kept as $value ) {
			expect( $dump )->toContain( $value );
		}

		expect( $dump )->toContain( '[redacted]' );
	}
} )->with( [
	'bluesky payload'          => fn (): array => [
		new BlueskyAuthPayload( 'did:plc:alice', 'https://pds.example', 'abcd-efgh-ijkl-mnop', 'access-jwt-secret', 'refresh-jwt-secret', 100, 200, 'alice.example.com' ),
		[ 'abcd-efgh-ijkl-mnop', 'access-jwt-secret', 'refresh-jwt-secret' ],
		[ 'did:plc:alice', 'https://pds.example', 'alice.example.com' ],
	],
	'mastodon payload'         => fn (): array => [
		new MastodonAuthPayload( 'https://mastodon.example', '42', 'client-id-value', 'client-secret-value', 'access-token-value', 'Bearer', 'write' ),
		[ 'client-secret-value', 'access-token-value' ],
		[ 'https://mastodon.example', 'client-id-value' ],
	],
	'mastodon registration'    => fn (): array => [
		new MastodonAppRegistration( 'https://mastodon.example', 'client-id-value', 'client-secret-value', [ 'https://app.example/callback' ] ),
		[ 'client-secret-value' ],
		[ 'https://mastodon.example', 'client-id-value' ],
	],
	'tumblr payload'           => fn (): array => [
		new TumblrAuthPayload( 'client-id-value', 'client-secret-value', 'access-token-value', 'refresh-token-value', 100, 'write offline_access', 'alice', 'bearer', 'grant-value' ),
		[ 'client-secret-value', 'access-token-value', 'refresh-token-value' ],
		[ 'client-id-value', 'alice', 'grant-value' ],
	],
	'tumblr app credentials'   => fn (): array => [
		new TumblrAppCredentials( 'client-id-value', 'client-secret-value' ),
		[ 'client-secret-value' ],
		[ 'client-id-value' ],
	],
	'fake payload'             => fn (): array => [
		new FakeAuthPayload( 'access-token-value', 'refresh-token-value', 'grant-value' ),
		[ 'access-token-value', 'refresh-token-value' ],
		[ 'grant-value' ],
	],
] );

it( 'keeps empty secrets visible in a dump, so a missing token is easy to spot', function (): void {
	$dump = implode( '', dumped( new TumblrAuthPayload( 'client-id-value', '', '', '', null, '', 'alice' ) ) );

	expect( $dump )->not->toContain( '[redacted]' );
} );
