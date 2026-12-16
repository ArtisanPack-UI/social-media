<?php

/**
 * BlueskyLinkCards.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Networks\Bluesky;

use ArtisanPackUI\SocialMedia\Media\ImagePreparer;
use ArtisanPackUI\SocialMedia\Media\MediaPreparationException;
use ArtisanPackUI\SocialMedia\Networks\Data\LinkCard;
use ArtisanPackUI\SocialMedia\Networks\Data\PreparedMedia;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\AuthenticationException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RateLimitedException;
use ArtisanPackUI\SocialMedia\Networks\Exceptions\RejectedException;
use ArtisanPackUI\SocialMedia\Networks\Http\SafeHttp;
use ArtisanPackUI\SocialMedia\Networks\Http\UnsafeRequestException;
use ArtisanPackUI\SocialMedia\Support\ResolvedMedia;
use DOMDocument;
use DOMElement;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Builds a post's `app.bsky.embed.external` link card.
 *
 * Bluesky doesn't fetch link previews itself: the client builds the card.
 * The card comes from the target's `link_preview` (the LinkCard the job
 * passes in). When the preview is empty, the page is fetched and its Open
 * Graph tags read. When that fails too, the card has the URL alone. The page
 * and its image are fetched through SafeHttp, the page capped at
 * PAGE_MAX_BYTES. A refused or failed fetch, or a thumbnail that can't be
 * prepared or uploaded, only drops the thumbnail or the card's text: it
 * never fails the target.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 *
 * @internal
 */
class BlueskyLinkCards
{
	/**
	 * The largest page read for its Open Graph tags, in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const PAGE_MAX_BYTES = 2_097_152;

	/**
	 * The largest image downloaded for a thumbnail, before it's prepared, in bytes.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_BYTES = 5_242_880;

	/**
	 * The longest card title kept, in characters.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const TITLE_MAX_LENGTH = 300;

	/**
	 * The most pixels a fetched image may declare before it's decoded.
	 *
	 * The page is untrusted, so a small, highly compressed file declaring huge
	 * dimensions (a decompression bomb) is refused before any engine opens it.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const IMAGE_MAX_PIXELS = 40_000_000;

	/**
	 * The longest card description kept, in characters.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const DESCRIPTION_MAX_LENGTH = 1000;

	/**
	 * Creates the builder.
	 *
	 * @since 1.0.0
	 *
	 * @param  SafeHttp              $http      The outbound guard.
	 * @param  ImagePreparer         $images    Brings a fetched image under the thumbnail limits.
	 * @param  BlueskyMediaUploader  $uploader  Uploads the thumbnail.
	 */
	public function __construct(
		protected SafeHttp $http,
		protected ImagePreparer $images,
		protected BlueskyMediaUploader $uploader,
	) {
	}

	/**
	 * Builds the embed for a link card.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth  The account's session, for the thumbnail upload.
	 * @param  LinkCard            $card  The card from the target's preview.
	 *
	 * @throws AuthenticationException When the thumbnail upload hits a session error, which the post would hit too.
	 *
	 * @return array<string, mixed> The `app.bsky.embed.external` embed.
	 */
	public function embed( BlueskyAuthPayload $auth, LinkCard $card ): array
	{
		$title       = $card->title;
		$description = $card->description;
		$thumbnail   = $card->thumbnail;
		$temporary   = [];

		try {
			if ( null === $title && null === $description && null === $thumbnail ) {
				$page        = $this->page( $card->url );
				$title       = $page['title'];
				$description = $page['description'];
				$thumbnail   = null === $page['image'] ? null : $this->thumbnail( $page['image'], $temporary );
			}

			$external = [
				'uri'         => $card->url,
				'title'       => Str::limit( $this->clean( $title ), self::TITLE_MAX_LENGTH ),
				'description' => Str::limit( $this->clean( $description ), self::DESCRIPTION_MAX_LENGTH ),
			];

			if ( null !== $thumbnail ) {
				$blob = $this->upload( $auth, $thumbnail );

				if ( null !== $blob ) {
					$external['thumb'] = $blob;
				}
			}

			return [ '$type' => 'app.bsky.embed.external', 'external' => $external ];
		} finally {
			foreach ( $temporary as $path ) {
				@unlink( $path );
			}
		}
	}

