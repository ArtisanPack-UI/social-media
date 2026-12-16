<?php

/**
 * Fake auth payload.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A network-neutral payload for tests and factories.
 *
 * Holds a token pair and an optional expiry, enough to exercise encryption,
 * credential keys and refresh without a real network.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class FakeAuthPayload implements AuthPayload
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
	 * Creates the payload.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $accessToken   The access token.
	 * @param  string|null           $refreshToken  The refresh token.
	 * @param  string                $grant         Identifies the grant; accounts sharing one share a credential key.
	 * @param  CarbonImmutable|null  $expiresAt     When the access token expires, or null.
	 */
	public function __construct(
		#[SensitiveParameter] public string $accessToken,
		#[SensitiveParameter] public ?string $refreshToken = null,
		public string $grant = 'fake',
		public ?CarbonImmutable $expiresAt = null,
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
			'accessToken'  => self::redacted( $this->accessToken ),
			'refreshToken' => self::redacted( $this->refreshToken ),
			'grant'        => $this->grant,
			'expiresAt'    => $this->expiresAt,
		];
	}

	/**
	 * Rebuilds a payload from toArray() output.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The stored payload data.
	 *
	 * @return static The payload.
	 */
	public static function fromArray( array $data ): static
	{
		return new static(
			accessToken: (string) ( $data['access_token'] ?? '' ),
			refreshToken: isset( $data['refresh_token'] ) ? (string) $data['refresh_token'] : null,
			grant: (string) ( $data['grant'] ?? 'fake' ),
			expiresAt: isset( $data['expires_at'] ) ? CarbonImmutable::parse( (string) $data['expires_at'] )->utc() : null,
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
	 * Gets when the access token expires.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null The expiry, or null.
	 */
	public function expiresAt(): ?CarbonImmutable
	{
		return $this->expiresAt;
	}

	/**
	 * Gets the credential grant key.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function credentialKey(): string
	{
		return 'fake:' . $this->grant;
	}

	/**
	 * Serializes the payload.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The payload data, including `v`.
	 */
	public function toArray(): array
	{
		return [
			'v'             => self::VERSION,
			'access_token'  => $this->accessToken,
			'refresh_token' => $this->refreshToken,
			'grant'         => $this->grant,
			'expires_at'    => $this->expiresAt?->utc()->toIso8601String(),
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
