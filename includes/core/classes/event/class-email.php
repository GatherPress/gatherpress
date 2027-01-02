<?php
/**
 * Event update, waiting list promotion and reminder emails.
 *
 * @package GatherPress\Core\Event
 * @since 0.37.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeZone;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Rsvp\Response\Provider\User as User_Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status as Rsvp_Status;
use GatherPress\Core\Rsvp\Storage as Rsvp_Storage;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Comment;

/**
 * Class Email.
 *
 * Decides who event emails go to and what they say: the update an editor
 * sends from an event, the confirmation an attendee gets when a spot opens
 * up and they move off the waiting list, and the reminder attendees get
 * before an event starts. Mailer queues and sends them.
 *
 * @since 0.37.0
 *
 * @phpstan-type SendOptions array{all: bool, attending: bool, waiting_list: bool, not_attending: bool}
 * @phpstan-import-type Recipient from Mailer
 * @phpstan-import-type Payload from Mailer
 */
final class Email {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The Mailer type for the message an organizer writes to an event's attendees.
	 *
	 * Sent from the event editor's email option, with the organizer's own
	 * subject and message, to the attendees they pick. The part of a change
	 * message for people not attending is sent as this type too, since it
	 * follows the attendee's event updates opt-in.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const EVENT_TYPE = 'event';

	/**
	 * The Mailer type for the message about a change to an event.
	 *
	 * Sent to attending and waiting list attendees when an organizer
	 * chooses to tell them that a published event's date, venue or status
	 * changed. It is about their own RSVP, so it skips the opt-in.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CHANGE_TYPE = 'event_change';

	/**
	 * The Mailer type for the email telling an attendee they moved off the waiting list.
	 *
	 * Sent automatically when a spot opens and the attendee is now
	 * attending, if the site sends waiting list emails. It is about their
	 * own RSVP, so it skips the opt-in.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const PROMOTION_TYPE = 'waiting_list_promotion';

	/**
	 * The Mailer type for the reminder sent before an event starts.
	 *
	 * Sent automatically to attendees at the time the site's reminder
	 * settings choose.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const REMINDER_TYPE = 'event_reminder';

	/**
	 * Class constructor.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
		$this->setup_hooks();
		$this->register_mail_types();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'gatherpress_rsvp_waiting_list_promoted', array( $this, 'queue_promotion_email' ), 10, 2 );
	}

	/**
	 * Tell Mailer who event emails go to and what they say.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function register_mail_types(): void {
		$mailer = Mailer::get_instance();

		$mailer->register(
			self::EVENT_TYPE,
			array(
				'context'    => Mailer::CONTEXT_EVENT,
				'users'      => $this->get_event_email_users( ... ),
				'recipients' => $this->get_event_email_rsvps( ... ),
				'compose'    => $this->compose_event_email( ... ),
			)
		);

		// A change to the date, venue, or status is about the attendee's own
		// RSVP, so it skips the opt-in, like the promotion below. Only
		// Event\Change queues it, and only for a change it detected.
		$mailer->register(
			self::CHANGE_TYPE,
			array(
				'context'    => Mailer::CONTEXT_RSVP,
				'recipients' => $this->get_change_email_rsvps( ... ),
				'compose'    => $this->compose_event_email( ... ),
			)
		);

		// A promotion is about the attendee's own RSVP, so it skips the opt-in.
		$mailer->register(
			self::PROMOTION_TYPE,
			array(
				'context'    => Mailer::CONTEXT_RSVP,
				'recipients' => $this->get_promoted_attendee( ... ),
				'compose'    => $this->compose_promotion_email( ... ),
			)
		);

		$mailer->register(
			self::REMINDER_TYPE,
			array(
				'context'    => Mailer::CONTEXT_REMINDER,
				'recipients' => $this->get_reminder_attendees( ... ),
				'compose'    => $this->compose_reminder_email( ... ),
			)
		);
	}

	/**
	 * Queue an event update email for the selected recipients.
	 *
	 * @since 0.37.0
	 * @since TBD    Takes the occurrence of a repeating event.
	 *
	 * @param int         $post_id Event post ID.
	 * @param array       $send    Who to send the email to.
	 * @param string      $message Optional message to include in the email.
	 * @param string      $subject Optional subject line. Defaults to the `📅 {title}` template when empty.
	 * @param string|null $recurrence_id The occurrence of a repeating event, or null for the occurrence `Rsvp` reads.
	 * @phpstan-param SendOptions $send
	 *
	 * @return bool True when the email is queued, false otherwise.
	 */
	public function send_emails(
		int $post_id,
		array $send,
		string $message,
		string $subject = '',
		?string $recurrence_id = null
	): bool {
		return post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			&& Mailer::get_instance()->queue(
				self::EVENT_TYPE,
				array(
					'post_id' => $post_id,
					'send'    => $send,
					'message' => $message,
					'subject' => $subject,
				) + self::occurrence_payload( $recurrence_id )
			);
	}

