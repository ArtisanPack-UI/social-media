<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Feature;
use ArtisanPackUI\SocialMedia\Networks\Contracts\SupportsThreads;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;
use Tests\Fixtures\CapableNetworkDriver;

/**
 * Lists every registered driver whose thread flag disagrees with its client.
 *
 * @param  NetworkRegistry  $registry  The registry.
 *
 * @return list<string> The keys of the drivers that disagree.
 */
function threadSupportMismatches( NetworkRegistry $registry ): array
{
	$mismatches = [];

	foreach ( $registry->keys() as $key ) {
		$driver  = $registry->driver( $key );
		$account = ( new SocialAccount() )->forceFill( [ 'network' => $key ] );

		if ( $driver->capabilities( $account )->supports( Feature::THREADS ) !== $driver->client( $account ) instanceof SupportsThreads ) {
			$mismatches[] = $key;
		}
	}

	return $mismatches;
}

it( 'agrees with the client on thread support for every registered driver', function (): void {
	$registry = SocialMedia::networks();

	$registry->extend( 'mastodon', static fn () => new CapableNetworkDriver( 'mastodon', static fn ( ?SocialAccount $account ) => MastodonCapabilities::forAccount( $account ), true ) );
	$registry->extend( 'bluesky', static fn () => new CapableNetworkDriver( 'bluesky', static fn () => BlueskyCapabilities::make(), true ) );
	$registry->extend( 'tumblr', static fn () => new CapableNetworkDriver( 'tumblr', static fn () => TumblrCapabilities::make(), false ) );

	expect( $registry->keys() )->toContain( 'mastodon', 'bluesky', 'tumblr' )
		->and( threadSupportMismatches( $registry ) )->toBe( [] );
} );

it( 'catches a driver whose capabilities disagree with its client', function (): void {
	$registry = SocialMedia::networks();

	$registry->extend( 'liar', static fn () => new CapableNetworkDriver( 'liar', static fn () => TumblrCapabilities::make(), true ) );

	expect( threadSupportMismatches( $registry ) )->toBe( [ 'liar' ] );
} );
