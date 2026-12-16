<?php

/**
 * BlueskyClient.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AmbiguousException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Publishes to, reads from and deletes on one Bluesky account.
 *
 * Posts are `app.bsky.feed.post` records written with `createRecord` under a
 * record key derived from the segment's idempotency key (BlueskyRecordKey),
 * and carry that idempotency key in the KEY_FIELD field. Before writing, the
 * client reads the key with `getRecord`: this segment's record there was
 * created by an earlier attempt, and is returned as the published post
 * instead of being sent again. Another segment's record there (two keys made
 * in the same millisecond can derive the same TID) moves the client on to the
 * next key in a fixed sequence, so a retry always lands on its own record. That's why the guarantee is
 * permanent(). A duplicate key on `createRecord` comes back as a generic 500,
 * so a 5xx or lost response is checked with `getRecord` once more before it's
 * reported as ambiguous.
 *
 * The client reads the stored session and never writes the account (0001). An
 * access JWT that has expired is reported as an AuthenticationException
 * without a call, so the caller refreshes it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyClient implements NetworkClient, SupportsThreads
{
	/**
	 * The collection posts are written to.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const COLLECTION = 'app.bsky.feed.post';

	/**
	 * The web URL profiles live under.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PROFILE_URL = 'https://bsky.app/profile/';

	/**
	 * The most URIs sent in one `app.bsky.feed.getPosts` call.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const METRICS_BATCH_SIZE = 25;

	/**
	 * The most distinct mentioned handles resolved for one post. Mentions past this stay plain text.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_MENTION_LOOKUPS = 20;

	/**
	 * The record field that carries the segment's idempotency key.
	 *
	 * Lexicon records accept extra fields. A lookup only counts a record as
	 * the segment's own when this field matches, so a segment whose derived
	 * record key collides with another's moves on to the next key instead of
	 * taking the other post for its own.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const KEY_FIELD = 'artisanpackIdempotencyKey';

	/**
	 * The most record keys tried for one segment before giving up.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_RECORD_KEY_PROBES = 16;

	/**
	 * The total time mention lookups may take for one post, in seconds.
	 *
	 * Kept well under the publish job's timeout. Mentions not resolved in time stay plain text.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MENTION_LOOKUP_BUDGET = 10;

	/**
	 * The timeout for resolving one mentioned handle, in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MENTION_LOOKUP_TIMEOUT = 5;

	/**
	 * Creates the client.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount            $account    The account.
	 * @param  BlueskyApi               $api        The API.
	 * @param  BlueskyAuth              $auth       The session helpers, for refreshAuth().
	 * @param  BlueskyIdentityResolver  $resolver   Finds the PDS again when a new session is needed.
	 * @param  BlueskyMediaUploader     $uploader   The image uploader.
	 * @param  BlueskyLinkCards         $linkCards  The link-card builder.
	 * @param  BlueskyRichText          $richText   Builds the sent text and its facets.
	 */
	public function __construct(
		protected SocialAccount $account,
		protected BlueskyApi $api,
		protected BlueskyAuth $auth,
		protected BlueskyIdentityResolver $resolver,
		protected BlueskyMediaUploader $uploader,
		protected BlueskyLinkCards $linkCards,
		protected BlueskyRichText $richText,
	) {
	}

	/**
	 * Parses an `at://` URI.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $uri  The URI.
	 *
	 * @return array{repo: string, collection: string, rkey: string}|null The parts, or null when it isn't a record URI.
	 */
	public static function parseAtUri( string $uri ): ?array
	{
		if ( 1 !== preg_match( '#^at://([^/?\#]+)/([a-zA-Z0-9.-]+)/([A-Za-z0-9._:~-]{1,512})$#', $uri, $matches ) ) {
			return null;
		}

		return [ 'repo' => $matches[1], 'collection' => $matches[2], 'rkey' => $matches[3] ];
	}

	/**
	 * Publishes one segment as a top-level post.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @throws AmbiguousException|RejectedException When the PDS refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The post. Its reference's id is the AT-URI and `meta.cid` its CID.
	 */
	public function publish( PublishRequest $request ): PublishedPost
	{
		return $this->post( $request, null, 'publish' );
	}

	/**
	 * Publishes one segment as a reply, with both the thread's root and the parent.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 * @param  ReplyContext    $replyTo  The thread.
	 *
	 * @throws AmbiguousException|RejectedException When the PDS refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The reply.
	 */
	public function publishReply( PublishRequest $request, ReplyContext $replyTo ): PublishedPost
	{
		return $this->post( $request, $replyTo, 'publishReply' );
	}

	/**
	 * Deletes a post with `deleteRecord`. One that's already gone counts as deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference  $post  The post.
	 *
	 * @throws RejectedException When the reference isn't one of this account's posts, or the PDS refuses the delete.
	 */
	public function delete( PostReference $post ): void
	{
		$auth = $this->session( 'delete' );
		$rkey = $this->ownRecordKey( $auth, $post, 'delete' );

		try {
			$this->api->call( 'POST', $auth->pdsUrl, 'com.atproto.repo.deleteRecord', 'delete', [
				'json' => [ 'repo' => $auth->did, 'collection' => self::COLLECTION, 'rkey' => $rkey ],
			], $auth->accessJwt );
		} catch ( RejectedException $exception ) {
			if ( 'RecordNotFound' !== BlueskyApi::errorName( $exception ) ) {
				throw $exception;
			}
		}
	}

	/**
	 * Reads the account's follower, following and post counts with `app.bsky.actor.getProfile`.
	 *
	 * @since 1.0.0
	 *
	 * @throws RejectedException When the read is refused.
	 *
	 * @return AccountMetrics The counts.
	 */
	public function fetchAccountMetrics(): AccountMetrics
	{
		$profile = $this->profile( $this->session( 'fetchAccountMetrics' ), 'fetchAccountMetrics' );

		return new AccountMetrics(
			followers: $this->count( $profile, 'followersCount' ),
			following: $this->count( $profile, 'followsCount' ),
			posts: $this->count( $profile, 'postsCount' ),
		);
	}

	/**
	 * Reads likes, reposts, replies and quotes with `app.bsky.feed.getPosts`, 25 posts a call.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<PostReference>  $posts  The posts.
	 *
	 * @throws RejectedException When a read is refused.
	 *
	 * @return array<string, PostMetrics> Keyed by AT-URI. Deleted or hidden posts are left out.
	 */
	public function fetchPostMetrics( array $posts ): array
	{
		$auth = $this->session( 'fetchPostMetrics' );
		$uris = array_values( array_unique( array_filter(
			array_map( static fn ( PostReference $post ): string => $post->id, $posts ),
			static fn ( string $uri ): bool => null !== static::parseAtUri( $uri ),
		) ) );

		$metrics = [];

		foreach ( array_chunk( $uris, self::METRICS_BATCH_SIZE ) as $chunk ) {
			$response = $this->api->call( 'GET', $auth->pdsUrl, 'app.bsky.feed.getPosts', 'fetchPostMetrics', [], $auth->accessJwt, query: [ 'uris' => $chunk ] );
			$found    = $this->api->json( $response, $auth->host(), 'fetchPostMetrics' )['posts'] ?? [];

			foreach ( is_array( $found ) ? $found : [] as $post ) {
				$uri = is_array( $post ) ? ( $post['uri'] ?? null ) : null;

				if ( is_string( $uri ) && in_array( $uri, $chunk, true ) ) {
					$metrics[ $uri ] = new PostMetrics(
						likes: $this->count( $post, 'likeCount' ),
						reposts: $this->count( $post, 'repostCount' ),
						replies: $this->count( $post, 'replyCount' ),
						quotes: $this->count( $post, 'quoteCount' ),
					);
				}
			}
		}

		return $metrics;
	}

	/**
	 * Proves the session works with `getSession` and returns the profile.
	 *
	 * The display name and avatar come from `getProfile`, best effort.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException|RejectedException When the session is refused, is for another account, or the PDS reports the account as not active.
	 *
	 * @return AccountProfile The profile. `metadata` holds the DID and PDS URL.
	 */
	public function verifyAuth(): AccountProfile
	{
		$auth     = $this->session( 'verifyAuth' );
		$response = $this->api->call( 'GET', $auth->pdsUrl, 'com.atproto.server.getSession', 'verifyAuth', [], $auth->accessJwt );
		$session  = $this->api->json( $response, $auth->host(), 'verifyAuth' );

		if ( ( $session['did'] ?? null ) !== $auth->did ) {
			throw new AuthenticationException(
				__( ':host returned a session for a different account. Reconnect it.', [ 'host' => $auth->host() ] ),
				Network::BLUESKY,
				'verifyAuth',
				$response->status(),
				[ 'host' => $auth->host() ],
			);
		}

		if ( false === ( $session['active'] ?? true ) ) {
			throw BlueskyApi::inactive( $session, $auth->host(), 'verifyAuth' );
		}

		$handle = $this->verifiedHandle( $auth );

		try {
			$profile = $this->profile( $auth, 'verifyAuth' );
		} catch ( AuthenticationException $exception ) {
			throw $exception;
		} catch ( RejectedException ) {
			$profile = [];
		}

		return new AccountProfile(
			externalId: $auth->did,
			handle: null === $handle ? null : '@' . $handle,
			displayName: $this->stringField( $profile, 'displayName' ) ?? $handle,
			avatarUrl: $this->stringField( $profile, 'avatar' ),
			profileUrl: self::PROFILE_URL . ( $handle ?? $auth->did ),
			metadata: [ 'did' => $auth->did, 'pds_url' => $auth->pdsUrl ],
		);
	}

	/**
	 * Refreshes the session, or starts a new one from the stored app password.
	 *
	 * Tries `refreshSession` first. Its refresh JWT is spent once that
	 * succeeds, so the caller must store the result. When the refresh JWT has
	 * lapsed, or the PDS reports the account as not active (deactivated after a
	 * move), the DID is resolved again (the account may have moved PDS) and a
	 * session is created with the app password. The password only follows a
	 * move for `did:plc`, whose document changes only by a signed operation: a
	 * `did:web` document is whatever its domain serves, and a domain that lapses
	 * and is re-registered could point it anywhere, so that account must reconnect.
	 *
	 * @since 1.0.0
	 *
	 * @throws AuthenticationException|RejectedException When neither works.
	 *
	 * @return AuthPayload The new BlueskyAuthPayload.
	 */
	public function refreshAuth(): AuthPayload
	{
		$auth = $this->stored( 'refreshAuth' );

		try {
			return $this->auth->refreshSession( $auth );
		} catch ( AuthenticationException $exception ) {
			if ( '' === $auth->appPassword || '' === $auth->did ) {
				throw $exception;
			}
		}

		$identity = $this->resolver->resolveDid( $auth->did );

		if ( $identity->pdsUrl !== $auth->pdsUrl && ! str_starts_with( $auth->did, 'did:plc:' ) ) {
			throw new AuthenticationException(
				__( 'The Bluesky account now names a different server. Reconnect it to confirm.' ),
				Network::BLUESKY,
				'refreshAuth',
				null,
				[ 'host' => BlueskyApi::hostOf( $identity->pdsUrl ) ],
			);
		}

		return $this->auth->startSession(
			$identity,
			$auth->appPassword,
			'refreshAuth',
		);
	}

	/**
	 * Gets how long a repeated publish is safe: always, thanks to the record key check.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The guarantee.
	 */
	public function idempotency(): IdempotencyGuarantee
	{
		return IdempotencyGuarantee::permanent();
	}

	/**
	 * Gets the account's current handle, verified both ways.
	 *
	 * Neither the PDS's `getSession` answer nor the handle stored at connect
	 * time is trusted: a self-hosted PDS could claim any handle, and a handle
	 * can move to another account. The DID is resolved again instead.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The session.
	 *
	 * @return string|null The verified handle, or null when there's none or it can't be checked.
	 */
	protected function verifiedHandle( BlueskyAuthPayload $auth ): ?string
	{
		try {
			return $this->resolver->resolveDid( $auth->did )->handle;
		} catch ( RejectedException ) {
			return null;
		}
	}

	/**
	 * Writes a segment's post, unless an earlier attempt already did.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest     $request    The segment.
	 * @param  ReplyContext|null  $replyTo    The thread, for a reply.
	 * @param  string             $operation  The operation, for exceptions.
	 *
	 * @throws AmbiguousException|RejectedException When the PDS refuses it or doesn't confirm it.
	 *
	 * @return PublishedPost The post.
	 */
	protected function post( PublishRequest $request, ?ReplyContext $replyTo, string $operation ): PublishedPost
	{
		$auth                = $this->session( $operation );
		[ $rkey, $existing ] = $this->claimRecordKey( $auth, $request->idempotencyKey, $operation );

		if ( null !== $existing ) {
			return $existing;
		}

		$record                     = $this->record( $auth, $request, $replyTo, $operation );
		$record[ self::KEY_FIELD ]  = $request->idempotencyKey;

		try {
			return $this->createRecord( $auth, $rkey, $record, $operation );
		} catch ( AmbiguousException $exception ) {
			return $this->confirmAfterAmbiguous( $auth, $rkey, $request->idempotencyKey, $operation ) ?? throw $exception;
		}
	}

	/**
	 * Finds the record key for a segment: its own record's, or the first free one.
	 *
	 * Keys are tried in BlueskyRecordKey's order for the idempotency key. A
	 * key holding this segment's record means an earlier attempt published
	 * it. A key holding another segment's record (a collision) is skipped. The
	 * walk is the same on every attempt, so a retry always finds its own record.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth            The session.
	 * @param  string              $idempotencyKey  The segment's idempotency key.
	 * @param  string              $operation       The operation.
	 *
	 * @throws RejectedException When the key isn't a UUIDv7, a lookup fails, or every key is taken.
	 *
	 * @return array{0: string, 1: PublishedPost|null} The record key, and the post when it's already published.
	 */
	protected function claimRecordKey( BlueskyAuthPayload $auth, string $idempotencyKey, string $operation ): array
	{
		for ( $probe = 0; $probe < self::MAX_RECORD_KEY_PROBES; $probe++ ) {
			try {
				$rkey = BlueskyRecordKey::fromIdempotencyKey( $idempotencyKey, $probe );
			} catch ( InvalidArgumentException $exception ) {
				throw new RejectedException( __( 'The post could not be given a Bluesky record key. Its idempotency key must be a UUIDv7.' ), Network::BLUESKY, $operation, false, null, [], $exception );
			}

			$record = $this->getRecord( $auth, $auth->did, $rkey, $operation );

			if ( null === $record ) {
				return [ $rkey, null ];
			}

			if ( $this->owns( $record, $idempotencyKey ) ) {
				return [ $rkey, $this->publishedRecord( $auth, $record, $operation ) ];
			}
		}

		throw new RejectedException( __( 'No free Bluesky record key was found for the post.' ), Network::BLUESKY, $operation, false, null, [ 'host' => $auth->host() ] );
	}

	/**
	 * Checks whether a record was written for a segment.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $record          The `getRecord` response.
	 * @param  string                   $idempotencyKey  The segment's idempotency key.
	 *
	 * @return bool Whether the record carries the key.
	 */
	protected function owns( array $record, string $idempotencyKey ): bool
	{
		$value = is_array( $record['value'] ?? null ) ? $record['value'] : [];
		$key   = $value[ self::KEY_FIELD ] ?? null;

		return is_string( $key ) && 0 === strcasecmp( $key, $idempotencyKey );
	}

	/**
	 * Writes the record with `createRecord`.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload    $auth       The session.
	 * @param  string                $rkey       The record key.
	 * @param  array<string, mixed>  $record     The record.
	 * @param  string                $operation  The operation.
	 *
	 * @throws AmbiguousException When the write may have happened but isn't confirmed.
	 * @throws RejectedException  When the PDS refused it.
	 *
	 * @return PublishedPost The post.
	 */
	protected function createRecord( BlueskyAuthPayload $auth, string $rkey, array $record, string $operation ): PublishedPost
	{
		$response = $this->api->call( 'POST', $auth->pdsUrl, 'com.atproto.repo.createRecord', $operation, [
			'json' => [ 'repo' => $auth->did, 'collection' => self::COLLECTION, 'rkey' => $rkey, 'record' => $record ],
		], $auth->accessJwt, posting: true );

		$created = $this->api->json( $response, $auth->host(), $operation, posting: true );
		$uri     = $this->stringField( $created, 'uri' );
		$cid     = $this->stringField( $created, 'cid' );

		if ( null === $uri || null === $cid ) {
			throw new AmbiguousException(
				__( ':host accepted the post but did not return its reference.', [ 'host' => $auth->host() ] ),
				Network::BLUESKY,
				$operation,
				$response->status(),
				[ 'host' => $auth->host() ],
			);
		}

		return $this->published( $auth, $uri, $cid, $record['createdAt'] );
	}

	/**
	 * Looks the record key up after an ambiguous write: this segment's record there means it was created.
	 *
	 * A failed check is ignored, so the write stays ambiguous.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth            The session.
	 * @param  string              $rkey            The record key.
	 * @param  string              $idempotencyKey  The segment's idempotency key.
	 * @param  string              $operation       The operation.
	 *
	 * @return PublishedPost|null The post, or null when it isn't there, isn't this segment's, or the check failed.
	 */
	protected function confirmAfterAmbiguous( BlueskyAuthPayload $auth, string $rkey, string $idempotencyKey, string $operation ): ?PublishedPost
	{
		try {
			$record = $this->getRecord( $auth, $auth->did, $rkey, $operation );

			return null !== $record && $this->owns( $record, $idempotencyKey ) ? $this->publishedRecord( $auth, $record, $operation ) : null;
		} catch ( RejectedException ) {
			return null;
		}
	}

	/**
	 * Builds the published post from a `getRecord` response.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload       $auth       The session.
	 * @param  array<array-key, mixed>  $record     The record (`uri`, `cid`, `value`).
	 * @param  string                   $operation  The operation.
	 *
	 * @throws RejectedException When the record has no reference.
	 *
	 * @return PublishedPost The post.
	 */
	protected function publishedRecord( BlueskyAuthPayload $auth, array $record, string $operation ): PublishedPost
	{
		$uri = $this->stringField( $record, 'uri' );
		$cid = $this->stringField( $record, 'cid' );

		if ( null === $uri || null === $cid ) {
			throw new RejectedException(
				__( ':host returned a record without its reference.', [ 'host' => $auth->host() ] ),
				Network::BLUESKY,
				$operation,
				true,
				null,
				[ 'host' => $auth->host() ],
			);
		}

		$value = is_array( $record['value'] ?? null ) ? $record['value'] : [];

		return $this->published( $auth, $uri, $cid, $value['createdAt'] ?? null );
	}

	/**
	 * Reads a post record with `getRecord`.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  string              $repo       The repo's DID.
	 * @param  string              $rkey       The record key.
	 * @param  string              $operation  The operation.
	 *
	 * @throws RejectedException When the read fails other than with RecordNotFound.
	 *
	 * @return array<array-key, mixed>|null The record (`uri`, `cid`, `value`), or null when it doesn't exist.
	 */
	protected function getRecord( BlueskyAuthPayload $auth, string $repo, string $rkey, string $operation ): ?array
	{
		try {
			$response = $this->api->call( 'GET', $auth->pdsUrl, 'com.atproto.repo.getRecord', $operation, [], $auth->accessJwt, query: [
				'repo'       => $repo,
				'collection' => self::COLLECTION,
				'rkey'       => $rkey,
			] );
		} catch ( RejectedException $exception ) {
			if ( 'RecordNotFound' === BlueskyApi::errorName( $exception ) || ( 404 === $exception->httpStatus && ! $exception instanceof AuthenticationException ) ) {
				return null;
			}

			throw $exception;
		}

		return $this->api->json( $response, $auth->host(), $operation );
	}

	/**
	 * Builds the post record: text, facets, embed and reply refs.
	 *
	 * Images go in an images embed, with their alt text. A post has one embed,
	 * so a segment with images gets no link card; its link stays a facet.
	 * Otherwise the request's link card becomes an external embed, when its URL
	 * is http(s).
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  PublishRequest      $request    The segment.
	 * @param  ReplyContext|null   $replyTo    The thread, for a reply.
	 * @param  string              $operation  The operation.
	 *
	 * @throws RejectedException When an upload or a reply ref can't be had.
	 *
	 * @return array<string, mixed> The record.
	 */
	protected function record( BlueskyAuthPayload $auth, PublishRequest $request, ?ReplyContext $replyTo, string $operation ): array
	{
		$rich   = $this->richText->build( $request->body );
		$record = [
			'$type'     => self::COLLECTION,
			'text'      => $rich['text'],
			'createdAt' => CarbonImmutable::now( 'UTC' )->format( 'Y-m-d\TH:i:s.v\Z' ),
		];

		if ( null !== $request->language ) {
			$record['langs'] = [ $request->language ];
		}

		$facets = $this->resolveMentions( $auth, $rich['facets'] );

		if ( [] !== $facets ) {
			$record['facets'] = $facets;
		}

		if ( null !== $replyTo ) {
			$record['reply'] = [
				'root'   => $this->strongRef( $auth, $replyTo->root, $operation ),
				'parent' => $this->strongRef( $auth, $replyTo->parent, $operation ),
			];
		}

		if ( [] !== $request->media ) {
			$record['embed'] = $this->imagesEmbed( $auth, $request->media );
		} elseif ( null !== $request->link && 1 === preg_match( '#^https?://#i', $request->link->url ) ) {
			$record['embed'] = $this->linkCards->embed( $auth, $request->link );
		}

		return $record;
	}

	/**
	 * Uploads a segment's images and builds the images embed.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload   $auth   The session.
	 * @param  list<PreparedMedia>  $media  The images. Only the first four are sent.
	 *
	 * @throws RejectedException When an upload fails.
	 *
	 * @return array<string, mixed> The `app.bsky.embed.images` embed.
	 */
	protected function imagesEmbed( BlueskyAuthPayload $auth, array $media ): array
	{
		$images = [];

		foreach ( array_slice( $media, 0, BlueskyCapabilities::MAX_IMAGES ) as $item ) {
			$image = [
				'image' => $this->uploader->upload( $auth, $item ),
				'alt'   => $this->limitUtf16( trim( $item->altText ?? '' ), BlueskyCapabilities::ALT_TEXT_MAX_LENGTH ),
			];

			if ( $item->width > 0 && $item->height > 0 ) {
				$image['aspectRatio'] = [ 'width' => $item->width, 'height' => $item->height ];
			}

			$images[] = $image;
		}

		return [ '$type' => 'app.bsky.embed.images', 'images' => $images ];
	}

	/**
	 * Swaps each mention facet's handle for its DID, dropping mentions that don't resolve.
	 *
	 * Handles are resolved by the PDS with `com.atproto.identity.resolveHandle`,
	 * at most MAX_MENTION_LOOKUPS of them within MENTION_LOOKUP_BUDGET seconds,
	 * so a post full of mentions or a slow PDS can't hold the send up for long.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload                                                                               $auth    The session.
	 * @param  list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}>  $facets  The facets from BlueskyRichText.
	 *
	 * @return list<array{index: array{byteStart: int, byteEnd: int}, features: list<array<string, string>>}> The facets to send.
	 */
	protected function resolveMentions( BlueskyAuthPayload $auth, array $facets ): array
	{
		$dids     = [];
		$kept     = [];
		$deadline = CarbonImmutable::now()->addSeconds( self::MENTION_LOOKUP_BUDGET );

		foreach ( $facets as $facet ) {
			$feature = $facet['features'][0];

			if ( BlueskyRichText::MENTION === $feature['$type'] ) {
				$handle = strtolower( $feature['did'] );

				if ( ! array_key_exists( $handle, $dids ) ) {
					$remaining       = CarbonImmutable::now()->diffInMilliseconds( $deadline, false ) / 1000;
					$dids[ $handle ] = count( $dids ) < self::MAX_MENTION_LOOKUPS && $remaining >= 0.5
						? $this->resolveMention( $auth, $handle, min( (float) self::MENTION_LOOKUP_TIMEOUT, $remaining ) )
						: null;
				}

				if ( null === $dids[ $handle ] ) {
					continue;
				}

				$facet['features'][0]['did'] = $dids[ $handle ];
			}

			$kept[] = $facet;
		}

		return $kept;
	}

	/**
	 * Resolves one mentioned handle, best effort.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth     The session.
	 * @param  string              $handle   The handle.
	 * @param  float               $timeout  The most seconds the lookup may take.
	 *
	 * @return string|null The DID, or null when it can't be resolved.
	 */
	protected function resolveMention( BlueskyAuthPayload $auth, string $handle, float $timeout ): ?string
	{
		try {
			$response = $this->api->call( 'GET', $auth->pdsUrl, 'com.atproto.identity.resolveHandle', 'resolveHandle', [ 'timeout' => $timeout ], query: [ 'handle' => $handle ] );
			$did      = $this->api->json( $response, $auth->host(), 'resolveHandle' )['did'] ?? null;
		} catch ( RejectedException ) {
			return null;
		}

		return is_string( $did ) && str_starts_with( $did, 'did:' ) ? $did : null;
	}

	/**
	 * Builds a `com.atproto.repo.strongRef` for a post in the thread.
	 *
	 * Uses the CID kept in the reference's meta, and reads the record when it's missing.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  PostReference       $post       The post.
	 * @param  string              $operation  The operation.
	 *
	 * @throws RejectedException When the post can't be found.
	 *
	 * @return array{uri: string, cid: string} The ref.
	 */
	protected function strongRef( BlueskyAuthPayload $auth, PostReference $post, string $operation ): array
	{
		$cid = $post->meta['cid'] ?? null;

		if ( is_string( $cid ) && '' !== $cid ) {
			return [ 'uri' => $post->id, 'cid' => $cid ];
		}

		$parts  = static::parseAtUri( $post->id );
		$record = null === $parts ? null : $this->getRecord( $auth, $parts['repo'], $parts['rkey'], $operation );
		$cid    = null === $record ? null : $this->stringField( $record, 'cid' );

		if ( null === $cid ) {
			throw new RejectedException( __( 'The post being replied to could not be found.' ), Network::BLUESKY, $operation, false, null, [ 'uri' => $post->id ] );
		}

		return [ 'uri' => $post->id, 'cid' => $cid ];
	}

	/**
	 * Builds the published post.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  string              $uri        The AT-URI.
	 * @param  string              $cid        The CID.
	 * @param  mixed               $createdAt  The record's `createdAt`.
	 *
	 * @return PublishedPost The post.
	 */
	protected function published( BlueskyAuthPayload $auth, string $uri, string $cid, mixed $createdAt ): PublishedPost
	{
		$parts = static::parseAtUri( $uri );

		return new PublishedPost(
			reference: new PostReference(
				$uri,
				null === $parts ? null : self::PROFILE_URL . $auth->did . '/post/' . $parts['rkey'],
				[ 'cid' => $cid ],
			),
			publishedAt: $this->timestamp( $createdAt ),
		);
	}

	/**
	 * Reads the account's profile with `app.bsky.actor.getProfile`.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  string              $operation  The operation.
	 *
	 * @throws RejectedException When the read is refused.
	 *
	 * @return array<array-key, mixed> The profile.
	 */
	protected function profile( BlueskyAuthPayload $auth, string $operation ): array
	{
		$response = $this->api->call( 'GET', $auth->pdsUrl, 'app.bsky.actor.getProfile', $operation, [], $auth->accessJwt, query: [ 'actor' => $auth->did ] );

		return $this->api->json( $response, $auth->host(), $operation );
	}

	/**
	 * Gets the record key of one of this account's posts.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The session.
	 * @param  PostReference       $post       The post.
	 * @param  string              $operation  The operation.
	 *
	 * @throws RejectedException When the reference isn't a post in this account's repo.
	 *
	 * @return string The record key.
	 */
	protected function ownRecordKey( BlueskyAuthPayload $auth, PostReference $post, string $operation ): string
	{
		$parts = static::parseAtUri( $post->id );

		if ( null === $parts || $parts['repo'] !== $auth->did || self::COLLECTION !== $parts['collection'] ) {
			throw new RejectedException( __( 'The post is not one of this account\'s Bluesky posts.' ), Network::BLUESKY, $operation, false, null, [ 'uri' => $post->id ] );
		}

		return $parts['rkey'];
	}

	/**
	 * Gets the stored session, ready to send.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $operation  The operation, for the exception.
	 *
	 * @throws AuthenticationException When the account has no usable session, or its access JWT has expired.
	 *
	 * @return BlueskyAuthPayload The session.
	 */
	protected function session( string $operation ): BlueskyAuthPayload
	{
		$auth = $this->stored( $operation );

		if ( $auth->accessExpired() ) {
			throw new AuthenticationException( __( 'The Bluesky session has expired.' ), Network::BLUESKY, $operation, null, [ 'host' => $auth->host() ] );
		}

		return $auth;
	}

	/**
	 * Gets the account's stored session.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $operation  The operation, for the exception.
	 *
	 * @throws AuthenticationException When the account has no usable Bluesky session.
	 *
	 * @return BlueskyAuthPayload The session.
	 */
	protected function stored( string $operation ): BlueskyAuthPayload
	{
		$auth = $this->account->auth;

		if ( ! $auth instanceof BlueskyAuthPayload || ! $auth->isUsable() ) {
			throw new AuthenticationException(
				__( 'The Bluesky account has no usable credentials. Reconnect it.' ),
				Network::BLUESKY,
				$operation,
				null,
			);
		}

		return $auth;
	}

	/**
	 * Cuts text to a number of UTF-16 code units without splitting a character.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text   The text.
	 * @param  int     $limit  The most code units.
	 *
	 * @return string The text.
	 */
	protected function limitUtf16( string $text, int $limit ): string
	{
		$units = 0;
		$kept  = '';

		foreach ( mb_str_split( mb_scrub( $text, 'UTF-8' ), 1, 'UTF-8' ) as $character ) {
			$units += strlen( $character ) > 3 ? 2 : 1;

			if ( $units > $limit ) {
				break;
			}

			$kept .= $character;
		}

		return $kept;
	}

	/**
	 * Reads a non-negative count.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The decoded object.
	 * @param  string                   $key   The field.
	 *
	 * @return int|null The count, or null when it isn't reported.
	 */
	protected function count( array $data, string $key ): ?int
	{
		$value = $data[ $key ] ?? null;

		return is_int( $value ) && $value >= 0 ? $value : null;
	}

	/**
	 * Reads a non-empty string field.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $data  The decoded object.
	 * @param  string                   $key   The field.
	 *
	 * @return string|null The value, or null.
	 */
	protected function stringField( array $data, string $key ): ?string
	{
		$value = $data[ $key ] ?? null;

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Reads a record's `createdAt`.
	 *
	 * @since 1.0.0
	 *
	 * @param  mixed  $value  The field.
	 *
	 * @return CarbonImmutable The time, in UTC, or now when it's missing or malformed.
	 */
	protected function timestamp( mixed $value ): CarbonImmutable
	{
		if ( is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			try {
				return CarbonImmutable::parse( $value )->utc();
			} catch ( Throwable ) {
				// Falls through to now.
			}
		}

		return CarbonImmutable::now( 'UTC' );
	}
}
