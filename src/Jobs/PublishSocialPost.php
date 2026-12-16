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

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Enums\PostStatus;
use ArtisanPackUI\SocialMedia\Enums\TargetStatus;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Models\SocialPostTarget;
use ArtisanPackUI\SocialMedia\Publishing\SocialPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;

/**
 * Claims a due post and fans out one PublishToTarget per pending target.
 *
 * In order: a post past its grace window becomes `missed`; a closed
 * publishing gate leaves it `scheduled` for a later run; otherwise the job
 * claims it with a compare-and-set, so of several duplicate dispatches only
 * one goes on to fan out. Each target is sent by its own job, so one target's
 * failure never holds up the others.
 *
 * Runs on the configured `social-media.queue` connection and queue.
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
	 * Runs the lateness check, the gate check and the claim, then fans out.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialPublisher  $publisher  The publisher.
	 * @param  PublishingGate   $gate       The host's publishing gate.
	 *
	 * @return void
	 */
	public function handle( SocialPublisher $publisher, PublishingGate $gate ): void
	{
		$post = $this->post->refresh();

		if ( PostStatus::Scheduled !== $post->status ) {
			return;
		}

		if ( $publisher->isLate( $post ) ) {
			$publisher->markMissedIfLate( $post );

			return;
		}

		if ( ! $gate->check()->isOpen() ) {
			return;
		}

		if ( ! $publisher->claim( $post ) ) {
			return;
		}

		$targets = $post->targets()
			->where( 'status', TargetStatus::Pending->value )
			->orderBy( 'id' )
			->get();

		if ( $targets->isEmpty() ) {
			$publisher->rollUp( $post );

			return;
		}

		$targets->each( static function ( SocialPostTarget $target ): void {
			Bus::dispatch( ( new PublishToTarget( $target ) )->afterCommit() );
		} );
	}
}
