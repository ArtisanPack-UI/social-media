# ArtisanPack UI Social Media

A social media publishing engine for Laravel. It connects Mastodon, Bluesky and Tumblr accounts, publishes and schedules posts and threads, and keeps follower and post metrics in local tables.

## Installation

```bash
composer require artisanpack-ui/social-media
```

The package loads its migrations automatically. To publish the configuration file:

```bash
php artisan vendor:publish --tag=social-media-config
```

## Documentation

Full documentation lives in [`docs/`](docs/home.md) and on [docs.artisanpackui.dev](https://docs.artisanpackui.dev).

## Contributing

As an open source project, this package is open to contributions from anyone. Please [read through the contributing guidelines](CONTRIBUTING.md) to learn more about how you can contribute to this project.
