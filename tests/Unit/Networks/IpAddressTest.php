<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Http\IpAddress;

it( 'accepts public addresses', function ( string $address ): void {
	expect( IpAddress::isPublic( $address ) )->toBeTrue();
} )->with( [
	'IPv4'                   => '8.8.8.8',
	'IPv4 next to 10/8'      => '11.0.0.1',
	'IPv4 next to 172.16/12' => '172.32.0.1',
	'IPv4 next to CGNAT'     => '100.128.0.1',
	'IPv6'                   => '2606:4700:4700::1111',
	'IPv6 in 2001::/16'      => '2001:4860:4860::8888',
	'NAT64 of a public v4'   => '64:ff9b::808:808',
] );

it( 'refuses private, loopback, link-local and reserved addresses', function ( string $address ): void {
	expect( IpAddress::isPublic( $address ) )->toBeFalse();
} )->with( [
	'this network'                          => '0.0.0.0',
	'private 10/8'                          => '10.1.2.3',
	'carrier-grade NAT'                     => '100.64.0.1',
	'loopback'                              => '127.0.0.1',
	'loopback high'                         => '127.255.255.254',
	'cloud metadata'                        => '169.254.169.254',
	'private 172.16/12'                     => '172.16.0.1',
	'private 172.31'                        => '172.31.255.255',
	'IETF protocol'                         => '192.0.0.8',
	'documentation v4'                      => '192.0.2.1',
	'6to4 relay'                            => '192.88.99.1',
	'private 192.168/16'                    => '192.168.1.1',
	'benchmarking'                          => '198.19.0.1',
	'multicast v4'                          => '224.0.0.1',
	'reserved v4'                           => '240.0.0.1',
	'broadcast'                             => '255.255.255.255',
	'unspecified v6'                        => '::',
	'loopback v6'                           => '::1',
	'mapped loopback'                       => '::ffff:127.0.0.1',
	'mapped public'                         => '::ffff:8.8.8.8',
	'compatible v4'                         => '::127.0.0.1',
	'NAT64 of loopback'                     => '64:ff9b::7f00:1',
	'NAT64 local-use /48 carrying 10.0.0.1' => '64:ff9b:1:a00:0:100:808:808',
	'NAT64 local-use'                       => '64:ff9b:1::a00:1',
	'discard'                               => '100::1',
	'Teredo'                                => '2001::1',
	'documentation v6'                      => '2001:db8::1',
	'6to4'                                  => '2002:7f00:1::1',
	'documentation 3fff'                    => '3fff::1',
	'unique local'                          => 'fd00::1',
	'link-local v6'                         => 'fe80::1',
	'multicast v6'                          => 'ff02::1',
] );

it( 'refuses things that are not addresses', function ( string $value ): void {
	expect( IpAddress::isPublic( $value ) )->toBeFalse()
		->and( IpAddress::isIp( $value ) )->toBeFalse();
} )->with( [ '', 'example.com', '256.1.1.1', '[::1]', '127.1', '2130706433' ] );

it( 'recognizes IP literals', function (): void {
	expect( IpAddress::isIp( '1.2.3.4' ) )->toBeTrue()
		->and( IpAddress::isIp( '2001:db8::1' ) )->toBeTrue();
} );
