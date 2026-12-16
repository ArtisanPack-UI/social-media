<?php

/**
 * RenderContext value object.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Rendering;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;

/**
 * What a draft filter knows about the draft it's changing.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class RenderContext
{
	/**
	 * Creates the context.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                 $network       The network key, such as `bluesky`.
	 * @param  SocialAccount|null     $account       The account the draft is for. Null when it was rendered for a network key.
	 * @param  NetworkCapabilities    $capabilities  The capabilities the draft is measured against.
	 * @param  string                 $template      The template that was rendered.
	 * @param  array<string, string>  $variables     The variables, with `{title}`, `{url}`, `{excerpt}` and `{site}` always set.
	 */
	public function __construct(
		public string $network,
		public ?SocialAccount $account,
		public NetworkCapabilities $capabilities,
		public string $template,
		public array $variables,
	) {
	}
}
