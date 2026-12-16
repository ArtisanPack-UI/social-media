<?php

/**
 * MastodonAuthPayload.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A Mastodon account's stored credentials.
 *
 * The payload copies the app's client id and secret, so the package can
 * revoke the token without asking the host (0001). Mastodon tokens don't
 * expire, so expiresAt() is always null.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class MastodonAuthPayload implements AuthPayload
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
	 * @param  string    $instanceUrl   The normalized instance URL, `https://host`.
	 * @param  string    $accountId     The account's id on the instance.
	 * @param  string    $clientId      The app's client id.
	 * @param  string    $clientSecret  The app's client secret.
	 * @param  string    $accessToken   The access token.
	 * @param  string    $tokenType     The token type, normally `Bearer`.
	 * @param  string    $scope         The granted scopes, space-separated.
	 * @param  int|null  $createdAt     When the token was issued, as a Unix timestamp.
	 */
	public function __construct(
		public string $instanceUrl,
		public string $accountId,
		public string $clientId,
		#[SensitiveParameter] public string $clientSecret,
		#[SensitiveParameter] public string $accessToken,
		public string $tokenType = 'Bearer',
		public string $scope = '',
		public ?int $createdAt = null,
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
			'instanceUrl'  => $this->instanceUrl,
			'accountId'    => $this->accountId,
			'clientId'     => $this->clientId,
			'clientSecret' => self::redacted( $this->clientSecret ),
			'accessToken'  => self::redacted( $this->accessToken ),
			'tokenType'    => $this->tokenType,
			'scope'        => $this->scope,
			'createdAt'    => $this->createdAt,
		];
	}

	/**
	 * Rebuilds a payload from its stored array.
	 *
	 * Missing fields become empty strings rather than errors, so a damaged
	 * row still loads. A client with an empty token gets an
	 * AuthenticationException on its first call, and the account is asked to
	 * reconnect.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The stored array.
	 *
	 * @return static The payload.
	 */
	public static function fromArray( array $data ): static
	{
		$string = static fn ( string $key, string $default = '' ): string => is_scalar( $data[ $key ] ?? null ) ? (string) $data[ $key ] : $default;

		return new static(
			instanceUrl: $string( 'instance_url' ),
			accountId: $string( 'account_id' ),
			clientId: $string( 'client_id' ),
			clientSecret: $string( 'client_secret' ),
			accessToken: $string( 'access_token' ),
			tokenType: $string( 'token_type', 'Bearer' ),
			scope: $string( 'scope' ),
			createdAt: is_int( $data['created_at'] ?? null ) ? $data['created_at'] : null,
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
	 * Gets when the token expires. Mastodon tokens don't.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonImmutable|null Always null.
	 */
	public function expiresAt(): ?CarbonImmutable
	{
		return null;
	}

	/**
	 * Gets the credential grant's key: `mastodon:{instance host}:{account id}`.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function credentialKey(): string
	{
		return 'mastodon:' . $this->host() . ':' . $this->accountId;
	}

	/**
	 * Gets the instance's host, with any port.
	 *
	 * @since 1.0.0
	 *
	 * @return string The host.
	 */
	public function host(): string
	{
		return MastodonApi::hostOf( $this->instanceUrl );
	}

	/**
	 * Checks whether the payload holds a token to send.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the instance URL and access token are set.
	 */
	public function isUsable(): bool
	{
		return '' !== $this->instanceUrl && '' !== $this->accessToken;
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
			'v'             => self::VERSION,
			'instance_url'  => $this->instanceUrl,
			'account_id'    => $this->accountId,
			'client_id'     => $this->clientId,
			'client_secret' => $this->clientSecret,
			'access_token'  => $this->accessToken,
			'token_type'    => $this->tokenType,
			'scope'         => $this->scope,
			'created_at'    => $this->createdAt,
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
