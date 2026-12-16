<?php

/**
 * BlueskyAuthPayload.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A Bluesky account's stored session.
 *
 * The session (access and refresh JWTs) is persisted and refreshed, never
 * created again for each publish, because `createSession` is tightly rate
 * limited. The app password is kept too, encrypted at rest with the rest of
 * the payload, so refreshAuth() can start a new session when the refresh JWT
 * has lapsed (0001). Refresh JWTs are single-use.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class BlueskyAuthPayload implements AuthPayload
{
	/**
	 * The payload schema version.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const VERSION = 1;

	/**
	 * How many seconds before the access JWT's expiry it's treated as expired.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const EXPIRY_LEEWAY_SECONDS = 30;

	/**
	 * Creates the payload.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $did               The account's DID.
	 * @param  string       $pdsUrl            The PDS URL, `https://host`.
	 * @param  string       $appPassword       The app password the session was created with.
	 * @param  string       $accessJwt         The access JWT.
	 * @param  string       $refreshJwt        The refresh JWT. Single-use.
	 * @param  int|null     $accessExpiresAt   When the access JWT expires, as a Unix timestamp, from its `exp` claim.
	 * @param  int|null     $refreshExpiresAt  When the refresh JWT expires, as a Unix timestamp.
	 * @param  string|null  $handle            The verified handle when the session was created.
	 */
	public function __construct(
		public string $did,
		public string $pdsUrl,
		#[SensitiveParameter] public string $appPassword,
		#[SensitiveParameter] public string $accessJwt,
		#[SensitiveParameter] public string $refreshJwt,
		public ?int $accessExpiresAt = null,
		public ?int $refreshExpiresAt = null,
		public ?string $handle = null,
	) {
	}

	/**
	 * Gets the payload's fields for var_dump(), print_r() and debug dumps.
	 *
	 * Secret values are replaced with `[redacted]`, so a dump in a log, a
	 * debug bar or Telescope never shows them.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The fields, with secrets redacted.
	 */
	public function __debugInfo(): array
	{
		return [
			'did'              => $this->did,
			'pdsUrl'           => $this->pdsUrl,
			'appPassword'      => self::redacted( $this->appPassword ),
			'accessJwt'        => self::redacted( $this->accessJwt ),
			'refreshJwt'       => self::redacted( $this->refreshJwt ),
			'accessExpiresAt'  => $this->accessExpiresAt,
			'refreshExpiresAt' => $this->refreshExpiresAt,
			'handle'           => $this->handle,
		];
	}

	/**
	 * Rebuilds a payload from its stored array.
	 *
	 * Missing fields become empty strings rather than errors, so a damaged row
	 * still loads. A client with an empty session gets an AuthenticationException
	 * on its first call, and the account is asked to reconnect.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The stored array.
	 *
	 * @return static The payload.
	 */
	public static function fromArray( array $data ): static
	{
		$string = static fn ( string $key ): string => is_scalar( $data[ $key ] ?? null ) ? (string) $data[ $key ] : '';
		$int    = static fn ( string $key ): ?int => is_int( $data[ $key ] ?? null ) ? $data[ $key ] : null;

		return new static(
			did: $string( 'did' ),
			pdsUrl: $string( 'pds_url' ),
			appPassword: $string( 'app_password' ),
			accessJwt: $string( 'access_jwt' ),
			refreshJwt: $string( 'refresh_jwt' ),
			accessExpiresAt: $int( 'access_expires_at' ),
			refreshExpiresAt: $int( 'refresh_expires_at' ),
			handle: '' === $string( 'handle' ) ? null : $string( 'handle' ),
		);
	}

	/**
	 * Builds a payload from a `createSession` or `refreshSession` response.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $did          The DID.
	 * @param  string       $pdsUrl       The PDS URL.
	 * @param  string       $appPassword  The app password.
	 * @param  string       $accessJwt    The access JWT.
	 * @param  string       $refreshJwt   The refresh JWT.
	 * @param  string|null  $handle       The verified handle.
	 *
	 * @return self The payload, with expiries read from the JWTs.
	 */
	public static function fromSession( string $did, string $pdsUrl, #[SensitiveParameter] string $appPassword, #[SensitiveParameter] string $accessJwt, #[SensitiveParameter] string $refreshJwt, ?string $handle = null ): self
	{
		return new self(
			did: $did,
			pdsUrl: $pdsUrl,
			appPassword: $appPassword,
			accessJwt: $accessJwt,
			refreshJwt: $refreshJwt,
			accessExpiresAt: BlueskyJwt::expiry( $accessJwt ),
			refreshExpiresAt: BlueskyJwt::expiry( $refreshJwt ),
			handle: $handle,
		);
	}

	/**
	 * Gets the payload schema version.
	 *
	 * @since 1.0.0
	 *
	 * @return int The version.
	 */
	public function version(): int
	{
		return self::VERSION;
	}

	/**
	 * Gets when the access JWT expires.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null The expiry, or null when the JWT carries none.
	 */
	public function expiresAt(): ?CarbonImmutable
	{
		return null === $this->accessExpiresAt ? null : CarbonImmutable::createFromTimestampUTC( $this->accessExpiresAt );
	}

	/**
	 * Checks whether the access JWT has expired, or is about to.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's within EXPIRY_LEEWAY_SECONDS of its expiry or past it.
	 */
	public function accessExpired(): bool
	{
		return null !== $this->accessExpiresAt && CarbonImmutable::now()->getTimestamp() >= $this->accessExpiresAt - self::EXPIRY_LEEWAY_SECONDS;
	}

	/**
	 * Gets the credential grant's key: `bluesky:{did}`.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function credentialKey(): string
	{
		return 'bluesky:' . $this->did;
	}

	/**
	 * Gets the PDS host, with any port.
	 *
	 * @since 1.0.0
	 *
	 * @return string The host.
	 */
	public function host(): string
	{
		return BlueskyApi::hostOf( $this->pdsUrl );
	}

	/**
	 * Checks whether the payload holds a session to send.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the DID, PDS URL and access JWT are set.
	 */
	public function isUsable(): bool
	{
		return '' !== $this->did && '' !== $this->pdsUrl && '' !== $this->accessJwt;
	}

	/**
	 * Converts the payload to its stored array.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The array.
	 */
	public function toArray(): array
	{
		return [
			'v'                  => self::VERSION,
			'did'                => $this->did,
			'handle'             => $this->handle,
			'pds_url'            => $this->pdsUrl,
			'app_password'       => $this->appPassword,
			'access_jwt'         => $this->accessJwt,
			'refresh_jwt'        => $this->refreshJwt,
			'access_expires_at'  => $this->accessExpiresAt,
			'refresh_expires_at' => $this->refreshExpiresAt,
		];
	}

	/**
	 * Redacts a secret for a debug dump.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $value  The secret.
	 *
	 * @return string|null `[redacted]`, or the value itself when it's empty or null.
	 */
	private static function redacted( ?string $value ): ?string
	{
		return null === $value || '' === $value ? $value : '[redacted]';
	}
}