	/**
	 * Queue the message about a change to an event.
	 *
	 * Attending and waiting list go through the change type, which skips the
	 * opt-in. Not attending goes through the event update type, which follows
	 * it. Call this through `Event\Change::send()`, which checks that a change
	 * was detected and uses it up.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       Event post ID.
	 * @param array       $send          The groups to send to.
	 * @param string      $message       The message.
	 * @param string      $subject       The subject line. Defaults to the `📅 {title}` template when empty.
	 * @param string|null $recurrence_id The occurrence that changed, or null when the whole event did.
	 * @phpstan-param array{attending: bool, waiting_list: bool, not_attending: bool} $send
	 *
	 * @return bool True when every part is queued, false otherwise.
	 */
	public function send_change_emails(
		int $post_id,
		array $send,
		string $message,
		string $subject,
		?string $recurrence_id = null
	): bool {
		$mailer  = Mailer::get_instance();
		$queued  = true;
		$payload = array(
			'post_id' => $post_id,
			'message' => $message,
			'subject' => $subject,
		) + self::change_payload( $recurrence_id );

		if ( $send['attending'] || $send['waiting_list'] ) {
			$queued = $mailer->queue(
				self::CHANGE_TYPE,
				array_merge(
					$payload,
					array(
						'send' => array(
							'attending'    => $send['attending'],
							'waiting_list' => $send['waiting_list'],
						),
					)
				)
			);
		}

		if ( $send['not_attending'] ) {
			$queued = $mailer->queue(
				self::EVENT_TYPE,
				array_merge( $payload, array( 'send' => array( 'not_attending' => true ) ) )
			) && $queued;
		}

		return $queued;
	}

	/**
	 * The part of a change message's payload that says whose RSVPs it goes to.
	 *
	 * A change to the event is a change to each of its occurrences, so every occurrence's
	 * RSVPs hear of it. A change to one occurrence is only for its own.
	 *
	 * @since TBD
	 *
	 * @param string|null $recurrence_id The occurrence that changed, or null when the whole event did.
	 *
	 * @return array<string, mixed> The payload's `every_occurrence` or `recurrence_id`.
	 */
	public static function change_payload( ?string $recurrence_id ): array {
		return null === $recurrence_id
			? array( 'every_occurrence' => true )
			: self::occurrence_payload( $recurrence_id );
	}

	/**
	 * Queue the email for an attendee promoted off the waiting list.
	 *
	 * Runs from the request that freed the spot, whether an attendee
	 * cancelling or an editor raising the limit, so the email is queued
	 * rather than sent while that request waits. Nothing is queued while
	 * waiting list emails are turned off under Notifications.
	 *
	 * @since 0.37.0
	 *
	 * @param int   $post_id Event post ID.
	 * @param State $state   The promoted RSVP.
	 *
	 * @return void
	 */
	public function queue_promotion_email( int $post_id, State $state ): void {
		if ( ! Settings::get_instance()->get( 'enable_waiting_list_emails' ) ) {
			return;
		}

		Mailer::get_instance()->queue(
			self::PROMOTION_TYPE,
			array(
				'post_id'    => $post_id,
				'comment_id' => (int) $state->comment->comment_ID,
			)
		);
	}

	/**
	 * Queue the reminder email for an event about to start.
	 *
	 * @since 0.37.0
	 * @since TBD    Takes the occurrence of a repeating event.
	 *
	 * @param int         $post_id Event post ID.
	 * @param string      $start   The GMT start the reminder is for.
	 * @param string|null $recurrence_id The occurrence of a repeating event being reminded, or null for the event's
	 *                                   own.
	 *
	 * @return bool True when the email is queued.
	 */
	public function queue_reminder_email( int $post_id, string $start, ?string $recurrence_id = null ): bool {
		return Mailer::get_instance()->queue(
			self::REMINDER_TYPE,
			array(
				'post_id' => $post_id,
				'start'   => $start,
			) + self::occurrence_payload( $recurrence_id )
		);
	}

	/**
	 * Get the users a queued event email goes to.
	 *
	 * @since 0.37.0
	 *
	 * @param array $payload The queued email: its `send` options.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<string, mixed>|null `get_users()` arguments for every user when "all" was picked, otherwise null.
	 */
	private function get_event_email_users( array $payload ): ?array {
		return empty( $payload['send']['all'] ) ? null : array();
	}

