<?php

/**
 * BlueskyAuth.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use SensitiveParameter;

/**
 * Stateless helpers for connecting a Bluesky account with an app password.
 *
 * The host owns the flow: it asks for the handle and app password, and
 * persists the result with SocialAccount::connect(). These methods only make
 * the calls (0001). Resolve the class from the container: `app( BlueskyAuth::class )`.
 *
 * The account's PDS comes from its DID document, so accounts hosted anywhere
 * work, not just on `bsky.social`. `createSession` is tightly rate limited, so
 * a session is created once, stored and refreshed after that.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class BlueskyAuth
{
	/**
	 * Creates the helper.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyApi               $api       The API.
	 * @param  BlueskyIdentityResolver  $resolver  Resolves handles and DIDs.
	 */
	public function __construct(
		protected BlueskyApi $api,
		protected BlueskyIdentityResolver $resolver,
	) {
	}

	/**
	 * Resolves a handle to its DID and PDS, verified both ways.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $handle  The handle, with or without a leading `@`.
	 *
	 * @throws RejectedException When the handle doesn't resolve or isn't claimed by its DID.
	 *
	 * @return BlueskyIdentity The identity.
	 */
	public function resolveHandle( string $handle ): BlueskyIdentity
	{
		return $this->resolver->resolveHandle( $handle );
	}

	/**
	 * Signs in with an app password and reads the account.
	 *
	 * Resolves the identifier to its PDS, calls `createSession` there, then
	 * reads the profile. A session made with the account's main password is
	 * deleted and refused: the password is stored, so it must be an app
	 * password the user can revoke.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $identifier   The handle (with or without `@`) or DID.
	 * @param  string  $appPassword  An app password.
	 *
	 * @throws AuthenticationException When the PDS refuses the credentials.
	 * @throws RateLimitedException    When the PDS is rate limiting sign-ins.
	 * @throws RejectedException       When the identifier can't be resolved or the password isn't an app password. The message is safe to show.
	 *
	 * @return ConnectedAccount The account. Its external id is the DID, and `metadata` holds the DID and PDS URL.
	 */
	public function createSession( string $identifier, #[SensitiveParameter] string $appPassword ): ConnectedAccount
	{
		$identifier  = trim( $identifier );
		$appPassword = trim( $appPassword );

		if ( '' === $appPassword ) {
			throw new RejectedException( __( 'Enter an app password for the Bluesky account.' ), Network::BLUESKY, 'createSession' );
		}

		$identity = BlueskyIdentityResolver::isDid( $identifier )
			? $this->resolver->resolveDid( $identifier )
			: $this->resolver->resolveHandle( $identifier );

		$payload = $this->startSession( $identity, $appPassword, 'createSession' );
		$profile = $this->profile( $payload );
		$handle  = $identity->handle;

		return new ConnectedAccount(
			network: Network::BLUESKY,
			externalId: $identity->did,
			auth: $payload,
			handle: null === $handle ? null : '@' . $handle,
			displayName: $profile['displayName'] ?? $handle,
			avatarUrl: $profile['avatar'] ?? null,
			profileUrl: BlueskyClient::PROFILE_URL . ( $handle ?? $identity->did ),
			metadata: [ 'did' => $identity->did, 'pds_url' => $identity->pdsUrl ],
		);
	}

	/**
	 * Exchanges the stored refresh JWT for a new session with `refreshSession`.
	 *
	 * The old refresh JWT is spent once this succeeds, so the new payload must
	 * be stored.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The stored session.
	 *
	 * @throws AuthenticationException When the refresh JWT is expired or revoked, or the account isn't active on the PDS.
	 * @throws RejectedException       When the PDS refuses the refresh for another reason.
	 *
	 * @return BlueskyAuthPayload The new session.
	 */
	public function refreshSession( BlueskyAuthPayload $auth ): BlueskyAuthPayload
	{
		if ( '' === $auth->refreshJwt || '' === $auth->pdsUrl ) {
			throw new AuthenticationException( __( 'The Bluesky account has no session to refresh. Reconnect it.' ), Network::BLUESKY, 'refreshSession', null );
		}

		$response = $this->api->call( 'POST', $auth->pdsUrl, 'com.atproto.server.refreshSession', 'refreshSession', [], $auth->refreshJwt );
		$session  = $this->api->json( $response, $auth->host(), 'refreshSession' );

		return $this->payloadFrom( $session, $auth->did, $auth->pdsUrl, $auth->appPassword, $auth->handle, 'refreshSession' );
	}

	/**
	 * Ends a session with `deleteSession`.
	 *
	 * A session the PDS refuses to authenticate (expired, already deleted, or
	 * an account that can't sign in) isn't an error, but it isn't confirmed
	 * ended either, so false comes back.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The stored session.
	 *
	 * @throws RejectedException When the PDS refuses the call for another reason.
	 *
	 * @return bool True when the PDS ended the session, false when there was no session or the PDS refused its credentials.
	 */
	public function deleteSession( BlueskyAuthPayload $auth ): bool
	{
		if ( '' === $auth->refreshJwt || '' === $auth->pdsUrl ) {
			return false;
		}

		try {
			$this->api->call( 'POST', $auth->pdsUrl, 'com.atproto.server.deleteSession', 'deleteSession', [], $auth->refreshJwt );
		} catch ( AuthenticationException ) {
			return false;
		}

		return true;
	}

	/**
	 * Creates a session on an identity's PDS with `createSession`.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyIdentity  $identity     The resolved identity.
	 * @param  string           $appPassword  The app password.
	 * @param  string           $operation    The operation, for exceptions.
	 *
	 * @throws AuthenticationException When the PDS refuses the credentials, or the account isn't active on it.
	 * @throws RejectedException       When the session is for another account or wasn't made with an app password.
	 *
	 * @return BlueskyAuthPayload The session.
	 */
	public function startSession( BlueskyIdentity $identity, #[SensitiveParameter] string $appPassword, string $operation ): BlueskyAuthPayload
	{
		$response = $this->api->call( 'POST', $identity->pdsUrl, 'com.atproto.server.createSession', $operation, [
			'json' => [ 'identifier' => $identity->did, 'password' => $appPassword ],
		] );

		$payload = $this->payloadFrom(
			$this->api->json( $response, BlueskyApi::hostOf( $identity->pdsUrl ), $operation ),
			$identity->did,
			$identity->pdsUrl,
			$appPassword,
			$identity->handle,
			$operation,
		);

		if ( BlueskyJwt::ACCOUNT_PASSWORD_SCOPE === BlueskyJwt::scope( $payload->accessJwt ) ) {
			$this->deleteQuietly( $payload );

			throw new RejectedException(
				__( 'Use an app password, not the account password. Create one in Bluesky under Settings, Privacy and security, App passwords.' ),
				Network::BLUESKY,
				$operation,
			);
		}

		return $payload;
	}

	/**
	 * Builds a payload from a session response, checking it's for the expected account.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $session      The decoded response.
	 * @param  string                   $did          The expected DID.
	 * @param  string                   $pdsUrl       The PDS URL.
	 * @param  string                   $appPassword  The app password.
	 * @param  string|null              $handle       The verified handle.
	 * @param  string                   $operation    The operation, for exceptions.
	 *
	 * @throws AuthenticationException When the PDS reports the account as not active (deactivated, suspended or taken down).
	 * @throws RejectedException       When the response has no tokens or is for another DID.
	 *
	 * @return BlueskyAuthPayload The payload.
	 */
	protected function payloadFrom( #[SensitiveParameter] array $session, string $did, string $pdsUrl, #[SensitiveParameter] string $appPassword, ?string $handle, string $operation ): BlueskyAuthPayload
	{
		$access  = $session['accessJwt'] ?? null;
		$refresh = $session['refreshJwt'] ?? null;
		$host    = BlueskyApi::hostOf( $pdsUrl );

		if ( ! is_string( $access ) || '' === $access || ! is_string( $refresh ) || '' === $refresh ) {
			throw new RejectedException( __( ':host did not return a session.', [ 'host' => $host ] ), Network::BLUESKY, $operation, true, null, [ 'host' => $host ] );
		}

		$payload = BlueskyAuthPayload::fromSession( $did, $pdsUrl, $appPassword, $access, $refresh, $handle );

		if ( ( $session['did'] ?? null ) !== $did ) {
			$this->deleteQuietly( $payload );

			throw new RejectedException( __( ':host returned a session for a different account.', [ 'host' => $host ] ), Network::BLUESKY, $operation, false, null, [ 'host' => $host ] );
		}

		if ( false === ( $session['active'] ?? true ) ) {
			$this->deleteQuietly( $payload );

			throw BlueskyApi::inactive( $session, $host, $operation );
		}

		return $payload;
	}

	/**
	 * Reads the account's profile with `app.bsky.actor.getProfile`, best effort.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The new session.
	 *
	 * @return array{displayName?: string, avatar?: string} The display name and avatar URL that are set.
	 */
	protected function profile( BlueskyAuthPayload $auth ): array
	{
		try {
			$response = $this->api->call( 'GET', $auth->pdsUrl, 'app.bsky.actor.getProfile', 'createSession', [], $auth->accessJwt, query: [ 'actor' => $auth->did ] );
			$profile  = $this->api->json( $response, $auth->host(), 'createSession' );
		} catch ( RejectedException ) {
			return [];
		}

		return array_filter( [
			'displayName' => is_string( $profile['displayName'] ?? null ) && '' !== trim( $profile['displayName'] ) ? $profile['displayName'] : null,
			'avatar'      => is_string( $profile['avatar'] ?? null ) && '' !== $profile['avatar'] ? $profile['avatar'] : null,
		] );
	}

	/**
	 * Ends a session, ignoring any failure.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The session.
	 */
	protected function deleteQuietly( BlueskyAuthPayload $auth ): void
	{
		try {
			$this->deleteSession( $auth );
		} catch ( RejectedException ) {
			return;
		}
	}
}
