<?php

/**
 * TumblrAuth.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Data\ConnectedAccount;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Stateless helpers for connecting Tumblr blogs.
 *
 * The host owns the flow: it registers the app, collects the consumer key
 * and secret, generates and checks the OAuth `state`, handles the redirect
 * and persists the blogs the user picks with SocialAccount::connect(). These
 * methods only make the HTTP calls (0001). Resolve the class from the
 * container: `app( TumblrAuth::class )`.
 *
 * Tumblr documents no PKCE parameters, so none are sent, and no revoke
 * endpoint: disconnecting a blog leaves the grant valid until the user
 * removes the app in their Tumblr settings.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class TumblrAuth
{
	/**
	 * The scopes asked for by default. `offline_access` is what returns a refresh token.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const DEFAULT_SCOPES = [ 'basic', 'write', 'offline_access' ];

	/**
	 * The access token lifetime assumed when Tumblr doesn't send `expires_in`, in seconds (the docs' example value).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DEFAULT_EXPIRES_IN = 2520;

	/**
	 * Creates the helper.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrApi  $api  The API.
	 */
	public function __construct( protected TumblrApi $api )
	{
	}

	/**
	 * Builds the URL to send the user to for authorization.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrAppCredentials  $app          The app.
	 * @param  string                $redirectUri  One of the app's registered redirect URLs.
	 * @param  string                $state        The host's OAuth state.
	 * @param  list<string>          $scopes       The scopes. Keep `offline_access`, or the grant dies with its first access token.
	 *
	 * @return string The authorization URL.
	 */
	public function authorizeUrl( TumblrAppCredentials $app, string $redirectUri, string $state, array $scopes = self::DEFAULT_SCOPES ): string
	{
		return TumblrApi::AUTHORIZE_URL . '?' . http_build_query( [
			'client_id'     => $app->clientId,
			'response_type' => 'code',
			'scope'         => implode( ' ', $scopes ),
			'state'         => $state,
			'redirect_uri'  => $redirectUri,
		], '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchanges an authorization code for tokens and reads the user's blogs.
	 *
	 * Calls `POST /v2/oauth2/token`, then `GET /v2/user/info`.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrAppCredentials  $app          The app.
	 * @param  string                $code         The code from the callback.
	 * @param  string                $redirectUri  The redirect URL sent to authorizeUrl().
	 *
	 * @throws AuthenticationException|RejectedException When Tumblr refuses the code or the read, or returns no refresh token.
	 *
	 * @return TumblrGrant The user and one account per blog they can post to. Every account carries the same payload.
	 */
	public function exchangeCode( TumblrAppCredentials $app, #[SensitiveParameter] string $code, string $redirectUri ): TumblrGrant
	{
		$issuedAt = CarbonImmutable::now( 'UTC' );
		$response = $this->api->send( 'POST', '/v2/oauth2/token', 'exchangeCode', [
			'form_params' => [
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $app->clientId,
				'client_secret' => $app->clientSecret,
				'redirect_uri'  => $redirectUri,
			],
		] );

		$token    = $this->api->json( $response, 'exchangeCode' );
		$access   = $this->tokenString( $token, 'access_token', 'exchangeCode' );
		$refresh  = $this->tokenString( $token, 'refresh_token', 'exchangeCode' );
		$user     = $this->user( $access, 'exchangeCode' );
		$userName = is_string( $user['name'] ?? null ) && '' !== $user['name'] ? $user['name'] : null;

		if ( null === $userName ) {
			throw new RejectedException( __( 'Tumblr did not return the user\'s name.' ), Network::TUMBLR, 'exchangeCode', true, $response->status() );
		}

		$blogs   = TumblrBlog::allFromUser( $user );
		$payload = $this->payload( $app, $token, $issuedAt, $access, $refresh, $userName, [] === $blogs ? '' : $blogs[0]->uuid );

		return new TumblrGrant( $userName, array_map(
			static fn ( TumblrBlog $blog ): ConnectedAccount => new ConnectedAccount(
				network: Network::TUMBLR,
				externalId: $blog->uuid,
				auth: $payload,
				handle: $blog->name,
				displayName: $blog->displayName(),
				avatarUrl: $blog->avatarUrl,
				profileUrl: $blog->url,
				metadata: $blog->metadata( $userName ),
			),
			$blogs,
		) );
	}

	/**
	 * Exchanges a payload's refresh token for new tokens.
	 *
	 * Tumblr may rotate the refresh token, so store the returned payload on
	 * every account with its credential key. When no new refresh token comes
	 * back, the old one is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrAppCredentials  $app   The app that issued the grant, normally `$auth->app()`.
	 * @param  TumblrAuthPayload     $auth  The stored payload.
	 *
	 * @throws AuthenticationException When the refresh token is refused or missing.
	 * @throws RejectedException       When Tumblr can't be reached or refuses the request otherwise.
	 *
	 * @return TumblrAuthPayload The new payload.
	 */
	public function refresh( TumblrAppCredentials $app, TumblrAuthPayload $auth ): TumblrAuthPayload
	{
		if ( '' === $auth->refreshToken ) {
			throw new AuthenticationException( __( 'The Tumblr account has no refresh token. Reconnect it.' ), Network::TUMBLR, 'refreshAuth', null );
		}

		$issuedAt = CarbonImmutable::now( 'UTC' );
		$response = $this->api->send( 'POST', '/v2/oauth2/token', 'refreshAuth', [
			'form_params' => [
				'grant_type'    => 'refresh_token',
				'refresh_token' => $auth->refreshToken,
				'client_id'     => $app->clientId,
				'client_secret' => $app->clientSecret,
			],
		] );

		$token   = $this->api->json( $response, 'refreshAuth' );
		$access  = $this->tokenString( $token, 'access_token', 'refreshAuth' );
		$refresh = is_string( $token['refresh_token'] ?? null ) && '' !== $token['refresh_token'] ? $token['refresh_token'] : $auth->refreshToken;

		return $this->payload( $app, $token, $issuedAt, $access, $refresh, $auth->userName, $auth->grantId, $auth->scope );
	}

	/**
	 * Reads `GET /v2/user/info`.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $accessToken  The access token.
	 * @param  string  $operation    The operation, for errors.
	 *
	 * @throws AuthenticationException|RejectedException When the token is refused or the body can't be read.
	 *
	 * @return array<array-key, mixed> The `user` object.
	 */
	public function user( #[SensitiveParameter] string $accessToken, string $operation ): array
	{
		$response = $this->api->send( 'GET', '/v2/user/info', $operation, [], $accessToken );
		$user     = $this->api->envelope( $response, $operation )['user'] ?? null;

		if ( ! is_array( $user ) ) {
			throw new RejectedException( __( 'Tumblr sent a response that could not be read.' ), Network::TUMBLR, $operation, true, $response->status() );
		}

		return $user;
	}

	/**
	 * Builds a payload from a token response.
	 *
	 * @since 1.0.0
	 *
	 * @param  TumblrAppCredentials     $app            The app.
	 * @param  array<array-key, mixed>  $token          The decoded token response.
	 * @param  CarbonImmutable          $issuedAt       When the token was requested, which `expires_in` counts from.
	 * @param  string                   $access         The access token.
	 * @param  string                   $refresh        The refresh token.
	 * @param  string                   $userName       The user's name.
	 * @param  string                   $grantId        The primary blog's UUID, or an empty string when the user has no blogs.
	 * @param  string                   $fallbackScope  The scope to keep when the response has none.
	 *
	 * @return TumblrAuthPayload The payload.
	 */
	protected function payload( TumblrAppCredentials $app, #[SensitiveParameter] array $token, CarbonImmutable $issuedAt, #[SensitiveParameter] string $access, #[SensitiveParameter] string $refresh, string $userName, string $grantId, string $fallbackScope = '' ): TumblrAuthPayload
	{
		$expiresIn = is_int( $token['expires_in'] ?? null ) && $token['expires_in'] > 0 ? $token['expires_in'] : self::DEFAULT_EXPIRES_IN;

		return new TumblrAuthPayload(
			clientId: $app->clientId,
			clientSecret: $app->clientSecret,
			accessToken: $access,
			refreshToken: $refresh,
			expiresAt: $issuedAt->addSeconds( $expiresIn )->getTimestamp(),
			scope: is_string( $token['scope'] ?? null ) && '' !== $token['scope'] ? $token['scope'] : ( '' === $fallbackScope ? implode( ' ', self::DEFAULT_SCOPES ) : $fallbackScope ),
			userName: $userName,
			tokenType: is_string( $token['token_type'] ?? null ) && '' !== $token['token_type'] ? $token['token_type'] : 'bearer',
			grantId: $grantId,
		);
	}

	/**
	 * Reads a required token from a token response.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $token      The decoded token response.
	 * @param  string                   $key        `access_token` or `refresh_token`.
	 * @param  string                   $operation  The operation, for the exception.
	 *
	 * @throws AuthenticationException When it's missing.
	 *
	 * @return string The token.
	 */
	protected function tokenString( #[SensitiveParameter] array $token, string $key, string $operation ): string
	{
		$value = $token[ $key ] ?? null;

		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$message = 'refresh_token' === $key
			? __( 'Tumblr did not return a refresh token. Ask for the offline_access scope.' )
			: __( 'Tumblr did not return an access token.' );

		throw new AuthenticationException( $message, Network::TUMBLR, $operation, null );
	}
}
