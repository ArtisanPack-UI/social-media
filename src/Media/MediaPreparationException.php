<?php

/**
 * MediaPreparationException.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Media;

use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use RuntimeException;

/**
 * An image can't be made ready for a network. Carries the violation to report.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class MediaPreparationException extends RuntimeException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  Violation  $violation  Why the image can't be used, ready to display.
	 */
	public function __construct( public readonly Violation $violation )
	{
		parent::__construct( $violation->message );
	}

	/**
	 * Builds the exception for a violation code, with the package's message.
	 *
	 * @since 1.0.0
	 *
	 * @param  string    $code     The violation code.
	 * @param  int|null  $segment  The segment position.
	 * @param  int|null  $index    The 0-based media index.
	 * @param  int|null  $limit    The limit that couldn't be met.
	 * @param  int|null  $actual   The measured value.
	 *
	 * @return self The exception.
	 */
	public static function make( string $code, ?int $segment = null, ?int $index = null, ?int $limit = null, ?int $actual = null ): self
	{
		return new self( Violation::make( $code, $segment, $index, $limit, $actual ) );
	}

	/**
	 * Gets a copy that belongs to a media item, with the message numbered for it.
	 *
	 * @since 1.0.0
	 *
	 * @param  int       $segment  The segment position.
	 * @param  int|null  $index    The 0-based media index.
	 *
	 * @return self The copy.
	 */
	public function forItem( int $segment, ?int $index ): self
	{
		$violation = $this->violation;

		return self::make( $violation->code, $segment, $index, $violation->limit, $violation->actual );
	}
}
