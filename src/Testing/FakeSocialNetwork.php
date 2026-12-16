<?php

/**
 * Fake social network.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Testing;

use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\AltTextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ImageLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\LinkBehavior;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\MediaLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkClient;
use ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver;
use ArtisanPackUI\SocialMedia\Networks\Contracts\RevokesAuth;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\AccountProfile;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Data\IdempotencyGuarantee;
use ArtisanPackUI\SocialMedia\Networks\Data\PostMetrics;
use ArtisanPackUI\SocialMedia\Networks\Data\PostReference;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishedPost;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Data\ReplyContext;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\NetworkException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * An in-memory network that records every call and can be scripted to fail.
 *
 * Swap it in for any network key with FakeSocialNetwork::swap() or
 * SocialMedia::fake(). Every account on that network then gets a fake client,
 * and the fake answers, records and asserts on what those clients were asked
 * to do. It makes no HTTP requests.
 *
 * Retries behave like the real network's: a publish repeated with the same
 * idempotency key returns the original post while the network's
 * IdempotencyGuarantee covers it, and creates a second post after that.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class FakeSocialNetwork implements NetworkDriver, RevokesAuth
{
	/**
	 * The key a fake uses when none is given.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DEFAULT_NETWORK = 'fake';

	/**
	 * The NetworkClient::publish() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PUBLISH = 'publish';

	/**
	 * The SupportsThreads::publishReply() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PUBLISH_REPLY = 'publishReply';

	/**
	 * The NetworkClient::delete() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DELETE = 'delete';

	/**
	 * The NetworkClient::fetchAccountMetrics() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const FETCH_ACCOUNT_METRICS = 'fetchAccountMetrics';

	/**
	 * The NetworkClient::fetchPostMetrics() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const FETCH_POST_METRICS = 'fetchPostMetrics';

	/**
	 * The NetworkClient::verifyAuth() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const VERIFY_AUTH = 'verifyAuth';

	/**
	 * The NetworkClient::refreshAuth() operation.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const REFRESH_AUTH = 'refreshAuth';

	/**
	 * The RevokesAuth::revokeAuth() operation, which teardown calls.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const REVOKE_AUTH = 'revokeAuth';

	/**
	 * Every operation a failure can be scripted for.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const OPERATIONS = [
		self::PUBLISH,
		self::PUBLISH_REPLY,
		self::DELETE,
		self::FETCH_ACCOUNT_METRICS,
		self::FETCH_POST_METRICS,
		self::VERIFY_AUTH,
		self::REFRESH_AUTH,
		self::REVOKE_AUTH,
	];

	/**
	 * How long a retried publish returns the original post.
	 *
	 * @since 1.0.0
	 *
	 * @var IdempotencyGuarantee
	 */
	protected IdempotencyGuarantee $idempotency;

	/**
	 * Whether the network supports threads, or null to follow its capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @var bool|null
	 */
	protected ?bool $threads = null;

	/**
	 * Capabilities that replace the network's own, or a factory for them.
	 *
	 * @since 1.0.0
	 *
	 * @var (Closure(SocialAccount|null): NetworkCapabilities)|NetworkCapabilities|null
	 */
	protected NetworkCapabilities|Closure|null $capabilities = null;

	/**
	 * What fetchAccountMetrics() returns, or null for counts of the fake's posts.
	 *
	 * @since 1.0.0
	 *
	 * @var AccountMetrics|null
	 */
	protected ?AccountMetrics $accountMetrics = null;

	/**
	 * Post metrics set by the test, keyed by post id.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, PostMetrics>
	 */
	protected array $postMetrics = [];

	/**
	 * What verifyAuth() returns, or null for a profile built from the account.
	 *
	 * @since 1.0.0
	 *
	 * @var AccountProfile|null
	 */
	protected ?AccountProfile $profile = null;

	/**
	 * Builds refreshAuth()'s payload, or null for the default rotation.
	 *
	 * @since 1.0.0
	 *
	 * @var (Closure(SocialAccount): AuthPayload)|null
	 */
	protected ?Closure $refreshUsing = null;

	/**
	 * Whether the network can revoke credentials, or null to follow the network.
	 *
	 * @since 1.0.0
	 *
	 * @var bool|null
	 */
	protected ?bool $revokes = null;

	/**
	 * The accounts whose credentials were revoked, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<SocialAccount>
	 */
	protected array $revocations = [];

	/**
	 * Scripted failures, in the order they were added.
	 *
	 * @since 1.0.0
	 *
	 * @var list<array{operations: list<string>, position: int|null, account: int|SocialAccount|string|null, failure: FakeFailure, remaining: int|null}>
	 */
	protected array $failures = [];

	/**
	 * The posts created on the network, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<FakePost>
	 */
	protected array $posts = [];

	/**
	 * Positions in the posts list, keyed by post id.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, int>
	 */
	protected array $byId = [];

	/**
	 * The newest post's position for each account and idempotency key.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, int>
	 */
	protected array $latestByKey = [];

	/**
	 * Post ids per account identity, oldest first.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, list<string>>
	 */
	protected array $byAccount = [];

	/**
	 * Positions of replies, keyed by the id of the post replied to.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, list<int>>
	 */
	protected array $replies = [];

	/**
	 * The number of replies in each thread, keyed by the root's id.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, int>
	 */
	protected array $threadReplies = [];

	/**
	 * Ids of deleted posts.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, true>
	 */
	protected array $deleted = [];

	/**
	 * Every delete call, in order, including ones for posts the fake never saw.
	 *
	 * @since 1.0.0
	 *
	 * @var list<array{account: SocialAccount, reference: PostReference}>
	 */
	protected array $deletions = [];

	/**
	 * Publish attempts per idempotency key, failed ones included.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, int>
	 */
	protected array $attempts = [];

	/**
	 * Every client call, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<array{operation: string, account: SocialAccount}>
	 */
	protected array $calls = [];

	/**
	 * The last post number handed out.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected int $sequence = 0;

	/**
	 * Creates the fake.
	 *
	 * The idempotency guarantee starts out as the named network's: Mastodon
	 * keeps keys for an hour, Bluesky for good and Tumblr not at all. Any other
	 * key gets a permanent guarantee. Thread support follows the capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param  string              $network   The network key the fake answers for.
	 * @param  NetworkDriver|null  $original  The driver it replaces, which keeps supplying the label and capabilities.
	 */
	public function __construct(
		protected string $network = self::DEFAULT_NETWORK,
		protected ?NetworkDriver $original = null,
	) {
		$this->idempotency = match ( $network ) {
			Network::MASTODON => IdempotencyGuarantee::forSeconds( 3600 ),
			Network::TUMBLR   => IdempotencyGuarantee::none(),
			default           => IdempotencyGuarantee::permanent(),
		};
	}

	/**
	 * Replaces a network's driver with a new fake and returns the fake.
	 *
	 * The key doesn't have to be registered yet. A driver that is registered
	 * keeps supplying the label and capabilities, so content validation still
	 * follows the real network's rules. A registered driver that can't be built
	 * is replaced all the same, and the fake falls back to its own defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $network   The network key to fake.
	 * @param  NetworkRegistry|null  $registry  The registry, or null for the container's.
	 *
	 * @return self The fake.
	 */
	public static function swap( string $network = self::DEFAULT_NETWORK, ?NetworkRegistry $registry = null ): self
	{
		$registry ??= app( NetworkRegistry::class );
		$original   = null;

		try {
			$current  = $registry->has( $network ) ? $registry->driver( $network ) : null;
			$original = $current instanceof self ? $current->original : $current;
		} catch ( Throwable ) {
			$original = null;
		}

		$fake = new self( $network, $original );

		$registry->extend( $network, static fn (): self => $fake );

		return $fake;
	}

	/**
	 * Gets the network key.
	 *
	 * @since 1.0.0
	 *
	 * @return string The key.
	 */
	public function key(): string
	{
		return $this->network;
	}

	/**
	 * Gets the network's display name.
	 *
	 * @since 1.0.0
	 *
	 * @return string The label.
	 */
	public function label(): string
	{
		if ( null !== $this->original ) {
			return $this->original->label();
		}

		return self::DEFAULT_NETWORK === $this->network ? 'Fake' : Str::headline( $this->network );
	}

	/**
	 * Builds a fake client for an account.
	 *
	 * The client implements SupportsThreads exactly when the account's
	 * capabilities list Feature::THREADS, so the validator and the client agree.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return NetworkClient A FakeThreadedNetworkClient, or a FakeNetworkClient without threads.
	 */
	public function client( SocialAccount $account ): NetworkClient
	{
		return $this->capabilities( $account )->supports( Feature::THREADS )
			? new FakeThreadedNetworkClient( $this, $account )
			: new FakeNetworkClient( $this, $account );
	}

	/**
	 * Gets the network's capabilities.
	 *
	 * In order: capabilities set with withCapabilities(), the replaced driver's,
	 * the package's own for Mastodon, Bluesky and Tumblr, and otherwise generous
	 * generic limits. withThreads() and withoutThreads() then add or remove
	 * Feature::THREADS, leaving everything else as it is.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|null  $account  The account, when the limits depend on it.
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	public function capabilities( ?SocialAccount $account = null ): NetworkCapabilities
	{
		$capabilities = match ( true ) {
			$this->capabilities instanceof Closure => ( $this->capabilities )( $account ),
			null !== $this->capabilities           => $this->capabilities,
			null !== $this->original               => $this->original->capabilities( $account ),
			default                                => match ( $this->network ) {
				Network::MASTODON => MastodonCapabilities::forAccount( $account ),
				Network::BLUESKY  => BlueskyCapabilities::make(),
				Network::TUMBLR   => TumblrCapabilities::make(),
				default           => $this->genericCapabilities(),
			},
		};

		if ( null === $this->threads || $this->threads === $capabilities->supports( Feature::THREADS ) ) {
			return $capabilities;
		}

		$features = array_values( array_diff( $capabilities->features, [ Feature::THREADS ] ) );

		return new NetworkCapabilities(
			network: $capabilities->network,
			text: $capabilities->text,
			media: $capabilities->media,
			link: $capabilities->link,
			features: $this->threads ? [ Feature::THREADS, ...$features ] : $features,
		);
	}

	/**
	 * Gets the payload class: the replaced driver's, so stored credentials read
	 * back unchanged, or FakeAuthPayload for a network with no real driver.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<AuthPayload> The payload class.
	 */
	public function authPayloadClass(): string
	{
		return $this->original?->authPayloadClass() ?? FakeAuthPayload::class;
	}

	/**
	 * Sets how long a retried publish returns the original post.
	 *
	 * @since 1.0.0
	 *
	 * @param  IdempotencyGuarantee  $guarantee  The guarantee.
	 *
	 * @return static The fake.
	 */
	public function withIdempotency( IdempotencyGuarantee $guarantee ): static
	{
		$this->idempotency = $guarantee;

		return $this;
	}

	/**
	 * Sets whether the network supports threads, in its clients and its capabilities alike.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool|null  $threads  Whether the network supports threads, or null to follow its capabilities.
	 *
	 * @return static The fake.
	 */
	public function withThreads( ?bool $threads = true ): static
	{
		$this->threads = $threads;

		return $this;
	}

	/**
	 * Sets whether revokeAuth() revokes anything.
	 *
	 * By default the fake follows the network: the replaced driver when it
	 * implements RevokesAuth, no revoke for Tumblr, and a revoke otherwise.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool|null  $revokes  Whether credentials can be revoked, or null to follow the network.
	 *
	 * @return static The fake.
	 */
	public function withRevoke( ?bool $revokes = true ): static
	{
		$this->revokes = $revokes;

		return $this;
	}

	/**
	 * Revokes an account's credentials, as teardown asks a network to.
	 *
	 * Records the call, throws a failure scripted with failOn( REVOKE_AUTH ),
	 * and otherwise records the revocation for assertRevoked(). Nothing about
	 * the account is changed.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return bool False when the network has no revoke (see withRevoke()), true otherwise.
	 */
	public function revokeAuth( SocialAccount $account ): bool
	{
		if ( ! $this->revokesAuth() ) {
			return false;
		}

		$this->answer( self::REVOKE_AUTH, $account );

		$this->revocations[] = $account;

		return true;
	}

	/**
	 * Drops threads: clients lose publishReply() and the capabilities lose Feature::THREADS.
	 *
	 * @since 1.0.0
	 *
	 * @return static The fake.
	 */
	public function withoutThreads(): static
	{
		return $this->withThreads( false );
	}

	/**
	 * Replaces the network's capabilities.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(SocialAccount|null): NetworkCapabilities)|NetworkCapabilities|null  $capabilities  The capabilities, a factory for them, or null to restore the default.
	 *
	 * @return static The fake.
	 */
	public function withCapabilities( NetworkCapabilities|Closure|null $capabilities ): static
	{
		$this->capabilities = $capabilities;

		return $this;
	}

	/**
	 * Sets what fetchAccountMetrics() returns.
	 *
	 * @since 1.0.0
	 *
	 * @param  AccountMetrics|null  $metrics  The metrics, or null for counts of the fake's posts.
	 *
	 * @return static The fake.
	 */
	public function withAccountMetrics( ?AccountMetrics $metrics ): static
	{
		$this->accountMetrics = $metrics;

		return $this;
	}

	/**
	 * Sets what fetchPostMetrics() returns for one post, whether or not the fake created it.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference|string  $post     The post or its id.
	 * @param  PostMetrics           $metrics  The metrics.
	 *
	 * @return static The fake.
	 */
	public function withPostMetrics( PostReference|string $post, PostMetrics $metrics ): static
	{
		$this->postMetrics[ $post instanceof PostReference ? $post->id : $post ] = $metrics;

		return $this;
	}

	/**
	 * Sets what verifyAuth() returns.
	 *
	 * @since 1.0.0
	 *
	 * @param  AccountProfile|null  $profile  The profile, or null to build one from the account.
	 *
	 * @return static The fake.
	 */
	public function withProfile( ?AccountProfile $profile ): static
	{
		$this->profile = $profile;

		return $this;
	}

	/**
	 * Sets how refreshAuth() builds the new payload.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(SocialAccount): AuthPayload)|null  $callback  Builds the payload, or null for the default rotation.
	 *
	 * @return static The fake.
	 */
	public function refreshUsing( ?Closure $callback ): static
	{
		$this->refreshUsing = $callback;

		return $this;
	}

	/**
	 * Makes publishing the segment at a position fail.
	 *
	 * Applies to publish() and publishReply() alike. Failures are used in the
	 * order they were added, each for `$times` matching calls.
	 *
	 * @since 1.0.0
	 *
	 * @param  int                            $position  The segment's position, from 0.
	 * @param  FakeFailure                    $failure   The failure.
	 * @param  int|null                       $times     How many calls fail, or null for every one.
	 * @param  int|SocialAccount|string|null  $account   Only this account's calls, by model or key.
	 *
	 * @throws InvalidArgumentException When the position or count is invalid.
	 *
	 * @return static The fake.
	 */
	public function failSegment( int $position, FakeFailure $failure, ?int $times = 1, SocialAccount|int|string|null $account = null ): static
	{
		if ( $position < 0 ) {
			throw new InvalidArgumentException( 'A segment position cannot be negative.' );
		}

		return $this->addFailure( [ self::PUBLISH, self::PUBLISH_REPLY ], $position, $failure, $times, $account );
	}

	/**
	 * Makes a client operation fail, such as delete or refreshAuth.
	 *
	 * Failing publish or publishReply here fails it for every segment. Only
	 * those two operations can fail ambiguously.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                         $operation  One of the OPERATIONS.
	 * @param  FakeFailure                    $failure    The failure.
	 * @param  int|null                       $times      How many calls fail, or null for every one.
	 * @param  int|SocialAccount|string|null  $account    Only this account's calls, by model or key.
	 *
	 * @throws InvalidArgumentException When the operation, failure or count is invalid.
	 *
	 * @return static The fake.
	 */
	public function failOn( string $operation, FakeFailure $failure, ?int $times = 1, SocialAccount|int|string|null $account = null ): static
	{
		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			throw new InvalidArgumentException( sprintf( 'The fake network has no [%s] operation. Use one of: %s.', $operation, implode( ', ', self::OPERATIONS ) ) );
		}

		return $this->addFailure( [ $operation ], null, $failure, $times, $account );
	}

	/**
	 * Builds a connection, as a network's auth helper would return after a successful connect.
	 *
	 * Pass it to SocialAccount::connect() to test a host's connect flow without
	 * HTTP. On a network with no real driver, the credentials default to a fresh
	 * FakeAuthPayload. A fake that replaced a registered driver stores that
	 * driver's payload class, so pass one as `$auth`.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null           $externalId   The network's account id, or null for a random one.
	 * @param  string|null           $handle       The handle.
	 * @param  string|null           $displayName  The display name.
	 * @param  AuthPayload|null      $auth         The credentials, or null for a fresh FakeAuthPayload where that is the payload class.
	 * @param  array<string, mixed>  $metadata     Non-secret facts.
	 * @param  string|null           $instanceUrl  The instance URL, for Mastodon-like networks.
	 * @param  string|null           $avatarUrl    The avatar URL.
	 * @param  string|null           $profileUrl   The profile URL.
	 *
	 * @throws InvalidArgumentException When the credentials aren't the network's payload class.
	 *
	 * @return ConnectedAccount The connection.
	 */
	public function connection(
		?string $externalId = null,
		?string $handle = null,
		?string $displayName = null,
		?AuthPayload $auth = null,
		array $metadata = [],
		?string $instanceUrl = null,
		?string $avatarUrl = null,
		?string $profileUrl = null,
	): ConnectedAccount {
		$payloadClass = $this->authPayloadClass();

		if ( null === $auth && FakeAuthPayload::class === $payloadClass ) {
			$auth = new FakeAuthPayload(
				accessToken: Str::random( 40 ),
				refreshToken: Str::random( 40 ),
				grant: (string) Str::uuid(),
			);
		}

		if ( ! $auth instanceof $payloadClass ) {
			throw new InvalidArgumentException( sprintf(
				'The [%s] network stores %s credentials; pass one as $auth.',
				$this->network,
				$payloadClass,
			) );
		}

		return new ConnectedAccount(
			network: $this->network,
			externalId: $externalId ?? (string) Str::uuid(),
			auth: $auth,
			handle: $handle,
			displayName: $displayName,
			avatarUrl: $avatarUrl,
			profileUrl: $profileUrl,
			instanceUrl: $instanceUrl,
			metadata: $metadata,
		);
	}

	/**
	 * Answers a client's publish or publishReply call.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount      $account  The account.
	 * @param  PublishRequest     $request  The segment.
	 * @param  ReplyContext|null  $replyTo  The thread position, for a reply.
	 *
	 * A retry the idempotency guarantee covers returns the original post, even if
	 * a reply's parent has since been deleted. A new reply needs a live parent;
	 * otherwise it is rejected before any scripted failure is used up.
	 *
	 * @throws NetworkException When a failure is scripted, or a reply's parent doesn't exist.
	 *
	 * @return PublishedPost The post.
	 */
	public function handlePublish( SocialAccount $account, PublishRequest $request, ?ReplyContext $replyTo = null ): PublishedPost
	{
		$operation = null === $replyTo ? self::PUBLISH : self::PUBLISH_REPLY;

		$this->record( $operation, $account );

		$this->attempts[ $request->idempotencyKey ] = ( $this->attempts[ $request->idempotencyKey ] ?? 0 ) + 1;

		$original = $this->deduplicated( $account, $request );

		if ( null === $original && null !== $replyTo && ! $this->isLive( $replyTo->parent->id ) ) {
			throw new RejectedException(
				sprintf( 'The post [%s] being replied to does not exist.', $replyTo->parent->id ),
				$this->network,
				$operation,
				false,
				404,
			);
		}

		$failure = $this->takeFailure( $operation, $account, $request->position );

		if ( null !== $failure && ! $failure->landed ) {
			throw $failure->toException( $this->network, $operation );
		}

		$post = $original ?? $this->create( $account, $request, $replyTo );

		if ( null !== $failure ) {
			throw $failure->toException( $this->network, $operation );
		}

		return $post->published;
	}

	/**
	 * Answers a client's delete call. Unknown and already-deleted posts count as success.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 * @param  PostReference  $post     The post.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return void
	 */
	public function handleDelete( SocialAccount $account, PostReference $post ): void
	{
		$this->answer( self::DELETE, $account );

		$this->deleted[ $post->id ] = true;
		$this->deletions[]          = [ 'account' => $account, 'reference' => $post ];
	}

	/**
	 * Answers a client's fetchAccountMetrics call.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return AccountMetrics The metrics: as set, or no followers and the account's live post count.
	 */
	public function handleAccountMetrics( SocialAccount $account ): AccountMetrics
	{
		$this->answer( self::FETCH_ACCOUNT_METRICS, $account );

		if ( null !== $this->accountMetrics ) {
			return $this->accountMetrics;
		}

		$ids = $this->byAccount[ $this->accountIdentity( $account ) ] ?? [];

		return new AccountMetrics( followers: 0, following: 0, posts: count( array_filter( $ids, fn ( string $id ): bool => ! isset( $this->deleted[ $id ] ) ) ) );
	}

	/**
	 * Answers a client's fetchPostMetrics call.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount        $account  The account.
	 * @param  list<PostReference>  $posts    The posts.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return array<string, PostMetrics> Metrics set with withPostMetrics(), or zeros and a
	 *                                    reply count for live posts. Deleted and unknown posts
	 *                                    are missing.
	 */
	public function handlePostMetrics( SocialAccount $account, array $posts ): array
	{
		$this->answer( self::FETCH_POST_METRICS, $account );

		$metrics = [];

		foreach ( $posts as $post ) {
			if ( isset( $this->deleted[ $post->id ] ) ) {
				continue;
			}

			if ( isset( $this->postMetrics[ $post->id ] ) ) {
				$metrics[ $post->id ] = $this->postMetrics[ $post->id ];
			} elseif ( $this->isLive( $post->id ) ) {
				$metrics[ $post->id ] = new PostMetrics( likes: 0, reposts: 0, replies: $this->replyCount( $post->id ), quotes: 0 );
			}
		}

		return $metrics;
	}

	/**
	 * Answers a client's verifyAuth call.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return AccountProfile The profile: as set, or built from the account's columns.
	 */
	public function handleVerifyAuth( SocialAccount $account ): AccountProfile
	{
		$this->answer( self::VERIFY_AUTH, $account );

		return $this->profile ?? new AccountProfile(
			externalId: (string) $account->external_id,
			handle: $account->handle,
			displayName: $account->display_name,
			avatarUrl: $account->avatar_url,
			profileUrl: $account->profile_url,
			metadata: is_array( $account->metadata ) ? $account->metadata : [],
		);
	}

	/**
	 * Answers a client's refreshAuth call.
	 *
	 * Without refreshUsing(), a FakeAuthPayload comes back with new tokens, the
	 * same grant and an expiry an hour away. Any other payload comes back unchanged.
	 *
	 * @internal Called by the fake clients.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @throws NetworkException When a failure is scripted, or the account has no credentials.
	 *
	 * @return AuthPayload The new payload. Nothing is persisted.
	 */
	public function handleRefreshAuth( SocialAccount $account ): AuthPayload
	{
		$this->answer( self::REFRESH_AUTH, $account );

		if ( null !== $this->refreshUsing ) {
			return ( $this->refreshUsing )( $account );
		}

		$auth = $account->auth;

		if ( ! $auth instanceof AuthPayload ) {
			throw new AuthenticationException( 'The account has no stored credentials.', $this->network, self::REFRESH_AUTH );
		}

		if ( ! $auth instanceof FakeAuthPayload ) {
			return $auth;
		}

		return new FakeAuthPayload(
			accessToken: Str::random( 40 ),
			refreshToken: Str::random( 40 ),
			grant: $auth->grant,
			expiresAt: CarbonImmutable::now( 'UTC' )->addHour(),
		);
	}

	/**
	 * Gets the guarantee the fake clients report.
	 *
	 * @since 1.0.0
	 *
	 * @return IdempotencyGuarantee The guarantee.
	 */
	public function idempotencyGuarantee(): IdempotencyGuarantee
	{
		return $this->idempotency;
	}

	/**
	 * Gets the posts created on the network, deleted ones included.
	 *
	 * @since 1.0.0
	 *
	 * @return list<FakePost> The posts, oldest first.
	 */
	public function posts(): array
	{
		return $this->posts;
	}

	/**
	 * Checks whether a post was deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param  PostReference|string  $post  The post or its id.
	 *
	 * @return bool Whether it was deleted.
	 */
	public function isDeleted( PostReference|string $post ): bool
	{
		return isset( $this->deleted[ $post instanceof PostReference ? $post->id : $post ] );
	}

	/**
	 * Gets every delete call.
	 *
	 * @since 1.0.0
	 *
	 * @return list<array{account: SocialAccount, reference: PostReference}> The deletions, oldest first.
	 */
	public function deletions(): array
	{
		return $this->deletions;
	}

	/**
	 * Gets every idempotency key a publish was attempted with.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> The keys, in the order first seen.
	 */
	public function idempotencyKeys(): array
	{
		return array_map( 'strval', array_keys( $this->attempts ) );
	}

	/**
	 * Counts the publish attempts made with an idempotency key, failed ones included.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $idempotencyKey  The key.
	 *
	 * @return int The number of attempts.
	 */
	public function attempts( string $idempotencyKey ): int
	{
		return $this->attempts[ $idempotencyKey ] ?? 0;
	}

	/**
	 * Gets the client calls made, failed ones included.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $operation  Only this operation, or null for all.
	 *
	 * @return list<array{operation: string, account: SocialAccount}> The calls, oldest first.
	 */
	public function calls( ?string $operation = null ): array
	{
		if ( null === $operation ) {
			return $this->calls;
		}

		return array_values( array_filter( $this->calls, static fn ( array $call ): bool => $operation === $call['operation'] ) );
	}

	/**
	 * Asserts that a matching post was created on the network.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(FakePost): bool)|string|null  $match  A body to match exactly, a callback, or null for any post.
	 * @param  int|null                               $times  The exact number of matching posts, or null for at least one.
	 *
	 * @return static The fake.
	 */
	public function assertPosted( Closure|string|null $match = null, ?int $times = null ): static
	{
		$count = count( $this->matching( $match ) );

		if ( null === $times ) {
			PHPUnit::assertTrue( $count > 0, sprintf( 'Expected a matching post on [%s]; none was posted.', $this->network ) );
		} else {
			PHPUnit::assertSame( $times, $count, sprintf( 'Expected %d matching posts on [%s]; found %d.', $times, $this->network, $count ) );
		}

		return $this;
	}

	/**
	 * Asserts that no matching post was created on the network.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(FakePost): bool)|string  $match  A body to match exactly, or a callback.
	 *
	 * @return static The fake.
	 */
	public function assertNotPosted( Closure|string $match ): static
	{
		$count = count( $this->matching( $match ) );

		PHPUnit::assertSame( 0, $count, sprintf( 'Expected no matching post on [%s]; found %d.', $this->network, $count ) );

		return $this;
	}

	/**
	 * Asserts that nothing was posted to the network.
	 *
	 * @since 1.0.0
	 *
	 * @return static The fake.
	 */
	public function assertNothingPosted(): static
	{
		PHPUnit::assertSame( [], $this->posts, sprintf( 'Expected nothing posted on [%s]; found %d posts.', $this->network, count( $this->posts ) ) );

		return $this;
	}

	/**
	 * Asserts that a thread was posted: a top-level post followed by replies, each to the one before.
	 *
	 * The thread must have exactly the given segments and no others: every reply
	 * names the first post as its root and the previous post as its parent, and
	 * no post branches off the chain. With an account, every segment must be that
	 * account's.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<(Closure(FakePost): bool)|string>  $segments  Each segment's body, or a callback, in order.
	 * @param  int|SocialAccount|string|null          $account   Only this account's posts, by model or key.
	 *
	 * @throws InvalidArgumentException When no segments are given.
	 *
	 * @return static The fake.
	 */
	public function assertThreadPosted( array $segments, SocialAccount|int|string|null $account = null ): static
	{
		$segments = array_values( $segments );

		if ( [] === $segments ) {
			throw new InvalidArgumentException( 'A thread needs at least one segment.' );
		}

		foreach ( $this->posts as $root ) {
			if ( $root->isReply() || ! $this->sameAccount( $account, $root->account ) || ! $this->matches( $root, $segments[0] ) ) {
				continue;
			}

			if ( $this->threadFollows( $root, array_slice( $segments, 1 ), $account ) ) {
				PHPUnit::assertTrue( true );

				return $this;
			}
		}

		PHPUnit::fail( sprintf( 'Expected a %d-segment thread on [%s]; no matching thread was posted.', count( $segments ), $this->network ) );
	}

	/**
	 * Asserts that a post is scheduled to go to an account on this network.
	 *
	 * Reads the database: a post in the `scheduled` status with a target whose
	 * account is on this network. Nothing reaches a network until the post is due.
	 *
	 * @since 1.0.0
	 *
	 * @param  CarbonInterface|(Closure(SocialPost): bool)|null  $match  The scheduled time (to the second), a callback, or null for any.
	 *
	 * @return static The fake.
	 */
	public function assertScheduled( Closure|CarbonInterface|null $match = null ): static
	{
		$posts = SocialPost::query()
			->where( 'status', PostStatus::Scheduled )
			->whereHas( 'targets.account', fn ( Builder $query ): Builder => $query->where( 'network', $this->network ) )
			->get();

		$found = $posts->contains( static function ( SocialPost $post ) use ( $match ): bool {
			if ( $match instanceof Closure ) {
				return (bool) $match( $post );
			}

			if ( $match instanceof CarbonInterface ) {
				return null !== $post->scheduled_at && $post->scheduled_at->getTimestamp() === $match->getTimestamp();
			}

			return true;
		} );

		PHPUnit::assertTrue( $found, sprintf( 'Expected a matching scheduled post for [%s]; none was found.', $this->network ) );

		return $this;
	}

	/**
	 * Asserts that delete was called for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(PostReference, SocialAccount): bool)|PostReference|string  $post  The post, its id, or a callback.
	 *
	 * @return static The fake.
	 */
	public function assertDeleted( PostReference|Closure|string $post ): static
	{
		$found = false;

		foreach ( $this->deletions as $deletion ) {
			$found = $post instanceof Closure
				? (bool) $post( $deletion['reference'], $deletion['account'] )
				: ( $post instanceof PostReference ? $post->id : $post ) === $deletion['reference']->id;

			if ( $found ) {
				break;
			}
		}

		PHPUnit::assertTrue( $found, sprintf( 'Expected a matching post to be deleted on [%s]; none was.', $this->network ) );

		return $this;
	}

	/**
	 * Asserts that delete was never called.
	 *
	 * @since 1.0.0
	 *
	 * @return static The fake.
	 */
	public function assertNothingDeleted(): static
	{
		PHPUnit::assertSame( [], $this->deletions, sprintf( 'Expected nothing deleted on [%s]; found %d deletions.', $this->network, count( $this->deletions ) ) );

		return $this;
	}

	/**
	 * Gets the accounts whose credentials were revoked, in order.
	 *
	 * @since 1.0.0
	 *
	 * @return list<SocialAccount> The accounts.
	 */
	public function revocations(): array
	{
		return $this->revocations;
	}

	/**
	 * Asserts that an account's credentials were revoked.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|SocialAccount|string|null  $account  The account, by model or key, or null for any.
	 * @param  int|null                       $times    How many revokes to expect, or null for at least one.
	 *
	 * @return static The fake.
	 */
	public function assertRevoked( SocialAccount|int|string|null $account = null, ?int $times = null ): static
	{
		$count = count( array_filter( $this->revocations, fn ( SocialAccount $revoked ): bool => $this->sameAccount( $account, $revoked ) ) );

		if ( null === $times ) {
			PHPUnit::assertGreaterThan( 0, $count, sprintf( 'Expected credentials to be revoked on [%s]; none were.', $this->network ) );
		} else {
			PHPUnit::assertSame( $times, $count, sprintf( 'Expected %d revokes on [%s]; found %d.', $times, $this->network, $count ) );
		}

		return $this;
	}

	/**
	 * Asserts that no credentials were revoked.
	 *
	 * @since 1.0.0
	 *
	 * @return static The fake.
	 */
	public function assertNothingRevoked(): static
	{
		PHPUnit::assertSame( [], $this->revocations, sprintf( 'Expected nothing revoked on [%s]; found %d revokes.', $this->network, count( $this->revocations ) ) );

		return $this;
	}

	/**
	 * Asserts that no idempotency key produced more than one post for the same account.
	 *
	 * Retries the network deduplicated pass. A retry after the idempotency
	 * guarantee lapsed, or on a network without one, fails.
	 *
	 * @since 1.0.0
	 *
	 * @return static The fake.
	 */
	public function assertNotDoublePosted(): static
	{
		$counts  = [];
		$doubled = [];

		foreach ( $this->posts as $post ) {
			$group            = $post->idempotencyKey() . '|' . $this->accountIdentity( $post->account );
			$counts[ $group ] = ( $counts[ $group ] ?? 0 ) + 1;

			if ( $counts[ $group ] > 1 ) {
				$doubled[ $post->idempotencyKey() ] = true;
			}
		}

		PHPUnit::assertSame(
			[],
			array_keys( $doubled ),
			sprintf( 'Expected no double posts on [%s]; these idempotency keys posted more than once: %s.', $this->network, implode( ', ', array_keys( $doubled ) ) ),
		);

		return $this;
	}

	/**
	 * Builds the capabilities of a network the package knows nothing about.
	 *
	 * @since 1.0.0
	 *
	 * @return NetworkCapabilities The capabilities.
	 */
	protected function genericCapabilities(): NetworkCapabilities
	{
		return new NetworkCapabilities(
			network: $this->network,
			text: new TextLimits( counter: $this->network, unit: TextUnit::Graphemes, maxLength: 500 ),
			media: new MediaLimits(
				maxItems: 4,
				images: new ImageLimits( mimeTypes: [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ], maxBytes: 10_000_000 ),
				altText: new AltTextLimits( maxLength: 1500, unit: TextUnit::Graphemes ),
			),
			link: LinkBehavior::Unfurled,
			features: [ Feature::THREADS, Feature::ALT_TEXT, Feature::EMPTY_TEXT_WITH_MEDIA ],
		);
	}

	/**
	 * Adds a scripted failure.
	 *
	 * @since 1.0.0
	 *
	 * @param  list<string>                   $operations  The operations it applies to.
	 * @param  int|null                       $position    The segment position, or null for any.
	 * @param  FakeFailure                    $failure     The failure.
	 * @param  int|null                       $times       How many calls fail, or null for every one.
	 * @param  int|SocialAccount|string|null  $account     Only this account's calls.
	 *
	 * @throws InvalidArgumentException When the count is invalid, or an ambiguous failure targets a read or delete.
	 *
	 * @return static The fake.
	 */
	protected function addFailure( array $operations, ?int $position, FakeFailure $failure, ?int $times, SocialAccount|int|string|null $account ): static
	{
		if ( null !== $times && $times < 1 ) {
			throw new InvalidArgumentException( 'A failure must apply at least once; pass null for every call.' );
		}

		if ( $failure->isAmbiguous() && [] !== array_diff( $operations, [ self::PUBLISH, self::PUBLISH_REPLY ] ) ) {
			throw new InvalidArgumentException( 'Only publish and publishReply can fail ambiguously.' );
		}

		$this->failures[] = [
			'operations' => $operations,
			'position'   => $position,
			'account'    => $account,
			'failure'    => $failure,
			'remaining'  => $times,
		];

		return $this;
	}

	/**
	 * Uses up the first scripted failure that matches a call.
	 *
	 * @since 1.0.0
	 *
	 * @param  string         $operation  The operation.
	 * @param  SocialAccount  $account    The account.
	 * @param  int|null       $position   The segment position, for a publish.
	 *
	 * @return FakeFailure|null The failure, or null to answer normally.
	 */
	protected function takeFailure( string $operation, SocialAccount $account, ?int $position = null ): ?FakeFailure
	{
		foreach ( $this->failures as $index => $scripted ) {
			if (
				0 === $scripted['remaining']
				|| ! in_array( $operation, $scripted['operations'], true )
				|| ( null !== $scripted['position'] && $scripted['position'] !== $position )
				|| ! $this->sameAccount( $scripted['account'], $account )
			) {
				continue;
			}

			if ( null !== $scripted['remaining'] ) {
				$this->failures[ $index ]['remaining'] = $scripted['remaining'] - 1;
			}

			return $scripted['failure'];
		}

		return null;
	}

	/**
	 * Records a non-publish call and throws its scripted failure, if any.
	 *
	 * @since 1.0.0
	 *
	 * @param  string         $operation  The operation.
	 * @param  SocialAccount  $account    The account.
	 *
	 * @throws NetworkException When a failure is scripted.
	 *
	 * @return void
	 */
	protected function answer( string $operation, SocialAccount $account ): void
	{
		$this->record( $operation, $account );

		$failure = $this->takeFailure( $operation, $account );

		if ( null !== $failure ) {
			throw $failure->toException( $this->network, $operation );
		}
	}

	/**
	 * Records a client call.
	 *
	 * @since 1.0.0
	 *
	 * @param  string         $operation  The operation.
	 * @param  SocialAccount  $account    The account.
	 *
	 * @return void
	 */
	protected function record( string $operation, SocialAccount $account ): void
	{
		$this->calls[] = [ 'operation' => $operation, 'account' => $account ];
	}

	/**
	 * Finds the post a retried request should get back, while the guarantee covers it.
	 *
	 * Compares against the latest post for the key, as a network's key store
	 * holds the newest entry once an older one has expired.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount   $account  The account.
	 * @param  PublishRequest  $request  The request.
	 *
	 * @return FakePost|null The original post, or null to create a new one.
	 */
	protected function deduplicated( SocialAccount $account, PublishRequest $request ): ?FakePost
	{
		$index = $this->latestByKey[ $this->accountIdentity( $account ) . '|' . $request->idempotencyKey ] ?? null;

		if ( null === $index ) {
			return null;
		}

		$post = $this->posts[ $index ];

		return $this->idempotency->covers( $post->published->publishedAt, CarbonImmutable::now( 'UTC' ) ) ? $post : null;
	}

	/**
	 * Creates a post on the network.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount      $account  The account.
	 * @param  PublishRequest     $request  The request.
	 * @param  ReplyContext|null  $replyTo  The thread position, for a reply.
	 *
	 * @return FakePost The post.
	 */
	protected function create( SocialAccount $account, PublishRequest $request, ?ReplyContext $replyTo ): FakePost
	{
		do {
			$number = ++$this->sequence;
			$id     = sprintf( '%s-%d', $this->network, $number );
		} while ( isset( $this->deleted[ $id ] ) );

		$post = new FakePost(
			network: $this->network,
			account: $account,
			request: $request,
			replyTo: $replyTo,
			published: new PublishedPost(
				reference: new PostReference(
					id: $id,
					url: sprintf( 'https://%s.test/posts/%d', Str::slug( $this->network ), $number ),
				),
				publishedAt: CarbonImmutable::now( 'UTC' ),
			),
		);

		$index         = count( $this->posts );
		$identity      = $this->accountIdentity( $account );
		$this->posts[] = $post;

		$this->byId[ $id ]                                               = $index;
		$this->latestByKey[ $identity . '|' . $request->idempotencyKey ] = $index;
		$this->byAccount[ $identity ][]                                  = $id;

		if ( null !== $replyTo ) {
			$this->replies[ $replyTo->parent->id ][]   = $index;
			$this->threadReplies[ $replyTo->root->id ] = ( $this->threadReplies[ $replyTo->root->id ] ?? 0 ) + 1;
		}

		return $post;
	}

	/**
	 * Checks whether a post exists and isn't deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $id  The post id.
	 *
	 * @return bool Whether it is live.
	 */
	protected function isLive( string $id ): bool
	{
		return ! isset( $this->deleted[ $id ] ) && isset( $this->byId[ $id ] );
	}

	/**
	 * Counts the live replies to a post.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $id  The post id.
	 *
	 * @return int The number of replies.
	 */
	protected function replyCount( string $id ): int
	{
		return count( array_filter(
			$this->replies[ $id ] ?? [],
			fn ( int $index ): bool => ! isset( $this->deleted[ $this->posts[ $index ]->id() ] ),
		) );
	}

	/**
	 * Checks that a root post's replies are exactly the remaining segments, in a single chain.
	 *
	 * @since 1.0.0
	 *
	 * @param  FakePost                                $root      The thread's first post.
	 * @param  list<(Closure(FakePost): bool)|string>  $segments  The segments after the first.
	 * @param  int|SocialAccount|string|null          $account   Only this account's posts.
	 *
	 * @return bool Whether the thread matches exactly.
	 */
	protected function threadFollows( FakePost $root, array $segments, SocialAccount|int|string|null $account ): bool
	{
		if ( count( $segments ) !== ( $this->threadReplies[ $root->id() ] ?? 0 ) ) {
			return false;
		}

		$previous = $root;

		foreach ( $segments as $segment ) {
			$replies = $this->repliesTo( $root, $previous );

			if ( 1 !== count( $replies ) || ! $this->sameAccount( $account, $replies[0]->account ) || ! $this->matches( $replies[0], $segment ) ) {
				return false;
			}

			$previous = $replies[0];
		}

		return [] === $this->repliesTo( $root, $previous );
	}

	/**
	 * Gets the replies in a thread to one of its posts.
	 *
	 * @since 1.0.0
	 *
	 * @param  FakePost  $root    The thread's first post.
	 * @param  FakePost  $parent  The post replied to.
	 *
	 * @return list<FakePost> The replies.
	 */
	protected function repliesTo( FakePost $root, FakePost $parent ): array
	{
		$replies = [];

		foreach ( $this->replies[ $parent->id() ] ?? [] as $index ) {
			if ( $this->posts[ $index ]->replyTo?->root->id === $root->id() ) {
				$replies[] = $this->posts[ $index ];
			}
		}

		return $replies;
	}

	/**
	 * Gets the posts that match.
	 *
	 * @since 1.0.0
	 *
	 * @param  (Closure(FakePost): bool)|string|null  $match  A body, a callback, or null for all.
	 *
	 * @return list<FakePost> The matching posts.
	 */
	protected function matching( Closure|string|null $match ): array
	{
		if ( null === $match ) {
			return $this->posts;
		}

		return array_values( array_filter( $this->posts, fn ( FakePost $post ): bool => $this->matches( $post, $match ) ) );
	}

	/**
	 * Checks whether a post matches a body or callback.
	 *
	 * @since 1.0.0
	 *
	 * @param  FakePost                         $post   The post.
	 * @param  (Closure(FakePost): bool)|string  $match  A body to match exactly, or a callback.
	 *
	 * @return bool Whether it matches.
	 */
	protected function matches( FakePost $post, Closure|string $match ): bool
	{
		return $match instanceof Closure ? (bool) $match( $post ) : $match === $post->body();
	}

	/**
	 * Identifies an account across model instances: by its key once saved.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount  $account  The account.
	 *
	 * @return string The identity.
	 */
	protected function accountIdentity( SocialAccount $account ): string
	{
		$key = $account->getKey();

		return null === $key ? 'object:' . spl_object_id( $account ) : 'key:' . $key;
	}

	/**
	 * Checks whether revokeAuth() revokes, from withRevoke() or the network.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it revokes.
	 */
	protected function revokesAuth(): bool
	{
		return $this->revokes ?? match ( true ) {
			null !== $this->original => $this->original instanceof RevokesAuth,
			default                  => Network::TUMBLR !== $this->network,
		};
	}

	/**
	 * Checks whether an account filter matches an account.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|SocialAccount|string|null  $expected  The filter: a model, a key, or null for any.
	 * @param  SocialAccount                  $actual    The account.
	 *
	 * @return bool Whether it matches.
	 */
	protected function sameAccount( SocialAccount|int|string|null $expected, SocialAccount $actual ): bool
	{
		if ( null === $expected ) {
			return true;
		}

		if ( $expected instanceof SocialAccount ) {
			return $expected === $actual || ( null !== $actual->getKey() && $expected->is( $actual ) );
		}

		return null !== $actual->getKey() && (string) $expected === (string) $actual->getKey();
	}
}
