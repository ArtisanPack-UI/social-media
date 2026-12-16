<?php

/**
 * UsesUtcTimestamps trait.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Models\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

/**
 * Keeps `created_at` and `updated_at` in UTC, whatever `app.timezone` is.
 *
 * The model casts both columns with UtcDateTime. Eloquent would otherwise
 * format them in `app.timezone` before the cast saw them, so they're removed
 * from the model's date attributes, and fresh timestamps (including the ones
 * query-builder updates and upserts add) are taken in UTC.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
trait UsesUtcTimestamps
{
	/**
	 * Gets the attributes Eloquent converts as dates itself: none, the casts do it.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> The date attributes.
	 */
	public function getDates(): array
	{
		return [];
	}

	/**
	 * Gets a fresh timestamp in UTC, in whichever Carbon class the host's Date factory uses.
	 *
	 * @since 1.0.0
	 *
	 * @return CarbonInterface The current time in UTC.
	 */
	public function freshTimestamp(): CarbonInterface
	{
		return Date::now( 'UTC' );
	}
}
