<?php

declare( strict_types=1 );

use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\Network;
use ArtisanPackUI\SocialMedia\Rendering\PostRenderer;
use ArtisanPackUI\SocialMedia\Rendering\RenderContext;
use ArtisanPackUI\SocialMedia\Rendering\RenderedDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses( RefreshDatabase::class );

beforeEach( function (): void {
	config( [ 'app.name' => 'Example Site' ] );

	$this->renderer = app( PostRenderer::class );
	$this->text     = fn ( string $template, array $variables = [], string $network = Network::MASTODON ): string => $this->renderer
		->renderFor( $network, $variables, $template )
		->text;
} );

afterEach( function (): void {
	app( PostRenderer::class )->forgetFilters();
} );

describe( 'variables', function (): void {
	it( 'fills {title}, {url}, {excerpt} and {site}', function (): void {
		$text = ( $this->text )( '{title} - {excerpt} {url} via {site}', [
			'title'   => 'Hello',
			'url'     => 'https://example.com/hello',
			'excerpt' => 'A short post.',
			'site'    => 'My Blog',
		] );

		expect( $text )->toBe( 'Hello - A short post. https://example.com/hello via My Blog' );
	} );

	it( 'defaults {site} to the app name', function (): void {
		expect( ( $this->text )( 'From {site}' ) )->toBe( 'From Example Site' );
	} );

	it( 'reads the app name and templates at render time, so a swapped config is seen (Octane)', function (): void {
		$renderer = app( PostRenderer::class );

		app()->instance( 'config', clone config() );
		config( [ 'app.name' => 'Changed', 'social-media.templates.default' => 'Now from {site}' ] );

		expect( $renderer->renderFor( Network::MASTODON, [] )->text )->toBe( 'Now from Changed' );
	} );

	it( 'leaves unknown placeholders as written', function (): void {
		expect( ( $this->text )( '{title} {author} {Title} { title } {}', [ 'title' => 'Hello' ] ) )
			->toBe( 'Hello {author} {Title} { title } {}' );
	} );

	it( 'fills extra variables the host passes', function (): void {
		expect( ( $this->text )( '{title} by {author_name}', [ 'title' => 'Hello', 'author_name' => 'Ada' ] ) )
			->toBe( 'Hello by Ada' );
	} );

	it( 'never substitutes inside a value', function (): void {
		expect( ( $this->text )( '{title} {url}', [ 'title' => 'About {url}', 'url' => 'https://example.com' ] ) )
			->toBe( 'About {url} https://example.com' );
	} );

	it( 'accepts numbers, Stringables and null', function (): void {
		expect( ( $this->text )( '{title} {count} {excerpt}', [ 'title' => str( 'Hello' ), 'count' => 3, 'excerpt' => null ] ) )
			->toBe( 'Hello 3' );
	} );

	it( 'rejects a value that can\'t be a string', function (): void {
		( $this->text )( '{title}', [ 'title' => [ 'Hello' ] ] );
	} )->throws( InvalidArgumentException::class, 'The value of the "title" variable' );

	it( 'rejects a variable name a placeholder can\'t reference', function ( mixed $name ): void {
		( $this->text )( '{title}', [ $name => 'Hello' ] );
	} )->with( [ 'uppercase' => 'Title', 'leading digit' => '1title', 'integer key' => 0, 'hyphen' => 'my-title' ] )
		->throws( InvalidArgumentException::class );

	it( 'normalizes CRLF and CR line endings', function (): void {
		expect( ( $this->text )( "{title}\r\n\r\n{excerpt}", [ 'title' => 'Hello', 'excerpt' => "One\rTwo" ] ) )
			->toBe( "Hello\n\nOne\nTwo" );
	} );
} );