	/**
	 * Get the RSVPs a queued event email goes to.
	 *
	 * When every user is already getting the email, RSVPs from users are left
	 * out, so nobody gets it twice.
	 *
	 * A change's optional message to not attending, queued with `every_occurrence`,
	 * goes to who isn't attending any of the event's occurrences.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the payload's occurrence, or every occurrence for a change's message.
	 *
	 * @param array $payload The queued email: its `post_id` and `send` options.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> Recipient rows from the event's RSVPs.
	 */
	private function get_event_email_rsvps( array $payload ): array {
		$send       = (array) ( $payload['send'] ?? array() );
		$recipients = empty( $payload['every_occurrence'] )
			? $this->get_rsvp_recipients( $send, (int) ( $payload['post_id'] ?? 0 ), self::occurrence_of( $payload ) )
			: $this->not_attending_any_occurrence( (int) ( $payload['post_id'] ?? 0 ) );

		if ( ! empty( $send['all'] ) ) {
			$recipients = array_values(
				array_filter( $recipients, static fn( array $recipient ): bool => ! $recipient['is_user'] )
			);
		}

		return $recipients;
	}

	/**
	 * Get the RSVPs a queued change email goes to.
	 *
	 * Only attending and waiting list, whatever the payload asks for, so the
	 * change type can never reach a group that must follow the opt-in.
	 *
	 * @since TBD
	 *
	 * @param array $payload The queued email: its `post_id` and `send` options.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> Recipient rows from the event's RSVPs.
	 */
	private function get_change_email_rsvps( array $payload ): array {
		$send = (array) ( $payload['send'] ?? array() );

		return $this->every_occurrence_recipients(
			array(
				'attending'    => ! empty( $send['attending'] ),
				'waiting_list' => ! empty( $send['waiting_list'] ),
			),
			(int) ( $payload['post_id'] ?? 0 ),
			self::occurrence_of( $payload )
		);
	}

	/**
	 * Get recipient rows for the RSVPs with the requested statuses, on every occurrence of a repeating event.
	 *
	 * Only occurrences still to end count: a change doesn't concern someone whose
	 * occurrence is over, or an occurrence the schedule no longer has. Each email gets one
	 * row, the one with the lowest comment ID, so someone with RSVPs to
	 * several occurrences gets one message. An attendee without an email address
	 * is told apart by their RSVP provider and identity instead. An event
	 * whose RSVPs aren't kept per occurrence reads its own.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $send          Which RSVP statuses to send to.
	 * @param int                  $post_id       The event post ID.
	 * @param string|null          $recurrence_id Optional. The only occurrence to read, for a change to one occurrence.
	 *
	 * @return array<int, Recipient> Recipient rows, in comment ID order.
	 */
	public function every_occurrence_recipients( array $send, int $post_id, ?string $recurrence_id = null ): array {
		$link           = Occurrence_Link::get_instance();
		$recurrence_ids = null === $recurrence_id
			? $link->occurrences_with_rsvps( $post_id )
			: array( $recurrence_id );
		$occurrences    = ( new Event( $post_id ) )->occurrences();
		$rows           = array();

		if ( ! $recurrence_ids ) {
			$recurrence_ids = array( null );
		}

		$recurrence_ids = array_filter(
			$recurrence_ids,
			static function ( ?string $recurrence_id ) use ( $link, $occurrences, $post_id ): bool {
				$occurrence = null === $recurrence_id ? null : $occurrences->find(
					$link->current_id( $post_id, $recurrence_id )
				);

				return null === $recurrence_id || ( null !== $occurrence && $occurrence->end->getTimestamp() > time() );
			}
		);

		foreach ( $recurrence_ids as $recurrence_id ) {
			$rows = array_merge( $rows, $this->get_rsvp_recipients( $send, $post_id, $recurrence_id ) );
		}

		usort( $rows, static fn( array $a, array $b ): int => $a['comment_id'] <=> $b['comment_id'] );

		$recipients = array();

		foreach ( $rows as $row ) {
			$recipients[ self::recipient_key( $row ) ] ??= $row;
		}

		return array_values( $recipients );
	}

