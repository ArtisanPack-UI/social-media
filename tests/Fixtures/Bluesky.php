<?php

/**
 * Bluesky test helpers.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyAuthPayload;
use Carbon\CarbonImmutable;

/**
 * Builds the JWTs, DID documents and payloads the Bluesky tests share.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class Bluesky
{
	/**
	 * The test account's DID.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

	/**
	 * The test account's PDS, which isn't bsky.social.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PDS = 'https://pds.example';

	/**
	 * The test account's handle.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const HANDLE = 'alice.example.com';

	/**
	 * Public test addresses for the hosts the tests call.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, list<string>>
	 */
	public const HOSTS = [
		'pds.example'       => [ '203.0.114.20' ],
		'pds2.example'      => [ '203.0.114.21' ],
		'plc.directory'     => [ '203.0.114.22' ],
		'alice.example.com' => [ '203.0.114.23' ],
		'web.example'       => [ '203.0.114.24' ],
		'news.example'      => [ '203.0.114.25' ],
		'cdn.example'       => [ '203.0.114.26' ],
		'internal.example'  => [ '10.0.0.5' ],
	];

	/**
	 * Builds an unsigned JWT with the given claims.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $claims  The claims.
	 *
	 * @return string The JWT.
	 */
	public static function jwt( array $claims ): string
	{
		$encode = static fn ( array $data ): string => rtrim( strtr( base64_encode( (string) json_encode( $data ) ), '+/', '-_' ), '=' );

		return $encode( [ 'typ' => 'at+jwt', 'alg' => 'ES256K' ] ) . '.' . $encode( $claims ) . '.signature';
	}

	/**
	 * Builds an app-password access JWT.
	 *
	 * @since 1.0.0
	 *
	 * @param  int     $ttl    Seconds until it expires.
	 * @param  string  $scope  The scope.
	 *
	 * @return string The JWT.
	 */
	public static function accessJwt( int $ttl = 7200, string $scope = 'com.atproto.appPass' ): string
	{
		return self::jwt( [ 'scope' => $scope, 'sub' => self::DID, 'exp' => CarbonImmutable::now()->getTimestamp() + $ttl, 'jti' => bin2hex( random_bytes( 4 ) ) ] );
	}

	/**
	 * Builds a refresh JWT.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $ttl  Seconds until it expires.
	 *
	 * @return string The JWT.
	 */
	public static function refreshJwt( int $ttl = 7776000 ): string
	{
		return self::jwt( [ 'scope' => 'com.atproto.refresh', 'sub' => self::DID, 'exp' => CarbonImmutable::now()->getTimestamp() + $ttl, 'jti' => bin2hex( random_bytes( 4 ) ) ] );
	}

	/**
	 * Builds a stored payload.
	 *
	 * @since 1.0.0
	 *
	 * @param  int     $ttl          Seconds until the access JWT expires.
	 * @param  string  $appPassword  The app password.
	 *
	 * @return BlueskyAuthPayload The payload.
	 */
	public static function payload( int $ttl = 7200, string $appPassword = 'abcd-efgh-ijkl-mnop' ): BlueskyAuthPayload
	{
		return BlueskyAuthPayload::fromSession( self::DID, self::PDS, $appPassword, self::accessJwt( $ttl ), self::refreshJwt(), self::HANDLE );
	}

	/**
	 * Builds a DID document.
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $did      The DID.
	 * @param  list<string>  $handles  The handles in `alsoKnownAs`.
	 * @param  string        $pds      The PDS endpoint.
	 *
	 * @return array<string, mixed> The document.
	 */
	public static function didDocument( string $did = self::DID, array $handles = [ self::HANDLE ], string $pds = self::PDS ): array
	{
		return [
			'@context'    => [ 'https://www.w3.org/ns/did/v1' ],
			'id'          => $did,
			'alsoKnownAs' => array_map( static fn ( string $handle ): string => 'at://' . $handle, $handles ),
			'service'     => [
				[ 'id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $pds ],
			],
		];
	}

	/**
	 * Builds a `createSession` or `refreshSession` response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $did    The DID.
	 * @param  string  $scope  The access JWT's scope.
	 *
	 * @return array<string, mixed> The response.
	 */
	public static function session( string $did = self::DID, string $scope = 'com.atproto.appPass' ): array
	{
		return [
			'did'        => $did,
			'handle'     => self::HANDLE,
			'accessJwt'  => self::accessJwt( 7200, $scope ),
			'refreshJwt' => self::refreshJwt(),
			'active'     => true,
		];
	}
}
