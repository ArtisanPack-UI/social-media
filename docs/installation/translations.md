---
title: Translations
menu_order: 15
meta_description: The languages the package ships, how to override one of its strings, and which locale stored error and status messages use.
---

# Translations

Every message the package shows a person, such as a validation problem, a skip reason or a reconnect prompt, goes through Laravel's translator. The package ships JSON catalogues for these locales:

| Locale | Language |
|---|---|
| `en` | English |
| `es` | Spanish |
| `fr` | French |
| `de` | German |
| `pt_BR` | Portuguese (Brazil) |
| `ja` | Japanese |
| `zh_CN` | Chinese (Simplified) |
| `it` | Italian |
| `ar` | Arabic |

The catalogues other than English are machine translated and still waiting for a review by fluent speakers. If a string reads badly in your language, override it as shown below, and consider sending the fix upstream.

The catalogues are loaded automatically. A message uses whatever locale is active when it's created, which is `app.locale` unless your app changes it with `App::setLocale()`.

## Override a string

Publish the catalogues:

```bash
php artisan vendor:publish --tag=social-media-lang
```

This copies them to `lang/vendor/social-media/{locale}.json`. Those files are loaded after the package's own, so any key you keep there wins. You can delete every key you don't want to change and keep only your overrides:

```json
{
    "The account is disconnected.": "This account was disconnected. Connect it again to keep posting."
}
```

The keys are the English strings. Your application's own `lang/{locale}.json` is loaded last, so a key there wins over both.

## Stored messages use the job's locale

Some messages are translated once and saved, not translated each time they're shown:

- `SocialPostTarget::$error`: why a target failed or was skipped.
- `SocialAccount::$status_message`: why an account needs attention, such as a reconnect.

These are written by queued jobs, so they use the locale that was active in the queue worker when the job ran, normally `app.locale`. They can't be translated again later. If your users choose their own language, either:

- set the worker's locale to the language your admins share, or
- show your own text instead, keyed on the stable codes: `SocialPostTarget::$error_kind` for failures, `SocialAccount::$status` for accounts, and `Violation::$code` for content problems (see the [network contracts reference](../reference/network-contracts.md#violation)).

Messages the package returns at the time you call it, such as the `Violation` messages from `SocialMedia::validator()` and the drafts from `SocialMedia::renderer()`, use the locale active during your request, so they follow each user's language.
