<?php

/**
 * GateDecision value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Support;

use ArtisanPackUI\SocialMedia\Exceptions\PublishingGateClosedException;

/**
 * The answer from a PublishingGate: open, or closed with a reason.
 *
 * The reason is meant for display. The code is for the host's own logic.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class GateDecision
{
	/**
	 * Creates the decision. Use the named constructors.
	 *
	 * @since 1.0.0
	 *
	 * @param  bool         $open    Whether publishing is allowed.
	 * @param  string|null  $reason  Why it isn't, ready to display.
	 * @param  string|null  $code    A code for the host's own logic.
	 */
	private function __construct(
		private bool $open,
		private ?string $reason = null,
		private ?string $code = null,
	) {
	}

	/**
	 * Publishing is allowed.
	 *
	 * @since 1.0.0
	 *
	 * @return self The decision.
	 */
	public static function open(): self
	{
		return new self( true );
	}

	/**
	 * Publishing is paused.
	 *
	 * @since 1.0.0
	 *
	 * @param  string       $reason  Why, ready to display.
	 * @param  string|null  $code    A code for the host's own logic.
	 *
	 * @return self The decision.
	 */
	public static function closed( string $reason, ?string $code = null ): self
	{
		return new self( false, $reason, $code );
	}

	/**
	 * Checks whether publishing is allowed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the gate is open.
	 */
	public function isOpen(): bool
	{
		return $this->open;
	}

	/**
	 * Throws when the gate is closed.
	 *
	 * Call it before any outbound call that uses stored credentials: a
	 * refresh, a metrics sync or a revoke.
	 *
	 * @since 1.0.0
	 *
	 * @throws PublishingGateClosedException When the gate is closed.
	 *
	 * @return void
	 */
	public function ensureOpen(): void
	{
		if ( ! $this->open ) {
			throw new PublishingGateClosedException( $this );
		}
	}

	/**
	 * Gets why the gate is closed.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null The reason, or null when the gate is open.
	 */
	public function reason(): ?string
	{
		return $this->reason;
	}

	/**
	 * Gets the host's code for a closed gate.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null The code, or null when there is none.
	 */
	public function code(): ?string
	{
		return $this->code;
	}
}
