<?php

/**
 * TumblrAppCredentials.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use SensitiveParameter;

/**
 * A Tumblr app's OAuth consumer key and secret.
 *
 * The host registers the app at tumblr.com/oauth/apps and collects these in
 * its own settings; the package never reads them from config (0001). They're
 * copied into every payload the app issues, because a refresh token only
 * works with the client that issued it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TumblrAppCredentials
{
	/**
	 * Creates the credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $clientId      The OAuth consumer key.
	 * @param  string  $clientSecret  The OAuth consumer secret.
	 */
	public function __construct(
		public string $clientId,
		#[SensitiveParameter] public string $clientSecret,
	) {
	}

	/**
	 * Gets the credentials' fields for var_dump(), print_r() and debug dumps.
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
