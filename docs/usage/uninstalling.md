---
title: Uninstalling
menu_order: 110
meta_description: Revoke connected accounts' access, drop the package's tables and remove the package cleanly.
---

# Uninstalling

Removing the package takes two steps: run `social-media:teardown` while the package is still installed, then remove it with Composer. Teardown revokes the access your app was given, drops the package's tables and forgets their migrations, so nothing is left behind and a later reinstall starts fresh.

## Before you start

- **Put the app in maintenance mode and stop the queue workers.** Teardown doesn't lock out a reconnect or token refresh that runs at the same time, and credentials saved meanwhile would be dropped without being revoked.
- **Don't revoke from a copy of production.** On a staging or local copy of a production database, revoking would end the live site's sessions. Pass `--skip-revoke` there, or keep the [publishing gate](../installation/publishing-gate.md) closed, which stops revocation too.

```bash
php artisan down
```

Then stop the workers the way you run them, such as `php artisan horizon:terminate` or stopping your Supervisor programs.

## Run the teardown

```bash
php artisan social-media:teardown
```

Before asking for confirmation, the command says how many accounts it holds and whether their credentials will be revoked. It then:

1. **Revokes credentials** where the network allows it, best effort. Mastodon tokens are revoked with the stored app credentials and Bluesky sessions are deleted. Accounts sharing one grant are revoked once. A network that can't be reached is reported, and teardown carries on.
2. **Drops the package's tables**, children first.
3. **Deletes the package's rows from the `migrations` table**, so a later `migrate` would create the tables again.

| Option | Effect |
|---|---|
| `--force` | Runs without asking for confirmation, for scripts and deploys. |
| `--skip-revoke` | Drops the tables without revoking any credentials. |

When it finishes, read the warnings. They list the access that may still be live:

- **Tumblr** has no revoke endpoint. The user removes the app under Tumblr's account settings.
- **Bluesky app passwords** stay valid after the session ends. The user deletes the app password in Bluesky's settings.
- Accounts whose credentials can't be decrypted, or whose network is no longer registered, are skipped.
- Accounts the network failed to revoke are listed with the network's message.

While the publishing gate is closed, nothing is revoked and the tables are still dropped. The gate is read once, before the confirmation, so the whole run follows that answer.

## Delete published migrations

If you published the migrations with `vendor:publish --tag=social-media-migrations`, the command lists the copies in `database/migrations`. Delete them before removing the package. Their `migrations` rows are gone, so the next `migrate` would run them and fail on the package classes they use.

## Remove the package

```bash
composer remove artisanpack-ui/social-media
```

Then remove the package's entries from your scheduler (`social-media:publish-due`, `social-media:sync-metrics`, `social-media:prune-metrics`, `social-media:refresh-accounts`), any listeners for its events, your `config/social-media.php` if you published it, and the `SOCIAL_*` variables in `.env`. Bring the app back up with `php artisan up` and restart your workers.

## Running the steps from code

The `Teardown` service does the same work for an uninstall flow of your own, such as a plugin manager. `run()` does every step and returns a `TeardownReport`:

```php
use ArtisanPackUI\SocialMedia\Database\Teardown;

$report = app( Teardown::class )->run();

foreach ( $report->publishedMigrations as $path ) {
	// Ask the admin to delete $path before removing the package.
}
```

To show the revocation results before any table is dropped, run the steps yourself, in this order:

```php
$teardown = app( Teardown::class );

$revocation = $teardown->revoke();
$dropped    = $teardown->dropTables();
$forgotten  = $teardown->forgetMigrations();
$published  = $teardown->publishedMigrations();
```

The [teardown reference](../reference/teardown.md) lists every method and the report's fields, and the [accounts reference](../reference/accounts.md) covers `RevocationReport`.
