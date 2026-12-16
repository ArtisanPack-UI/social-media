<?php

/**
 * MastodonMediaUploader.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Mastodon;

use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\LazyOpenStream;
use Illuminate\Support\Sleep;

/**
 * Uploads media to a Mastodon instance and waits until it's processed.
 *
 * `POST /api/v2/media` answers 200 when the file was processed straight away
 * and 202 while it's still processing. A 202 is polled with
 * `GET /api/v1/media/:id`, which answers 206 until the file is ready, for at
 * most MAX_WAIT_SECONDS.
 *
 * Upload failures are never ambiguous (0001): an orphaned upload is harmless,
 * so a lost response, a server error or a timeout while processing is a
 * retryable RejectedException. A file the instance won't take is a
 * non-retryable one.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class MastodonMediaUploader
{
	/**
	 * The upload's whole-request timeout, in seconds. Larger than SafeHttp's default, for big images.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const UPLOAD_TIMEOUT = 120;

	/**
	 * How long to wait between processing checks, in milliseconds.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const POLL_INTERVAL_MILLISECONDS = 1000;

	/**
	 * The longest wait for processing, in seconds, before the upload counts as failed.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const MAX_WAIT_SECONDS = 30;

	/**
	 * Creates the uploader.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonApi  $api  The API.
	 */
	public function __construct( protected MastodonApi $api )
	{
	}

	/**
	 * Uploads one file with its alt text and waits until it's processed.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth   The account's credentials.
	 * @param  PreparedMedia        $media  The file.
	 *
	 * @throws RejectedException When the upload fails or processing doesn't finish in time.
	 *
	 * @return string The media attachment id, to send in `media_ids`.
	 */
	public function upload( MastodonAuthPayload $auth, PreparedMedia $media ): string
	{
		$host = $auth->host();

		if ( ! is_file( $media->path ) || ! is_readable( $media->path ) ) {
			throw new RejectedException(
				__( 'The image to upload could not be read.' ),
				Network::MASTODON,
				'uploadMedia',
				false,
				null,
				[ 'host' => $host ],
			);
		}

		$multipart = [
			[
				'name'     => 'file',
				'contents' => new LazyOpenStream( $media->path, 'rb' ),
				'filename' => basename( $media->path ),
				'headers'  => [ 'Content-Type' => $media->mime ],
			],
		];

		if ( null !== $media->altText && '' !== trim( $media->altText ) ) {
			$multipart[] = [ 'name' => 'description', 'contents' => $media->altText ];
		}

		$response = $this->api->send(
			'POST',
			$auth->instanceUrl,
			'/api/v2/media',
			'uploadMedia',
			[ 'multipart' => $multipart, 'timeout' => self::UPLOAD_TIMEOUT ],
			$auth->accessToken,
		);

		$attachment = $this->api->json( $response, $host, 'uploadMedia' );
		$id         = $this->id( $attachment );

		if ( null === $id ) {
			throw $this->retryable( __( ':host did not return an id for the uploaded image.', [ 'host' => $host ] ), $host );
		}

		if ( 202 === $response->status() || ! $this->processed( $attachment ) ) {
			$this->waitUntilProcessed( $auth, $id );
		}

		return $id;
	}

	/**
	 * Polls an attachment until it's processed.
	 *
	 * The wait is a wall-clock deadline of MAX_WAIT_SECONDS: each check's
	 * timeout is cut to the time left, so a slow instance can't stretch it.
	 * The number of checks is capped too, so a frozen test clock can't loop forever.
	 *
	 * @since 1.0.0
	 *
	 * @param  MastodonAuthPayload  $auth  The account's credentials.
	 * @param  string               $id    The attachment id.
	 *
	 * @throws RejectedException When processing fails or takes longer than MAX_WAIT_SECONDS.
	 */
	protected function waitUntilProcessed( MastodonAuthPayload $auth, string $id ): void
	{
		$host     = $auth->host();
		$deadline = CarbonImmutable::now()->addSeconds( self::MAX_WAIT_SECONDS );
		$attempts = max( 1, intdiv( self::MAX_WAIT_SECONDS * 1000, self::POLL_INTERVAL_MILLISECONDS ) );

		for ( $attempt = 0; $attempt < $attempts; $attempt++ ) {
			Sleep::for( self::POLL_INTERVAL_MILLISECONDS )->milliseconds();

			$remaining = CarbonImmutable::now()->diffInMilliseconds( $deadline, false ) / 1000;

			if ( $remaining <= 0 ) {
				break;
			}

			$response = $this->api->send( 'GET', $auth->instanceUrl, '/api/v1/media/' . rawurlencode( $id ), 'uploadMedia', [ 'timeout' => $remaining ], $auth->accessToken );

			if ( 206 === $response->status() ) {
				continue;
			}

			if ( $this->processed( $this->api->json( $response, $host, 'uploadMedia' ) ) ) {
				return;
			}
		}

		throw $this->retryable( __( ':host did not finish processing the uploaded image in time.', [ 'host' => $host ] ), $host );
	}

	/**
	 * Checks whether an attachment is processed: its `url` is set.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $attachment  The decoded attachment.
	 *
	 * @return bool Whether it's ready to post.
	 */
	protected function processed( array $attachment ): bool
	{
		return is_string( $attachment['url'] ?? null ) && '' !== $attachment['url'];
	}

	/**
	 * Reads an attachment's id.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<array-key, mixed>  $attachment  The decoded attachment.
	 *
	 * @return string|null The id, or null when it's missing.
	 */
	protected function id( array $attachment ): ?string
	{
		$id = $attachment['id'] ?? null;

		return ( is_string( $id ) && '' !== $id ) || is_int( $id ) ? (string) $id : null;
	}

	/**
	 * Builds a retryable upload failure.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $message  The message.
	 * @param  string  $host     The instance host.
	 *
	 * @return RejectedException The exception.
	 */
	protected function retryable( string $message, string $host ): RejectedException
	{
		return new RejectedException( $message, Network::MASTODON, 'uploadMedia', true, null, [ 'host' => $host ] );
	}
}
