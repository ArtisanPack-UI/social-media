<?php

/**
 * PreparedTargetMedia.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;

/**
 * A target's images, ready to upload, and the files to delete once the send is over.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class PreparedTargetMedia
{
	/**
	 * The prepared images, by segment key.
	 *
	 * @since 1.0.0
	 *
	 * @var array<int|string, list<PreparedMedia>>
	 */
	protected array $media = [];

	/**
	 * The link-card thumbnail, if any.
	 *
	 * @since 1.0.0
	 *
	 * @var PreparedMedia|null
	 */
	protected ?PreparedMedia $thumbnail = null;

	/**
	 * The files to delete: re-encoded images and the resolver's temporary files.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, true>
	 */
	protected array $temporary = [];

	/**
	 * Adds a segment's prepared image.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string     $segment  The segment key.
	 * @param  PreparedMedia  $media    The image.
	 *
	 * @return void
	 */
	public function add( int|string $segment, PreparedMedia $media ): void
	{
		$this->media[ $segment ][] = $media;
	}

	/**
	 * Gets a segment's prepared images, in order.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|string  $segment  The segment key.
	 *
	 * @return list<PreparedMedia> The images.
	 */
	public function for( int|string $segment ): array
	{
		return $this->media[ $segment ] ?? [];
	}

	/**
	 * Sets the link-card thumbnail.
	 *
	 * @since 1.0.0
	 *
	 * @param  PreparedMedia|null  $thumbnail  The thumbnail.
	 *
	 * @return void
	 */
	public function setThumbnail( ?PreparedMedia $thumbnail ): void
	{
		$this->thumbnail = $thumbnail;
	}

	/**
	 * Gets the link-card thumbnail.
	 *
	 * @since 1.0.0
	 *
	 * @return PreparedMedia|null The thumbnail, or null when there's none.
	 */
	public function thumbnail(): ?PreparedMedia
	{
		return $this->thumbnail;
	}

	/**
	 * Records a file to delete in cleanup().
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The file.
	 *
	 * @return void
	 */
	public function deleteLater( string $path ): void
	{
		$this->temporary[ $path ] = true;
	}

	/**
	 * Deletes the temporary files. Safe to call more than once.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function cleanup(): void
	{
		foreach ( array_keys( $this->temporary ) as $path ) {
			if ( is_file( $path ) ) {
				@unlink( $path );
			}
		}

		$this->temporary = [];
	}
}