describe( 'empty variables', function (): void {
	it( 'collapses the spaces around an empty variable', function ( string $template, string $expected ): void {
		expect( ( $this->text )( $template, [ 'title' => 'Hello', 'url' => 'https://example.com' ] ) )->toBe( $expected );
	} )->with( [
		'between'         => [ '{title} {excerpt} {url}', 'Hello https://example.com' ],
		'two in a row'    => [ '{title} {excerpt} {excerpt} {url}', 'Hello https://example.com' ],
		'adjacent'        => [ '{title} {excerpt}{excerpt} {url}', 'Hello https://example.com' ],
		'at the start'    => [ '{excerpt} {title}', 'Hello' ],
		'at the end'      => [ '{title} {excerpt}', 'Hello' ],
		'no spaces'       => [ '{title}{excerpt}.', 'Hello.' ],
		'one side spaced' => [ '{title}{excerpt} {url}', 'Hello https://example.com' ],
		'with tabs'       => [ "{title}\t{excerpt}\t{url}", 'Hello https://example.com' ],
	] );

	it( 'drops a line an empty variable leaves blank, with one blank line beside it', function ( string $template, string $expected ): void {
		expect( ( $this->text )( $template, [ 'title' => 'Hello', 'url' => 'https://example.com' ] ) )->toBe( $expected );
	} )->with( [
		'paragraph'          => [ "{title}\n\n{excerpt}\n\n{url}", "Hello\n\nhttps://example.com" ],
		'two paragraphs'     => [ "{title}\n\n{excerpt}\n\n{excerpt}\n\n{url}", "Hello\n\nhttps://example.com" ],
		'single newlines'    => [ "{title}\n{excerpt}\n{url}", "Hello\nhttps://example.com" ],
		'first line'         => [ "{excerpt}\n\n{title}", 'Hello' ],
		'last line'          => [ "{title}\n\n{excerpt}", 'Hello' ],
		'spaces on the line' => [ "{title}\n  {excerpt}  \n{url}", "Hello\nhttps://example.com" ],
	] );

	it( 'keeps blank lines the template wrote', function (): void {
		expect( ( $this->text )( "{title}\n\n\n{url}", [ 'title' => 'Hello', 'url' => 'https://example.com' ] ) )
			->toBe( "Hello\n\n\nhttps://example.com" );
	} );

	it( 'keeps a line whose literal text survives an empty variable', function (): void {
		expect( ( $this->text )( "{title}\nRead more: {url}", [ 'title' => 'Hello' ] ) )->toBe( "Hello\nRead more:" );
	} );

	it( 'renders empty when every variable is empty', function (): void {
		expect( ( $this->text )( '{title} {url}', [ 'site' => '' ] ) )->toBe( '' );
	} );
} );

describe( 'templates', function (): void {
	it( 'uses {title} {url} when nothing is configured', function (): void {
		config( [ 'social-media.templates' => null ] );

		expect( $this->renderer->renderFor( Network::MASTODON, [ 'title' => 'Hello', 'url' => 'https://example.com' ] )->text )
			->toBe( 'Hello https://example.com' );
	} );

	it( 'picks per-network overrides first, then the call\'s template, then the config', function (): void {
		config( [
			'social-media.templates.default'           => 'config default: {title}',
			'social-media.templates.networks.tumblr'   => 'config tumblr: {title}',
			'social-media.templates.networks.mastodon' => 'config mastodon: {title}',
		] );

		$variables = [ 'title' => 'Hello' ];
		$texts     = fn ( ?string $template, array $templates = [] ): array => array_map(
			static fn ( RenderedDraft $draft ): string => $draft->text,
			$this->renderer->render( [ Network::MASTODON, Network::BLUESKY, Network::TUMBLR ], $variables, $template, $templates ),
		);

		expect( $texts( null ) )->toBe( [ 'config mastodon: Hello', 'config default: Hello', 'config tumblr: Hello' ] )
			->and( $texts( 'call: {title}' ) )->toBe( [ 'call: Hello', 'call: Hello', 'call: Hello' ] )
			->and( $texts( 'call: {title}', [ Network::BLUESKY => 'call bluesky: {title}' ] ) )
			->toBe( [ 'call: Hello', 'call bluesky: Hello', 'call: Hello' ] )
			->and( $texts( null, [ Network::BLUESKY => 'call bluesky: {title}' ] ) )
			->toBe( [ 'config mastodon: Hello', 'call bluesky: Hello', 'config tumblr: Hello' ] );
	} );

	it( 'reads a configured template for a network key with a dot in it', function (): void {
		SocialMedia::fake( 'example.social' );
		config( [ 'social-media.templates.networks' => [ 'example.social' => 'dotted: {title}' ] ] );

		expect( $this->renderer->renderFor( 'example.social', [ 'title' => 'Hello' ] )->text )->toBe( 'dotted: Hello' );
	} );

	it( 'rejects a configured template that isn\'t a string', function (): void {
		config( [ 'social-media.templates.networks.mastodon' => [ 'oops' ] ] );

		$this->renderer->renderFor( Network::MASTODON, [] );
	} )->throws( InvalidArgumentException::class, 'The template for the mastodon network must be a string.' );

	it( 'records the template it rendered on the draft', function (): void {
		$draft = $this->renderer->renderFor( Network::BLUESKY, [], '{title}', [ Network::BLUESKY => '{url}' ] );

		expect( $draft->template )->toBe( '{url}' );
	} );
} );

