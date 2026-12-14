<?php

/**
 * SocialMedia facade.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * Static access to the SocialMedia class.
 *
 * @see \ArtisanPackUI\SocialMedia\SocialMedia
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class SocialMedia extends Facade
{
	/**
	 * Gets the container binding the facade resolves.
	 *
	 * @since 1.0.0
	 *
	 * @return string The container binding.
	 */
	protected static function getFacadeAccessor(): string
	{
		return 'social-media';
	}
}
