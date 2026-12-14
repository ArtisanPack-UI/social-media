<?php

/**
 * PublishToTarget job.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Jobs;

use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Publishing\TargetSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends a target's segments in order.
 *
 * The work is done by TargetSender: send-time validation, the claim, thread
 * resume and the failure handling in decision record 0003. A retryable
 * failure queues a new, delayed PublishToTarget rather than releasing this
 * one, so the next attempt knows whether it counts towards `max_attempts`.
 *
 * Runs on the configured `social-media.queue` connection and queue.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishToTarget implements ShouldQueue
{
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;
	use SerializesModels;

	/**
	 * Drop the job quietly when its target was deleted while it waited.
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
	 * @param  SocialPostTarget  $target        The target.
	 * @param  bool              $countAttempt  Whether this attempt counts towards `max_attempts`. Not after a rate limit.
	 */
	public function __construct( public SocialPostTarget $target, public bool $countAttempt = true )
	{
		$this->onConnection( config( 'social-media.queue.connection' ) );
		$this->onQueue( config( 'social-media.queue.name' ) );
	}

	/**
	 * Sends the target.
	 *
	 * @since 1.0.0
	 *
	 * @param  TargetSender  $sender  The sender.
	 *
	 * @return void
	 */
	public function handle( TargetSender $sender ): void
	{
		$sender->send( $this->target, $this->countAttempt );
	}
}
