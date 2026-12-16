<?php

/**
 * MastodonAuth.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Stateless helpers for connecting a Mastodon account.
 *
 * The host owns the flow: it stores the app registration, generates and
 * checks the OAuth `state` (and the PKCE verifier, with Pkce::generate()),
 * handles the redirect and persists the result with SocialAccount::connect().
 * These methods only make the HTTP calls (0001). Resolve the class from the
 * container: `app( MastodonAuth::class )`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class MastodonAuth
{
	/**
	 * The scopes an app asks for by default: enough to publish, delete and read metrics.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const DEFAULT_SCOPES = [ 'read:accounts', 'read:statuses', 'write:statuses', 'write:media' ];

	/**
	 * Creates the helper.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonApi  $api  The API.
	 */
	public function __construct( protected MastodonApi $api )
	{
	}

	/**
	 * Normalizes an instance URL an admin typed in.
	 *
	 * Accepts a bare host such as `mastodon.social` as well as a URL. The host
	 * must pass SafeHttp's checks, so this needs DNS.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $input  The instance, as typed.
	 *
	 * @throws RejectedException When the URL isn't usable. The message is safe to show.
	 *
	 * @return string `https://host`, with a port when it isn't the default, and no path.
	 */
	public function normalizeInstanceUrl( string $input ): string
	{
		$input = trim( $input );

		if ( '' !== $input && 1 !== preg_match( '#^[a-z][a-z0-9+.-]*://#i', $input ) ) {
			$input = 'https://' . $input;
		}

		try {
			return $this->api->http()->check( $input )->origin();
		} catch ( UnsafeRequestException $exception ) {
			throw new RejectedException(
				$exception->getMessage(),
				Network::MASTODON,
				'normalizeInstanceUrl',
				false,
				null,
				array_filter( [ 'host' => $exception->host, 'reason' => $exception->reason ] ),
				$exception,
			);
		}
	}

	/**
	 * Registers an app on an instance with `POST /api/v1/apps`.
	 *
	 * Redirect URIs are sent newline-separated, which every Mastodon version
	 * accepts (4.3 also takes an array).
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $instanceUrl   The instance, as typed or normalized.
	 * @param  string        $clientName    The app name users see when authorizing.
	 * @param  list<string>  $redirectUris  The host's OAuth callback URLs.
	 * @param  string|null   $website       The app's website.
	 * @param  list<string>  $scopes        The scopes.
	 *
	 * @throws InvalidArgumentException When no redirect URI is given.
	 * @throws RejectedException        When the instance refuses the registration.
	 *
	 * @return MastodonAppRegistration The registration. Store it, once per instance.
	 */
	public function registerApp( string $instanceUrl, string $clientName, array $redirectUris, ?string $website = null, array $scopes = self::DEFAULT_SCOPES ): MastodonAppRegistration
	{
		$redirectUris = array_values( array_filter( $redirectUris, static fn ( mixed $uri ): bool => is_string( $uri ) && '' !== trim( $uri ) ) );

		if ( [] === $redirectUris ) {
			throw new InvalidArgumentException( 'A Mastodon app needs at least one redirect URI.' );
		}

		$instanceUrl = $this->normalizeInstanceUrl( $instanceUrl );
		$response    = $this->api->send( 'POST', $instanceUrl, '/api/v1/apps', 'registerApp', [
			'form_params' => array_filter( [
				'client_name'   => $clientName,
				'redirect_uris' => implode( "\n", $redirectUris ),
				'scopes'        => implode( ' ', $scopes ),
				'website'       => $website,
			], static fn ( ?string $value ): bool => null !== $value && '' !== $value ),
		] );

		$app          = $this->api->json( $response, MastodonApi::hostOf( $instanceUrl ), 'registerApp' );
		$clientId     = $app['client_id'] ?? null;
		$clientSecret = $app['client_secret'] ?? null;

		if ( ! is_string( $clientId ) || '' === $clientId || ! is_string( $clientSecret ) || '' === $clientSecret ) {
			throw new RejectedException(
				__( ':host did not return app credentials.', [ 'host' => MastodonApi::hostOf( $instanceUrl ) ] ),
				Network::MASTODON,
				'registerApp',
				false,
				$response->status(),
				[ 'host' => MastodonApi::hostOf( $instanceUrl ) ],
			);
		}

		return new MastodonAppRegistration( $instanceUrl, $clientId, $clientSecret, $redirectUris, array_values( $scopes ) );
	}

	/**
	 * Builds the URL to send the user to for authorization.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAppRegistration  $app            The registration.
	 * @param  string                   $redirectUri    One of the registered redirect URIs.
	 * @param  string                   $state          The host's OAuth state.
	 * @param  string|null              $codeChallenge  A PKCE S256 challenge (Mastodon 4.3+), or null.
	 *
	 * @throws InvalidArgumentException When the redirect URI isn't registered.
	 *
	 * @return string The authorization URL.
	 */
	public function authorizeUrl( MastodonAppRegistration $app, string $redirectUri, string $state, ?string $codeChallenge = null ): string
	{
		$this->ensureRegistered( $app, $redirectUri );

		$query = [
			'response_type' => 'code',
			'client_id'     => $app->clientId,
			'redirect_uri'  => $redirectUri,
			'scope'         => implode( ' ', $app->scopes ),
			'state'         => $state,
		];

		if ( null !== $codeChallenge ) {
			$query['code_challenge']        = $codeChallenge;
			$query['code_challenge_method'] = 'S256';
		}

		return rtrim( $app->instanceUrl, '/' ) . '/oauth/authorize?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchanges an authorization code for a token and reads the account.
	 *
	 * Calls `POST /oauth/token`, then `verify_credentials` and the instance API.
	 * When either read fails, the new token is revoked, best effort, so it isn't left behind.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAppRegistration  $app           The registration.
	 * @param  string                   $code          The code from the callback.
	 * @param  string                   $redirectUri   The redirect URI the code was issued for.
	 * @param  string|null              $codeVerifier  The PKCE verifier, when a challenge was sent.
	 *
	 * @throws InvalidArgumentException                  When the redirect URI isn't registered.
	 * @throws AuthenticationException|RejectedException When the instance refuses the code or a read.
	 *
	 * @return ConnectedAccount The account, with the instance's limits in `metadata.instance_limits`.
	 */
	public function exchangeCode( MastodonAppRegistration $app, #[SensitiveParameter] string $code, string $redirectUri, #[SensitiveParameter] ?string $codeVerifier = null ): ConnectedAccount
	{
		$this->ensureRegistered( $app, $redirectUri );

		$host     = MastodonApi::hostOf( $app->instanceUrl );
		$response = $this->api->send( 'POST', $app->instanceUrl, '/oauth/token', 'exchangeCode', [
			'form_params' => array_filter( [
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $app->clientId,
				'client_secret' => $app->clientSecret,
				'redirect_uri'  => $redirectUri,
				'code_verifier' => $codeVerifier,
			], static fn ( ?string $value ): bool => null !== $value ),
		] );

		$token       = $this->api->json( $response, $host, 'exchangeCode' );
		$accessToken = $token['access_token'] ?? null;

		if ( ! is_string( $accessToken ) || '' === $accessToken ) {
			throw new AuthenticationException( __( ':host did not return an access token.', [ 'host' => $host ] ), Network::MASTODON, 'exchangeCode', $response->status(), [ 'host' => $host ] );
		}

		try {
			$account = $this->api->json(
				$this->api->send( 'GET', $app->instanceUrl, '/api/v1/accounts/verify_credentials', 'exchangeCode', [], $accessToken ),
				$host,
				'exchangeCode',
			);
			$instance = $this->api->instance( $app->instanceUrl, $accessToken );
			$profile  = MastodonProfile::fromAccount( $account, $app->instanceUrl, 'exchangeCode', MastodonApi::accountDomain( $instance, $app->instanceUrl ) );
			$limits   = MastodonApi::extractLimits( $instance );
		} catch ( RejectedException $exception ) {
			$this->revokeQuietly( $app, $accessToken );

			throw $exception;
		}

		return new ConnectedAccount(
			network: Network::MASTODON,
			externalId: $profile->externalId,
			auth: new MastodonAuthPayload(
				instanceUrl: $app->instanceUrl,
				accountId: $profile->accountId,
				clientId: $app->clientId,
				clientSecret: $app->clientSecret,
				accessToken: $accessToken,
				tokenType: is_string( $token['token_type'] ?? null ) && '' !== $token['token_type'] ? $token['token_type'] : 'Bearer',
				scope: is_string( $token['scope'] ?? null ) ? $token['scope'] : implode( ' ', $app->scopes ),
				createdAt: is_int( $token['created_at'] ?? null ) ? $token['created_at'] : null,
			),
			handle: $profile->handle,
			displayName: $profile->displayName,
			avatarUrl: $profile->avatarUrl,
			profileUrl: $profile->profileUrl,
			instanceUrl: $app->instanceUrl,
			metadata: [ 'instance_limits' => $limits ],
		);
	}

	/**
	 * Revokes an access token with `POST /oauth/revoke`.
	 *
	 * Mastodon answers 200 for a token that's already revoked.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAppRegistration  $app          The registration that issued the token.
	 * @param  string                   $accessToken  The token.
	 *
	 * @throws RejectedException When the instance refuses the revoke.
	 */
	public function revoke( MastodonAppRegistration $app, #[SensitiveParameter] string $accessToken ): void
	{
		$this->api->send( 'POST', $app->instanceUrl, '/oauth/revoke', 'revoke', [
			'form_params' => [
				'client_id'     => $app->clientId,
				'client_secret' => $app->clientSecret,
				'token'         => $accessToken,
			],
		] );
	}

	/**
	 * Builds the registration a stored payload was issued by, for revoke().
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth  The payload.
	 *
	 * @throws InvalidArgumentException When the payload's instance URL isn't an http or https origin.
	 *
	 * @return MastodonAppRegistration The registration. Its redirect URIs are unknown, so it can only revoke, not authorize.
	 */
	public function registrationFor( MastodonAuthPayload $auth ): MastodonAppRegistration
	{
		return new MastodonAppRegistration( $auth->instanceUrl, $auth->clientId, $auth->clientSecret, [], '' === $auth->scope ? self::DEFAULT_SCOPES : explode( ' ', $auth->scope ) );
	}

	/**
	 * Revokes a token, ignoring any failure.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAppRegistration  $app          The registration that issued the token.
	 * @param  string                   $accessToken  The token.
	 */
	protected function revokeQuietly( MastodonAppRegistration $app, #[SensitiveParameter] string $accessToken ): void
	{
		try {
			$this->revoke( $app, $accessToken );
		} catch ( RejectedException ) {
			return;
		}
	}

	/**
	 * Checks that a redirect URI is one the app registered.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAppRegistration  $app          The registration.
	 * @param  string                   $redirectUri  The redirect URI.
	 *
	 * @throws InvalidArgumentException When it isn't, or the registration lists none.
	 */
	protected function ensureRegistered( MastodonAppRegistration $app, string $redirectUri ): void
	{
		if ( ! in_array( $redirectUri, $app->redirectUris, true ) ) {
			throw new InvalidArgumentException( 'The redirect URI is not one the Mastodon app registered.' );
		}
	}
}
