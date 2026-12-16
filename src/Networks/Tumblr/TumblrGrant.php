<?php

/**
 * TumblrGrant.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;

/**
 * The result of a Tumblr login: the user and every blog they can post to.
 *
 * All the blogs share one token set and the credential key
 * `tumblr:{client id}:{primary blog UUID}`. The host lets the user pick which blogs to connect
 * and passes each chosen one to SocialAccount::connect().
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TumblrGrant
{
	/**
	 * Creates the grant.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                  $userName  The Tumblr user's name.
	 * @param  list<ConnectedAccount>  $blogs     One account per blog the user can post to, primary blog first.
	 */
	public function __construct(
		public string $userName,
		public array $blogs,
	) {
	}

	/**
	 * Finds a blog by its UUID or name.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $identifier  The blog's UUID, such as `t:0aY0xL2Fi1OFJg4YxpmegQ`, or its name.
	 *
	 * @return ConnectedAccount|null The blog, or null when the user can't post to it.
	 */
	public function blog( string $identifier ): ?ConnectedAccount
	{
		foreach ( $this->blogs as $blog ) {
			if ( $blog->externalId === $identifier || $blog->handle === $identifier ) {
				return $blog;
			}
		}

		return null;
	}
}
