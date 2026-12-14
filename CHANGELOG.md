# ArtisanPack UI Social Media Changelog

All notable changes to this package are documented here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Package skeleton: service provider, `config/social-media.php` with queue settings, automatic migration loading, and the `SocialMedia` facade.
- Testing utilities: `FakeSocialNetwork`, swapped in for any network key with `SocialMedia::fake()`. It records posts, threads and deletions; asserts on them, on scheduled posts and on double posts; scripts rejected, rate-limited, authentication and ambiguous failures for a chosen segment or operation; models each network's idempotency guarantee; and builds `ConnectedAccount`s so host connect flows can be tested without HTTP.
