---
title: Rendering Drafts
menu_order: 60
meta_description: Turn a template and variables into a draft for each network, measured against its limits, before you create the post.
---

# Rendering Drafts

The post renderer turns a template such as `{title} {url}` and your variables into a draft for each account or network. Each draft is measured and checked against its network's limits, so a composer can show a character count and any problems before the post is saved.

## Render a draft per account

`SocialMedia::renderer()` returns the `PostRenderer`. Pass the accounts you're posting to and the variables:

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Models\SocialAccount;

$accounts = SocialAccount::whereIn( 'id', $selectedIds )->get();

$drafts = SocialMedia::renderer()->render( $accounts, [
	'title'   => $article->title,
	'url'     => route( 'articles.show', $article ),
	'excerpt' => $article->excerpt,
] );

foreach ( $drafts as $draft ) {
	$draft->account;    // The SocialAccount.
	$draft->text;       // The draft text.
	$draft->length;     // Measured the network's way.
	$draft->isBlocked(); // Whether a violation stops it being sent.
}
```

Drafts come back in the order of the targets. Each one is a `RenderedDraft` with:

| Property | Description |
|---|---|
| `network` | The network key, such as `bluesky`. |
| `account` | The account, or null when you rendered for a network key. |
| `capabilities` | The limits the draft was measured against. |
| `template` | The template that was used. |
| `text` | The draft text, after your filters. |
| `sentText` | The text the network client would send. On Bluesky, long links are shortened. |
| `length` | The length, counted the way the network counts it. |
| `violations` | Every limit the draft breaks, as `Violation` objects. |

Pass the text to `addTarget()` to [create the post](publishing-posts.md#create-a-post):

```php
use ArtisanPackUI\SocialMedia\Models\SocialPost;

$post = SocialPost::create( [
	'source_type' => 'article',
	'source_id'   => (string) $article->id,
] );

foreach ( $drafts as $draft ) {
	$post->addTarget( $draft->account, $draft->text, link: route( 'articles.show', $article ) );
}
```

Rendering for an account uses that account's own limits, such as its Mastodon server's character limit. To preview before any account is chosen, pass network keys instead, which use the network's default limits:

```php
$drafts = SocialMedia::renderer()->render( [ 'mastodon', 'bluesky', 'tumblr' ], $variables );
```

`renderFor()` renders a single account or network key and returns one draft.

## Variables

`{title}`, `{url}`, `{excerpt}` and `{site}` are always available. A missing one renders as empty, and `{site}` defaults to your `app.name`. You can pass any other variable too:

```php
SocialMedia::renderer()->render( $accounts, [
	'title'  => $episode->title,
	'url'    => $episode->url,
	'guest'  => $episode->guest_name,
], template: 'New episode with {guest}: {title} {url}' );
```

Variable names are lowercase letters, digits and underscores, starting with a letter. Values may be strings, numbers, `Stringable` objects or null. A placeholder with no matching variable, such as `{unknown}`, is left in the text as written.

An empty variable doesn't leave a gap. The spaces around it collapse to one, a line it leaves blank is dropped, and the draft is trimmed. So `{title}` + blank line + `{excerpt}` + blank line + `{url}` with no excerpt gives the title, one blank line and the URL.

## Templates

The renderer picks each network's template in this order:

1. The call's `$templates[ $network ]`.
2. The call's `$template`.
3. `social-media.templates.networks.{network}` in the config.
4. `social-media.templates.default` in the config, which is `{title} {url}` unless you change it.

```php
SocialMedia::renderer()->render(
	$accounts,
	$variables,
	template: '{title} {url}',
	templates: [
		'tumblr' => '{title}' . PHP_EOL . PHP_EOL . '{excerpt}' . PHP_EOL . PHP_EOL . '{url}',
	],
);
```

To set them once for the whole app, use the config. See [Configuration](../installation/configuration.md).

## Posts with images

Some networks accept a post with images and no text. Pass `hasMedia: true` so an empty draft isn't reported as `text_empty` on those networks:

```php
$drafts = SocialMedia::renderer()->render( $accounts, $variables, hasMedia: true );
```

## Filters

A filter changes every draft after the template is filled in and before it's measured. Register filters once, in a service provider's `boot()` method. They run in the order they were added.

```php
use ArtisanPackUI\SocialMedia\Facades\SocialMedia;
use ArtisanPackUI\SocialMedia\Rendering\RenderContext;

public function boot(): void
{
	SocialMedia::renderer()->filter( function ( string $text, RenderContext $context ): string {
		if ( 'bluesky' === $context->network ) {
			return $text . ' #sourdough';
		}

		return $text;
	} );
}
```

A filter receives the text and a `RenderContext` with the `network`, the `account` (or null), the `capabilities`, the `template` and the `variables`, and must return a string. `forgetFilters()` removes them all, which is useful in tests.

## Drafts over a limit

The renderer never shortens a draft. A draft that is too long keeps its full text and reports a `text_too_long` violation, so the user decides what to cut:

```php
foreach ( $draft->violations as $violation ) {
	echo $violation->message; // "The text is 342 characters long. The limit is 300."
}
```

## Sending drafts to a frontend

`RenderedDraft` is JSON-serializable. `toArray()` gives the network, account id, template, text, sent text, length, the network's maximum length and the violations:

```php
return response()->json( [
	'drafts' => SocialMedia::renderer()->render( $accounts, $variables ),
] );
```

Bytes that aren't valid UTF-8 are replaced with U+FFFD in the array, so a draft blocked by `invalid_encoding` still encodes. The object's properties keep the raw text.

> **Note:** A draft's `text` and `sent_text` are plain text built from your variables, which often come from users or another system. Show them with `x-text` or `textContent`, or bind them to a `<textarea>`, never with `x-html` or `innerHTML`. In Blade, print them with `{{ }}`, never `{!! !!}`. The same goes for every string the package returns, including violation messages.

Every renderer method is listed in the [rendering and media reference](../reference/rendering-and-media.md#postrenderer).
