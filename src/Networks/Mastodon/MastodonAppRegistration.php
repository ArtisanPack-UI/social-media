<?php

/**
 * MastodonAppRegistration.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * An app registered on one Mastodon instance.
 *
 * MastodonAuth::registerApp() returns it. The host stores it, once per
 * instance, and passes it back to authorizeUrl(), exchangeCode() and
 * revoke(). toArray() and fromArray() round-trip it for storage. The client
 * secret is a secret: store it encrypted.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class MastodonAppRegistration
{
	/**
	 * Creates the registration.
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $instanceUrl   The normalized instance URL, `https://host`.
	 * @param  string        $clientId      The client id.
	 * @param  string        $clientSecret  The client secret.
	 * @param  list<string>  $redirectUris  The registered redirect URIs.
	 * @param  list<string>  $scopes        The registered scopes.
	 *
	 * @throws InvalidArgumentException When the instance URL isn't an http or https origin.
	 */
	public function __construct(
		public string $instanceUrl,
		public string $clientId,
		#[SensitiveParameter] public string $clientSecret,
		public array $redirectUris,
		public array $scopes = MastodonAuth::DEFAULT_SCOPES,
	) {
		if ( 1 !== preg_match( '#^https?://[^/?\#\s@]+$#i', $instanceUrl ) ) {
			throw new InvalidArgumentException( 'A Mastodon app registration\'s instance URL must be an http or https origin, such as https://mastodon.social.' );
		}
	}

	/**
	 * Gets the registration's fields for var_dump(), print_r() and debug dumps.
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
			'clientId'     => $this->clientId,
			'clientSecret' => self::redacted( $this->clientSecret ),
			'redirectUris' => $this->redirectUris,
			'scopes'       => $this->scopes,
		];
	}

	/**
	 * Rebuilds a registration from its stored array.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, mixed>  $data  The stored array.
	 *
	 * @throws InvalidArgumentException When a required field is missing, or the instance URL isn't an http or https origin.
	 *
	 * @return self The registration.
	 */
	public static function fromArray( array $data ): self
	{
		foreach ( [ 'instance_url', 'client_id', 'client_secret' ] as $key ) {
			if ( ! is_string( $data[ $key ] ?? null ) || '' === $data[ $key ] ) {
				throw new InvalidArgumentException( sprintf( 'A Mastodon app registration needs a non-empty [%s].', $key ) );
			}
		}

		return new self(
			instanceUrl: $data['instance_url'],
			clientId: $data['client_id'],
			clientSecret: $data['client_secret'],
			redirectUris: self::strings( $data['redirect_uris'] ?? [] ),
			scopes: isset( $data['scopes'] ) ? self::strings( $data['scopes'] ) : MastodonAuth::DEFAULT_SCOPES,
		);
	}

	/**
	 * Converts the registration to an array for storage.
	 *
	 * @since 1.0.0
	 *
	 * @return array{instance_url: string, client_id: string, client_secret: string, redirect_uris: list<string>, scopes: list<string>} The array.
	 */
	public function toArray(): array
	{
		return [
			'instance_url'  => $this->instanceUrl,
			'client_id'     => $this->clientId,
			'client_secret' => $this->clientSecret,
			'redirect_uris' => $this->redirectUris,
			'scopes'        => $this->scopes,
		];
	}

	/**
	 * Reads a list of strings.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $value  The value.
	 *
	 * @return list<string> The strings, skipping anything else.
	 */
	private static function strings( mixed $value ): array
	{
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : [];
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
