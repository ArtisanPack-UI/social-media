<?php

/**
 * StaticTxtResolver test fixture.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace Tests\Fixtures;

use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;

/**
 * Answers TXT lookups from a fixed map, so handle resolution needs no DNS.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class StaticTxtResolver implements TxtResolver
{
	/**
	 * The names looked up, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public array $lookups = [];

	/**
	 * Creates the resolver.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<string, list<string>>  $records  TXT records by name. Unlisted names have none.
	 */
	public function __construct( public array $records = [] )
	{
	}

	/**
	 * Gets a name's records from the map.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $name  The name.
	 *
	 * @return list<string> The records.
	 */
	public function lookup( string $name ): array
	{
		$this->lookups[] = $name;

		return $this->records[ $name ] ?? [];
	}
}
