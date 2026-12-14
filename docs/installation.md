---
title: Installation
menu_order: 20
---

# Installation

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13

## Install with Composer

```bash
composer require artisanpack-ui/social-media
```

The service provider registers itself through package discovery, and the migrations run with your application's own `php artisan migrate`.

## Publish the configuration

```bash
php artisan vendor:publish --tag=social-media-config
```

To customise the migrations, publish them too:

```bash
php artisan vendor:publish --tag=social-media-migrations
```

## Configuration

The package runs every job on the queue set by `SOCIAL_QUEUE_CONNECTION` and `SOCIAL_QUEUE`, falling back to your application's defaults. Every option is listed in the [configuration reference](reference.md#configuration).
