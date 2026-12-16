<?php

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Support\GateDecision;

/**
 * A gate a test can close, at once or after a number of open checks.
 *
 * @since 1.0.0
 */
class SwitchablePublishingGate implements PublishingGate
{
	/**
	 * How many checks have been answered.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public int $checks = 0;

	/**
	 * Creates the gate.
	 *
	 * @since 1.0.0
	 *
	 * @param  int|null  $openChecks  How many checks answer open before it closes, or null to stay open.
	 * @param  string    $reason      The reason given once it's closed.
	 */
	public function __construct(
		public ?int $openChecks = null,
		public string $reason = 'This is a staging copy.',
	) {
	}

	/**
	 * Answers open until the allowed checks are used up, then closed.
	 *
	 * @since 1.0.0
	 *
	 * @return GateDecision The decision.
	 */
	public function check(): GateDecision
	{
		$this->checks++;

		if ( null === $this->openChecks || $this->checks <= $this->openChecks ) {
			return GateDecision::open();
		}

		return GateDecision::closed( $this->reason, 'staging' );
	}
}
