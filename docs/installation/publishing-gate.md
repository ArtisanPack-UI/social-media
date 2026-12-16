---
title: Publishing Gate
menu_order: 40
meta_description: Use a publishing gate to stop a staging or cloned copy of your site from posting to real accounts or spending production's refresh tokens.
---

# Publishing Gate

A copy of your production database holds real, working credentials. Without a guard, a staging site or a developer's clone would publish its scheduled posts to your real accounts, and refreshing its tokens could spend refresh tokens production still needs, which disconnects production's accounts. The publishing gate is the guard: the package asks it before anything uses stored credentials.

The default gate, `OpenPublishingGate`, is always open. Replace it in any application that may be copied.

## What a closed gate stops

While the gate is closed:

- Due posts aren't sent. They stay `scheduled` and become `missed` once they're later than `publishing.grace_minutes`.
- A target whose gate closes partway through a send fails with the gate's reason.
- Credentials aren't refreshed. `AccountCredentials::refresh()` throws `PublishingGateClosedException`.
- `social-media:refresh-accounts` and `social-media:sync-metrics` queue nothing, and queued account checks and metrics syncs do nothing.
- `social-media:teardown` revokes nothing, though it still drops the tables.

Composing, scheduling and `publishNow()` keep working, so the application stays usable. `social-media:prune-metrics` also keeps running, since it never calls a network.

## Write a gate

A gate implements `PublishingGate` and returns a `GateDecision`. Closed decisions carry a reason ready to show your users, and an optional code for your own logic. This one only opens on the production URL:

```php
<?php

// app/Social/ProductionOnlyGate.php

namespace App\Social;

use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;
use ArtisanPackUI\SocialMedia\Support\GateDecision;

class ProductionOnlyGate implements PublishingGate
{
	public function check(): GateDecision
	{
		if ( 'https://example.com' === config( 'app.url' ) && app()->isProduction() ) {
			return GateDecision::open();
		}

		return GateDecision::closed(
			__( 'Publishing is paused because this is not the production site.' ),
			'not-production',
		);
	}
}
```

The gate is asked again every time, so it can read a setting that changes at runtime, such as a "pause publishing" switch in your admin.

## Register it

Name the class in the config:

```php
// config/social-media.php

'publishing_gate' => App\Social\ProductionOnlyGate::class,
```

Or bind it in a service provider's `register()` method:

```php
// app/Providers/AppServiceProvider.php

use App\Social\ProductionOnlyGate;
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;

public function register(): void
{
	$this->app->bind( PublishingGate::class, ProductionOnlyGate::class );
}
```

The configured class is made through the container. A class that doesn't implement `PublishingGate` throws an `InvalidArgumentException` the first time the gate is needed.

## Check the gate yourself

Show the reason in your UI, or guard your own calls, by resolving the gate:

```php
use ArtisanPackUI\SocialMedia\Contracts\PublishingGate;

$decision = app( PublishingGate::class )->check();

if ( ! $decision->isOpen() ) {
	$message = $decision->reason();
}

// Or throw PublishingGateClosedException when it's closed:
$decision->ensureOpen();
```

A custom [network driver](../advanced/adding-a-network.md) that calls a network outside the package's own flows should call `ensureOpen()` first, like the package does before a refresh, a metrics sync or a revoke.

See [`PublishingGate` and `GateDecision`](../reference/publishing.md) for the full API.
