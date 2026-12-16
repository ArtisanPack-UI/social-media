<?php

/**
 * IllegalTransitionException.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SocialMedia\Exceptions;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Thrown when an action isn't allowed from a post's, target's or segment's current status.
 *
 * The publisher never silently ignores an action it can't take (decision
 * record 0003). The exception carries the model, the status it was in when the
 * action was refused, and the action's name, such as `cancel`.
 *
 * @package    ArtisanPack_UI
 * @subpackage SocialMedia
 *
 * @since      1.0.0
 */
class IllegalTransitionException extends LogicException
{
	/**
	 * Creates the exception.
	 *
	 * @since 1.0.0
	 *
	 * @param  Model        $model          The post, target or segment.
	 * @param  BackedEnum   $currentStatus  Its status when the action was refused.
	 * @param  string       $action         The attempted action, such as `publishNow`.
	 * @param  string|null  $reason         Why the action was refused, when the status alone doesn't say.
	 */
	public function __construct(
		public readonly Model $model,
		public readonly BackedEnum $currentStatus,
		public readonly string $action,
		public readonly ?string $reason = null,
	) {
		$message = sprintf(
			'Can\'t %s %s #%s while it is [%s]',
			$action,
			class_basename( $model ),
			(string) $model->getKey(),
			(string) $currentStatus->value,
		);

		parent::__construct( null === $reason ? $message . '.' : $message . ': ' . $reason . '.' );
	}
}
