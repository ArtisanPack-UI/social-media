<?php

/**
 * BlueskyIdentityResolver.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Illuminate\Http\Client\ConnectionException;

/**
 * Resolves atproto handles and DIDs to a verified identity and its PDS.
 *
 * A handle resolves to a DID through its `_atproto` DNS TXT record, or else
 * `https://{handle}/.well-known/atproto-did`. The DID document comes from the
 * PLC directory (`social-media.bluesky.plc_url`) for `did:plc`, or from
 * `https://{host}/.well-known/did.json` for `did:web`. A handle only counts
 * when it's verified both ways: it resolves to the DID, and the DID document
 * lists it in `alsoKnownAs`. Every HTTP request goes through SafeHttp, since
 * handle and `did:web` hosts are user-supplied.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyIdentityResolver
{
	/**
	 * The PLC directory used when `social-media.bluesky.plc_url` isn't set.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DEFAULT_PLC_URL = 'https://plc.directory';

	/**
	 * The largest `atproto-did` response read, in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const WELL_KNOWN_MAX_BYTES = 2048;

	/**
	 * The largest DID document read, in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DID_DOCUMENT_MAX_BYTES = 262144;

	/**
	 * A valid handle, as the atproto spec defines it. Checked after lowercasing.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const HANDLE_PATTERN = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/';

	/**
	 * A DID method this package resolves: `did:plc` or a host-only `did:web`.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DID_PATTERN = '/^(did:plc:[a-z2-7]{24}|did:web:[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$/';

	/**
	 * Top-level domains the atproto spec doesn't allow in handles.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const DISALLOWED_TLDS = [ 'alt', 'arpa', 'example', 'internal', 'invalid', 'local', 'localhost', 'onion' ];

	/**
	 * Creates the resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  SafeHttp     $http  The outbound guard.
	 * @param  TxtResolver  $dns   Looks up `_atproto` TXT records.
	 */
	public function __construct(
		protected SafeHttp $http,
		protected TxtResolver $dns,
	) {
	}

	/**
	 * Normalizes a handle someone typed: trims it, drops a leading `@` and lowercases it.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $handle  The handle.
	 *
	 * @return string|null The handle, or null when it isn't a valid one.
	 */
	public static function normalizeHandle( string $handle ): ?string
	{
		$handle = strtolower( ltrim( trim( $handle ), '@' ) );

		if ( 1 !== preg_match( self::HANDLE_PATTERN, $handle ) ) {
			return null;
		}

		$tld = substr( (string) strrchr( $handle, '.' ), 1 );

		return in_array( $tld, self::DISALLOWED_TLDS, true ) ? null : $handle;
	}

	/**
	 * Checks whether a string is a DID this package resolves.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $did  The string.
	 *
	 * @return bool Whether it's a `did:plc` or host-only `did:web`.
	 */
	public static function isDid( string $did ): bool
	{
		return 1 === preg_match( self::DID_PATTERN, $did );
	}

	/**
	 * Resolves a handle to its DID and PDS, verified both ways.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $handle  The handle, with or without a leading `@`.
	 *
	 * @throws RejectedException When the handle is invalid, doesn't resolve, or isn't claimed by its DID. The message is safe to show.
	 *
	 * @return BlueskyIdentity The identity.
	 */
	public function resolveHandle( string $handle ): BlueskyIdentity
	{
		$normalized = static::normalizeHandle( $handle );

		if ( null === $normalized ) {
			throw $this->rejected( __( 'That is not a valid Bluesky handle.' ), 'resolveHandle' );
		}

		$did = $this->handleToDid( $normalized );

		if ( null === $did ) {
			throw $this->rejected( __( 'The handle :handle could not be resolved.', [ 'handle' => $normalized ] ), 'resolveHandle', [ 'handle' => $normalized ] );
		}

		[ $aliases, $pdsUrl ] = $this->didDocument( $did, 'resolveHandle' );

		if ( ! in_array( $normalized, $aliases, true ) ) {
			throw $this->rejected(
				__( 'The handle :handle is not claimed by the account it points to.', [ 'handle' => $normalized ] ),
				'resolveHandle',
				[ 'handle' => $normalized, 'did' => $did ],
			);
		}

		return new BlueskyIdentity( $did, $normalized, $pdsUrl );
	}

	/**
	 * Resolves a DID to its PDS and, when it's verified both ways, its handle.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $did  The DID.
	 *
	 * @throws RejectedException When the DID is invalid or its document can't be read.
	 *
	 * @return BlueskyIdentity The identity. Its handle is null when the document's handle doesn't resolve back to the DID.
	 */
	public function resolveDid( string $did ): BlueskyIdentity
	{
		if ( ! static::isDid( $did ) ) {
			throw $this->rejected( __( 'That is not a valid Bluesky DID.' ), 'resolveDid' );
		}

		[ $aliases, $pdsUrl ] = $this->didDocument( $did, 'resolveDid' );
		$handle               = null;

		foreach ( $aliases as $alias ) {
			if ( $this->handleToDid( $alias ) === $did ) {
				$handle = $alias;

				break;
			}
		}

		return new BlueskyIdentity( $did, $handle, $pdsUrl );
	}

	/**
	 * Resolves a handle to a DID, by DNS first and then the well-known URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $handle  The normalized handle.
	 *
	 * @return string|null The DID, or null when neither method gives exactly one.
	 */
	protected function handleToDid( string $handle ): ?string
	{
		$dids = [];

		foreach ( $this->dns->lookup( '_atproto.' . $handle ) as $record ) {
			if ( str_starts_with( $record, 'did=' ) && static::isDid( substr( $record, 4 ) ) ) {
				$dids[ substr( $record, 4 ) ] = true;
			}
		}

		if ( 1 === count( $dids ) ) {
			return (string) array_key_first( $dids );
		}

		if ( count( $dids ) > 1 ) {
			return null;
		}

		try {
			$response = $this->http->send( 'GET', 'https://' . $handle . '/.well-known/atproto-did', [ 'max_bytes' => self::WELL_KNOWN_MAX_BYTES ] );
		} catch ( UnsafeRequestException|ConnectionException ) {
			return null;
		}

		$did = trim( $response->body() );

		return $response->successful() && static::isDid( $did ) ? $did : null;
	}

	/**
	 * Reads a DID document's handles and PDS.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $did        The DID.
	 * @param  string  $operation  The operation, for the exception.
	 *
	 * @throws RejectedException When the document can't be read, is for another DID, or names no usable PDS.
	 *
	 * @return array{0: list<string>, 1: string} The normalized `at://` handles from `alsoKnownAs`, and the PDS URL.
	 */
	protected function didDocument( string $did, string $operation ): array
	{
		$url = str_starts_with( $did, 'did:plc:' )
			? rtrim( $this->plcUrl(), '/' ) . '/' . $did
			: 'https://' . substr( $did, 8 ) . '/.well-known/did.json';

		try {
			$response = $this->http->send( 'GET', $url, [ 'max_bytes' => self::DID_DOCUMENT_MAX_BYTES, 'headers' => [ 'Accept' => 'application/did+ld+json, application/json' ] ] );
		} catch ( UnsafeRequestException $exception ) {
			throw $this->rejected( $exception->getMessage(), $operation, [ 'did' => $did, 'reason' => $exception->reason ] );
		} catch ( ConnectionException ) {
			throw $this->rejected( __( 'The DID document for :did could not be fetched.', [ 'did' => $did ] ), $operation, [ 'did' => $did ], true );
		}

		if ( ! $response->successful() ) {
			throw $this->rejected(
				__( 'The DID document for :did could not be fetched (HTTP :status).', [ 'did' => $did, 'status' => $response->status() ] ),
				$operation,
				[ 'did' => $did ],
				$response->status() >= 500 || 429 === $response->status(),
			);
		}

		$document = json_decode( $response->body(), true );

		if ( ! is_array( $document ) || ( $document['id'] ?? null ) !== $did ) {
			throw $this->rejected( __( 'The DID document for :did is not valid.', [ 'did' => $did ] ), $operation, [ 'did' => $did ] );
		}

		return [ $this->aliases( $document ), $this->pdsUrl( $document, $did, $operation ) ];
	}

	/**
	 * Reads the handles a DID document claims.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $document  The document.
	 *
	 * @return list<string> The valid handles, normalized, in document order.
	 */
	protected function aliases( array $document ): array
	{
		$handles = [];

		foreach ( is_array( $document['alsoKnownAs'] ?? null ) ? $document['alsoKnownAs'] : [] as $alias ) {
			if ( is_string( $alias ) && str_starts_with( $alias, 'at://' ) ) {
				$handle = static::normalizeHandle( substr( $alias, 5 ) );

				if ( null !== $handle ) {
					$handles[] = $handle;
				}
			}
		}

		return array_values( array_unique( $handles ) );
	}

	/**
	 * Reads the `#atproto_pds` service endpoint from a DID document.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $document   The document.
	 * @param  string                   $did        The DID.
	 * @param  string                   $operation  The operation, for the exception.
	 *
	 * @throws RejectedException When there's no PDS, or its URL isn't one SafeHttp allows.
	 *
	 * @return string The PDS origin, `https://host`.
	 */
	protected function pdsUrl( array $document, string $did, string $operation ): string
	{
		foreach ( is_array( $document['service'] ?? null ) ? $document['service'] : [] as $service ) {
			if (
				! is_array( $service )
				|| ! in_array( $service['id'] ?? null, [ '#atproto_pds', $did . '#atproto_pds' ], true )
				|| 'AtprotoPersonalDataServer' !== ( $service['type'] ?? null )
				|| ! is_string( $service['serviceEndpoint'] ?? null )
			) {
				continue;
			}

			$path = parse_url( $service['serviceEndpoint'], PHP_URL_PATH );

			if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
				break;
			}

			try {
				return $this->http->check( $service['serviceEndpoint'] )->origin();
			} catch ( UnsafeRequestException $exception ) {
				throw $this->rejected( $exception->getMessage(), $operation, [ 'did' => $did, 'reason' => $exception->reason ] );
			}
		}

		throw $this->rejected( __( 'The account :did has no usable PDS.', [ 'did' => $did ] ), $operation, [ 'did' => $did ] );
	}

	/**
	 * Gets the PLC directory URL.
	 *
	 * @since 1.0.0
	 *
	 * @return string The URL.
	 */
	protected function plcUrl(): string
	{
		$url = config( 'social-media.bluesky.plc_url' );

		return is_string( $url ) && '' !== $url ? $url : self::DEFAULT_PLC_URL;
	}

	/**
	 * Builds a resolution failure.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $message    The message, safe to show.
	 * @param  string                $operation  The operation.
	 * @param  array<string, mixed>  $context    The context.
	 * @param  bool                  $retryable  Whether trying again later may work.
	 *
	 * @return RejectedException The exception.
	 */
	protected function rejected( string $message, string $operation, array $context = [], bool $retryable = false ): RejectedException
	{
		return new RejectedException( $message, Network::BLUESKY, $operation, $retryable, null, $context );
	}
}
