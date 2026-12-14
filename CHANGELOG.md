# ArtisanPack UI Social Media Changelog

All notable changes to this package are documented here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Package skeleton: service provider, `config/social-media.php` with queue settings, automatic migration loading, and the `SocialMedia` facade.
- `SocialPublisher` (`SocialMedia::publisher()`), the single owner of post, target and segment status transitions: `publishNow()`, `schedule()`, `reschedule()`, `hold()`, `release()`, `cancel()`, `retryTarget()` and `duplicate()` for hosts, plus the claim, skip, fail, segment and roll-up transitions the publish jobs use. Every transition is a compare-and-set, illegal ones throw `IllegalTransitionException`, publish-now always queues, and the post, target and segment events fire after commit. New `social-media.publishing` settings: `grace_minutes`, `stale_minutes`, `max_attempts`, `backoff_seconds` and `max_rate_limit_wait_minutes`.
- Testing utilities: `FakeSocialNetwork`, swapped in for any network key with `SocialMedia::fake()`. It records posts, threads and deletions; asserts on them, on scheduled posts and on double posts; scripts rejected, rate-limited, authentication and ambiguous failures for a chosen segment or operation; models each network's idempotency guarantee; and builds `ConnectedAccount`s so host connect flows can be tested without HTTP.
