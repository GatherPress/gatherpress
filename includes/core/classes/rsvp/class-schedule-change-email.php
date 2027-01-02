<?php
/**
 * Tells attendees what a schedule change did to their RSVPs.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Email as Event_Email;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Traits\Singleton;
use WP_Comment;

/**
 * Class Schedule_Change_Email.
 *
 * Each person gets one email about a change, with a line for each of their
 * RSVPs it moved or canceled. It is about their own RSVP, so it skips the
 * event updates opt-in.
 *
 * @since TBD
 *
 * @phpstan-import-type Recipient from Mailer
 * @phpstan-import-type Payload from Mailer
 */
final class Schedule_Change_Email {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The Mailer type.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const TYPE = 'rsvp_schedule_change';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		Mailer::get_instance()->register(
			self::TYPE,
			array(
				'context'    => Mailer::CONTEXT_RSVP,
				'recipients' => $this->recipients( ... ),
				'compose'    => $this->compose( ... ),
			)
		);
	}

	/**
	 * Whether an RSVP has anyone to email.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return bool False when the RSVP is gone or nobody can be found for it.
	 */
	public function reaches( int $comment_id ): bool {
		$row = $this->recipient( $comment_id );

		// An account can be deleted after it RSVPs. Without an address, a provider of its own can still reach someone.
		return $row && ( ! $row['is_user'] || get_userdata( $row['user_id'] ) );
	}

	/**
	 * Queue the email about a change.
	 *
	 * @since TBD
	 *
	 * @param int                $post_id The event post ID.
	 * @param array<int, string> $changed The removed occurrence each RSVP the change moved or canceled was for, by
	 *                                    the RSVP's comment ID.
	 *
	 * @return bool True when the email is queued, false when it can't be or there is nobody to email.
	 */
	public function queue( int $post_id, array $changed ): bool {
		$people = array();

		foreach ( $changed as $comment_id => $recurrence_id ) {
			$row = $this->recipient( $comment_id );

			if ( $row ) {
				$people[ Event_Email::recipient_key( $row ) ][ $comment_id ] = $recurrence_id;
			}
		}

		return $people && Mailer::get_instance()->queue(
			self::TYPE,
			array(
				'post_id' => $post_id,
				// One entry per person, with all of their RSVPs.
				'rsvps'   => array_values( $people ),
			)
		);
	}

	/**
	 * The people a queued email goes to.
	 *
	 * @since TBD
	 *
	 * @param array $payload The queued email.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> Recipient rows.
	 */
	private function recipients( array $payload ): array {
		$rows = array();

		// Found through the first of a person's RSVPs that still exists.
		foreach ( (array) ( $payload['rsvps'] ?? array() ) as $theirs ) {
			$found = array_filter( array_map( array( $this, 'recipient' ), array_keys( (array) $theirs ) ) );

			if ( $found ) {
				// Paged by an ID that stays the same when the RSVP found is deleted between batches.
				$rows[] = reset( $found ) + array( 'page_id' => (int) array_key_first( $theirs ) );
			}
		}

		return $rows;
	}

	/**
	 * The recipient row of an RSVP's attendee.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return array|null The row, or null when the RSVP is gone or has no provider.
	 * @phpstan-return Recipient|null
	 */
	private function recipient( int $comment_id ): ?array {
		$comment = $comment_id ? get_comment( $comment_id ) : null;

		return $comment instanceof WP_Comment ? Event_Email::build_comment_recipient( $comment ) : null;
	}

	/**
	 * Build the email for one person.
	 *
	 * Read from the RSVPs as the email goes out, so someone who changed their
	 * new RSVP meanwhile isn't told what no longer holds. Shows the first
	 * occurrence they moved to, or else the first they had an RSVP for.
	 *
	 * @since TBD
	 *
	 * @param array $recipient The person.
	 * @param array $payload   The queued email.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	private function compose( array $recipient, array $payload ): array {
		$post_id  = (int) ( $payload['post_id'] ?? 0 );
		$link     = Occurrence_Link::get_instance();
		$lines    = array();
		$removed  = null;
		$moved_to = null;
		$changed  = array();

		$occurrences = ( new Event( $post_id ) )->occurrences();
		$change      = new Schedule_Change( $post_id );

		foreach ( (array) ( $payload['rsvps'] ?? array() ) as $theirs ) {
			$changed = isset( $theirs[ $recipient['comment_id'] ] ) ? $theirs : $changed;
		}

		foreach ( $changed as $comment_id => $old ) {
			// One deleted since doesn't say where it moved.
			if ( '' === Schedule_Change::label( (int) $comment_id ) ) {
				continue;
			}

			$old      = (string) $old;
			$new_id   = Schedule_Change::replacement( (int) $comment_id );
			$status   = $new_id ? Storage::get_status( $new_id ) : Status::NO_STATUS;
			$approval = $new_id ? wp_get_comment_status( $new_id ) : false;
			$new      = null;
			$waits    = false;

			if (
				in_array( $status, Schedule_Change::AFFECTED_STATUSES, true )
				&& in_array( $approval, array( 'approved', 'unapproved' ), true )
			) {
				$new = $link->linked_occurrence( $new_id, $post_id );
				// A later change can remove that occurrence too, and still have to move or cancel its approved RSVPs.
				$waits = 'approved' === $approval && $change->is_pending( $new );
			}

			$lines[]    = $this->line( $post_id, $old, $new, $status, 'unapproved' === $approval, $waits );
			$removed  ??= $old;
			$moved_to ??= $new && $occurrences->find( $new ) ? $new : null;
		}

		$title    = get_the_title( $post_id );
		$sections = array( 'recurrence_id' => $moved_to ?? $removed );

		if ( null !== $moved_to ) {
			$sections['rsvp_button_label'] = Event_Email::strings( $post_id )['change_rsvp_button'];
		}

		return Event_Email::get_instance()->build_event_email(
			$post_id,
			sprintf(
				/* translators: %s: Event title. */
				__( 'The schedule of %s changed.', 'gatherpress' ),
				$title
			) . "\n" . implode( "\n", $lines ),
			sprintf(
				/* translators: %s: Event title. */
				_x( 'Your RSVP for %s changed', 'Schedule change email subject', 'gatherpress' ),
				$title
			),
			// An event that isn't public has no page to send them to.
			null !== $moved_to && 'publish' === get_post_status( $post_id ),
			$sections
		);
	}

	/**
	 * What happened to one RSVP.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id The event post ID.
	 * @param string      $old     The removed occurrence's recurrence ID.
	 * @param string|null $current The recurrence ID of the occurrence the RSVP is for now, even a removed one, or
	 *                             null for none.
	 * @param Status      $status  The status of the RSVP there.
	 * @param bool        $held    Whether the RSVP there waits for approval.
	 * @param bool        $waits   Whether a later change still has to move or cancel the RSVP there.
	 *
	 * @return string The sentence.
	 */
	private function line(
		int $post_id,
		string $old,
		?string $current,
		Status $status,
		bool $held,
		bool $waits
	): string {
		$link        = Occurrence_Link::get_instance();
		$occurrences = ( new Event( $post_id ) )->occurrences();
		$label       = static fn( string $id ): string => $link->occurrence_for( $post_id, $id )?->label() ?? $id;
		// It can be back by the time the email goes out.
		$is_back = null !== $occurrences->find( $old );

		if ( null === $current ) {
			$message = $is_back
				/* translators: %s: The date of an occurrence that was removed and is back. */
				? __(
					'%s was taken off the schedule and then put back, but your RSVP for it was canceled.',
					'gatherpress'
				)
				/* translators: %s: The date of an occurrence that was removed. */
				: __( '%s is no longer on the schedule, and your RSVP for it was canceled.', 'gatherpress' );

			return sprintf( $message, $label( $old ) );
		}

		$removed = $is_back
			/* translators: %s: The date of an occurrence that was removed and is back. */
			? __( '%s was taken off the schedule and then put back.', 'gatherpress' )
			/* translators: %s: The date of an occurrence that was removed. */
			: __( '%s is no longer on the schedule.', 'gatherpress' );

		// Once the later change is carried out, the email about it says what became of the RSVP.
		if ( $waits ) {
			return sprintf( $removed, $label( $old ) ) . ' ' . __( 'Your RSVP is still being updated.', 'gatherpress' );
		}

		if ( null === $occurrences->find( $current ) ) {
			// A later change removed that one too, and kept its RSVPs.
			/* translators: %s: The date of the occurrence an RSVP moved to, which was removed too. */
			$message = __( 'Your RSVP moved to %s, but that date is no longer on the schedule.', 'gatherpress' );
		} elseif ( $held ) {
			/* translators: %s: The date of the occurrence an RSVP moved to. */
			$message = __( 'Your RSVP for %s is still waiting to be confirmed.', 'gatherpress' );
		} elseif ( Status::WAITING_LIST === $status ) {
			/* translators: %s: The date of the occurrence an RSVP moved to. */
			$message = __( 'You are on the waiting list for %s instead.', 'gatherpress' );
		} else {
			/* translators: %s: The date of the occurrence an RSVP moved to. */
			$message = __( 'Your RSVP is now for %s.', 'gatherpress' );
		}

		return sprintf( $removed, $label( $old ) ) . ' ' . sprintf( $message, $label( $current ) );
	}
}
