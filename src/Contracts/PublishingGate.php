<?php

/**
 * PublishingGate contract.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Contracts;

use ArtisanPackUI\SocialMedia\Support\GateDecision;

/**
 * A host-provided switch the package consults before anything leaves the building.
 *
 * While the gate is closed, due posts stay `scheduled` (and age into
 * `missed`), and a target whose gate closes in the middle of publishing
 * fails with the gate's reason. No call that uses stored credentials goes
 * out either: a credential refresh throws PublishingGateClosedException, and
 * so must metrics syncs and revokes (GateDecision::ensureOpen()). A host
 * uses it so a cloned or staging install can't publish to real accounts or
 * spend production's rotating refresh tokens. The default binding, OpenPublishingGate, is
 * always open. Replace it through the `social-media.publishing_gate` config
 * key or with a container binding.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
interface PublishingGate
{
	/**
	 * Checks whether the package may publish right now.
	 *
	 * @since 1.0.0
	 *
	 * @return GateDecision Open, or closed with a reason ready to display.
	 */
	public function check(): GateDecision;
}
