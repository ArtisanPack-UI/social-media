<?php

/**
 * Unknown network exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

use ArtisanPackUI\SocialMedia\Support\Translations;
use InvalidArgumentException;

/**
 * Thrown when no driver is registered for a network key.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class UnknownNetworkException extends InvalidArgumentException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $network  The unknown network key.
	 */
	public function __construct( public readonly string $network )
	{
		parent::__construct( Translations::line( 'No social network driver is registered for [:network].', [ 'network' => $network ] ) );
	}
}
