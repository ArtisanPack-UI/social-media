<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Networks\Bluesky\BlueskyTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\TextCounters;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Counters\UnitCounter;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextLimits;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\TextUnit;
use ArtisanPackUI\SocialMedia\Networks\Mastodon\MastodonTextCounter;
use ArtisanPackUI\SocialMedia\Networks\Tumblr\TumblrTextCounter;

it( 'resolves the shipped counters by key', function (): void {
	expect( TextCounters::for( 'mastodon' ) )->toBeInstanceOf( MastodonTextCounter::class )
		->and( TextCounters::for( 'bluesky' ) )->toBeInstanceOf( BlueskyTextCounter::class )
		->and( TextCounters::for( 'tumblr' ) )->toBeInstanceOf( TumblrTextCounter::class )
		->and( TextCounters::for( 'mastodon' ) )->toBe( TextCounters::for( 'mastodon' ) );
} );

it( 'falls back to a plain count in the unit for an unknown counter', function (): void {
	$counter = TextCounters::for( 'threads' );
	$limits  = new TextLimits( counter: 'threads', unit: TextUnit::CodePoints, maxLength: 500 );

	expect( $counter )->toBeInstanceOf( UnitCounter::class )
		->and( $counter->measure( "cafe\u{0301} https://example.com", $limits ) )->toBe( 25 )
		->and( $counter->sentText( 'Hello', $limits ) )->toBe( 'Hello' )
		->and( $counter->blocks( "a\nb" ) )->toBe( [ "a\nb" ] );
} );

it( 'resolves a custom counter by its class name', function (): void {
	$counter = TextCounters::for( ShoutingTextCounter::class );
	$limits  = new TextLimits( counter: ShoutingTextCounter::class, unit: TextUnit::CodePoints, maxLength: 10 );

	expect( $counter )->toBeInstanceOf( ShoutingTextCounter::class )
		->and( $counter )->toBe( TextCounters::for( ShoutingTextCounter::class ) )
		->and( $counter->sentText( 'hello', $limits ) )->toBe( 'HELLO' )
		->and( $counter->measure( 'hello', $limits ) )->toBe( 10 );
} );

it( 'ignores a class name that is not a concrete text counter', function ( string $class ): void {
	expect( TextCounters::for( $class ) )->toBeInstanceOf( UnitCounter::class );
} )->with( [ stdClass::class, AbstractTextCounter::class ] );

it( 'builds the text Mastodon counts', function ( string $text, string $countable ): void {
	expect( ( new MastodonTextCounter() )->countableText( $text )['text'] )->toBe( str_replace( 'xxx', 'x', $countable ) );
} )->with( [
	'url'                       => [ 'See https://example.com/a?b=c', 'See xxx' ],
	'uppercase scheme'          => [ 'HTTPS://EXAMPLE.COM', 'xxx' ],
	'two urls'                  => [ 'https://a.com and http://b.org', 'xxx and xxx' ],
	'trailing punctuation'      => [ 'Go https://example.com/a!?', 'Go xxx!?' ],
	'balanced parentheses'      => [ 'https://en.wikipedia.org/wiki/PHP_(language)', 'xxx' ],
	'scheme with no host'       => [ 'https:// nothing', 'https:// nothing' ],
	'url glued to a word'       => [ 'xhttps://example.com', 'xhttps://example.com' ],
	'remote mention'            => [ '@alice@mastodon.social hi', '@alice hi' ],
	'mention after punctuation' => [ '(@bob@example.com)', '(@bob)' ],
	'mention in a url'          => [ 'https://mastodon.social/@alice', 'xxx' ],
	'mention after slash'       => [ 'a/@alice@example.com', 'a/@alice@example.com' ],
	'mention followed by @'     => [ '@alice@example.com@x', '@alice@example.com@x' ],
	'mention before accent'     => [ "@no\u{00EB}l@example.com", "@no\u{00EB}l@example.com" ],
	'blank text'                => [ " \n\t", '' ],
] );

it( 'counts every URL once and weighs it arithmetically', function (): void {
	$counter = new MastodonTextCounter();
	$limits  = new TextLimits( counter: 'mastodon', unit: TextUnit::Graphemes, urlLength: 100_000_000 );

	expect( $counter->countableText( 'a https://a.com b http://b.org @c@d.e' ) )->toBe( [ 'text' => 'a x b x @c', 'urls' => 2 ] )
		->and( $counter->measure( 'see https://a.com', $limits ) )->toBe( 100_000_004 )
		->and( $counter->measure( 'https://a.com https://b.com', new TextLimits( counter: 'mastodon', unit: TextUnit::Graphemes, urlLength: PHP_INT_MAX ) ) )->toBe( PHP_INT_MAX )
		->and( $counter->measure( "https://a.com\u{0301}", new TextLimits( counter: 'mastodon', unit: TextUnit::Graphemes, urlLength: 23 ) ) )->toBe( 23 );
} );

it( 'handles long adversarial Mastodon text in linear time', function ( string $text ): void {
	$start = microtime( true );

	( new MastodonTextCounter() )->measure( $text, new TextLimits( counter: 'mastodon', unit: TextUnit::Graphemes, urlLength: 23 ) );

	expect( microtime( true ) - $start )->toBeLessThan( 2.0 );
} )->with( [
	'trailing closers' => [ 'https://a.com/' . str_repeat( ')', 200_000 ) ],
	'trailing periods' => [ 'https://a.com/' . str_repeat( '.', 500_000 ) ],
	'many mentions'    => [ str_repeat( '@a ', 200_000 ) ],
	'many urls'        => [ str_repeat( 'https://a.co ', 50_000 ) ],
] );

