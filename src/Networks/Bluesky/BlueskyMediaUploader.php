<?php

/**
 * BlueskyMediaUploader.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use GuzzleHttp\Psr7\LazyOpenStream;

/**
 * Uploads images to the account's PDS as blobs with `com.atproto.repo.uploadBlob`.
 *
 * Images arrive already prepared under Bluesky's ceilings by ImagePreparer
 * (#13): 2,000,000 bytes for a post image, 1,000,000 for a link-card
 * thumbnail. Upload failures are never ambiguous (0001): an orphaned blob is
 * harmless, and the PDS drops blobs no record uses.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class BlueskyMediaUploader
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
	 * Creates the uploader.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyApi  $api  The API.
	 */
	public function __construct( protected BlueskyApi $api )
	{
	}

	/**
	 * Uploads one image.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth      The account's session.
	 * @param  PreparedMedia       $media     The image.
	 * @param  int                 $maxBytes  The blob limit it must be under.
	 *
	 * @throws RejectedException When the file can't be read, is over the limit, or the upload fails.
	 *
	 * @return array<string, mixed> The blob reference to put in the record, as the PDS returned it.
	 */
	public function upload( BlueskyAuthPayload $auth, PreparedMedia $media, int $maxBytes = BlueskyCapabilities::IMAGE_MAX_BYTES ): array
	{
		$host = $auth->host();
		$size = is_file( $media->path ) && is_readable( $media->path ) ? filesize( $media->path ) : false;

		if ( false === $size ) {
			throw new RejectedException( __( 'The image to upload could not be read.' ), Network::BLUESKY, 'uploadBlob', false, null, [ 'host' => $host ] );
		}

		if ( $size > $maxBytes ) {
			throw new RejectedException(
				__( 'The image is larger than Bluesky\'s :limit byte limit.', [ 'limit' => number_format( $maxBytes ) ] ),
				Network::BLUESKY,
				'uploadBlob',
				false,
				null,
				[ 'host' => $host ],
			);
		}

		$response = $this->api->call(
			'POST',
			$auth->pdsUrl,
			'com.atproto.repo.uploadBlob',
			'uploadBlob',
			[
				'body'    => new LazyOpenStream( $media->path, 'rb' ),
				'headers' => [ 'Content-Type' => $media->mime ],
				'timeout' => self::UPLOAD_TIMEOUT,
			],
			$auth->accessJwt,
		);

		$blob = $this->api->json( $response, $host, 'uploadBlob' )['blob'] ?? null;

		if ( ! is_array( $blob ) || ! is_array( $blob['ref'] ?? null ) || ! is_string( $blob['ref']['$link'] ?? null ) ) {
			throw new RejectedException( __( ':host did not return a reference for the uploaded image.', [ 'host' => $host ] ), Network::BLUESKY, 'uploadBlob', true, null, [ 'host' => $host ] );
		}

		return $blob;
	}
}
