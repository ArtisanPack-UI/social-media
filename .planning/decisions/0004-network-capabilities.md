# 0004: NetworkCapabilities, character counting and shared test vectors

**Status:** Proposed · **Issue:** #4 · **Date:** 2026-12-13
**Source plan:** `plans/plugins/07-social-media-manager.md` in the Keystone repo, §3, §10.2
**Builds on:** [0001: Public contracts](0001-public-contracts.md)

This record defines the data a host's composer reads, instead of hard-coding network limits, and the counting rules a host's JavaScript must mirror exactly. Every limit was checked against primary sources on 2026-12-13 (see [Sources](#sources)). Where a source is silent, the value is marked *unverified* and set to the conservative choice.

## Principles

- **Counting is a rule, not a number.** Each network has a named counter. The counter defines the text that is actually sent, the unit it counts in and any substitutions. A host mirrors the counter, not just the limit.
- **The server is authoritative.** `NetworkCapabilities` and the validator run on the server at compose time and again when the post is sent (0003). If a host's JavaScript disagrees with the server in some edge case, the server's answer wins, and the composer shows the server's violation.
- **Limits are data.** Nothing outside a network's driver branches on the network key. New flags and limits are added as new keys, never by changing existing ones.
- **Image limits are targets, not rejections.** Byte and pixel ceilings tell `ImagePreparer` (#13) what to aim for. A media violation is reported only when the image can't be brought under them.

## The object

`ArtisanPackUI\SocialMedia\Networks\NetworkCapabilities` is a `final readonly` value object. Hosts get it from `NetworkDriver::capabilities( ?SocialAccount $account = null )` (0001).

```php
final readonly class NetworkCapabilities implements JsonSerializable
{
	public function __construct(
		public string $network,
		public TextLimits $text,
		public MediaLimits $media,
		public LinkBehavior $link,
		/** @var list<string> */
		public array $features,
	) {}

	public function measure( string $text ): int;

	/** @return list<Violation> */
	public function validateText( string $text, bool $hasMedia ): array;

	public function supports( string $feature ): bool;

	public function toArray(): array;

	public static function fromArray( array $data ): self;
}
```

| Part | Fields |
|---|---|
| `TextLimits` | `counter: string` (`mastodon`, `bluesky` or `tumblr`), `unit: TextUnit`, `maxLength: ?int` (`null` means no practical limit), `maxBytes: ?int`, `maxBlockLength: ?int` (a per-paragraph limit), `urlLength: ?int` (fixed URL weight), `emptyAllowedWithMedia: bool` |
| `MediaLimits` | `maxItems: int`, `images: ImageLimits`, `altText: AltTextLimits` |
| `ImageLimits` | `mimeTypes: list<string>`, `maxBytes: int`, `maxPixels: ?int`, `maxDimension: ?int` (per side), `gifMaxBytes: ?int`, `gifMaxPixels: ?int` |
| `AltTextLimits` | `maxLength: int`, `unit: TextUnit` |
| `LinkBehavior` | Enum. `Unfurled`: the network builds its own preview from the URL in the text, and the package sends nothing extra. `Card`: the package builds the card from `link_preview`. `Block`: a native link block. |
| `TextUnit` | Enum: `Graphemes` (UAX #29 extended grapheme clusters), `CodePoints`, `Utf16` or `Utf8Bytes` |
| `features` | Strings: `threads`, `alt_text`, `link_card_with_media`, `empty_text_with_media` |

**Extending it.** Later flags join `features`: `image_required`, `first_comment` and `video` are planned (plan §11, and v1.1 for video). Later limit groups are added as new nullable properties that serialize as new keys, so v1.1 adds `media.video: ?VideoLimits`. The `v` key in the serialized form (below) goes up only if an existing key changes meaning, which this rule is there to prevent.

**Threads.** `supports( 'threads' )` must agree with the client implementing `SupportsThreads` (0001). A test in #7 asserts that the two agree for every registered driver.

## v1.0 values

| | Mastodon (stock instance, or the instance's own values) | Bluesky | Tumblr |
|---|---|---|---|
| Counter / unit | `mastodon` / graphemes | `bluesky` / graphemes | `tumblr` / code points |
| `maxLength` | 500, or the instance's `max_characters` | 300 | `null` (a 1 MB post ceiling) |
| `maxBytes` | — | 3000 (UTF-8) | — |
| `maxBlockLength` | — | — | 4096 per text block (paragraph) |
| `urlLength` | 23, or `characters_reserved_per_url` | — (see the counter) | — |
| Empty text with media | yes | yes | yes |
| `maxItems` | 4, or `max_media_attachments` | 4 | 30 |
| Image types | jpeg, png, gif, webp (the instance list, filtered to images) | jpeg, png, webp, gif | jpeg, png, webp, gif |
| Image `maxBytes` | 16 MiB (16,777,216), or `image_size_limit` | 2,000,000 | 10 MB (*unverified* for the API: the help pages say 20 MB, and the legacy API docs say 10 MB) |
| `maxPixels` | 33,177,600, or `image_matrix_limit` | — (none in the lexicon or server) | 100,000,000 |
| `maxDimension` | — | 4000 (the official app's client-side ceiling, used as the `ImagePreparer` target) | 10,000 |
| GIF limits | 921,600 px (not exposed by the API, so applied as a constant) | — | 5 MB (the help page's limit for compressed GIFs) |
| Alt text | 1500, or the instance's `description_limit` / code points | 2000 / UTF-16 (the official app's cap; the lexicon has none) | 4096 / code points |
| Link | `Unfurled` | `Card`, but **never alongside images** | `Block` |
| Threads | yes | yes | no |

### Mastodon per-instance values

At connect time and on every daily health check (#18), the client reads `GET /api/v2/instance`. It falls back to `GET /api/v1/instance` on servers older than 4.0. It caches these fields in the account's `metadata.instance_limits`:

- `configuration.statuses.max_characters`
- `configuration.statuses.characters_reserved_per_url`
- `configuration.statuses.max_media_attachments`
- `configuration.media_attachments.image_size_limit`
- `configuration.media_attachments.image_matrix_limit`
- `configuration.media_attachments.supported_mime_types`, filtered to `image/*`
- `configuration.media_attachments.description_limit`

`capabilities( $account )` overlays the cached values on the stock defaults. Any field missing from the cache keeps its stock default.

**The stock alt-text default is 1500, not 10,000.** Mastodon 5.0 raised the limit to 10,000. But `description_limit` was only added to the API in 4.4, and servers before 5.0 cap alt text at 1500. When the field is absent, the safe assumption is the old limit. `capabilities( null )` (no account yet) returns the stock defaults, including the 1500.

Image types are taken from the instance list, never assumed. Mastodon 5.0 stopped accepting HEIC, HEIF and AVIF, which 4.x accepted and converted.

## Counters

`measure()` returns the length in the counter's unit, for display. `validateText()` applies every text limit, including the ones `measure()` doesn't show: Bluesky's byte limit and Tumblr's per-block limit.

### `mastodon`

This mirrors `StatusLengthValidator` (Mastodon 5.0):

1. Replace every URL that has an `http://` or `https://` scheme with `urlLength` characters. Bare domains such as `example.com` are **not** URLs here, and count literally.
2. Replace every mention `@user@domain` with `@user`.
3. Count extended grapheme clusters.

Hashtags and `:shortcode:` emoji count literally. Mastodon also counts the content warning, but the package never sends one in v1.0.

Mastodon finds URLs with the `uts58` extractor. The package's URL pattern approximates it, and the test vectors pin the edge cases the package commits to. The server stays authoritative for anything outside them.

### `bluesky`

Bluesky counts the text that is **sent**. The package sends the same text the official app does: it shortens every detected link in the text and keeps the full URL in the link facet.

1. Detect links the way `@atproto/api` `RichText.detectFacets()` does. That includes bare domains with a valid top-level domain.
2. Shorten each `http`/`https` link with the official app's `toShortUrl` rule:
   - drop the scheme, giving `host + path`
   - if the path is longer than 15 characters, use `host + path[0..13] + "..."`
3. Count extended grapheme clusters of the result (maximum 300), and check its UTF-8 bytes (maximum 3000).

The client (#16) sends exactly this shortened text and computes the facet byte offsets on it. The counter and the sender share one implementation, so they can't drift apart.

**Link cards and images.** A Bluesky post has exactly one embed. When a target has images, it gets no link card: the link stays as a clickable facet in the text, and the per-network preview shows it that way. `features` omits `link_card_with_media` for Bluesky.

### `tumblr`

The package sends one NPF text block per line of the body, splitting on newlines. Tumblr limits each text block to 4096 Unicode **code points**, and the whole post to about 1 MB.

- `measure()` returns the code points of the whole text.
- `validateText()` reports any single line over `maxBlockLength`, with the line number.

There's no overall length limit to show a countdown for, so a host composer shows a plain count, not "n remaining."

### Units outside the counters

| `TextUnit` | PHP | JavaScript |
|---|---|---|
| `Graphemes` | `preg_match_all( '/\X/u', $text )` | `[ ...new Intl.Segmenter().segment( text ) ].length` |
| `CodePoints` | `mb_strlen( $text, 'UTF-8' )` | `[ ...text ].length` |
| `Utf16` | `strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2` | `text.length` |
| `Utf8Bytes` | `strlen( $text )` | `new TextEncoder().encode( text ).length` |

Grapheme counting deliberately uses PCRE's `\X`, not `grapheme_strlen()`, so the package doesn't require the `intl` extension. PCRE2 and browser ICU can be on different Unicode versions. The test vectors therefore avoid characters newer than Unicode 15.0, where the two are known to agree.

## Validation

`validateText()`, and the media validation that #7 and #13 build alongside it, return `list<Violation>`:

```php
final readonly class Violation
{
	public function __construct(
		public string $code,
		public string $message,     // Translated and ready to display.
		public ?int $segment = null, // Segment position, when the violation belongs to one.
		public ?int $index = null,   // Media index or Tumblr line number.
		public ?int $limit = null,
		public ?int $actual = null,
	) {}
}
```

The codes are stable strings that a host can switch on:

- `text_too_long`, `text_too_many_bytes`, `text_block_too_long`, `text_empty`
- `too_many_media`, `media_type_unsupported`, `media_too_large` (still too large after `ImagePreparer`), `alt_text_too_long`
- `media_not_found` (the resolver returned `null`) and `media_resolver_missing` (no resolver configured, or the config names something that isn't one), added by #13
- `thread_unsupported`
- `link_card_dropped`: informational only. It never blocks a post and is never a reason to skip a target.

A target with any violation other than `link_card_dropped` is blocked at compose time and `skipped` at send time (0003).

## Serialized form

`toArray()` and `jsonSerialize()` produce the same stable, snake_case structure, so a host can ship it to its frontend as is:

```json
{
	"v": 1,
	"network": "bluesky",
	"text": {
		"counter": "bluesky",
		"unit": "graphemes",
		"max_length": 300,
		"max_bytes": 3000,
		"max_block_length": null,
		"url_length": null,
		"empty_allowed_with_media": true
	},
	"media": {
		"max_items": 4,
		"images": {
			"mime_types": [ "image/jpeg", "image/png", "image/webp", "image/gif" ],
			"max_bytes": 2000000,
			"max_pixels": null,
			"max_dimension": 4000,
			"gif_max_bytes": null,
			"gif_max_pixels": null
		},
		"alt_text": { "max_length": 2000, "unit": "utf16" }
	},
	"link": "card",
	"features": [ "threads", "alt_text", "empty_text_with_media" ]
}
```

`fromArray()` round-trips this. Unknown keys are ignored, so an older host frontend keeps working when a newer package adds keys.

## Test vectors

The package ships the vectors at `resources/test-vectors/text-measure.json`. They live in `resources/` rather than `tests/` so a host can read them from `vendor/artisanpack-ui/social-media/` in its own JavaScript test suite.

```json
{
	"v": 1,
	"unicode": "15.0",
	"cases": [
		{
			"id": "mastodon-url-weight",
			"network": "mastodon",
			"overrides": { "url_length": 23 },
			"input": "Read this: https://example.com/a/very/long/path?with=query",
			"expected": { "length": 34, "violations": [] },
			"note": "Any http(s) URL counts as url_length."
		},
		{
			"id": "bluesky-link-shortened",
			"network": "bluesky",
			"input": "New post https://example.com/blog/2026/12/a-long-slug",
			"expected": {
				"length": 36,
				"bytes": 36,
				"sent_text": "New post example.com/blog/2026/12...",
				"violations": []
			}
		}
	]
}
```

Each case has:

- `id`: unique and stable
- `network`
- `input`. Non-ASCII characters may be written as `\u` escapes so a reviewer can see them.
- optional `overrides`, the same keys as `text` in the serialized form, for per-instance limits
- `expected.length`: what `measure()` returns
- `expected.violations`: the violation codes, in order
- `expected.bytes` and `expected.sent_text`, where the counter changes the text that's sent (Bluesky)
- an optional `note`

Required coverage, built in #7:

- **Every counter:** empty text, ASCII only, multi-code-point emoji (family, flags, skin tones), combining marks, and right-to-left text
- **Mastodon:** http and https URLs, a bare domain counted literally, local and remote mentions, a hashtag, `:shortcode:`, and a non-default `url_length` override
- **Bluesky:** a short link kept whole, a long link shortened, a bare domain, and text that passes the grapheme limit but fails the byte limit
- **Tumblr:** a 4096-code-point line that passes, a 4097-code-point line that fails, and multi-line text with exactly one line over the limit

The package's own test suite runs every case through `measure()` and `validateText()`. A host's JavaScript suite runs the same file. When a counter's behavior changes, its vectors change in the same pull request.

## Changes to other records and issues

- **Plan §10.2 says Bluesky blobs are about 1 MB.** They're now 2,000,000 bytes. Link-card thumbnails are still 1,000,000.
- **0001.** A duplicate Bluesky rkey almost certainly comes back as a generic 500, so it's classified as ambiguous. The `getRecord` check before a re-send is therefore required, not just an optimization.
- **#7:** implement this record, including the `supports( 'threads' )` versus `SupportsThreads` check and the vector suite.
- **#13:** the `ImagePreparer` targets come from `ImageLimits`, including the GIF limits. Bluesky's ceiling is 4000 px per side and 2 MB.
- **#15:** cache the instance limits, with the v1 fallback. Use `description_limit` when present, and 1500 otherwise. Never assume HEIC support.
- **#16:** link shortening shared with the counter. No link card when the target has images. Alt text capped at 2000 UTF-16 units.
- **#17:**
  - one NPF text block per line
  - `403` codes `8023` (daily posts) and `8004` (daily media), as well as `429`, map to `RateLimitedException`
  - no PKCE and no revoke endpoint are documented
  - treat `expires_in` as variable (2520 seconds in the docs example)
- **#22:** `PostRenderer` measures its output with these counters.

## Sources

All checked on 2026-12-13.

**Mastodon** (`main`, 5.1.0-dev, and release v5.0.1):

- `app/validators/status_length_validator.rb`: grapheme counting, the URL and mention rewrites, `MAX_CHARS = 500`
- `app/lib/extractor.rb` and the `uts58` gem: only `https?://` URLs are matched
- `app/serializers/rest/instance_serializer.rb` and `content/en/entities/Instance.md` (docs): the instance field paths. `description_limit` was added in 4.4.
- `app/models/media_attachment.rb`:
  - `IMAGE_LIMIT = 16.megabytes`
  - `MAX_DESCRIPTION_LENGTH = 10_000` (1_500 through v4.5.0)
  - `IMAGE_MIME_TYPES`, with HEIC, HEIF and AVIF disabled
  - `GIF_MATRIX_LIMIT = 921_600`
- `app/models/concerns/attachmentable.rb`: `MAX_MATRIX_LIMIT = 33_177_600`
- `app/models/status.rb`: `MEDIA_ATTACHMENTS_LIMIT = 4`
- `app/services/post_status_service.rb` and `content/en/methods/statuses.md`: idempotency keys are kept for 3600 seconds, per account

**Bluesky** (`bluesky-social/atproto` and `bluesky-social/social-app`, `main`):

- `packages/api/lexicons/app/bsky/feed/post.json`: `text` has `maxLength` 3000 (UTF-8 bytes, per `packages/lexicon/src/validators/primitives.ts`) and `maxGraphemes` 300. The record key is `tid`.
- `packages/api/lexicons/app/bsky/embed/images.json`: at most 4 images, a 2,000,000-byte `maxSize`, and no length limit on `alt`
- `packages/api/lexicons/app/bsky/embed/external.json`: a 1,000,000-byte limit on `thumb`
- `packages/api/src/rich-text/unicode.ts`: `graphemeLen`, using `Intl.Segmenter` with a `unicode-segmenter` fallback
- social-app:
  - `src/lib/strings/rich-text-manip.ts` (`shortenLinks`)
  - `src/lib/strings/url-helpers.ts` (`toShortUrl`)
  - `src/view/com/composer/state/composer.ts` (counts the shortened text)
  - `src/lib/constants.ts` (`MAX_ALT_TEXT = 2000`, `maxDimension: 4000`)
- `packages/repo/src/mst/mst.ts`: a duplicate key throws a plain `Error`, which `createRecord` doesn't map

**Tumblr** (`tumblr/docs`, `master`):

- `npf-spec.md`, Post Content Limits:
  - 4096 code points per text block
  - a 1 MB post ceiling
  - 30 image blocks per post and 10 link blocks
  - `alt_text` up to 4096
- `api.md`:
  - OAuth2: no PKCE parameters; `client_secret` on both the code and refresh grants; `offline_access` for a refresh token; `expires_in` 2520 in the example
  - rate limits: 250 posts and 250 images per day, per user; error codes `403.8023` and `403.8004` as well as `429`
  - the multipart upload layout
- Help pages `image-gif-troubleshooting` and `adding-creating-gifs`: 20 MB JPEG, PNG and WebP images; a maximum of 10,000 px per side and 100 megapixels; GIFs up to 10 MB, or 5 MB compressed
