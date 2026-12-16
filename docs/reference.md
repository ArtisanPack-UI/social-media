---
title: Reference
menu_order: 85
meta_description: Lookup material for the social media package: configuration, commands, events, models and every public class.
---

# Reference

Lookup material for every part of the package that an app or a network driver can use. The guides show how these fit together; these pages list the whole surface.

The package fires no action or filter hooks and has no global helper functions. Apps extend it through its contracts, its events and the `SocialMedia` facade.

## Pages

- [Facade](reference/facade.md): the `SocialMedia` facade, the entry point to everything else.
- [Configuration](reference/configuration.md): every key in `config/social-media.php`.
- [Commands](reference/commands.md): the Artisan commands and how often to schedule them.
- [Events](reference/events.md): every event the package dispatches and its payload.
- [Models](reference/models.md): the Eloquent models, their columns and relationships, and the status enums.
- [Publishing](reference/publishing.md): the publisher, publishing settings and status, the publishing gate, exceptions and jobs.
- [Rendering and media](reference/rendering-and-media.md): the post renderer and the media resolver contract.
- [Accounts](reference/accounts.md): credential refresh, account health and revocation.
- [Networks](reference/networks.md): the network registry and the Mastodon, Bluesky and Tumblr classes.
- [Metrics](reference/metrics.md): the metrics aggregator, sync, settings and pruner.
- [Teardown](reference/teardown.md): the teardown service and the package's table names.
- [Network contracts](reference/network-contracts.md): the contracts, value objects, capabilities and exceptions for writing a network driver.
- [HTTP](reference/http.md): `SafeHttp`, the outbound guard for hosts an admin types in.
- [Testing](reference/testing.md): `FakeSocialNetwork` and the other testing utilities.
