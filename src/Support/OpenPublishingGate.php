<?php

/**
 * OpenPublishingGate.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Support;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;

/**
 * The default gate: publishing is always allowed.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class OpenPublishingGate implements PublishingGate
{
	/**
	 * Allows publishing.
	 *
	 * @since 1.0.0
	 *
	 * @return GateDecision An open decision.
	 */
	public function check(): GateDecision
	{
		return GateDecision::open();
	}
}
