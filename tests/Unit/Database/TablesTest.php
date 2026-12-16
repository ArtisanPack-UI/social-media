<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Database\Tables;

it( 'lists every table in drop order, children first', function (): void {
	expect( Tables::all() )->toBe( [
		'social_media_target_metrics',
		'social_media_account_metrics',
		'social_media_post_segments',
		'social_media_post_targets',
		'social_media_posts',
		'social_media_accounts',
	] );
} );

it( 'prefixes every table with social_media_', function (): void {
	foreach ( Tables::all() as $table ) {
		expect( $table )->toStartWith( 'social_media_' );
	}
} );