	/**
	 * Fetches a page and reads its title, description and image.
	 *
	 * Open Graph tags come first, then Twitter card tags, then the `<title>`
	 * element and description meta tag. A relative image URL is resolved
	 * against the page's final URL, after redirects.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $url  The page URL.
	 *
	 * @return array{title: string|null, description: string|null, image: string|null} What the page has. All null when it can't be fetched or isn't HTML.
	 */
	public function page( string $url ): array
	{
		$none = [ 'title' => null, 'description' => null, 'image' => null ];

		try {
			$response = $this->http->send( 'GET', $url, [ 'max_bytes' => self::PAGE_MAX_BYTES, 'headers' => [ 'Accept' => 'text/html,application/xhtml+xml' ] ] );
		} catch ( UnsafeRequestException|ConnectionException|TransferException ) {
			return $none;
		}

		$type = strtolower( (string) $response->header( 'Content-Type' ) );

		if ( ! $response->successful() || ( ! str_contains( $type, 'text/html' ) && ! str_contains( $type, 'application/xhtml' ) ) ) {
			return $none;
		}

		$meta  = [];
		$title = null;

		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="UTF-8">' . $this->utf8Body( $response->body(), $type ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			return $none;
		}

		foreach ( $document->getElementsByTagName( 'meta' ) as $element ) {
			if ( ! $element instanceof DOMElement ) {
				continue;
			}

			$key = strtolower( trim( $element->getAttribute( 'property' ) ?: $element->getAttribute( 'name' ) ) );

			if ( '' !== $key && ! isset( $meta[ $key ] ) && '' !== trim( $element->getAttribute( 'content' ) ) ) {
				$meta[ $key ] = trim( $element->getAttribute( 'content' ) );
			}
		}

		$titleElement = $document->getElementsByTagName( 'title' )->item( 0 );

		if ( null !== $titleElement ) {
			$title = $titleElement->textContent;
		}

		$image = $meta['og:image:secure_url'] ?? $meta['og:image'] ?? $meta['og:image:url'] ?? $meta['twitter:image'] ?? $meta['twitter:image:src'] ?? null;