describe( 'measuring', function (): void {
	it( 'measures each draft with its network\'s counter', function (): void {
		$url    = 'https://example.com/blog/2026/12/a-long-slug';
		$drafts = $this->renderer->render(
			[ Network::MASTODON, Network::BLUESKY, Network::TUMBLR ],
			[ 'title' => 'New post', 'url' => $url ],
		);

		expect( $drafts )->toHaveCount( 3 )
			->and( $drafts[0]->network )->toBe( Network::MASTODON )
			->and( $drafts[0]->length )->toBe( 9 + 23 )
			->and( $drafts[1]->network )->toBe( Network::BLUESKY )
			->and( $drafts[1]->sentText )->toBe( 'New post example.com/blog/2026/12...' )
			->and( $drafts[1]->length )->toBe( 36 )
			->and( $drafts[2]->network )->toBe( Network::TUMBLR )
			->and( $drafts[2]->length )->toBe( mb_strlen( 'New post ' . $url ) )
			->and( $drafts[2]->sentText )->toBe( 'New post ' . $url );
	} );

	it( 'reports an over-limit draft without shortening it', function (): void {
		$excerpt = str_repeat( 'a', 600 );
		$draft   = $this->renderer->renderFor( Network::MASTODON, [ 'title' => 'Hello', 'excerpt' => $excerpt ], '{title} {excerpt}' );

		expect( $draft->text )->toBe( 'Hello ' . $excerpt )
			->and( $draft->length )->toBe( 606 )
			->and( $draft->violations )->toHaveCount( 1 )
			->and( $draft->violations[0]->code )->toBe( Violation::TEXT_TOO_LONG )
			->and( $draft->violations[0]->limit )->toBe( 500 )
			->and( $draft->violations[0]->actual )->toBe( 606 )
			->and( $draft->isBlocked() )->toBeTrue();
	} );

	it( 'measures Bluesky\'s link-shortened text, so a long URL fits', function (): void {
		$title = str_repeat( 'a', 260 );
		$url   = 'https://example.com/' . str_repeat( 'b', 200 );
		$draft = $this->renderer->renderFor( Network::BLUESKY, [ 'title' => $title, 'url' => $url ] );

		expect( $draft->text )->toBe( $title . ' ' . $url )
			->and( $draft->length )->toBe( 260 + 1 + 27 )
			->and( $draft->violations )->toBe( [] )
			->and( $draft->isBlocked() )->toBeFalse();
	} );

	it( 'reports Bluesky\'s byte limit', function (): void {
		$draft = $this->renderer->renderFor( Network::BLUESKY, [ 'title' => str_repeat( "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", 200 ) ], '{title}' );

		expect( array_map( static fn ( Violation $violation ): string => $violation->code, $draft->violations ) )
			->toBe( [ Violation::TEXT_TOO_MANY_BYTES ] );
	} );

	it( 'reports a Tumblr line over the block limit', function (): void {
		$draft = $this->renderer->renderFor( Network::TUMBLR, [ 'title' => 'Hello', 'excerpt' => str_repeat( 'a', 4097 ) ], "{title}\n{excerpt}" );

		expect( $draft->violations )->toHaveCount( 1 )
			->and( $draft->violations[0]->code )->toBe( Violation::TEXT_BLOCK_TOO_LONG )
			->and( $draft->violations[0]->index )->toBe( 2 );
	} );

	it( 'reports empty text unless the post has images', function (): void {
		$withoutMedia = $this->renderer->renderFor( Network::MASTODON, [ 'site' => '' ], '{title}' );
		$withMedia    = $this->renderer->renderFor( Network::MASTODON, [ 'site' => '' ], '{title}', hasMedia: true );

		expect( $withoutMedia->violations[0]->code )->toBe( Violation::TEXT_EMPTY )
			->and( $withMedia->violations )->toBe( [] );
	} );

	it( 'reports text that isn\'t valid UTF-8', function (): void {
		$draft = $this->renderer->renderFor( Network::BLUESKY, [ 'title' => "Bad \xC3\x28" ], '{title}' );

		expect( $draft->length )->toBe( 0 )
			->and( $draft->sentText )->toBe( "Bad \xC3\x28" )
			->and( $draft->violations )->toHaveCount( 1 )
			->and( $draft->violations[0]->code )->toBe( Violation::INVALID_ENCODING );
	} );

	it( 'uses an account\'s own capabilities, such as its Mastodon instance\'s limit', function (): void {
		$account = SocialAccount::factory()->create( [
			'network'  => Network::MASTODON,
			'metadata' => [ 'instance_limits' => [ 'max_characters' => 1000 ] ],
		] );
		$text   = str_repeat( 'a', 600 );
		$drafts = $this->renderer->render( [ $account, Network::MASTODON ], [ 'title' => $text ], '{title}' );

		expect( $drafts[0]->account?->is( $account ) )->toBeTrue()
			->and( $drafts[0]->capabilities->text->maxLength )->toBe( 1000 )
			->and( $drafts[0]->violations )->toBe( [] )
			->and( $drafts[1]->account )->toBeNull()
			->and( $drafts[1]->violations[0]->code )->toBe( Violation::TEXT_TOO_LONG );
	} );

	it( 'throws for a network with no driver', function (): void {
		$this->renderer->render( [ 'myspace' ], [ 'title' => 'Hello' ] );
	} )->throws( UnknownNetworkException::class );

	it( 'rejects a target that isn\'t an account or a network key', function ( mixed $target ): void {
		$this->renderer->render( [ $target ], [ 'title' => 'Hello' ] );
	} )->with( [ 'empty key' => '', 'integer' => 5, 'null' => null ] )
		->throws( InvalidArgumentException::class, 'Each target must be a SocialAccount or a network key.' );

	it( 'renders nothing for no targets', function (): void {
		expect( $this->renderer->render( [], [ 'title' => 'Hello' ] ) )->toBe( [] );
	} );
} );

