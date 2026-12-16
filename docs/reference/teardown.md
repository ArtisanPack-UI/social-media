---
title: Teardown
menu_order: 110
meta_description: The Teardown service, TeardownReport and the Tables constants used when uninstalling the social media package.
---

# Teardown

The classes that remove the package's data before it's uninstalled, and the constants that name its tables. They live in the `ArtisanPackUI\SocialMedia\Database` namespace. [Uninstalling](../usage/uninstalling.md) walks through the whole process, and the `social-media:teardown` command is in the [commands reference](commands.md).

## `Teardown`

`ArtisanPackUI\SocialMedia\Database\Teardown`

Removes the package's data for an app that's uninstalling it. `run()` revokes every account's credentials, best effort, then drops the package's tables children first, then deletes the package's rows from the `migrations` table so a later `migrate` creates the tables again. Running it twice does nothing more.

Run it with queue workers stopped and the app in maintenance mode. It doesn't lock out a reconnect or token refresh that saves new credentials while it runs, and those would be dropped without being revoked.

**Since:** 1.0.0

| Method | Returns | Description |
|---|---|---|
| `__construct( AccountRevoker $revoker )` | | Resolve it from the container. |
| `run( bool $revoke = true )` | `TeardownReport` | Revokes credentials (unless `$revoke` is false), drops the tables and forgets the migrations. |
| `revoke()` | `RevocationReport\|null` | Revokes every account's credentials, the first step of `run()`. Null when there's no accounts table. |
| `dropTables()` | `list<string>` | Drops every package table that exists, in `Tables::all()` order. Returns the tables dropped. |
| `forgetMigrations()` | `list<string>` | Deletes the package's rows from the `migrations` table on the default connection. Returns the migration names deleted. |
| `publishedMigrations( ?string $directory = null )` | `list<string>` | Paths of published copies of the package's migrations in `$directory` (default `database_path( 'migrations' )`). |
| `static migrationNames()` | `list<string>` | The package's migration file names without the `.php` extension or date prefix. |

Revocation goes through `AccountRevoker`, which skips every revoke while the [publishing gate](../installation/publishing-gate.md) is closed. See the [accounts reference](accounts.md) for `AccountRevoker` and `RevocationReport`.

### `run()`

| Parameter | Type | Description |
|---|---|---|
| `$revoke` | `bool` | Whether to revoke credentials before dropping the tables. Pass false on a copy of a production database. |

**Returns:** `TeardownReport`, what was done.

**Since:** 1.0.0

```php
use ArtisanPackUI\SocialMedia\Database\Teardown;

$report = app( Teardown::class )->run( revoke: false );
```

### `revoke()`

Revokes every account's credentials. Call it yourself, followed by `dropTables()`, `forgetMigrations()` and `publishedMigrations()`, to show which accounts still need attention before any table is dropped, even if a later step fails.

**Returns:** `RevocationReport|null`, or null when there's no accounts table.

**Since:** 1.0.0

### `publishedMigrations()`

Finds copies of the package's migrations published with `vendor:publish --tag=social-media-migrations`. Migration rows are matched by file name with any date prefix, so `forgetMigrations()` deletes the rows for these copies too. Once the package is removed, the next `migrate` would run the copies and fail on the missing package classes, so they must be deleted first.

| Parameter | Type | Description |
|---|---|---|
| `$directory` | `string\|null` | The folder to search, or null for `database_path( 'migrations' )`. |

**Returns:** `list<string>`, the files' paths.

**Since:** 1.0.0

## `TeardownReport`

`ArtisanPackUI\SocialMedia\Database\TeardownReport`, a `final readonly` value object returned by `Teardown::run()`.

**Since:** 1.0.0

| Property | Type | Description |
|---|---|---|
| `$revocation` | `RevocationReport\|null` | The revocation, or null when it wasn't attempted (`$revoke` was false, or there was no accounts table). |
| `$droppedTables` | `list<string>` | The tables that existed and were dropped, in drop order. |
| `$forgottenMigrations` | `list<string>` | The `migrations` rows deleted. |
| `$publishedMigrations` | `list<string>` | Paths of published copies of the migrations, which must be deleted before the package is removed. |

## `Tables`

`ArtisanPackUI\SocialMedia\Database\Tables`

The names of the package's tables. The models read their table names from these constants, and nothing else in the package hard-codes one. Use them in your own queries, joins or reports.

**Since:** 1.0.0

| Constant | Value | Holds |
|---|---|---|
| `ACCOUNTS` | `'social_media_accounts'` | Connected network accounts. |
| `POSTS` | `'social_media_posts'` | Posts: one per piece of content shared to one or more accounts. |
| `POST_TARGETS` | `'social_media_post_targets'` | Post targets: one per account a post is shared to. |
| `POST_SEGMENTS` | `'social_media_post_segments'` | Post segments: one per network post, so a thread has several. |
| `ACCOUNT_METRICS` | `'social_media_account_metrics'` | Daily account metric snapshots. |
| `TARGET_METRICS` | `'social_media_target_metrics'` | The latest metrics per published target. |

| Method | Returns | Description |
|---|---|---|
| `static all()` | `list<string>` | Every package table in drop order, children first: target metrics, account metrics, segments, targets, posts, accounts. |

```php
use ArtisanPackUI\SocialMedia\Database\Tables;
use Illuminate\Support\Facades\Schema;

$installed = Schema::hasTable( Tables::ACCOUNTS );
```
