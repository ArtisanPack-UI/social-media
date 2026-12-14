<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Models\SocialPost;
use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\ContentValidator;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonCapabilities;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\CapableNetworkDriver;

uses( RefreshDatabase::class );

/**
 * Builds image media items.
 *
 * @param  int          $count    How many.
 * @param  string|null  $altText  Each item's alt text.
 *
 * @return list<array{kind: string, media_id: string, alt_text: string|null}> The items.
 */
function images( int $count, ?string $altText = null ): array
{
	return array_map( static fn ( int $id ): array => [ 'kind' => 'image', 'media_id' => (string) $id, 'alt_text' => $altText ], range( 1, $count ) );
}

/**
 * Lists violations as code => segment pairs.
 *
 * @param  list<Violation>  $violations  The violations.
 *
 * @return list<array{0: string, 1: int|null, 2: int|null}> Code, segment and index of each.
 */
function violationSummary( array $violations ): array
{
	return array_map( static fn ( Violation $violation ): array => [ $violation->code, $violation->segment, $violation->index ], $violations );
}

it( 'is available from the facade', function (): void {
	expect( SocialMedia::validator() )->toBeInstanceOf( ContentValidator::class );
} );

it( 'passes content within every limit', function (): void {
	$validator = SocialMedia::validator();

	expect( $validator->validate( MastodonCapabilities::make(), [ 'One', [ 'body' => 'Two', 'media' => images( 4, 'A cat' ) ] ] ) )->toBe( [] )
		->and( $validator->validate( TumblrCapabilities::make(), [ [ 'body' => '', 'media' => images( 30 ) ] ], true ) )->toBe( [] );
} );

it( 'reports a thread on a network without threads once', function (): void {
	$violations = SocialMedia::validator()->validate( TumblrCapabilities::make(), [ 'One', 'Two', 'Three' ] );

	expect( violationSummary( $violations ) )->toBe( [ [ Violation::THREAD_UNSUPPORTED, null, null ] ] );
} );

it( 'tags text violations with their segment', function (): void {
	$violations = SocialMedia::validator()->validate( BlueskyCapabilities::make(), [ 'Fine', str_repeat( 'a', 301 ), '' ] );

	expect( violationSummary( $violations ) )->toBe( [
		[ Violation::TEXT_TOO_LONG, 1, null ],
		[ Violation::TEXT_EMPTY, 2, null ],
	] );
} );

it( 'checks the media count, kind and alt text', function (): void {
	$media = [
		...images( 3, 'Short' ),
		[ 'kind' => 'video', 'media_id' => '9' ],
		[ 'kind' => 'image', 'media_id' => '10', 'alt_text' => str_repeat( "\u{1F600}", 1001 ) ],
		'not an item',
	];

	$violations = SocialMedia::validator()->validateSegment( BlueskyCapabilities::make(), 'Look', $media, 2 );

	expect( violationSummary( $violations ) )->toBe( [
		[ Violation::TOO_MANY_MEDIA, 2, null ],
		[ Violation::MEDIA_TYPE_UNSUPPORTED, 2, 3 ],
		[ Violation::ALT_TEXT_TOO_LONG, 2, 4 ],
		[ Violation::MEDIA_TYPE_UNSUPPORTED, 2, 5 ],
	] )
		->and( $violations[0]->limit )->toBe( 4 )
		->and( $violations[0]->actual )->toBe( 6 )
		->and( $violations[2]->limit )->toBe( 2000 )
		->and( $violations[2]->actual )->toBe( 2002 );
} );

it( 'measures alt text in the network\'s unit', function (): void {
	$alt = str_repeat( "\u{1F600}", 1500 );

	expect( SocialMedia::validator()->validateSegment( MastodonCapabilities::make(), 'Hi', images( 1, $alt ) ) )->toBe( [] )
		->and( SocialMedia::validator()->validateSegment( BlueskyCapabilities::make(), 'Hi', images( 1, $alt ) ) )->toHaveCount( 1 );
} );

it( 'reports a dropped link card when segment 0 has images', function ( Closure $capabilities, bool $dropped ): void {
	$violations = SocialMedia::validator()->validate( $capabilities(), [ [ 'body' => 'Look', 'media' => images( 1 ) ] ], true );

	expect( violationSummary( $violations ) )->toBe( $dropped ? [ [ Violation::LINK_CARD_DROPPED, 0, null ] ] : [] );

	if ( $dropped ) {
		expect( $violations[0]->isBlocking() )->toBeFalse();
	}
} )->with( [
	'mastodon' => [ fn () => MastodonCapabilities::make(), true ],
	'bluesky'  => [ fn () => BlueskyCapabilities::make(), true ],
	'tumblr'   => [ fn () => TumblrCapabilities::make(), false ],
] );

it( 'keeps the link card without images or without a link', function (): void {
	$validator = SocialMedia::validator();

	expect( $validator->validate( BlueskyCapabilities::make(), [ 'Look' ], true ) )->toBe( [] )
		->and( $validator->validate( BlueskyCapabilities::make(), [ [ 'body' => 'Look', 'media' => images( 1 ) ] ] ) )->toBe( [] )
		->and( $validator->validate( BlueskyCapabilities::make(), [ 'Look', [ 'body' => 'More', 'media' => images( 1 ) ] ], true ) )->toBe( [] );
} );

