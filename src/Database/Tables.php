<?php

/**
 * Package table names.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Database;

/**
 * Names of the package's tables.
 *
 * Models read their `$table` from these constants, and teardown drops all()
 * in order. Nothing else hard-codes a table name.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
final class Tables
{
	/**
	 * Connected network accounts.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ACCOUNTS = 'social_media_accounts';

	/**
	 * Posts: one per piece of content shared to one or more accounts.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const POSTS = 'social_media_posts';

	/**
	 * Post targets: one per account a post is shared to.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const POST_TARGETS = 'social_media_post_targets';

	/**
	 * Post segments: one per network post, so a thread has several.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const POST_SEGMENTS = 'social_media_post_segments';

	/**
	 * Daily account metric snapshots.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ACCOUNT_METRICS = 'social_media_account_metrics';

	/**
	 * Latest metrics per published target.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const TARGET_METRICS = 'social_media_target_metrics';

	/**
	 * Gets every package table in drop order, children first.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string> The table names.
	 */
	public static function all(): array
	{
		return [
			self::TARGET_METRICS,
			self::ACCOUNT_METRICS,
			self::POST_SEGMENTS,
			self::POST_TARGETS,
			self::POSTS,
			self::ACCOUNTS,
		];
	}
}
