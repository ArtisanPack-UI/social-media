<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyRecordKey;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\TxtResolver;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;
use ArtisanPackUI\SocialMedia\Networks\Http\HostResolver;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonAuthPayload;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fixtures\Bluesky;
use Tests\Fixtures\StaticHostResolver;
use Tests\Fixtures\StaticTxtResolver;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	$this->app->instance( HostResolver::class, new StaticHostResolver( [ ...Bluesky::HOSTS, 'mastodon.example' => [ '203.0.114.10' ] ] ) );
	$this->app->instance( TxtResolver::class, new StaticTxtResolver( [ '_atproto.' . Bluesky::HANDLE => [ 'did=' . Bluesky::DID ] ] ) );

	Http::preventStrayRequests();
} );

describe( 'Bluesky', function (): void {
	beforeEach( function (): void {
		$this->key = (string) Str::uuid7();
		$rkey      = BlueskyRecordKey::fromIdempotencyKey( $this->key );

		Http::fake( [
			'pds.example/xrpc/com.atproto.repo.getRecord*'   => Http::response( [ 'error' => 'RecordNotFound', 'message' => 'Could not locate record' ], 400 ),
			'pds.example/xrpc/com.atproto.repo.createRecord' => Http::response( [ 'uri' => 'at://' . Bluesky::DID . '/app.bsky.feed.post/' . $rkey, 'cid' => 'bafyreicid' . $rkey ] ),
		] );

		$account = SocialAccount::factory()->create( [
			'network'     => Network::BLUESKY,
			'external_id' => Bluesky::DID,
			'auth'        => Bluesky::payload(),
		] );

		$this->publish = fn ( PublishRequest $request ) => app( NetworkRegistry::class )->driver( Network::BLUESKY )->client( $account )->publish( $request );

		$this->record = fn (): array => Http::recorded()
			->map( fn ( array $pair ): Request => $pair[0] )
			->first( fn ( Request $request ): bool => str_contains( $request->url(), 'com.atproto.repo.createRecord' ) )
			->data()['record'];
	} );

	it( 'sends the post\'s language as langs', function (): void {
		( $this->publish )( new PublishRequest( $this->key, 'Hola', language: 'es' ) );

		expect( ( $this->record )()['langs'] )->toBe( [ 'es' ] );
	} );

	it( 'leaves langs out when the post has no language', function (): void {
		( $this->publish )( new PublishRequest( $this->key, 'Hello' ) );

		expect( ( $this->record )() )->not->toHaveKey( 'langs' );
	} );
} );

describe( 'Mastodon', function (): void {
	beforeEach( function (): void {
		Http::fake( [ 'mastodon.example/api/v1/statuses' => Http::response( [ 'id' => '111', 'url' => 'https://mastodon.example/@jacob/111', 'created_at' => '2026-12-15T10:00:00.000Z' ] ) ] );

		$account = SocialAccount::factory()->create( [
			'network'      => Network::MASTODON,
			'instance_url' => 'https://mastodon.example',
			'auth'         => new MastodonAuthPayload( 'https://mastodon.example', '109', 'client-id', 'client-secret', 'token-123', 'Bearer', 'read write' ),
		] );

		$this->publish = fn ( PublishRequest $request ) => app( NetworkRegistry::class )->driver( Network::MASTODON )->client( $account )->publish( $request );
	} );

	it( 'sends the post\'s language with the status', function (): void {
		( $this->publish )( new PublishRequest( 'key-1', 'Olá', language: 'pt-BR' ) );

		Http::assertSent( fn ( Request $request ): bool => [ 'status' => 'Olá', 'language' => 'pt-BR' ] === $request->data() );
	} );

	it( 'leaves the language out when the post has none', function (): void {
		( $this->publish )( new PublishRequest( 'key-1', 'Hello' ) );

		Http::assertSent( fn ( Request $request ): bool => [ 'status' => 'Hello' ] === $request->data() );
	} );
} );