	/**
	 * The key that tells one person's recipient rows apart from another's.
	 *
	 * The lowercased email address. A row without one, from an RSVP provider
	 * that reaches people another way, is keyed by its provider and the
	 * identity on its RSVP, such as an ActivityPub actor URL, so the same
	 * attendee's RSVPs to several occurrences share a key and different attendees
	 * don't merge into one. A row whose identity can't be read is keyed by
	 * its RSVP.
	 *
	 * @since TBD
	 *
	 * @param array $row A recipient row.
	 * @phpstan-param Recipient $row
	 *
	 * @return string The key.
	 */
	public static function recipient_key( array $row ): string {
		if ( is_email( $row['email'] ) ) {
			return strtolower( $row['email'] );
		}

		// A provider slug can't contain `#`, so this can't match a provider's key.
		$key      = '#' . $row['comment_id'];
		$provider = Provider_Registry::get_instance()->get( $row['provider'] ?? '' );
		$comment  = get_comment( $row['comment_id'] );

		if ( null !== $provider && $comment instanceof WP_Comment ) {
			$identity = Rsvp_Storage::get_identity_from_comment( $comment, $provider::get_identity_type() );
			$key      = null === $identity ? $key : $provider::get_slug() . ':' . $identity->value;
		}

		return $key;
	}

	/**
	 * Get the people who said they aren't attending a repeating event's occurrences, and aren't attending any other.
	 *
	 * For the optional message about a change, which someone attending one
	 * occurrence already gets as an attendee.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, Recipient> Recipient rows, in comment ID order.
	 */
	private function not_attending_any_occurrence( int $post_id ): array {
		$attending = array_map(
			self::recipient_key( ... ),
			$this->every_occurrence_recipients(
				array(
					'attending'    => true,
					'waiting_list' => true,
				),
				$post_id
			)
		);

		return array_values(
			array_filter(
				$this->every_occurrence_recipients( array( 'not_attending' => true ), $post_id ),
				static fn( array $row ): bool => ! in_array( self::recipient_key( $row ), $attending, true )
			)
		);
	}

	/**
	 * Get the attendee a queued promotion email goes to.
	 *
	 * Looked up when the job runs, and only while the RSVP is still attending,
	 * since the attendee can cancel between the promotion and the email.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the payload's occurrence.
	 *
	 * @param array $payload The queued email: its `post_id` and the promoted RSVP's `comment_id`.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> The attendee, or nobody.
	 */
	private function get_promoted_attendee( array $payload ): array {
		$comment_id = (int) ( $payload['comment_id'] ?? 0 );

		return array_values(
			array_filter(
				$this->get_rsvp_recipients(
					array( 'attending' => true ),
					(int) ( $payload['post_id'] ?? 0 ),
					self::promoted_occurrence( $payload )
				),
				static fn( array $recipient ): bool => $comment_id === $recipient['comment_id']
			)
		);
	}

	/**
	 * Get the attendees a queued reminder email goes to.
	 *
	 * Looked up when each batch runs, so an RSVP changed after the reminder
	 * was queued is respected. Nobody gets it once the event is no longer
	 * published, once it has been canceled, once it has started, or once its
	 * start has moved, since the new start gets its own reminder.
	 *
	 * @since 0.37.0
	 * @since TBD    Checks and reads the payload's occurrence.
	 *
	 * @param array $payload The queued email: its `post_id` and the `start` it was queued for.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> The attending RSVPs, or nobody.
	 */
	private function get_reminder_attendees( array $payload ): array {
		$post_id       = (int) ( $payload['post_id'] ?? 0 );
		$start         = (string) ( $payload['start'] ?? '' );
		$recurrence_id = self::reminder_occurrence( $payload );
		// An occurrence that moved since the reminder was queued is reminded for its new start.
		$current = null === $recurrence_id
			? get_post_meta( $post_id, Scheduler::START_META_KEY, true )
			: $this->occurrence_start( $post_id, $recurrence_id );

		if (
			'publish' !== get_post_status( $post_id )
			// An occurrence's own status counts, not its event's, which `occurrence_start()` has checked.
			|| ( null === $recurrence_id && ( new Status( $post_id ) )->is_canceled() )
			|| (int) strtotime( $start ) <= time()
			|| $current !== $start
		) {
			return array();
		}

		return $this->get_rsvp_recipients(
			array( 'attending' => true ),
			$post_id,
			$recurrence_id
		);
	}

	/**
	 * The occurrence a queued reminder is for.
	 *
	 * A reminder queued before occurrences were kept carries none, and is the
	 * first occurrence's, not every occurrence's.
	 *
	 * @since TBD
	 *
	 * @param array $payload The queued email.
	 * @phpstan-param Payload $payload
	 *
	 * @return string|null The occurrence, or null for an event not kept per occurrence.
	 */
	private static function reminder_occurrence( array $payload ): ?string {
		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$link    = Occurrence_Link::get_instance();

		return self::occurrence_of( $payload )
			?? ( $link->applies_to( $post_id ) ? $link->first_occurrence( $post_id ) : null );
	}

