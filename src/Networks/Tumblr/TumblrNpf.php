<?php

/**
 * TumblrNpf.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Tumblr;

use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Data\PublishRequest;

/**
 * Builds a Neue Post Format (NPF) post from a segment.
 *
 * The body becomes one text block per line, split the way TumblrTextCounter
 * counts them (0004). Blank lines at either end are dropped, as Tumblr would
 * drop them; blank lines in between stay as empty paragraphs. Images follow
 * as image blocks with their alt text, each pointing at a multipart file by
 * identifier, and the link card comes last as a link block.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
final class TumblrNpf
{
	/**
	 * The multipart field name prefix for image `n`: `image-0`, `image-1`, ….
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const IDENTIFIER_PREFIX = 'image-';

	/**
	 * Builds the post's content blocks.
	 *
	 * The link block carries only the URL, title and description: a thumbnail
	 * file can't be attached to one, and with only a URL Tumblr fetches the
	 * page's OpenGraph data itself.
	 *
	 * @since 1.0.0
	 *
	 * @param  PublishRequest  $request  The segment.
	 *
	 * @return list<array<string, mixed>> The NPF `content` array.
	 */
	public static function content( PublishRequest $request ): array
	{
		$content = array_map(
			static fn ( string $line ): array => [ 'type' => 'text', 'text' => $line ],
			self::lines( $request->body ),
		);

		foreach ( array_values( $request->media ) as $index => $media ) {
			$content[] = self::imageBlock( $media, $index );
		}

		if ( null !== $request->link ) {
			$content[] = array_filter( [
				'type'        => 'link',
				'url'         => $request->link->url,
				'title'       => $request->link->title,
				'description' => $request->link->description,
			], static fn ( ?string $value ): bool => null !== $value && '' !== $value );
		}

		return $content;
	}

	/**
	 * Gets the multipart field name for an image.
	 *
	 * @since 1.0.0
	 *
	 * @param  int  $index  The image's position in the segment.
	 *
	 * @return string The identifier.
	 */
	public static function identifier( int $index ): string
	{
		return self::IDENTIFIER_PREFIX . $index;
	}

	/**
	 * Splits the body into the lines sent as text blocks, without blank lines at either end.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $body  The segment body.
	 *
	 * @return list<string> The lines.
	 */
	public static function lines( string $body ): array
	{
		$lines = TumblrTextCounter::lines( $body );

		while ( [] !== $lines && '' === trim( $lines[0] ) ) {
			array_shift( $lines );
		}

		while ( [] !== $lines && '' === trim( $lines[ count( $lines ) - 1 ] ) ) {
			array_pop( $lines );
		}

		return $lines;
	}

	/**
	 * Builds an image block whose file is uploaded in the same request.
	 *
	 * @since 1.0.0
	 *
	 * @param  PreparedMedia  $media  The image.
	 * @param  int            $index  Its position in the segment.
	 *
	 * @return array<string, mixed> The block.
	 */
	private static function imageBlock( PreparedMedia $media, int $index ): array
	{
		$block = [
			'type'  => 'image',
			'media' => [
				[
					'type'       => $media->mime,
					'identifier' => self::identifier( $index ),
					'width'      => $media->width,
					'height'     => $media->height,
				],
			],
		];

		if ( null !== $media->altText && '' !== trim( $media->altText ) ) {
			$block['alt_text'] = $media->altText;
		}

		return $block;
	}
}
