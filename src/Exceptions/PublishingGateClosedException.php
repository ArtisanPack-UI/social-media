<?php

/**
 * PublishingGateClosedException.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Exceptions;

use ArtisanPackUI\SocialMedia\Support\GateDecision;
use RuntimeException;

/**
 * Thrown when an outbound call that uses stored credentials is refused because the publishing gate is closed.
 *
 * While the gate is closed the package refreshes no credentials, syncs no
 * metrics and revokes nothing (decision record 0001), so a cloned database
 * can't spend production's rotating refresh tokens or revoke production's
 * access. The message is ready to display: "Publishing is paused: <reason>".
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PublishingGateClosedException extends RuntimeException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  GateDecision  $decision  The closed decision.
	 */
	public function __construct( public readonly GateDecision $decision )
	{
		parent::__construct( __( 'Publishing is paused: :reason', [ 'reason' => (string) $decision->reason() ] ) );
	}
}
