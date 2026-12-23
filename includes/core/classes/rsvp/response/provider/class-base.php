<?php
/**
 * Abstract RSVP Response Type.
 *
 * Providers define WHAT an identity is, not HOW it is stored.
 *
 * @package GatherPress\Core\Rsvp\Response\Provider
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp\Response\Provider;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Mailer;
use GatherPress\Core\Notification;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;

/**
 * Abstract base class for RSVP response providers.
 *
 * @since 0.35.0
 */
abstract class Base {

	/**
	 * Constant representing the RSVP provider taxonomy.
	 * This constant defines the provider taxonomy for RSVP comment type.
	 *
	 * @since 0.35.0
	 *
	 * @var string
	 */
	public const TAXONOMY = '_gatherpress_rsvp_provider';

	/**
	 * Get the slug of the provider.
	 *
	 * Should be unique and only contain lowercase and underscores.
	 *
	 * @since 0.35.0
	 *
	 * @return string The unique provider slug.
	 */
	abstract public static function get_slug(): string;

	/**
	 * Get identity type.
	 *
	 * Defines how identity is stored within a WordPress comment.
	 *
	 * The types 'user', 'email', 'url' will lead to direct storage in the comment
	 * Any other valid string will lead to storage in Comment Meta.
	 *
	 * @since 0.35.0
	 *
	 * @return Identity_Type The identity type of this provider.
	 */
	abstract public static function get_identity_type(): Identity_Type;

	/**
	 * Get the label for this Attendee type.
	 *
	 * @since 0.35.0
	 *
	 * @return string The human-readable label.
	 */
	abstract public static function get_label(): string;

	// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- overrides read the identity.
	/**
	 * Get the display name for an identity.
	 *
	 * Providers that can name a responder override this, the way the user
	 * provider reports an account's display name. The rest inherit nothing to
	 * show, because an identity that only identifies someone — an address, a
	 * URL, an external ID — has no name in it, and this answer is stored and
	 * displayed as one. Callers decide what to show in its place, so that an
	 * identifier is never presented as a name.
	 *
	 * @since 0.35.0
	 * @since 0.35.2 No longer abstract; providers without a name return an empty string.
	 *
	 * @param Identity $identity The identity.
	 *
	 * @return string The display name, or an empty string when there is none to give.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Overrides read the identity.
	 */
	public function get_display_name( Identity $identity ): string {
		return '';
	}
	// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter.Found

	/**
	 * Get the avatar URL for an RSVP identity.
	 *
	 * Returns an avatar URL for user IDs and email addresses.
	 *
	 * @since 0.35.0
	 *
	 * @param Identity $identity The identity.
	 *
	 * @return string|null The avatar URL, or null if the identity has no avatar.
	 */
	public function get_avatar_url( Identity $identity ): ?string {
		// An integer identity is an ID, never an address.
		$is_email = is_string( $identity->value ) && is_email( $identity->value );

		if ( Identity_Type::WP_USER_ID === $identity->type || $is_email ) {
			$avatar_url = get_avatar_url( $identity->value );

			// `get_avatar_url()` is false when avatars are turned off or the identity resolves to none.
			return false === $avatar_url ? null : $avatar_url;
		}

		return null;
	}

	/**
	 * Get profile URL.
	 *
	 * @since 0.35.0
	 *
	 * @param Identity $identity The identity.
	 *
	 * @return string|null The profile URL, or null if the identity value is not a URL.
	 */
	public function get_url( Identity $identity ): ?string {
		if ( is_string( $identity->value ) && false !== filter_var( $identity->value, FILTER_VALIDATE_URL ) ) {
			return $identity->value;
		}

		return null;
	}

	/**
	 * Check whether this provider handles a notification for its attendee.
	 *
	 * Mailer asks before anything else, so a notification this answers no
	 * for is not sent, counted or composed, and no consent filter can change
	 * that. The default handles any notification for a valid email address.
	 * A provider that reaches people another way overrides it, and can
	 * answer no for a mail type it leaves to some other channel. Don't call
	 * `$notification->email()` here: Mailer also asks when it counts
	 * recipients, outside the recipient's context, and the email is kept once
	 * it is composed.
	 *
	 * @since TBD
	 *
	 * @param Notification $notification The notification.
	 *
	 * @return bool True when the provider handles it.
	 */
	public function handles_notification( Notification $notification ): bool {
		return false !== is_email( $notification->recipient['email'] );
	}

	/**
	 * Deliver a notification.
	 *
	 * Runs in the recipient's context (their locale, for a user account),
	 * after Mailer has asked `handles_notification()` and checked consent.
	 * The default emails it. A provider that delivers later,
	 * such as by queuing a job, returns true once the delivery is queued.
	 * Mailer doesn't retry a false return. A provider that delivers another
	 * way overrides this, and can still call
	 * `Mailer::get_instance()->email( $notification )` for a notification it
	 * would rather email.
	 *
	 * @since TBD
	 *
	 * @param Notification $notification The notification.
	 *
	 * @return bool True when it was delivered or queued for delivery, false when it couldn't be.
	 */
	public function notify( Notification $notification ): bool {
		return Mailer::get_instance()->email( $notification );
	}
}
