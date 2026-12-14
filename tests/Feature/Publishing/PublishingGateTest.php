<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Support\GateDecision;
use ArtisanPackUI\SocialMedia\Support\OpenPublishingGate;
use Tests\Fixtures\SwitchablePublishingGate;

it( 'binds an always-open gate by default', function (): void {
	$gate = app( PublishingGate::class );

	expect( $gate )->toBeInstanceOf( OpenPublishingGate::class )
		->and( $gate->check()->isOpen() )->toBeTrue();
} );

it( 'binds the gate class named in the config', function (): void {
	config( [ 'social-media.publishing_gate' => SwitchablePublishingGate::class ] );

	expect( app( PublishingGate::class ) )->toBeInstanceOf( SwitchablePublishingGate::class );
} );

it( 'refuses a configured class that isn\'t a gate', function (): void {
	config( [ 'social-media.publishing_gate' => stdClass::class ] );

	app( PublishingGate::class );
} )->throws( InvalidArgumentException::class, 'social-media.publishing_gate' );

it( 'describes an open and a closed decision', function (): void {
	$open   = GateDecision::open();
	$closed = GateDecision::closed( 'This is a staging copy.', 'staging' );

	expect( $open->isOpen() )->toBeTrue()
		->and( $open->reason() )->toBeNull()
		->and( $open->code() )->toBeNull()
		->and( $closed->isOpen() )->toBeFalse()
		->and( $closed->reason() )->toBe( 'This is a staging copy.' )
		->and( $closed->code() )->toBe( 'staging' );
} );
