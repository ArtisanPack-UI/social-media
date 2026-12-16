<?php

/**
 * SocialAccount model.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models;

use ArtisanPackUI\SocialMedia\Accounts\AccountRevoker;
use ArtisanPackUI\SocialMedia\Accounts\RevocationReport;
use ArtisanPackUI\SocialMedia\Casts\AsAuthPayload;
use ArtisanPackUI\SocialMedia\Casts\UtcDateTime;
use ArtisanPackUI\SocialMedia\Database\Factories\SocialAccountFactory;
use ArtisanPackUI\SocialMedia\Database\Tables;
use ArtisanPackUI\SocialMedia\Enums\AccountStatus;
use ArtisanPackUI\SocialMedia\Events\AccountConnected;
use ArtisanPackUI\SocialMedia\Events\AccountDisconnected;
use ArtisanPackUI\SocialMedia\Models\Concerns\UsesUtcTimestamps;
use ArtisanPackUI\SocialMedia\Networks\Contracts\AuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;

/**
 * A connected account on one network.
 *
 * Accounts are unique on (`network`, `external_id`) and created or updated
 * through connect(). The encrypted `auth` column hydrates into the driver's
 * AuthPayload class, and is null when it can't be decrypted. There are no soft
 * deletes: `disconnected` is the soft state, and targets keep pointing at the
 * account so post history survives.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @property int                       $id
 * @property string                    $network
 * @property string                    $external_id
 * @property string|null               $handle
 * @property string|null               $display_name
 * @property string|null               $avatar_url
 * @property string|null               $profile_url
 * @property string|null               $instance_url
 * @property AuthPayload|null          $auth
 * @property string                    $credential_key
 * @property AccountStatus             $status
 * @property string|null               $status_message
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable           $connected_at
 * @property CarbonImmutable|null      $last_verified_at
 * @property CarbonImmutable|null      $created_at
 * @property CarbonImmutable|null      $updated_at
 */
class SocialAccount extends Model
{
	/** @use HasFactory<SocialAccountFactory> */
	use HasFactory;

	use UsesUtcTimestamps;

	/**
	 * The table.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $table = Tables::ACCOUNTS;

	/**
	 * The mass-assignable attributes. Status changes go through the package.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $fillable = [
		'network',
		'external_id',
		'handle',
		'display_name',
		'avatar_url',
		'profile_url',
		'instance_url',
		'auth',
		'metadata',
	];

	/**
	 * The attributes never serialized.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	protected $hidden = [
		'auth',
	];

	/**
	 * Default attribute values.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, mixed>
	 */
	protected $attributes = [
		'status' => 'connected',
	];

	/**
	 * The attribute casts. A property, not casts(), which Laravel 10 ignores.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	protected $casts = [
		'auth'             => AsAuthPayload::class,
		'status'           => AccountStatus::class,
		'metadata'         => 'array',
		'connected_at'     => UtcDateTime::class,
		'last_verified_at' => UtcDateTime::class,
		'created_at'       => UtcDateTime::class,
		'updated_at'       => UtcDateTime::class,
	];

	/**
	 * Saves a connected account, creating it or updating the existing one.
	 *
	 * Upserts on (`network`, `external_id`), so connecting an account again
	 * refreshes its profile and credentials and marks it connected. Sets
	 * `credential_key` from the payload and fires AccountConnected.
	 *
	 * @since 1.0.0
	 *
	 * @param  ConnectedAccount  $connection  The result of a network's connect flow.
	 *
	 * @throws UnknownNetworkException       When the network isn't registered.
	 * @throws InvalidNetworkDriverException When the network's driver is invalid.
	 * @throws InvalidArgumentException      When the payload isn't the driver's payload class.
	 *
	 * @return static The saved account.
	 */
	public static function connect( ConnectedAccount $connection ): static
	{
		$payloadClass = app( NetworkRegistry::class )->driver( $connection->network )->authPayloadClass();

		if ( ! $connection->auth instanceof $payloadClass ) {
			throw new InvalidArgumentException( sprintf(
				'The [%s] network stores %s credentials; %s given.',
				$connection->network,
				$payloadClass,
				$connection->auth::class,
			) );
		}

		$now = CarbonImmutable::now( 'UTC' );

		/** @var static $account */
		$account = static::unguarded( fn (): self => static::query()->updateOrCreate(
			[
				'network'     => $connection->network,
				'external_id' => $connection->externalId,
			],
			[
				'handle'           => $connection->handle,
				'display_name'     => $connection->displayName,
				'avatar_url'       => static::webUrl( $connection->avatarUrl ),
				'profile_url'      => static::webUrl( $connection->profileUrl ),
				'instance_url'     => $connection->instanceUrl,
				'auth'             => $connection->auth,
				'metadata'         => $connection->metadata,
				'status'           => AccountStatus::Connected,
				'status_message'   => null,
				'connected_at'     => $now,
				'last_verified_at' => $now,
			],
		) );

		Event::dispatch( new AccountConnected( $account, ! $account->wasRecentlyCreated ) );

		return $account;
	}

