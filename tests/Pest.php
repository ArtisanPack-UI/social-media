<?php

pest()->extend( Tests\TestCase::class )->in( 'Feature' );

/**
 * Forces a post, target or segment into a status for a test, bypassing the publisher.
 *
 * @since 1.0.0
 *
 * @param  Illuminate\Database\Eloquent\Model  $model       The model.
 * @param  BackedEnum                          $status      The status.
 * @param  array<string, mixed>                $attributes  Other attributes to set.
 *
 * @return Illuminate\Database\Eloquent\Model The model, saved.
 */
function forceStatus( Illuminate\Database\Eloquent\Model $model, BackedEnum $status, array $attributes = [] ): Illuminate\Database\Eloquent\Model
{
	$model->forceFill( [ 'status' => $status ] + $attributes )->saveQuietly();

	return $model;
}

/**
 * Creates a post in a status, with one target on a new account.
 *
 * @since 1.0.0
 *
 * @param  ArtisanPackUI\SocialMedia\Enums\PostStatus  $status    The post's status.
 * @param  list<string>|string                         $segments  The target's content.
 *
 * @return ArtisanPackUI\SocialMedia\Models\SocialPost The post.
 */
function postWithTarget( ArtisanPackUI\SocialMedia\Enums\PostStatus $status = ArtisanPackUI\SocialMedia\Enums\PostStatus::Draft, array|string $segments = 'Hello world' ): ArtisanPackUI\SocialMedia\Models\SocialPost
{
	$post = ArtisanPackUI\SocialMedia\Models\SocialPost::factory()->create();
	$post->addTarget( ArtisanPackUI\SocialMedia\Models\SocialAccount::factory()->create(), $segments );

	return forceStatus( $post, $status );
}

/**
 * Gets the first target of a new `publishing` post.
 *
 * @since 1.0.0
 *
 * @param  list<string>|string  $segments  The target's content.
 *
 * @return ArtisanPackUI\SocialMedia\Models\SocialPostTarget The target, `pending`.
 */
function publishingTarget( array|string $segments = 'Hello world' ): ArtisanPackUI\SocialMedia\Models\SocialPostTarget
{
	return postWithTarget( ArtisanPackUI\SocialMedia\Enums\PostStatus::Publishing, $segments )->targets()->firstOrFail();
}
