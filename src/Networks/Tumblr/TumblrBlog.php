<?php

/**
 * TumblrBlog.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

/**
 * The profile fields read from a blog in a `GET /v2/user/info` response.
 *
 * The external id is the blog's UUID (`t:…`), which survives a rename; the
 * blog's name is the handle (0001).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class TumblrBlog
{
	/**
	 * Creates the blog.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $uuid        The blog's UUID.
	 * @param  string       $name        The blog's short name.
	 * @param  string|null  $title       The blog's title.
	 * @param  string|null  $avatarUrl   The widest avatar's URL.
	 * @param  string|null  $url         The blog's URL.
	 * @param  bool         $primary     Whether it's the user's primary blog.
	 * @param  int|null     $followers   The follower count, when reported.
	 */
	public function __construct(
		public string $uuid,
		public string $name,
		public ?string $title,
		public ?string $avatarUrl,
		public ?string $url,
		public bool $primary,
		public ?int $followers,
	) {
	}

	/**
	 * Reads one entry of `user.blogs`.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $blog  The decoded entry.
	 *
	 * @return self|null The blog, or null when it has no UUID or name.
	 */
	public static function fromArray( mixed $blog ): ?self
	{
		if ( ! is_array( $blog ) ) {
			return null;
		}

		$uuid = self::string( $blog, 'uuid' );
		$name = self::string( $blog, 'name' );

		if ( null === $uuid || null === $name ) {
			return null;
		}

		return new self(
			uuid: $uuid,
			name: $name,
			title: self::string( $blog, 'title' ),
			avatarUrl: self::avatar( $blog['avatar'] ?? null ),
			url: self::string( $blog, 'url' ),
			primary: true === ( $blog['primary'] ?? null ),
			followers: is_int( $blog['followers'] ?? null ) && $blog['followers'] >= 0 ? $blog['followers'] : null,
		);
	}

	/**
	 * Reads every blog in a `user/info` response, primary blog first.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $user  The decoded `user` object.
	 *
	 * @return list<self> The blogs. Entries without a UUID or name are left out.
	 */
	public static function allFromUser( array $user ): array
	{
		$blogs = array_values( array_filter( array_map(
			static fn ( mixed $blog ): ?self => self::fromArray( $blog ),
			is_array( $user['blogs'] ?? null ) ? array_values( $user['blogs'] ) : [],
		) ) );

		usort( $blogs, static fn ( self $a, self $b ): int => (int) $b->primary <=> (int) $a->primary );

		return $blogs;
	}

	/**
	 * Gets the name shown for the blog: its title, or its name when it has none.
	 *
	 * @since 1.0.0
	 *
	 * @return string The display name.
	 */
	public function displayName(): string
	{
		return $this->title ?? $this->name;
	}

	/**
	 * Gets the non-secret facts kept in the account's metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $userName  The Tumblr user's name.
	 *
	 * @return array<string, mixed> The metadata.
	 */
	public function metadata( string $userName ): array
	{
		return [ 'blog_name' => $this->name, 'user_name' => $userName, 'primary' => $this->primary ];
	}

	/**
	 * Picks the widest avatar from the blog's `avatar` list.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $avatars  The decoded list of `{width, height, url}`.
	 *
	 * @return string|null The URL, or null when there's none.
	 */
	private static function avatar( mixed $avatars ): ?string
	{
		$best  = null;
		$width = -1;

		foreach ( is_array( $avatars ) ? $avatars : [] as $avatar ) {
			$url = is_array( $avatar ) ? self::string( $avatar, 'url' ) : null;
			$w   = is_array( $avatar ) && is_int( $avatar['width'] ?? null ) ? $avatar['width'] : 0;

			if ( null !== $url && $w > $width ) {
				$best  = $url;
				$width = $w;
			}
		}

		return $best;
	}

	/**
	 * Reads a non-empty string field.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The entity.
	 * @param  string                   $key   The field.
	 *
	 * @return string|null The value, or null.
	 */
	private static function string( array $data, string $key ): ?string
	{
		$value = $data[ $key ] ?? null;

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