	/**
	 * Keeps a URL a network reported for the account only when it's an http(s) URL.
	 *
	 * Hosts render `avatar_url` and `profile_url` as links and images, and a
	 * self-hosted server can report anything, such as a `javascript:` URL.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $url  The URL.
	 *
	 * @return string|null The URL, or null when it isn't an absolute http(s) URL.
	 */
	public static function webUrl( ?string $url ): ?string
	{
		if ( null === $url ) {
			return null;
		}

		$scheme = parse_url( $url, PHP_URL_SCHEME );
		$host   = parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), [ 'http', 'https' ], true ) || ! is_string( $host ) || '' === $host ) {
			return null;
		}

		return $url;
	}

	/**
	 * Gets the post targets on this account.
	 *
	 * @since 1.0.0
	 *
	 * @return HasMany<SocialPostTarget, $this> The targets.
	 */
	public function targets(): HasMany
	{
		return $this->hasMany( SocialPostTarget::class, 'social_account_id' );
	}

	/**
	 * Gets the account's daily metric snapshots, oldest first.
	 *
	 * @since 1.0.0
	 *
	 * @return HasMany<SocialAccountMetric, $this> The snapshots.
	 */
	public function metrics(): HasMany
	{
		return $this->hasMany( SocialAccountMetric::class, 'social_account_id' )->orderBy( 'date' );
	}

	/**
	 * Checks whether the account has credentials the package can read.
	 *
	 * False when the payload can't be decrypted, for example after an `APP_KEY`
	 * rotation without `APP_PREVIOUS_KEYS`, and after disconnect() cleared it.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the credentials are readable.
	 */
	public function hasCredentials(): bool
	{
		return null !== $this->auth;
	}

	/**
	 * Disconnects the account: revokes its access on the network, clears its stored credentials and marks it `disconnected`.
	 *
	 * Its targets keep pointing at it, so post history and metrics survive,
	 * and pending targets on it are skipped. Revoking is best effort and never
	 * stops the disconnect: it's skipped while the publishing gate is closed,
	 * on a network with no revoke (Tumblr), and when another connected account
	 * shares the credentials, as a second Tumblr blog from the same login does.
	 * Connecting the account again with connect() restores it. Fires
	 * AccountDisconnected after commit.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool  $revoke  Whether to revoke the account's access on the network first.
	 *
	 * @return RevocationReport|null What happened to its access, or null when `$revoke` is false.
	 */
	public function disconnect( bool $revoke = true ): ?RevocationReport
	{
		$revocation = $revoke ? app( AccountRevoker::class )->revokeAccount( $this ) : null;

		$this->forceFill( [
			'auth'           => null,
			'status'         => AccountStatus::Disconnected,
			'status_message' => null,
		] )->save();

		Event::dispatch( new AccountDisconnected( $this, $revocation ) );

		return $revocation;
	}

	/**
	 * Boots the model: refuses deleting an account that has post history.
	 *
	 * Targets keep their account so history survives (decision record 0002),
	 * which the database enforces too. Disconnect such an account instead.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException When the account has post targets.
	 *
	 * @return void
	 */
	protected static function booted(): void
	{
		static::deleting( static function ( self $account ): void {
			if ( $account->targets()->exists() ) {
				throw new LogicException( sprintf(
					'SocialAccount #%s has post history, so it can\'t be deleted. Disconnect it with disconnect() instead.',
					(string) $account->getKey(),
				) );
			}
		} );
	}

	/**
	 * Creates the model's factory.
	 *
	 * @since 1.0.0
	 *
	 * @return SocialAccountFactory The factory.
	 */
	protected static function newFactory(): SocialAccountFactory
	{
		return SocialAccountFactory::new();
	}
}