		return [
			'title'       => $this->nonEmpty( $meta['og:title'] ?? $meta['twitter:title'] ?? $title ),
			'description' => $this->nonEmpty( $meta['og:description'] ?? $meta['twitter:description'] ?? $meta['description'] ?? null ),
			'image'       => null === $image ? null : $this->absolute( (string) ( $response->effectiveUri() ?? $url ), $image ),
		];
	}

	/**
	 * Downloads and prepares a page's image as a thumbnail.
	 *
	 * @since 1.0.0
	 *
	 * @param  string        $url        The image URL.
	 * @param  list<string>  $temporary  Collects the files to delete.
	 *
	 * @return PreparedMedia|null The thumbnail, or null when it can't be fetched or prepared.
	 */
	protected function thumbnail( string $url, array &$temporary ): ?PreparedMedia
	{
		try {
			$response = $this->http->send( 'GET', $url, [ 'max_bytes' => self::IMAGE_MAX_BYTES, 'headers' => [ 'Accept' => 'image/*' ] ] );
		} catch ( UnsafeRequestException|ConnectionException|TransferException ) {
			return null;
		}

		if ( ! $response->successful() || '' === $response->body() ) {
			return null;
		}

		$path = tempnam( sys_get_temp_dir(), 'bsky-card' );

		if ( false === $path ) {
			return null;
		}

		$temporary[] = $path;

		if ( false === file_put_contents( $path, $response->body() ) || ! $this->safeToDecode( $path ) ) {
			return null;
		}

		try {
			$prepared = $this->images->prepare(
				new ResolvedMedia( $path, strtolower( trim( explode( ';', (string) $response->header( 'Content-Type' ) )[0] ) ), temporary: true ),
				ImagePreparer::thumbnailLimits( BlueskyCapabilities::make()->media->images ),
			);
		} catch ( MediaPreparationException ) {
			return null;
		}

		if ( $prepared->path !== $path ) {
			$temporary[] = $prepared->path;
		}

		return $prepared;
	}

	/**
	 * Checks a fetched image before it's decoded.
	 *
	 * Refuses files that aren't images, declare more than IMAGE_MAX_PIXELS,
	 * or are GIFs: a GIF's frames are all expanded when it's opened, and a
	 * card thumbnail doesn't need animation.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $path  The downloaded file.
	 *
	 * @return bool Whether it may be prepared.
	 */
	protected function safeToDecode( string $path ): bool
	{
		$info = @getimagesize( $path );

		if ( false === $info || IMAGETYPE_GIF === $info[2] ) {
			return false;
		}

		return $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= self::IMAGE_MAX_PIXELS;
	}

	/**
	 * Uploads the thumbnail, or gives up on it.
	 *
	 * @since 1.0.0
	 *
	 * @param  BlueskyAuthPayload  $auth       The account's session.
	 * @param  PreparedMedia       $thumbnail  The thumbnail.
	 *
	 * @throws AuthenticationException When the PDS refuses the session.
	 *
	 * @return array<string, mixed>|null The blob reference, or null when the upload failed otherwise, rate limits included: a thumbnail is optional.
	 */
	protected function upload( BlueskyAuthPayload $auth, PreparedMedia $thumbnail ): ?array
	{
		try {
			return $this->uploader->upload( $auth, $thumbnail, ImagePreparer::THUMBNAIL_MAX_BYTES );
		} catch ( AuthenticationException $exception ) {
			throw $exception;
		} catch ( RateLimitedException|RejectedException ) {
			return null;
		}
	}

	/**
	 * Resolves a possibly relative URL against the page's.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $base  The page URL.
	 * @param  string  $url   The URL from the page.
	 *
	 * @return string|null The absolute http(s) URL, or null when it isn't one.
	 */
	protected function absolute( string $base, string $url ): ?string
	{
		try {
			$resolved = UriResolver::resolve( new Uri( $base ), new Uri( trim( $url ) ) );
		} catch ( MalformedUriException ) {
			return null;
		}

		return in_array( $resolved->getScheme(), [ 'http', 'https' ], true ) ? (string) $resolved : null;
	}

	/**
	 * Converts a page body to UTF-8 from the charset it declares.
	 *
	 * The charset comes from the `Content-Type` header, or else from a
	 * `<meta charset>` or `<meta http-equiv="Content-Type">` tag in the first
	 * 4 KB. A body with no charset, a UTF-8 one, or one PHP can't convert is
	 * returned as it is.
	 *
	 * @since 1.0.0
	 *
	 * @param  string  $body         The response body.
	 * @param  string  $contentType  The lowercased `Content-Type` header.
	 *
	 * @return string The body in UTF-8.
	 */
	protected function utf8Body( string $body, string $contentType ): string
	{
		$header = '/charset\s*=\s*["\']?\s*([A-Za-z0-9._:-]+)/i';
		$meta   = '/<meta[^>]+?charset\s*=\s*["\']?\s*([A-Za-z0-9._:-]+)/i';

		if ( 1 !== preg_match( $header, $contentType, $match ) && 1 !== preg_match( $meta, substr( $body, 0, 4096 ), $match ) ) {
			return $body;
		}

		$charset = strtolower( $match[1] );
		$charset = match ( $charset ) {
			'shift_jis', 'shift-jis', 'sjis', 'x-sjis', 'ms_kanji', 'windows-31j', 'cp932'                       => 'SJIS-win',
			'iso-8859-1', 'iso8859-1', 'latin1', 'l1', 'us-ascii', 'ascii', 'windows-1252', 'cp1252', 'x-cp1252' => 'Windows-1252',
			'euc-kr', 'ks_c_5601-1987', 'windows-949', 'cp949'                                                   => 'UHC',
			'gb2312', 'gbk', 'x-gbk', 'cp936', 'windows-936'                                                     => 'CP936',
			'euc-jp', 'x-euc-jp'                                                                                 => 'eucJP-win',
			'big5', 'big5-hkscs', 'x-x-big5'                                                                     => 'BIG-5',
			default                                                                                              => $charset,
		};

		if ( in_array( $charset, [ 'utf-8', 'utf8' ], true ) ) {
			return $body;
		}

		$known = array_map( 'strtolower', mb_list_encodings() );

		if ( ! in_array( strtolower( $charset ), $known, true ) ) {
			return $body;
		}

		return mb_convert_encoding( $body, 'UTF-8', $charset );
	}

	/**
	 * Collapses whitespace and drops invalid UTF-8.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $text  The text.
	 *
	 * @return string The text on one line, or an empty string.
	 */
	protected function clean( ?string $text ): string
	{
		if ( null === $text ) {
			return '';
		}

		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', mb_scrub( $text, 'UTF-8' ) ) );
	}

	/**
	 * Gets a cleaned value, or null when nothing is left.
	 *
	 * @since 1.0.0
	 *
	 * @param  string|null  $text  The text.
	 *
	 * @return string|null The text, or null.
	 */
	protected function nonEmpty( ?string $text ): ?string
	{
		$text = $this->clean( $text );

		return '' === $text ? null : $text;
	}
}
