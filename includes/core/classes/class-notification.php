<?php
/**
 * One notification on its way to one attendee.
 *
 * This file contains the Notification class, which Mailer hands to an RSVP
 * provider so the provider can decide how, and whether, to deliver it.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Closure;

/**
 * Class Notification.
 *
 * Carries what a provider needs to deliver one notification: who it is for,
 * which mail type it is, and the plain data it was queued with. The email
 * version is composed only when asked for, so a provider that sends
 * something else, or nothing, never renders the email template.
 *
 * @since TBD
 *
 * @phpstan-import-type Recipient from Mailer
 * @phpstan-import-type ComposedEmail from Mailer
 * @phpstan-import-type Payload from Mailer
 */
final class Notification {

	/**
	 * The composed email, once something has asked for it.
	 *
	 * @since TBD
	 *
	 * @var array|null
	 * @phpstan-var ComposedEmail|null
	 */
	private ?array $email = null;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param array   $recipient Recipient row: `comment_id` names the RSVP, and is 0 for a user reached
	 *                           without one.
	 * @param string  $type      The mail type, e.g. `Event\Email::EVENT_TYPE` or `Event\Email::CHANGE_TYPE`.
	 *                           Empty for a notification sent outside a mail type.
	 * @param array   $payload   Plain data the notification was queued with.
	 * @param Closure $compose   Builds the email for the recipient.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 * @phpstan-param Closure(Recipient): ComposedEmail $compose
	 */
	public function __construct(
		public readonly array $recipient,
		public readonly string $type,
		public readonly array $payload,
		private readonly Closure $compose
	) {}

	/**
	 * Get the email version of the notification.
	 *
	 * Composed on the first call, in the recipient's context, and kept for
	 * any call after it.
	 *
	 * @since TBD
	 *
	 * @return array The email: its `subject`, `body` and optional `headers`.
	 * @phpstan-return ComposedEmail
	 */
	public function email(): array {
		$this->email ??= ( $this->compose )( $this->recipient );

		return $this->email;
	}
}
