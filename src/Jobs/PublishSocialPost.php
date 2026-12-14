<?php

/**
 * PublishSocialPost job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Models\SocialPost;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LogicException;

/**
 * Claims a due post and fans out one PublishToTarget per pending target.
 *
 * Runs on the configured `social-media.queue` connection and queue. The
 * publisher dispatches it; its handler arrives with the publish jobs (#10).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishSocialPost implements ShouldQueue
{
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;
	use SerializesModels;

	/**
	 * Drop the job quietly when its post was deleted while it waited.
	 *
	 * @since 1.0.0
	 *
	 * @var bool
	 */
	public bool $deleteWhenMissingModels = true;

	/**
	 * Creates the job on the package's queue.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPost  $post  The post.
	 */
	public function __construct( public SocialPost $post )
	{
		$this->onConnection( config( 'social-media.queue.connection' ) );
		$this->onQueue( config( 'social-media.queue.name' ) );
	}

	/**
	 * Runs the job.
	 *
	 * @since 1.0.0
	 *
	 * @throws LogicException Until the publish jobs are implemented.
	 *
	 * @return void
	 */
	public function handle(): void
	{
		throw new LogicException( sprintf( '%s has no handler yet.', static::class ) );
	}
}
