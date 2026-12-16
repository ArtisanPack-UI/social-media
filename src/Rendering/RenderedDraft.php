<?php

/**
 * RenderedDraft value object.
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
use ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities;
use JsonSerializable;

/**
 * One network's draft of a post, rendered from a template and measured against the network's limits.
 *
 * A draft over a limit keeps its full text and reports the violation; the
 * renderer never shortens it.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final readonly class RenderedDraft implements JsonSerializable
{
	/**
	 * Creates the draft.
	 *
	 * @since 1.0.0
	 *
	 * @param  string               $network       The network key, such as `bluesky`.
	 * @param  SocialAccount|null   $account       The account the draft is for. Null when it was rendered for a network key.
	 * @param  NetworkCapabilities  $capabilities  The capabilities it was measured against.
	 * @param  string               $template      The template that was rendered.
	 * @param  string               $text          The draft text, after the host's filters.
	 * @param  string               $sentText      The text the network client would send, such as Bluesky's text with shortened links.
	 * @param  int                  $length        The length from NetworkCapabilities::measure(). 0 when the text isn't valid UTF-8.
	 * @param  list<Violation>      $violations    The violations from NetworkCapabilities::validateText().
	 */
	public function __construct(
		public string $network,
		public ?SocialAccount $account,
		public NetworkCapabilities $capabilities,
		public string $template,
		public string $text,
		public string $sentText,
		public int $length,
		public array $violations,
	) {
	}

	/**
	 * Checks whether any violation blocks the draft from being sent.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether it's blocked.
	 */
	public function isBlocked(): bool
	{
		foreach ( $this->violations as $violation ) {
			if ( $violation->isBlocking() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Serializes the draft for a host's frontend.
	 *
	 * Bytes in the template or text that aren't valid UTF-8 become U+FFFD, so
	 * a draft blocked by `invalid_encoding` can still be JSON-encoded. The
	 * properties keep the raw bytes.
	 *
	 * @since 1.0.0
	 *
	 * @return array{network: string, account_id: int|null, template: string, text: string, sent_text: string, length: int, max_length: int|null, violations: list<array{code: string, message: string, segment: int|null, index: int|null, limit: int|null, actual: int|null}>} The draft.
	 */
	public function toArray(): array
	{
		$accountId = $this->account?->getKey();

		return [
			'network'    => $this->network,
			'account_id' => null === $accountId ? null : (int) $accountId,
			'template'   => self::utf8( $this->template ),
			'text'       => self::utf8( $this->text ),
			'sent_text'  => self::utf8( $this->sentText ),
			'length'     => $this->length,
			'max_length' => $this->capabilities->text->maxLength,
			'violations' => array_map( static fn ( Violation $violation ): array => $violation->toArray(), $this->violations ),
		];
	}

	/**
	 * Serializes the draft for json_encode().
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The draft, as toArray() gives it.
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}

	/**
	 * Replaces bytes that aren't valid UTF-8 with U+FFFD, leaving valid text unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $text  The text.
	 *
	 * @return string The text, valid UTF-8.
	 */
	private static function utf8( string $text ): string
	{
		if ( mb_check_encoding( $text, 'UTF-8' ) ) {
			return $text;
		}

		$previous = mb_substitute_character();

		mb_substitute_character( 0xFFFD );

		try {
			return mb_scrub( $text, 'UTF-8' );
		} finally {
			mb_substitute_character( $previous );
		}
	}
}
