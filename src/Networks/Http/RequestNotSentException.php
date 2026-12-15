<?php

/**
 * RequestNotSentException.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Http;

use Illuminate\Http\Client\ConnectionException;

/**
 * A connection failure raised before the request was sent.
 *
 * SafeHttp throws it when the whole-request deadline runs out before the
 * first hop is dispatched, for example because DNS took the whole budget.
 * The server can't have received the request, so a caller may retry even a
 * write that isn't idempotent.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class RequestNotSentException extends ConnectionException
{
}
