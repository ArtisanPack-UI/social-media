<?php

/**
 * PostRenderer.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Rendering;

use ArtisanPackUI\SocialMedia\Models\SocialAccount;
use ArtisanPackUI\SocialMedia\Networks\Capabilities\Violation;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\InvalidNetworkDriverException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\UnknownNetworkException;
use ArtisanPackUI\SocialMedia\Networks\NetworkRegistry;
use Closure;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Stringable;
use UnexpectedValueException;

/**
 * Renders a template and variables into a draft for each target network.
 *
 * A template is plain text with `{name}` placeholders. `{title}`, `{url}`,
 * `{excerpt}` and `{site}` are always known: a missing one renders as empty,
 * and `{site}` defaults to `app.name`. A host may pass more variables. Any
 * other placeholder is left in the text as written.
 *
 * An empty variable doesn't leave a gap: the spaces around it collapse to
 * one, and a line it leaves blank is dropped, with one blank line next to it.
 * The draft is trimmed.
 *
 * Each draft is then passed through the host's filters, in the order they
 * were added, and measured and validated with its network's capabilities. A
 * draft over a limit is reported, never shortened.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class PostRenderer
{
	/**
	 * The variables every template can use.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	public const VARIABLES = [ 'title', 'url', 'excerpt', 'site' ];

	/**
	 * The template used when neither the call nor the config gives one.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DEFAULT_TEMPLATE = '{title} {url}';

	/**
	 * A placeholder: a lowercase name in braces.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected const PLACEHOLDER = '/\{([a-z][a-z0-9_]*)\}/';

	/**
	 * The filters drafts pass through, in order.
	 *
	 * @since 1.0.0
	 *
	 * @var list<Closure(string, RenderContext): string>
	 */
	protected array $filters = [];

	/**
	 * Creates the renderer.
	 *
	 * @since 1.0.0
	 *
	 * @param  NetworkRegistry  $networks  Gives each target's capabilities.
	 * @param  Repository       $config    Holds the configured templates and the site name.
	 */
	public function __construct( protected NetworkRegistry $networks, protected Repository $config )
	{
	}

	/**
	 * Adds a filter that every rendered draft passes through before it's measured.
	 *
	 * @since 1.0.0
	 *
	 * @param  Closure(string, RenderContext): string  $filter  Takes the draft text and its context, and returns the text to use.
	 *
	 * @return static The renderer.
	 */
	public function filter( Closure $filter ): static
	{
		$this->filters[] = $filter;

		return $this;
	}

	/**
	 * Removes every filter.
	 *
	 * @since 1.0.0
	 *
	 * @return static The renderer.
	 */
	public function forgetFilters(): static
	{
		$this->filters = [];

		return $this;
	}

	/**
	 * Renders a draft for each target.
	 *
	 * The template for a network is, in order: `$templates[ $network ]`,
	 * `$template`, `social-media.templates.networks.{network}`, then
	 * `social-media.templates.default`.
	 *
	 * @since 1.0.0
	 *
	 * @param  iterable<SocialAccount|string>                       $targets    Accounts, measured with their own capabilities (such as a Mastodon instance's limits), or network keys, measured with the network's defaults.
	 * @param  array<string, float|int|string|Stringable|null>      $variables  The variables, such as `[ 'title' => 'Hello', 'url' => 'https://example.com/hello' ]`.
	 * @param  string|null                                          $template   The template for every network without its own. Null uses the configured templates.
	 * @param  array<string, string>                                $templates  Templates for single networks, keyed by network key.
	 * @param  bool                                                 $hasMedia   Whether the post will have images, so empty text is allowed where the network accepts that.
	 *
	 * @throws InvalidArgumentException      When a target, variable or template isn't valid.
	 * @throws UnexpectedValueException      When a filter doesn't return a string.
	 * @throws UnknownNetworkException       When a target's network has no driver.
	 * @throws InvalidNetworkDriverException When the registered driver is invalid.
	 *
	 * @return list<RenderedDraft> The drafts, in the order of the targets.
	 */
	public function render( iterable $targets, array $variables, ?string $template = null, array $templates = [], bool $hasMedia = false ): array
	{
		$drafts = [];

		foreach ( $targets as $target ) {
			if ( ! $target instanceof SocialAccount && ! ( is_string( $target ) && '' !== $target ) ) {
				throw new InvalidArgumentException( 'Each target must be a SocialAccount or a network key.' );
			}

			$drafts[] = $this->renderFor( $target, $variables, $template, $templates, $hasMedia );
		}

		return $drafts;
	}

	/**
	 * Renders the draft for one target.
	 *
	 * @since 1.0.0
	 *
	 * @param  SocialAccount|string                             $target     An account, or a network key.
	 * @param  array<string, float|int|string|Stringable|null>  $variables  The variables.
	 * @param  string|null                                      $template   The template for every network without its own. Null uses the configured templates.
	 * @param  array<string, string>                            $templates  Templates for single networks, keyed by network key.
	 * @param  bool                                             $hasMedia   Whether the post will have images.
	 *
	 * @throws InvalidArgumentException      When a variable or template isn't valid.
	 * @throws UnexpectedValueException      When a filter doesn't return a string.
	 * @throws UnknownNetworkException       When the target's network has no driver.
	 * @throws InvalidNetworkDriverException When the registered driver is invalid.
	 *
	 * @return RenderedDraft The draft.
	 */
	public function renderFor( SocialAccount|string $target, array $variables, ?string $template = null, array $templates = [], bool $hasMedia = false ): RenderedDraft
	{
		$account      = $target instanceof SocialAccount ? $target : null;
		$network      = $account?->network ?? $target;
		$capabilities = $this->networks->driver( $network )->capabilities( $account );
		$chosen       = $this->templateFor( $network, $template, $templates );
		$values       = $this->values( $variables );
		$context      = new RenderContext( $network, $account, $capabilities, $chosen, $values );

		return $this->draft( $context, $this->applyFilters( $this->substitute( $chosen, $values ), $context ), $hasMedia );
	}

	/**
	 * Fills a template's placeholders.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                 $template  The template.
	 * @param  array<string, string>  $values    The values, keyed by name.
	 *
	 * @return string The text, with empty variables' gaps closed and the result trimmed.
	 */
	protected function substitute( string $template, array $values ): string
	{
		$lines         = [];
		$dropNextBlank = false;

		foreach ( explode( "\n", $this->normalizeNewlines( $template ) ) as $line ) {
			[ $rendered, $hadEmpty ] = $this->substituteLine( $line, $values );
			$blank                   = '' === trim( $rendered );

			if ( $blank && $hadEmpty ) {
				$previous      = end( $lines );
				$dropNextBlank = false === $previous || '' === trim( $previous );

				continue;
			}

			if ( $blank && $dropNextBlank ) {
				$dropNextBlank = false;

				continue;
			}

			$dropNextBlank = false;
			$lines[]       = $rendered;
		}

		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Fills one line's placeholders.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                 $line    The template line.
	 * @param  array<string, string>  $values  The values, keyed by name.
	 *
	 * @return array{0: string, 1: bool} The line, and whether a variable in it was empty.
	 */
	protected function substituteLine( string $line, array $values ): array
	{
		$parts    = preg_split( self::PLACEHOLDER, $line, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts    = false === $parts ? [ $line ] : $parts;
		$result   = '';
		$hadEmpty = false;
		$gap      = false;
		$spaced   = false;

		foreach ( $parts as $index => $part ) {
			$isName = 1 === $index % 2;

			if ( $isName && ! array_key_exists( $part, $values ) ) {
				$part   = '{' . $part . '}';
				$isName = false;
			}

			$piece = $isName ? $values[ $part ] : $part;

			if ( $isName && '' === $piece ) {
				$trimmed  = rtrim( $result, " \t" );
				$spaced   = $spaced || $trimmed !== $result;
				$result   = $trimmed;
				$gap      = true;
				$hadEmpty = true;

				continue;
			}

			if ( $gap ) {
				$trimmed = $isName ? $piece : ltrim( $piece, " \t" );
				$spaced  = $spaced || $trimmed !== $piece;

				if ( '' === $trimmed ) {
					continue;
				}

				$piece  = ( $spaced && '' !== $result ) ? ' ' . $trimmed : $trimmed;
				$gap    = false;
				$spaced = false;
			}

			$result .= $piece;
		}

		return [ $result, $hadEmpty ];
	}

	/**
	 * Picks the template for a network.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                 $network    The network key.
	 * @param  string|null            $template   The call's template for every network.
	 * @param  array<string, string>  $templates  The call's templates for single networks.
	 *
	 * @throws InvalidArgumentException When the chosen template isn't a string.
	 *
	 * @return string The template.
	 */
	protected function templateFor( string $network, ?string $template, array $templates ): string
	{
		$configured = $this->config->get( 'social-media.templates.networks' );
		$chosen     = $templates[ $network ]
			?? $template
			?? ( is_array( $configured ) ? ( $configured[ $network ] ?? null ) : null )
			?? $this->config->get( 'social-media.templates.default' )
			?? self::DEFAULT_TEMPLATE;

		if ( ! is_string( $chosen ) ) {
			throw new InvalidArgumentException( sprintf( 'The template for the %s network must be a string.', $network ) );
		}

		return $chosen;
	}

	/**
	 * Normalizes the variables to strings, with the standard ones always set.
	 *
	 * @since 1.0.0
	 *
	 * @param  array<mixed>  $variables  The variables.
	 *
	 * @throws InvalidArgumentException When a name isn't a lowercase placeholder name, or a value can't be a string.
	 *
	 * @return array<string, string> The values, keyed by name.
	 */
	protected function values( array $variables ): array
	{
		$values = array_fill_keys( self::VARIABLES, '' );
		$site   = $this->config->get( 'app.name' );

		$values['site'] = is_string( $site ) ? $site : '';

		foreach ( $variables as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/\A[a-z][a-z0-9_]*\z/', $name ) ) {
				throw new InvalidArgumentException( sprintf( 'The variable name "%s" must be lowercase letters, digits and underscores, starting with a letter.', $name ) );
			}

			if ( null !== $value && ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) && ! $value instanceof Stringable ) {
				throw new InvalidArgumentException( sprintf( 'The value of the "%s" variable must be a string, a number, a Stringable or null.', $name ) );
			}

			$values[ $name ] = $this->normalizeNewlines( (string) $value );
		}

		return $values;
	}

	/**
	 * Passes the text through the host's filters.
	 *
	 * @since 1.0.0
	 *
	 * @param  string         $text     The rendered text.
	 * @param  RenderContext  $context  The draft's context.
	 *
	 * @throws UnexpectedValueException When a filter doesn't return a string.
	 *
	 * @return string The filtered text.
	 */
	protected function applyFilters( string $text, RenderContext $context ): string
	{
		foreach ( $this->filters as $filter ) {
			$text = $filter( $text, $context );

			if ( ! is_string( $text ) ) {
				throw new UnexpectedValueException( 'A PostRenderer filter must return the draft text as a string.' );
			}
		}

		return $text;
	}

	/**
	 * Measures and validates the final text.
	 *
	 * @since 1.0.0
	 *
	 * @param  RenderContext  $context   The draft's context.
	 * @param  string         $text      The final text.
	 * @param  bool           $hasMedia  Whether the post will have images.
	 *
	 * @return RenderedDraft The draft.
	 */
	protected function draft( RenderContext $context, string $text, bool $hasMedia ): RenderedDraft
	{
		$capabilities = $context->capabilities;
		$valid        = mb_check_encoding( $text, 'UTF-8' );

		return new RenderedDraft(
			network: $context->network,
			account: $context->account,
			capabilities: $capabilities,
			template: $context->template,
			text: $text,
			sentText: $valid ? $capabilities->sentText( $text ) : $text,
			length: $valid ? $capabilities->measure( $text ) : 0,
			violations: $valid ? $capabilities->validateText( $text, $hasMedia ) : [ Violation::make( Violation::INVALID_ENCODING ) ],
		);
	}

	/**
	 * Turns CRLF and CR line endings into LF.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return string The text with LF line endings.
	 */
	protected function normalizeNewlines( string $text ): string
	{
		return str_replace( [ "\r\n", "\r" ], "\n", $text );
	}
}
