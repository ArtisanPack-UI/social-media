---
title: Installation
menu_order: 20
meta_description: Install the package, run its migrations, publish its config, and set up the queue, scheduler, media resolver and publishing gate.
---

# Installation

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13
- A queue worker. Every send, retry, metrics sync and account check runs as a queued job.
- The Laravel scheduler, running `schedule:run` every minute.
- The curl extension. Requests to hosts an admin types in, such as a Mastodon instance, are pinned to the checked IP address through curl, and without it those hosts are refused.
- Imagick or GD, to post images. Imagick is used when it's installed.
- A cache store with atomic locks that every server shares, such as `redis` or `database`.

The `intl` extension is optional. When it's loaded, the package uses it to count characters and to convert international domain names. The `exif` extension is optional too: with it, JPEGs taken sideways are rotated upright before upload.

Composer requires `ext-curl`, and suggests `ext-imagick`, `ext-gd`, `ext-intl` and `ext-exif`.

## Install with Composer

```bash
composer require artisanpack-ui/social-media
php artisan migrate
```

The service provider registers itself through package discovery, and the six `social_media_*` tables are created by your application's own `migrate`.

## Publish the configuration

```bash
php artisan vendor:publish --tag=social-media-config
```

This copies `config/social-media.php` into your application. You only need it to change a setting that has no environment variable.

To customize the migrations, publish them too:

```bash
php artisan vendor:publish --tag=social-media-migrations
```

To override any of the package's translated strings, publish its language files. See [Translations](installation/translations.md).

```bash
php artisan vendor:publish --tag=social-media-lang
```

## Set up the package

Each of these pages covers one part of the setup:

- [Configuration](installation/configuration.md): the settings you're most likely to change, and the environment variables for them.
- [Translations](installation/translations.md): the shipped languages, how to override a string, and which locale stored messages use.
- [Queue and scheduler](installation/queue-and-scheduler.md): the worker, the cache store, the four scheduled commands and how to check they're running. Scheduled posts don't go out without these.
- [Media resolver](installation/media-resolver.md): connect the package to your media library so posts can carry images.
- [Publishing gate](installation/publishing-gate.md): stop a staging or cloned copy of your site from posting to real accounts.
