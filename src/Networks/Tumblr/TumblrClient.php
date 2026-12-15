<?php

/**
 * TumblrClient.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\LazyOpenStream;
use JsonException;

/**
 * Publishes to, reads from and deletes on one Tumblr blog.
 *
 * The account's external id is the blog's UUID, which every call uses as the
 * blog identifier. The client reads the account's credentials on every call
 * and never writes the account (0001).
 *
 * Tumblr has no idempotency key, so idempotency() is none(): an ambiguous
 * post fails its target with a "may have posted" message rather than being
 * sent again. Tumblr has no threads either, so the client doesn't implement
 * SupportsThreads.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TumblrClient implements NetworkClient
{
	/**
	 * The whole-request timeout for a post with images, in seconds. The images travel in the same request.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const UPLOAD_TIMEOUT = 120;

	/**
	 * The page size for `GET /v2/blog/{blog}/posts`, Tumblr's maximum.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const POSTS_PAGE_SIZE = 20;

	/**
	 * How many pages of recent posts fetchPostMetrics() reads before looking up the rest one at a time.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const METRICS_MAX_PAGES = 5;

	/**
	 * Creates the client.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account     The account.
	 * @param  TumblrApi      $api         The API.
	 * @param  TumblrAuth     $tumblrAuth  The auth helpers, for refresh.
	 */
	public function __construct(
		protected SocialAccount $account,
		protected TumblrApi $api,
		protected TumblrAuth $tumblrAuth,
	) {
	}

	/**
	 * Publishes one segment as an NPF post, with its images in the same multipart request.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @throws AmbiguousException|RejectedException When Tumblr refuses the post or doesn't confirm it.
	 *
	 * @return PublishedPost The post.
	 */
	public function publish( PublishRequest $request ): PublishedPost
	{
		$auth    = $this->auth( 'publish' );
		$options = $this->postOptions( $request );

		$response = $this->api->send( 'POST', $this->blogPath( '/posts' ), 'publish', $options, $auth->accessToken, posting: true );
		$created  = $this->api->envelope( $response, 'publish', posting: true );
		$id       = $this->stringField( $created, 'id' ) ?? $this->stringField( $created, 'id_string' );

		if ( null === $id ) {
			throw new AmbiguousException(
				__( 'Tumblr accepted the post but did not return its id.' ),
				Network::TUMBLR,
				'publish',
				$response->status(),
			);
		}

		return new PublishedPost(
			reference: new PostReference( $id, $this->postUrl( $id ) ),
			publishedAt: CarbonImmutable::now( 'UTC' ),
		);
	}

	/**
	 * Deletes a post. One that's already gone counts as deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The post.
	 *
	 * @throws RejectedException When Tumblr refuses the delete.
	 */
	public function delete( PostReference $post ): void
	{
		$auth = $this->auth( 'delete' );

		try {
			$this->api->send( 'POST', $this->blogPath( '/post/delete' ), 'delete', [ 'form_params' => [ 'id' => $post->id ] ], $auth->accessToken );
		} catch ( RejectedException $exception ) {
			if ( 404 !== $exception->httpStatus ) {
				throw $exception;
			}
		}
	}

	/**
	 * Reads the blog's follower count. Tumblr reports no following or post count for it here.
	 *
	 * @since 1.0.0
	 *
	 * @throws RejectedException When Tumblr refuses the read.
	 *
	 * @return AccountMetrics The counts.
	 */
	public function fetchAccountMetrics(): AccountMetrics
	{
		$auth      = $this->auth( 'fetchAccountMetrics' );
		$response  = $this->api->send( 'GET', $this->blogPath( '/followers' ), 'fetchAccountMetrics', [ 'query' => [ 'limit' => 1 ] ], $auth->accessToken );
		$followers = $this->api->envelope( $response, 'fetchAccountMetrics' )['total_users'] ?? null;

		return new AccountMetrics( followers: is_int( $followers ) && $followers >= 0 ? $followers : null );
	}

	/**
	 * Reads note counts for posts.
	 *
	 * Reads up to METRICS_MAX_PAGES pages of the blog's recent posts, matching
	 * them by id, then looks up any post still missing on its own with `id=`.
	 * Tumblr reports notes only, which count likes, reblogs and replies together.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The posts.
	 *
	 * @throws RejectedException When Tumblr refuses a read, other than with 404 for a single post.
	 *
	 * @return array<array-key, PostMetrics> Keyed by post id. PHP stores a numeric id, which Tumblr ids are, as an int key, so look metrics up by id rather than comparing keys strictly. Deleted posts are left out.
	 */
	public function fetchPostMetrics( array $posts ): array
	{
		$auth    = $this->auth( 'fetchPostMetrics' );
		$wanted  = array_fill_keys( array_map( static fn ( PostReference $post ): string => $post->id, $posts ), true );
		$metrics = [];

		for ( $page = 0; $page < self::METRICS_MAX_PAGES && [] !== $wanted; $page++ ) {
			$found = $this->posts( $auth, [ 'offset' => $page * self::POSTS_PAGE_SIZE, 'limit' => self::POSTS_PAGE_SIZE ] );

			$this->collectMetrics( $found, $wanted, $metrics );

			if ( count( $found ) < self::POSTS_PAGE_SIZE ) {
				break;
			}
		}

		foreach ( array_keys( $wanted ) as $id ) {
			try {
				$this->collectMetrics( $this->posts( $auth, [ 'id' => (string) $id ] ), $wanted, $metrics );
			} catch ( RejectedException $exception ) {
				if ( 404 !== $exception->httpStatus ) {
					throw $exception;
				}
			}
		}

		return $metrics;
	}

	/**
	 * Proves the token works and that the user can still post to the blog.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException When the token is refused or the user can no longer post to the blog.
	 * @throws RejectedException       When Tumblr can't be read.
	 *
	 * @return AccountProfile The blog's profile.
	 */
	public function verifyAuth(): AccountProfile
	{
		$auth = $this->auth( 'verifyAuth' );
		$user = $this->tumblrAuth->user( $auth->accessToken, 'verifyAuth' );

		foreach ( TumblrBlog::allFromUser( $user ) as $blog ) {
			if ( $blog->uuid === $this->account->external_id ) {
				return new AccountProfile(
					externalId: $blog->uuid,
					handle: $blog->name,
					displayName: $blog->displayName(),
					avatarUrl: $blog->avatarUrl,
					profileUrl: $blog->url,
					metadata: $blog->metadata( is_string( $user['name'] ?? null ) && '' !== $user['name'] ? $user['name'] : $auth->userName ),
				);
			}
		}

		throw new AuthenticationException(
			__( 'The Tumblr user can no longer post to this blog. Reconnect it.' ),
			Network::TUMBLR,
			'verifyAuth',
			null,
		);
	}

	/**
	 * Exchanges the refresh token for new tokens. It doesn't persist anything.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException When the account can't be refreshed or the refresh token is refused.
	 * @throws RejectedException       When Tumblr can't be reached or refuses the request otherwise.
	 *
	 * @return AuthPayload The new payload.
	 */
	public function refreshAuth(): AuthPayload
	{
		$auth = $this->account->auth;

		if ( ! $auth instanceof TumblrAuthPayload || ! $auth->isRefreshable() ) {
			throw new AuthenticationException(
				__( 'The Tumblr account has no usable credentials. Reconnect it.' ),
				Network::TUMBLR,
				'refreshAuth',
				null,
			);
		}

		return $this->tumblrAuth->refresh( $auth->app(), $auth );
	}

	/**
	 * Gets the guarantee for a repeated publish: none, because Tumblr takes no idempotency key.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The guarantee.
	 */
	public function idempotency(): IdempotencyGuarantee
	{
		return IdempotencyGuarantee::none();
	}

	/**
	 * Builds the request options for a new post: a JSON body, or multipart with the JSON first when there are images.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @throws RejectedException When the body can't be encoded or an image can't be read.
	 *
	 * @return array<string, mixed> The SafeHttp options.
	 */
	protected function postOptions( PublishRequest $request ): array
	{
		try {
			$json = json_encode(
				[ 'content' => TumblrNpf::content( $request ), 'state' => 'published' ],
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
			);
		} catch ( JsonException $exception ) {
			throw new RejectedException( __( 'The post could not be encoded for Tumblr.' ), Network::TUMBLR, 'publish', false, null, [], $exception );
		}

		if ( [] === $request->media ) {
			return [ 'body' => $json, 'headers' => [ 'Content-Type' => 'application/json' ] ];
		}

		$multipart = [ [ 'name' => 'json', 'contents' => $json, 'headers' => [ 'Content-Type' => 'application/json' ] ] ];

		foreach ( array_values( $request->media ) as $index => $media ) {
			if ( ! is_file( $media->path ) || ! is_readable( $media->path ) ) {
				throw new RejectedException( __( 'The image to upload could not be read.' ), Network::TUMBLR, 'publish', false );
			}

			$multipart[] = [
				'name'     => TumblrNpf::identifier( $index ),
				'contents' => new LazyOpenStream( $media->path, 'rb' ),
				'filename' => basename( $media->path ),
				'headers'  => [ 'Content-Type' => $media->mime ],
			];
		}

		return [ 'multipart' => $multipart, 'timeout' => self::UPLOAD_TIMEOUT ];
	}

	/**
	 * Reads posts from `GET /v2/blog/{blog}/posts`.
	 *
	 * The consumer key is sent as `api_key` as well as the bearer token, since
	 * the docs list this endpoint as API-key authenticated.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrAuthPayload     $auth   The credentials.
	 * @param  array<string, mixed>  $query  The query: `offset` and `limit`, or `id`.
	 *
	 * @throws RejectedException When Tumblr refuses the read, or the response has no `posts` list (retryable).
	 *
	 * @return list<array<array-key, mixed>> The posts.
	 */
	protected function posts( TumblrAuthPayload $auth, array $query ): array
	{
		$response = $this->api->send(
			'GET',
			$this->blogPath( '/posts' ),
			'fetchPostMetrics',
			[ 'query' => [ 'api_key' => $auth->clientId, ...$query ] ],
			$auth->accessToken,
		);

		$posts = $this->api->envelope( $response, 'fetchPostMetrics' )['posts'] ?? null;

		if ( ! is_array( $posts ) || ! array_is_list( $posts ) ) {
			throw new RejectedException( __( 'Tumblr sent a response that could not be read.' ), Network::TUMBLR, 'fetchPostMetrics', true, $response->status() );
		}

		return array_values( array_filter( $posts, 'is_array' ) );
	}

	/**
	 * Moves the wanted posts found in a page into the metrics.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<array<array-key, mixed>>  $posts    The posts read.
	 * @param  array<array-key, true>         $wanted   The ids still wanted, as keys. Found ids are removed.
	 * @param  array<array-key, PostMetrics>  $metrics  The metrics so far.
	 */
	protected function collectMetrics( array $posts, array &$wanted, array &$metrics ): void
	{
		foreach ( $posts as $post ) {
			$id = $this->stringField( $post, 'id_string' ) ?? $this->stringField( $post, 'id' );

			if ( null === $id || ! isset( $wanted[ $id ] ) ) {
				continue;
			}

			$notes          = $post['note_count'] ?? null;
			$metrics[ $id ] = new PostMetrics( notes: is_int( $notes ) && $notes >= 0 ? $notes : null );

			unset( $wanted[ $id ] );
		}
	}

	/**
	 * Builds a path under the account's blog.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $suffix  The rest of the path, starting with `/`.
	 *
	 * @return string `/v2/blog/{blog uuid}{suffix}`. Anything other than UUID characters is percent-encoded, dots included, so the id can't climb out of the blog's path.
	 */
	protected function blogPath( string $suffix ): string
	{
		$blog = (string) $this->account->external_id;

		$segment = 1 === preg_match( '/^[A-Za-z0-9:_-]+$/', $blog ) ? $blog : str_replace( '.', '%2E', rawurlencode( $blog ) );

		return '/v2/blog/' . $segment . $suffix;
	}

	/**
	 * Builds a post's permalink from the blog's name.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $id  The post id.
	 *
	 * @return string|null The URL, or null when the blog's name isn't known.
	 */
	protected function postUrl( string $id ): ?string
	{
		$name = $this->account->metadata['blog_name'] ?? $this->account->handle;

		return is_string( $name ) && '' !== $name ? 'https://www.tumblr.com/' . rawurlencode( $name ) . '/' . rawurlencode( $id ) : null;
	}

	/**
	 * Gets the account's credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $operation  The operation, for the exception.
	 *
	 * @throws AuthenticationException When the account has no usable Tumblr credentials.
	 *
	 * @return TumblrAuthPayload The credentials.
	 */
	protected function auth( string $operation ): TumblrAuthPayload
	{
		$auth = $this->account->auth;

		if ( ! $auth instanceof TumblrAuthPayload || ! $auth->isUsable() ) {
			throw new AuthenticationException(
				__( 'The Tumblr account has no usable credentials. Reconnect it.' ),
				Network::TUMBLR,
				$operation,
				null,
			);
		}

		return $auth;
	}

	/**
	 * Reads an id field.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The decoded entity.
	 * @param  string                   $key   The field.
	 *
	 * @return string|null The value, or null when it's missing or empty.
	 */
	protected function stringField( array $data, string $key ): ?string
	{
		$value = $data[ $key ] ?? null;

		return ( is_string( $value ) && '' !== $value ) || is_int( $value ) ? (string) $value : null;
	}
}