it( 'reports content with no segments as empty', function (): void {
	expect( violationSummary( SocialMedia::validator()->validate( BlueskyCapabilities::make(), [] ) ) )->toBe( [ [ Violation::TEXT_EMPTY, 0, null ] ] );
} );

it( 'treats malformed segments and media safely', function (): void {
	$validator = SocialMedia::validator();
	$caps      = BlueskyCapabilities::make();

	expect( violationSummary( $validator->validate( $caps, [ [ 'body' => [ 'x' ] ] ] ) ) )->toBe( [ [ Violation::TEXT_EMPTY, 0, null ] ] )
		->and( violationSummary( $validator->validate( $caps, [ 5 ] ) ) )->toBe( [ [ Violation::TEXT_EMPTY, 0, null ] ] )
		->and( violationSummary( $validator->validate( $caps, [ [ 'body' => 'Hi', 'media' => [ 'kind' => 'image', 'media_id' => '1' ] ] ] ) ) )->toBe( [] )
		->and( violationSummary( $validator->validate( $caps, [ [ 'body' => 'Hi', 'media' => 'oops' ] ] ) ) )->toBe( [ [ Violation::MEDIA_TYPE_UNSUPPORTED, 0, 0 ] ] );
} );

it( 'reports body and alt text that are not valid UTF-8', function (): void {
	$violations = SocialMedia::validator()->validate( BlueskyCapabilities::make(), [
		"bad\xFF",
		[ 'body' => 'Hi', 'media' => images( 1, "alt\xFF" ) ],
	] );

	expect( violationSummary( $violations ) )->toBe( [
		[ Violation::INVALID_ENCODING, 0, null ],
		[ Violation::INVALID_ENCODING, 1, 0 ],
	] )
		->and( $violations[1]->message )->toBe( 'The alt text for image 1 contains characters that can\'t be read.' );
} );

it( 'validates a saved target with its account\'s capabilities', function (): void {
	SocialMedia::networks()->extend( 'mastodon', static fn (): CapableNetworkDriver => new CapableNetworkDriver(
		'mastodon',
		static fn ( ?SocialAccount $account ) => MastodonCapabilities::forAccount( $account ),
		true,
	) );

	$account = SocialAccount::factory()->create( [
		'network'  => 'mastodon',
		'metadata' => [ 'instance_limits' => [ 'max_characters' => 600, 'max_media_attachments' => 2 ] ],
	] );

	$target = SocialPost::factory()->create()->addTarget(
		$account,
		[ str_repeat( 'a', 550 ), [ 'body' => str_repeat( 'b', 601 ), 'media' => images( 3 ) ] ],
		'https://example.com',
	);

	expect( violationSummary( SocialMedia::validator()->validateTarget( $target->fresh() ) ) )->toBe( [
		[ Violation::TEXT_TOO_LONG, 1, null ],
		[ Violation::TOO_MANY_MEDIA, 1, null ],
	] );
} );

it( 'reports saved segment positions, gaps included', function (): void {
	SocialMedia::networks()->extend( 'bluesky', static fn (): CapableNetworkDriver => new CapableNetworkDriver( 'bluesky', static fn () => BlueskyCapabilities::make(), true ) );

	$account = SocialAccount::factory()->create( [ 'network' => 'bluesky' ] );
	$target  = SocialPost::factory()->create()->addTarget( $account, [ 'First', [ 'body' => str_repeat( 'a', 301 ), 'media' => images( 1 ) ] ], 'https://example.com' );

	$target->segments->firstWhere( 'position', 0 )->delete();

	expect( violationSummary( SocialMedia::validator()->validateTarget( $target->fresh() ) ) )->toBe( [
		[ Violation::TEXT_TOO_LONG, 1, null ],
		[ Violation::LINK_CARD_DROPPED, 1, null ],
	] );
} );

it( 'reports a dropped link card from a saved target\'s link preview', function (): void {
	SocialMedia::networks()->extend( 'bluesky', static fn (): CapableNetworkDriver => new CapableNetworkDriver( 'bluesky', static fn () => BlueskyCapabilities::make(), true ) );

	$account = SocialAccount::factory()->create( [ 'network' => 'bluesky' ] );
	$target  = SocialPost::factory()->create()->addTarget( $account, [ [ 'body' => 'Look', 'media' => images( 1 ) ] ], null, [ 'title' => 'Example' ] );

	expect( violationSummary( SocialMedia::validator()->validateTarget( $target ) ) )->toBe( [ [ Violation::LINK_CARD_DROPPED, 0, null ] ] );
} );

it( 'fails for a target whose network has no driver', function (): void {
	$account = SocialAccount::factory()->create();
	$target  = SocialPost::factory()->create()->addTarget( $account, 'Hello' );

	$account->forceFill( [ 'network' => 'gone' ] );
	$target->setRelation( 'account', $account );

	SocialMedia::validator()->validateTarget( $target );
} )->throws( UnknownNetworkException::class );
