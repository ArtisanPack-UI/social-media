<?php

/**
 * Ambiguous network request exception.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Exceptions;

/**
 * A write may have taken effect: a timeout after sending, a dropped connection
 * or a 5xx response.
 *
 * Raised only by publish() and publishReply(). Whether it may be retried is
 * decided by the job, through the client's IdempotencyGuarantee.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class AmbiguousException extends NetworkException
{
}