describe( 'filters', function (): void {
	it( 'passes each draft through the filters in order, before measuring', function (): void {
		$seen = [];

		SocialMedia::renderer()
			->filter( function ( string $text, RenderContext $context ) use ( &$seen ): string {
				$seen[] = [ $context->network, $context->template, $context->variables['title'], $context->capabilities->network ];

				return Network::BLUESKY === $context->network ? $text . ' #bluesky' : $text;
			} )
			->filter( static fn ( string $text ): string => strtoupper( $text ) );

		$drafts = $this->renderer->render( [ Network::MASTODON, Network::BLUESKY ], [ 'title' => 'Hello' ], '{title}' );

		expect( $seen )->toBe( [
			[ Network::MASTODON, '{title}', 'Hello', Network::MASTODON ],
			[ Network::BLUESKY, '{title}', 'Hello', Network::BLUESKY ],
		] )
			->and( $drafts[0]->text )->toBe( 'HELLO' )
			->and( $drafts[1]->text )->toBe( 'HELLO #BLUESKY' )
			->and( $drafts[1]->length )->toBe( 14 );
	} );

	it( 'measures what the filter returns, so a filter can push a draft over the limit', function (): void {
		SocialMedia::renderer()->filter( static fn ( string $text ): string => $text . str_repeat( '!', 500 ) );

		$draft = $this->renderer->renderFor( Network::MASTODON, [ 'title' => 'Hello' ], '{title}' );

		expect( $draft->length )->toBe( 505 )
			->and( $draft->violations[0]->code )->toBe( Violation::TEXT_TOO_LONG );
	} );

	it( 'gives the filter the account a draft is for', function (): void {
		$account = SocialAccount::factory()->create( [ 'network' => Network::MASTODON ] );
		$seen    = null;

		$this->renderer->filter( function ( string $text, RenderContext $context ) use ( &$seen ): string {
			$seen = $context->account;

			return $text;
		} );

		$this->renderer->renderFor( $account, [ 'title' => 'Hello' ] );

		expect( $seen?->is( $account ) )->toBeTrue();
	} );

	it( 'throws when a filter doesn\'t return a string', function (): void {
		$this->renderer->filter( static fn ( string $text ): ?string => null );

		$this->renderer->renderFor( Network::MASTODON, [ 'title' => 'Hello' ] );
	} )->throws( UnexpectedValueException::class, 'A PostRenderer filter must return the draft text as a string.' );

	it( 'keeps filters for the life of the app, until they\'re forgotten', function (): void {
		SocialMedia::renderer()->filter( static fn ( string $text ): string => $text . '!' );

		expect( app( PostRenderer::class )->renderFor( Network::MASTODON, [ 'title' => 'Hello' ], '{title}' )->text )->toBe( 'Hello!' );

		SocialMedia::renderer()->forgetFilters();

		expect( app( PostRenderer::class )->renderFor( Network::MASTODON, [ 'title' => 'Hello' ], '{title}' )->text )->toBe( 'Hello' );
	} );
} );

