<?php

/**
 * TumblrAuthPayload.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A Tumblr login's stored credentials.
 *
 * One payload covers every blog connected from the same login: it holds
 * nothing blog-specific, so a refresh can write the same payload to all of
 * them (0001). The app's consumer key and secret are copied in, because the
 * refresh token only works with the client that issued it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TumblrAuthPayload implements AuthPayload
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
	 * @param  string    $clientId      The app's consumer key.
	 * @param  string    $clientSecret  The app's consumer secret.
	 * @param  string    $accessToken   The access token.
	 * @param  string    $refreshToken  The refresh token.
	 * @param  int|null  $expiresAt     When the access token expires, as a Unix timestamp.
	 * @param  string    $scope         The granted scopes, space-separated.
	 * @param  string    $userName      The Tumblr user's name, for display.
	 * @param  string    $tokenType     The token type, normally `bearer`.
	 * @param  string    $grantId       The primary blog's UUID, which identifies the login in credentialKey().
	 */
	public function __construct(
		public string $clientId,
		#[SensitiveParameter] public string $clientSecret,
		#[SensitiveParameter] public string $accessToken,
		#[SensitiveParameter] public string $refreshToken,
		public ?int $expiresAt,
		public string $scope,
		public string $userName,
		public string $tokenType = 'bearer',
		public string $grantId = '',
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
			'clientId'     => $this->clientId,
			'clientSecret' => self::redacted( $this->clientSecret ),
			'accessToken'  => self::redacted( $this->accessToken ),
			'refreshToken' => self::redacted( $this->refreshToken ),
			'expiresAt'    => $this->expiresAt,
			'scope'        => $this->scope,
			'userName'     => $this->userName,
			'tokenType'    => $this->tokenType,
			'grantId'      => $this->grantId,
		];
	}

	/**
	 * Rebuilds a payload from its stored array.
	 *
	 * Missing fields become empty strings rather than errors, so a damaged row
	 * still loads. A client with an empty token gets an AuthenticationException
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
		$string = static fn ( string $key, string $default = '' ): string => is_scalar( $data[ $key ] ?? null ) ? (string) $data[ $key ] : $default;

		return new static(
			clientId: $string( 'client_id' ),
			clientSecret: $string( 'client_secret' ),
			accessToken: $string( 'access_token' ),
			refreshToken: $string( 'refresh_token' ),
			expiresAt: is_int( $data['expires_at'] ?? null ) ? $data['expires_at'] : null,
			scope: $string( 'scope' ),
			userName: $string( 'user_name' ),
			tokenType: $string( 'token_type', 'bearer' ),
			grantId: $string( 'grant_id' ),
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
	 * @return CarbonImmutable|null The expiry, in UTC, or null when it isn't known.
	 */
	public function expiresAt(): ?CarbonImmutable
	{
		return null === $this->expiresAt ? null : CarbonImmutable::createFromTimestamp( $this->expiresAt, 'UTC' );
	}

	/**
	 * Gets the credential grant's key, shared by every blog from the login.
	 *
	 * The key is `tumblr:{client id}:{primary blog UUID}`. The user name
	 * isn't used: it follows the primary blog's name, which can be renamed and
	 * then claimed by someone else, and two logins sharing a key would
	 * overwrite each other's tokens on refresh. The client id is included so
	 * that a blog reconnected through a new app doesn't share its key with
	 * siblings still on the old app's grant. A payload without a grant id (a
	 * login with no blogs) falls back to `tumblr:{client id}:name:{user name}`.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function credentialKey(): string
	{
		$login = '' === $this->grantId ? 'name:' . $this->userName : $this->grantId;

		return 'tumblr:' . $this->clientId . ':' . $login;
	}

	/**
	 * Gets the app credentials that issued the grant.
	 *
	 * @since 1.0.0
	 *
	 * @return TumblrAppCredentials The credentials.
	 */
	public function app(): TumblrAppCredentials
	{
		return new TumblrAppCredentials( $this->clientId, $this->clientSecret );
	}

	/**
	 * Checks whether the payload holds a token to send.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the access token is set.
	 */
	public function isUsable(): bool
	{
		return '' !== $this->accessToken;
	}

	/**
	 * Checks whether the payload can be refreshed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the refresh token and app credentials are set.
	 */
	public function isRefreshable(): bool
	{
		return '' !== $this->refreshToken && '' !== $this->clientId && '' !== $this->clientSecret;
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
			'client_id'     => $this->clientId,
			'client_secret' => $this->clientSecret,
			'access_token'  => $this->accessToken,
			'refresh_token' => $this->refreshToken,
			'expires_at'    => $this->expiresAt,
			'scope'         => $this->scope,
			'user_name'     => $this->userName,
			'token_type'    => $this->tokenType,
			'grant_id'      => $this->grantId,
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
