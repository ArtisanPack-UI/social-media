<?php

/**
 * Social media package configuration.
 *
 * Later issues add their own keys here (networks, publishing, media).
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

return [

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
