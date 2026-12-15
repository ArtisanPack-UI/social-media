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
		public string $clientSecret,
	) {
	}
}