	/**
	 * Build a queued event update email for one recipient.
	 *
	 * @since 0.37.0
	 * @since TBD    Shows the payload's occurrence, without an RSVP button for one the schedule no longer has.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param array $recipient The recipient, required by Mailer's compose signature.
	 * @param array $payload   The queued email: its `post_id`, `message` and `subject`.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function compose_event_email( array $recipient, array $payload ): array {
		$post_id       = (int) ( $payload['post_id'] ?? 0 );
		$recurrence_id = self::occurrence_of( $payload );
		$link          = Occurrence_Link::get_instance();

		// An occurrence the schedule no longer has takes no RSVPs, so its email offers none.
		$removed = null !== $recurrence_id
			&& null === ( new Event( $post_id ) )->occurrences()->find( $link->current_id( $post_id, $recurrence_id ) );

		return $this->build_event_email(
			$post_id,
			(string) ( $payload['message'] ?? '' ),
			(string) ( $payload['subject'] ?? '' ),
			! $removed,
			array( 'recurrence_id' => $recurrence_id )
		);
	}

	/**
	 * Build a queued promotion email for the promoted attendee.
	 *
	 * Mailer calls this while the attendee's language is active, so the
	 * subject and message are translated for them.
	 *
	 * @since 0.37.0
	 * @since TBD    Shows the payload's occurrence.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param array $recipient The attendee, required by Mailer's compose signature.
	 * @param array $payload   The queued email: its `post_id`.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function compose_promotion_email( array $recipient, array $payload ): array {
		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$title   = get_the_title( $post_id );
		$strings = self::strings( $post_id );

		// The attendee already holds a spot, so the RSVP button would read as
		// asking them to respond again.
		return $this->build_event_email(
			$post_id,
			sprintf( $strings['waiting_list_promotion_message'], $title ),
			sprintf( $strings['waiting_list_promotion_subject'], $title ),
			false,
			array( 'recurrence_id' => self::promoted_occurrence( $payload ) )
		);
	}

	/**
	 * Build a queued reminder email for one attendee.
	 *
	 * Mailer calls this while the attendee's language and timezone are
	 * active, so the subject and the event time are shown for them. The
	 * button leads back to the event, where the attendee can change their RSVP.
	 *
	 * @since 0.37.0
	 * @since TBD    Shows the payload's occurrence.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param array $recipient The attendee, required by Mailer's compose signature.
	 * @param array $payload   The queued email: its `post_id`.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function compose_reminder_email( array $recipient, array $payload ): array {
		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$title   = get_the_title( $post_id );

		return $this->build_event_email(
			$post_id,
			sprintf(
				/* translators: %s: Event title. */
				__( 'This is a reminder that you are attending %s.', 'gatherpress' ),
				$title
			),
			sprintf(
				/* translators: %s: Event title. */
				_x( 'Reminder: %s', 'Event reminder email subject', 'gatherpress' ),
				$title
			),
			true,
			array(
				'show_online_link'    => true,
				'show_calendar_links' => true,
				'rsvp_button_label'   => self::strings( $post_id )['change_rsvp_button'],
				'recurrence_id'       => self::reminder_occurrence( $payload ),
			)
		);
	}

	/**
	 * Wording in event emails that a site can change, in the current language.
	 *
	 * @since TBD
	 *
	 * @param int $post_id Event post ID.
	 *
	 * @return array<string, string> Strings, keyed by name.
	 */
	public static function strings( int $post_id ): array {
		$strings = array(
			'rsvp_button'                    => __( 'RSVP Now', 'gatherpress' ),
			'change_rsvp_button'             => __( 'View or change your RSVP', 'gatherpress' ),
			/* translators: %s: Event title. */
			'waiting_list_promotion_subject' => _x(
				'Your RSVP for %s is confirmed',
				'Waiting list promotion email subject',
				'gatherpress'
			),
			/* translators: %s: Event title. */
			'waiting_list_promotion_message' => __(
				'A spot has opened up and your RSVP for %s is now confirmed.',
				'gatherpress'
			),
		);

		/**
		 * Filters the wording in event emails, for sites that use another word for "RSVP", such as "Attend".
		 *
		 * Runs in the recipient's language, so strings can be translated. A
		 * string left out keeps its default.
		 *
		 * Text in one email is named for its mail type and part, such as
		 * `waiting_list_promotion_subject`. A button several emails share is
		 * named for its action, such as `change_rsvp_button`.
		 *
		 * @since TBD
		 *
		 * @example
		 * add_filter(
		 *     'gatherpress_email_strings',
		 *     function ( array $strings ): array {
		 *         $strings['rsvp_button'] = __( 'Attend', 'my-plugin' );
		 *
		 *         return $strings;
		 *     }
		 * );
		 *
		 * @param array<string, string> $strings {
		 *     Strings, keyed by name.
		 *
		 *     @type string $rsvp_button                    Button in an event update.
		 *     @type string $change_rsvp_button             Button in a reminder or an email about a schedule
		 *                                                  change, for someone who has already responded.
		 *     @type string $waiting_list_promotion_subject Subject of the email sent when someone moves off the
		 *                                                  waiting list. %s is the event title. Write any other
		 *                                                  percent sign as %%.
		 *     @type string $waiting_list_promotion_message Message of that email. %s is the event title. Write
		 *                                                  any other percent sign as %%.
		 * }
		 * @param int                   $post_id Event post ID.
		 *
		 * @return array<string, string> Strings, keyed by name.
		 */
		return array_merge( $strings, (array) apply_filters( 'gatherpress_email_strings', $strings, $post_id ) );
	}

	/**
	 * Build the subject and body for an event email.
	 *
	 * Runs while the recipient's context is active so the default subject and
	 * the template are translated in the recipient's locale and timezone.
	 *
	 * The email about a private event has no RSVP button, date links or calendar
	 * links, whatever the caller asks for, since not everyone it reaches can open it.
	 *
	 * @since 0.37.0
	 * @since TBD    Renders the occurrence a section names.
	 *
	 * @param int    $post_id          Event post ID.
	 * @param string $message          Optional message for the email body.
	 * @param string $subject          Optional subject line. Empty falls back to the default template.
	 * @param bool   $show_rsvp_button Whether the body offers the RSVP button. Default true.
	 * @param array  $sections         Optional. More of the template to show: `show_online_link`,
	 *                                 `show_calendar_links`, `rsvp_button_label` and `changes`, or to leave out:
	 *                                 `show_date`.
	 * @phpstan-param array{
	 *     show_date?: bool,
	 *     changes?: array<int, array{text: string, url: string}>,
	 *     show_online_link?: bool,
	 *     show_calendar_links?: bool,
	 *     rsvp_button_label?: string,
	 *     recurrence_id?: string|null
	 * } $sections
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} Composed email.
	 */
	public function build_event_email(
		int $post_id,
		string $message,
		string $subject,
		bool $show_rsvp_button = true,
		array $sections = array()
	): array {
		$template = sprintf( '%s/includes/templates/admin/emails/event-email.php', GATHERPRESS_CORE_PATH );

		if ( '' === $subject ) {
			$subject = sprintf(
				// translators: %s: event title.
				_x( '📅 %s', 'Email notification subject with event title', 'gatherpress' ),
				get_the_title( $post_id )
			);
		}

		/**
		 * Filters the subject of an event email.
		 *
		 * Covers the update an editor sends from an event, the confirmation an
		 * attendee gets when they move off the waiting list, the reminder
		 * attendees get before an event starts, the email they get when a
		 * schedule change moves or removes their date, and the one about an RSVP
		 * the organizer moved or canceled with it. Lets a site brand or reword the
		 * subject, for example with a site prefix.
		 *
		 * @since 0.36.0
		 *
		 * @param string $subject Email subject line.
		 * @param int    $post_id Event post ID.
		 *
		 * @return string Email subject line.
		 */
		$subject       = apply_filters( 'gatherpress_email_subject', $subject, $post_id );
		$recurrence_id = is_string( $sections['recurrence_id'] ?? null ) ? $sections['recurrence_id'] : null;

		unset( $sections['recurrence_id'] );

		// Not everyone a private event's email reaches can open its page, so it links to none of it.
		if ( 'private' === get_post_status( $post_id ) ) {
			$show_rsvp_button                = false;
			$sections['show_calendar_links'] = false;
			$sections['changes']             = array_map(
				static fn( array $change ): array => array( 'url' => '' ) + $change,
				$sections['changes'] ?? array()
			);
		}

		$render = static fn(): string => Utility::render_template(
			$template,
			array_merge(
				$sections,
				array(
					'event_id'         => $post_id,
					'message'          => $message,
					'show_rsvp_button' => $show_rsvp_button,
				)
			),
		);

		return array(
			'subject' => $subject,
			'body'    => Occurrence_Link::get_instance()->with_occurrence( $post_id, $recurrence_id, $render ),
			'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
		);
	}

	/**
	 * Get the list of recipients for an event update email.
	 *
	 * Every user when "all" is picked, plus the RSVPs with the picked
	 * statuses, from users and people without an account alike.
	 *
	 * @since 0.37.0
	 * @since TBD    Takes the occurrence of a repeating event.
	 *
	 * @param array       $send    Who to send the email to.
	 * @param int         $post_id The event post ID.
	 * @param string|null $recurrence_id The occurrence of a repeating event, or null for the occurrence `Rsvp` reads.
	 * @phpstan-param SendOptions $send
	 *
	 * @return array<int, Recipient> Recipient rows. An RSVP's row can have an empty or invalid `email` when
	 *                               its provider reaches people another way.
	 */
	public function get_recipients( array $send, int $post_id, ?string $recurrence_id = null ): array {
		$recipients = array();

		if ( ! empty( $send['all'] ) ) {
			$recipients = array_map(
				static fn( $user ): array => array(
					'is_user'    => true,
					'user_id'    => $user->ID,
					'comment_id' => 0,
					'email'      => $user->user_email,
					'name'       => $user->display_name,
					'provider'   => User_Provider::get_slug(),
				),
				get_users()
			);
		}

		return array_merge( $recipients, $this->get_rsvp_recipients( $send, $post_id, $recurrence_id ) );
	}

	/**
	 * Get recipient rows for the RSVPs with the requested statuses.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads one occurrence of a repeating event.
	 *
	 * @param array       $send          Which RSVP statuses to send to.
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The occurrence of a repeating event, or null for the occurrence `Rsvp` reads.
	 * @phpstan-param array<string, mixed> $send
	 *
	 * @return array<int, Recipient> Recipient rows, one per RSVP whose provider resolves.
	 */
	private function get_rsvp_recipients( array $send, int $post_id, ?string $recurrence_id = null ): array {
		return $this->recipients_of( $post_id, $this->rsvp_comment_ids( $send, $post_id, $recurrence_id ) );
	}

	/**
	 * Get recipient rows for some of an event's RSVPs.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id     The event post ID.
	 * @param int[] $comment_ids The RSVPs' comment IDs.
	 *
	 * @return array<int, Recipient> Recipient rows, one per approved RSVP whose provider resolves.
	 */
	public function recipients_of( int $post_id, array $comment_ids ): array {
		$recipients = array();

		if ( empty( $comment_ids ) ) {
			return $recipients;
		}

		// Get full comment data for the RSVPs and build recipient rows.
		$comments = Rsvp_Query::get_instance()->get_rsvps(
			array(
				'post_id'     => $post_id,
				'status'      => 'approve',
				'comment__in' => $comment_ids,
			)
		);

		// Each row looks up its RSVP's provider term, so load them all in one query.
		update_object_term_cache( $comment_ids, 'comment' );

		foreach ( $comments as $comment ) {
			// get_rsvps() is typed loosely enough to return counts, so only comment rows
			// are turned into recipients.
			if ( ! $comment instanceof WP_Comment ) {
				continue;
			}

			$recipient = self::build_comment_recipient( $comment );

			if ( null !== $recipient ) {
				$recipients[] = $recipient;
			}
		}

		return $recipients;
	}

	/**
	 * The comment IDs of one occurrence's RSVPs, or the event's, with the requested statuses.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $send          The statuses to send to, keyed by status.
	 * @param int                  $post_id       The event post ID.
	 * @param string|null          $recurrence_id The occurrence, or null for the event's RSVPs.
	 *
	 * @return int[] The comment IDs.
	 */
	private function rsvp_comment_ids( array $send, int $post_id, ?string $recurrence_id ): array {
		$statuses = array_values(
			array_filter(
				array( 'attending', 'waiting_list', 'not_attending' ),
				static fn( string $status ): bool => ! empty( $send[ $status ] )
			)
		);

		$link = Occurrence_Link::get_instance();
		// An email queued before a schedule change names the occurrence's old ID.
		$recurrence_id = null === $recurrence_id ? null : $link->current_id( $post_id, $recurrence_id );

		// An occurrence off the schedule keeps its RSVPs, which `Rsvp` would read as another occurrence's.
		if ( null !== $recurrence_id && ! $link->has_occurrence( $post_id, $recurrence_id ) ) {
			return $statuses ? $this->linked_comment_ids( $post_id, $recurrence_id, $statuses ) : array();
		}

		$responses   = ( new Rsvp( $post_id, $recurrence_id ) )->responses();
		$comment_ids = array();

		foreach ( $statuses as $status ) {
			$comment_ids = array_merge( $comment_ids, array_column( $responses[ $status ]['records'], 'comment_id' ) );
		}

		return array_map( 'intval', $comment_ids );
	}

	/**
	 * The comment IDs of RSVPs linked to an occurrence, with the given statuses, whether or not the event still has it.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id       The event post ID.
	 * @param string   $recurrence_id The occurrence.
	 * @param string[] $statuses      The statuses to include.
	 *
	 * @return int[] The comment IDs.
	 */
	private function linked_comment_ids( int $post_id, string $recurrence_id, array $statuses ): array {
		$ids = Rsvp_Query::get_instance()->get_rsvps(
			array(
				'post_id'                  => $post_id,
				'fields'                   => 'ids',
				Occurrence_Link::QUERY_VAR => $recurrence_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One event's RSVPs.
				'tax_query'                => array(
					array(
						'taxonomy' => Rsvp_Status::TAXONOMY,
						'field'    => 'slug',
						'terms'    => $statuses,
					),
				),
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * An occurrence's start, in GMT, as reminders record it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence.
	 *
	 * @return string The start, or an empty string if the event doesn't have the occurrence or it's canceled.
	 */
	private function occurrence_start( int $post_id, string $recurrence_id ): string {
		// An occurrence whose ID a schedule change moved, as a timezone change does, is found where it went.
		$current    = Occurrence_Link::get_instance()->current_id( $post_id, $recurrence_id );
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $current );

		// An occurrence canceled since its reminder was queued isn't reminded.
		return null === $occurrence || $occurrence->is_canceled()
			? ''
			: $occurrence->start->setTimezone( new DateTimeZone( 'UTC' ) )->format( Event::DATETIME_FORMAT );
	}

	/**
	 * The payload entry naming an occurrence, for a repeating event's email.
	 *
	 * Left out for any other event, so its payload is as it was.
	 *
	 * @since TBD
	 *
	 * @param string|null $recurrence_id The occurrence, or null.
	 *
	 * @return array<string, string> The entry, or none.
	 */
	private static function occurrence_payload( ?string $recurrence_id ): array {
		return null === $recurrence_id ? array() : array( 'recurrence_id' => $recurrence_id );
	}

	/**
	 * The occurrence a queued promotion email is for.
	 *
	 * The promoted RSVP's occurrence when the email is sent, so an occurrence a schedule
	 * change moved since the email was queued is followed.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string|null The recurrence ID, or null for an event not kept per occurrence.
	 */
	private static function promoted_occurrence( array $payload ): ?string {
		return Occurrence_Link::get_instance()->occurrence_of( (int) ( $payload['comment_id'] ?? 0 ) );
	}

	/**
	 * The occurrence a queued email's payload is for.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $payload The payload.
	 *
	 * @return string|null The recurrence ID, or null for the event's own occurrence.
	 */
	private static function occurrence_of( array $payload ): ?string {
		$recurrence_id = $payload['recurrence_id'] ?? null;

		return is_string( $recurrence_id ) && '' !== $recurrence_id ? $recurrence_id : null;
	}

	/**
	 * Build a recipient row from an approved RSVP comment.
	 *
	 * Uses the account's email and display name when the RSVP belongs to a
	 * user, and names the RSVP's provider, which decides how the attendee is
	 * reached. An attendee without an email address is kept, since their
	 * provider may reach them another way. Returns null only when the RSVP's
	 * provider can't be resolved. An RSVP without an account is read as
	 * stored: queued emails are sent without a user, who would get an
	 * anonymous one without its address.
	 *
	 * @since 0.37.0
	 * @since TBD    Names the RSVP's provider, and keeps an attendee without an email address.
	 *               Includes anonymous RSVPs made without an account.
	 *
	 * @param WP_Comment $comment RSVP comment row from `Rsvp_Query::get_rsvps()`.
	 *
	 * @return Recipient|null Recipient row, or null when the RSVP has no provider.
	 */
	public static function build_comment_recipient( WP_Comment $comment ): ?array {
		$provider = Provider_Registry::get_instance()->for_comment( $comment );

		if ( null === $provider ) {
			return null;
		}

		$stored  = Comment_Access::get_stored_comment( (int) $comment->comment_ID ) ?? $comment;
		$user_id = intval( $comment->user_id );
		$user    = $user_id ? get_userdata( $user_id ) : false;

		return array(
			'is_user'    => (bool) $user_id,
			'user_id'    => $user_id,
			'comment_id' => (int) $comment->comment_ID,
			'email'      => $user ? $user->user_email : $stored->comment_author_email,
			'name'       => $user ? $user->display_name : $stored->comment_author,
			'provider'   => $provider::get_slug(),
		);
	}
}
