---
title: Troubleshooting
menu_order: 99
meta_description: Symptoms, causes and fixes for scheduled posts that don't send, failed retries, refused hosts, reconnects and metrics that don't update.
---

# Troubleshooting

## Scheduled posts stay `scheduled`, then become `missed`

**Cause:** Nothing is sending them. Either `social-media:publish-due` isn't in the scheduler, no queue worker is running on the package's queue, or the publishing gate is closed.

**Fix:** Check `SocialMedia::status()->schedulerIsRunning()` and `workerIsRunning()`, schedule the command every minute and start a worker. If both are running, check the gate. See [Queue and scheduler](installation/queue-and-scheduler.md#check-that-theyre-running) and [Publishing gate](installation/publishing-gate.md).

## `workerIsRunning()` stays false although a worker is running

**Cause:** The worker listens on a different queue from `social-media.queue`, or the cache store is `array` or isn't shared between the scheduler and the workers.

**Fix:** Point the worker at the package's queue and set `SOCIAL_CACHE_STORE` to a shared store with atomic locks, such as `redis` or `database`. See [Queue and scheduler](installation/queue-and-scheduler.md#choose-a-cache-store).

## Retryable failures fail the target at once

**Cause:** The package's jobs run on the `sync` queue connection, which can't delay a job, so a send that would wait for a backoff or a rate limit fails instead.

**Fix:** Set `SOCIAL_QUEUE_CONNECTION` to a real queue, such as `redis` or `database`. See [Retries and failures](reliability/retries-and-failures.md#queues-that-cant-delay).

## Long threads lose an attempt or log a second delivery of the same job

**Cause:** The queue connection's `retry_after` is shorter than a send can take. A send may run for up to `publishing.stale_minutes` minus one minute (14 minutes by default), while Laravel's default `retry_after` is 90 seconds, so the queue hands the job to a second worker. The claim stops a double post, but the attempt is wasted.

**Fix:** Set `retry_after` in `config/queue.php` at least 30 seconds above the send timeout, such as `960` for the default settings. `social-media:publish-due` logs a warning while it's too short. See [Queue and scheduler](installation/queue-and-scheduler.md#run-a-worker).

## Targets fail with "Publishing is paused"

**Cause:** The publishing gate closed while the target was being sent.

**Fix:** Open the gate, then retry the target with `SocialMedia::publisher()->retryTarget()`. See [Missed posts](reliability/missed-posts.md#while-the-publishing-gate-is-closed).

## A target fails with "This may have posted"

**Cause:** A send timed out or the connection dropped after the request left, and the network can't confirm whether the post landed. Tumblr has no way to deduplicate, so this happens there most.

**Fix:** Check the account on the network first. Retry the target only if the post isn't there. See [Idempotency](reliability/idempotency.md#this-may-have-posted).

## A target with images is skipped because no media resolver is configured

**Cause:** Neither `social-media.media.resolver` nor `SocialMedia::resolveMediaUsing()` is set in the process that sends the post. A closure registered in a controller isn't there when a queue worker runs the job.

**Fix:** Set the resolver class in config, or register the closure in a service provider's `boot()`. See [Media resolver](installation/media-resolver.md#register-it).

## A large image is `media_too_large` even though the network accepts its size

**Cause:** Before opening an image, the package refuses any whose header declares more than 100 megapixels, or a GIF whose frames add up to more than 400 megapixels, so a decompression bomb can't take a worker down. With `memory_limit = -1`, GD also refuses a decode that would need more than 2 GiB.

**Fix:** Resize the image before attaching it. See [Adding images](usage/adding-images.md#how-images-are-prepared).

## An animated GIF is too large on a server without Imagick

**Cause:** GD can only keep the first frame of a GIF, so the package can't shrink an animated GIF without Imagick and reports `media_too_large`.

**Fix:** Install the Imagick extension, or use a smaller GIF. See [Adding images](usage/adding-images.md#how-images-are-prepared).

## The Bluesky link card is missing from a post with images

**Cause:** A Bluesky post can carry images or a link card, not both, so the card is dropped and validation reports `link_card_dropped`.

**Fix:** Nothing to fix. Drop the images if the card matters more. See [Adding images](usage/adding-images.md#images-and-link-cards).

## A Mastodon instance or Bluesky PDS is refused as unsafe

**Cause:** The host resolves to a private, loopback or other reserved address, uses http, or the server has no curl extension to pin the checked address. `SafeHttp` refuses all of these.

**Fix:** In production, use the instance's public https address. For a local instance in development only, set `SOCIAL_HTTP_ALLOW_PRIVATE_HOSTS=true`. See [Outbound HTTP](advanced/outbound-http.md).

## Every account moves to `reconnect_required` after a deploy

**Cause:** `APP_KEY` changed, so the stored credentials can't be decrypted.

**Fix:** Put the old key in `APP_PREVIOUS_KEYS`, or ask the users to reconnect. See [Managing accounts](usage/managing-accounts.md#reacting-to-reconnect_required).

## `authorizeUrl()` throws about the Mastodon redirect URI

**Cause:** The callback URL has changed since the app was registered on that instance.

**Fix:** Register the app on the instance again with the new redirect URI and store the new registration. See [Connecting Mastodon](usage/connecting-mastodon.md#send-the-user-to-their-instance).

## Deleting an account throws "has post history"

**Cause:** The account has post targets, and targets keep their account so history survives.

**Fix:** Call `$account->disconnect()` instead. See [Managing accounts](usage/managing-accounts.md#deleting-an-account).

## Editing a post throws `IllegalTransitionException`

**Cause:** The post is being sent or is finished. Content can change only while a post is `draft`, `scheduled`, `held` or `missed`, plus the unpublished segments of a failed or skipped target after a `partial` or `failed` post.

**Fix:** Check `$post->isEditable()` before showing an editor. To change a sent post, [copy it](usage/publishing-posts.md#copy-a-post) as a new draft. See [Publishing posts](usage/publishing-posts.md#change-a-targets-content).

## Metrics never update

**Cause:** `social-media:sync-metrics` isn't scheduled, no worker is running, or the publishing gate is closed.

**Fix:** Schedule the command hourly and check the worker and the gate. See [Showing metrics](usage/showing-metrics.md#syncing-metrics).

## `migrate` fails after `composer remove`

**Cause:** Published copies of the package's migrations are still in `database/migrations`, and they reference classes that are gone.

**Fix:** Delete the published copies that `social-media:teardown` listed. See [Uninstalling](usage/uninstalling.md#delete-published-migrations).
