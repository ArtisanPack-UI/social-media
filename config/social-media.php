<?php

/**
 * Social media package configuration.
 *
 * Later issues add their own keys here (publishing, media).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

return [

	/*
	|--------------------------------------------------------------------------
	| Networks
	|--------------------------------------------------------------------------
	|
	| The network drivers the package can publish to, as key => driver class.
	| The key is what accounts store in their `network` column, and each class
	| implements ArtisanPackUI\SocialMedia\Networks\Contracts\NetworkDriver.
	| Drivers can also be registered at runtime with
	| SocialMedia::networks()->extend( $key, $factory ).
	|
	*/

	'networks' => [],

	/*
	|--------------------------------------------------------------------------
	| Queue
	|--------------------------------------------------------------------------
	|
	| Every job the package dispatches runs on this connection and queue.
	| Leave either value null to use the application's default.
	|
	*/

	'queue' => [
		'connection' => env( 'SOCIAL_QUEUE_CONNECTION' ),
		'name'       => env( 'SOCIAL_QUEUE' ),
	],

];