it( 'shortens URLs the way the Bluesky app does', function ( string $url, string $short ): void {
	expect( ( new BlueskyTextCounter() )->shortUrl( $url ) )->toBe( $short );
} )->with( [
	'root'                   => [ 'https://example.com', 'example.com' ],
	'uppercase host'         => [ 'https://EXAMPLE.com/Path', 'example.com/Path' ],
	'default https port'     => [ 'https://example.com:443/a', 'example.com/a' ],
	'default http port'      => [ 'http://example.com:80/a', 'example.com/a' ],
	'other port'             => [ 'https://example.com:8080/a', 'example.com:8080/a' ],
	'user info'              => [ 'https://user:pass@example.com/a', 'example.com/a' ],
	'fragment'               => [ 'https://example.com/#top', 'example.com#top' ],
	'non-ascii path'         => [ "https://example.com/caf\u{00E9}", 'example.com/caf%C3%A9' ],
	'long non-ascii path'    => [ "https://example.com/\u{00E9}\u{00E9}\u{00E9}", 'example.com/%C3%A9%C3%A9...' ],
	'not a url'              => [ 'example.com/a/very/long/path', 'example.com/a/very/long/path' ],
	'other scheme'           => [ 'ftp://example.com/a/very/long/path', 'ftp://example.com/a/very/long/path' ],
	'no host'                => [ 'https://', 'https://' ],
	'percent-encoded host'   => [ 'http://%41.com/', 'a.com' ],
	'extra slashes'          => [ 'https:///example.com/a', 'example.com/a' ],
	'backslashes as slashes' => [ 'https:\\\\example.com\\a', 'example.com/a' ],
	'backslash host'         => [ 'https://evil.example\\@bank.com/login', 'evil.example/@bank.com/lo...' ],
	'backslash in query'     => [ 'https://a.com/x?y=\\z', 'a.com/x?y=\\z' ],
	'dot segments'           => [ 'http://a.com/a/../b/./c', 'a.com/b/c' ],
	'trailing dot-dot'       => [ 'http://a.com/a/b/..', 'a.com/a/' ],
	'dot-dot past root'      => [ 'http://a.com/..', 'a.com' ],
	'encoded dot segment'    => [ 'http://a.com/a/%2e%2E/b', 'a.com/b' ],
] );

it( 'converts an international host to punycode when intl is available', function (): void {
	expect( ( new BlueskyTextCounter() )->shortUrl( "https://b\u{00FC}cher.example/a" ) )->toBe( 'xn--bcher-kva.example/a' )
		->and( ( new BlueskyTextCounter() )->shortUrl( "https://fa\u{00DF}.example/" ) )->toBe( 'xn--fa-hia.example' );
} )->skip( ! function_exists( 'idn_to_ascii' ), 'The intl extension is not installed.' );

it( 'shortens only http(s) links in text', function ( string $text, string $sent ): void {
	expect( ( new BlueskyTextCounter() )->shorten( $text ) )->toBe( $sent );
} )->with( [
	'two links'                 => [ 'https://example.com/aaaaaaaaaaaaaaaa and https://example.org/b', 'example.com/aaaaaaaaaaaa... and example.org/b' ],
	'link in parentheses'       => [ '(https://example.com/a)', '(example.com/a)' ],
	'parenthesis kept'          => [ 'https://en.wikipedia.org/wiki/A_(b)', 'en.wikipedia.org/wiki/A_(b)' ],
	'long path, parenthesis'    => [ 'https://en.wikipedia.org/wiki/PHP_(language)', 'en.wikipedia.org/wiki/PHP_(la...' ],
	'glued to a word'           => [ 'xhttps://example.com/a', 'xhttps://example.com/a' ],
	'bare domain swallows link' => [ 'example.com/https://example.org/aaaaaaaaaaaaaaaa', 'example.com/https://example.org/aaaaaaaaaaaaaaaa' ],
	'uppercase scheme'          => [ 'HTTPS://example.com/a', 'HTTPS://example.com/a' ],
	'link on a new line'        => [ "Hi\nhttps://example.com/a", "Hi\nexample.com/a" ],
	'byte order mark before'    => [ "\u{FEFF}https://example.com/aaaaaaaaaaaaaaaa", "\u{FEFF}example.com/aaaaaaaaaaaa..." ],
	'multibyte before a link'   => [ "\u{1F44D} https://example.com/a", "\u{1F44D} example.com/a" ],
] );

it( 'splits Tumblr text into lines', function (): void {
	expect( TumblrTextCounter::lines( "one\r\ntwo\nthree\rfour" ) )->toBe( [ 'one', 'two', 'three', 'four' ] )
		->and( TumblrTextCounter::lines( '' ) )->toBe( [ '' ] );
} );

/**
 * A counter that upper-cases the text and counts every character twice.
 */
final class ShoutingTextCounter implements TextCounter
{
	public function sentText( string $text, TextLimits $limits ): string
	{
		return strtoupper( $text );
	}

	public function measure( string $text, TextLimits $limits ): int
	{
		return 2 * mb_strlen( $text );
	}

	public function blocks( string $sentText ): array
	{
		return [ $sentText ];
	}
}

/**
 * A counter that can't be built.
 */
abstract class AbstractTextCounter implements TextCounter
{
}