describe( 'serializing', function (): void {
	it( 'serializes a draft for a host frontend', function (): void {
		$account = SocialAccount::factory()->create( [ 'network' => Network::BLUESKY ] );
		$draft   = $this->renderer->renderFor( $account, [ 'title' => 'Hello', 'url' => 'https://example.com/blog/2026/12/a-long-slug' ] );

		expect( json_decode( json_encode( $draft, JSON_THROW_ON_ERROR ), true ) )->toBe( [
			'network'    => Network::BLUESKY,
			'account_id' => $account->id,
			'template'   => '{title} {url}',
			'text'       => 'Hello https://example.com/blog/2026/12/a-long-slug',
			'sent_text'  => 'Hello example.com/blog/2026/12...',
			'length'     => 33,
			'max_length' => 300,
			'violations' => [],
		] );
	} );

	it( 'serializes a draft that isn\'t valid UTF-8 with replacement characters, keeping the raw bytes on the draft', function (): void {
		$substitute = mb_substitute_character();
		$drafts     = $this->renderer->render(
			[ Network::BLUESKY, Network::MASTODON ],
			[ 'title' => "Bad \xC3\x28" ],
			"{title} \xFF",
			[ Network::MASTODON => '{site}' ],
		);
		$json = json_decode( json_encode( $drafts, JSON_THROW_ON_ERROR ), true );

		expect( $json[0]['template'] )->toBe( "{title} \u{FFFD}" )
			->and( $json[0]['text'] )->toBe( "Bad \u{FFFD}( \u{FFFD}" )
			->and( $json[0]['sent_text'] )->toBe( "Bad \u{FFFD}( \u{FFFD}" )
			->and( $json[0]['violations'][0]['code'] )->toBe( Violation::INVALID_ENCODING )
			->and( $json[1]['text'] )->toBe( 'Example Site' )
			->and( $drafts[0]->text )->toBe( "Bad \xC3\x28 \xFF" )
			->and( $drafts[0]->isBlocked() )->toBeTrue()
			->and( mb_substitute_character() )->toBe( $substitute );
	} );

	it( 'serializes violations and a null account', function (): void {
		$array = $this->renderer->renderFor( Network::MASTODON, [ 'title' => str_repeat( 'a', 501 ) ], '{title}' )->toArray();

		expect( $array['account_id'] )->toBeNull()
			->and( $array['violations'] )->toHaveCount( 1 )
			->and( $array['violations'][0]['code'] )->toBe( Violation::TEXT_TOO_LONG );
	} );
} );
