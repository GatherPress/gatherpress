<?php
/**
 * Class responsible for WP-CLI commands related to events within GatherPress.
 *
 * This class handles various WP-CLI commands specific to managing events in the GatherPress plugin.
 * Developers can use these commands to interact with and manage event-related functionalities via the command line.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Core\Commands;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Anonymity;
use GatherPress\Core\Rsvp\Counts as Rsvp_Counts;
use GatherPress\Core\Rsvp\Occurrence_Link;
use WP_CLI;

/**
 * WP-CLI commands for managing events within GatherPress.
 *
 * This class contains WP-CLI commands specifically designed for managing events in the GatherPress plugin.
 * Developers can use these commands to perform various actions on events, such as updating RSVP status.
 *
 * @package GatherPress\Core
 * @since 0.29.0
 */
final class Event_Cli extends WP_CLI {

	/**
	 * Update RSVP status for an event.
	 *
	 * This WP-CLI command allows you to update the RSVP status for a user attending an event.
	 *
	 * ## OPTIONS
	 *
	 * [--event_id=<event_id>]
	 * : ID of an event.
	 *
	 * [--user_id=<user_id>]
	 * : ID of a user.
	 *
	 * [--status=<status>]
	 * : Attendance status.
	 * ---
	 * default: attending
	 * options:
	 *  - attending
	 *  - not_attending
	 *  - waiting_list
	 * ---
	 *
	 * [--guests=<guests>]
	 * : Number of guests accompanying the attendee.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--occurrence=<recurrence_id>]
	 * : The occurrence of a repeating event, as its recurrence ID, such as 20261207T190000. Defaults to its first
	 * occurrence.
	 *
	 * [--anonymous=<anonymous>]
	 * : Whether to hide the attendee's identity from the public response list. Defaults to what the attendee
	 * chose, or 0 for a new RSVP.
	 * ---
	 * options:
	 *  - 0
	 *  - 1
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *    # Update RSVP for an event.
	 *    $ wp gatherpress event rsvp --event_id=525 --user_id=1 --status="not_attending"
	 *    Success: The RSVP status for Event ID "525" has been successfully set to "not_attending" for User ID "1".
	 *
	 *    # RSVP to one occurrence of a repeating event.
	 *    $ wp gatherpress event rsvp --event_id=525 --user_id=1 --occurrence=20261207T190000
	 *    Success: The RSVP status for Event ID "525" has been successfully set to "attending" for User ID "1".
	 *
	 *    # RSVP with two guests, anonymously.
	 *    $ wp gatherpress event rsvp --event_id=525 --user_id=1 --guests=2 --anonymous=1
	 *    Success: The RSVP status for Event ID "525" has been successfully set to "attending" for User ID "1".
	 *
	 * @since 0.29.0
	 * @since TBD    Takes the occurrence of a repeating event, and keeps an attendee anonymous unless told otherwise.
	 *
	 * @param string[]                   $args       Positional arguments for the script.
	 * @param array<string, string|bool> $assoc_args Associative arguments for the script.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function rsvp( array $args = array(), array $assoc_args = array() ): void {
		$event_id = (int) $assoc_args['event_id'];
		$user_id  = (int) $assoc_args['user_id'];
		$guests   = ! empty( $assoc_args['guests'] ) ? (int) $assoc_args['guests'] : 0;
		$status   = ! empty( $assoc_args['status'] ) ? (string) $assoc_args['status'] : 'attending';

		// Any value given is checked, even one PHP reads as empty, such as "0".
		$recurrence_id = isset( $assoc_args['occurrence'] ) ? (string) $assoc_args['occurrence'] : null;

		// The error message names this support, so gate on it rather than on event dates.
		if ( ! post_type_supports( (string) get_post_type( $event_id ), Rsvp::SUPPORT ) ) {
			self::error(
				sprintf(
					/* translators: %d: event ID. */
					__( 'Event ID "%d" does not exist or does not support RSVPs.', 'gatherpress' ),
					$event_id
				)
			);

			return; // @phpstan-ignore deadCode.unreachable
		}

		$link = Occurrence_Link::get_instance();

		if (
			null !== $recurrence_id
			&& ! ( $link->applies_to( $event_id ) && $link->has_occurrence( $event_id, $recurrence_id ) )
		) {
			self::error(
				sprintf(
					/* translators: %1$d: event ID, %2$s: recurrence ID. */
					__( 'Event ID "%1$d" has no occurrence "%2$s".', 'gatherpress' ),
					$event_id,
					$recurrence_id
				)
			);

			return; // @phpstan-ignore deadCode.unreachable
		}

		$rsvp = ( new Rsvp( $event_id, $recurrence_id ) )->as_organizer();

		// Without the option, the save keeps what the person chose.
		$anonymous = isset( $assoc_args['anonymous'] ) ? (int) $assoc_args['anonymous'] : null;
		$response  = $rsvp->save(
			$user_id,
			$status,
			$anonymous,
			$guests
		);

		// A save that didn't happen, such as an occurrence link that couldn't be written, comes back without its event.
		if ( empty( $response['post_id'] ) ) {
			$is_refused = $anonymous
				&& ( new Anonymity( new Rsvp( $event_id, $recurrence_id ) ) )->is_refused_for( $user_id, $status );

			self::error(
				sprintf(
					$is_refused
						/* translators: %1$d: event ID, %2$d: user ID. */
						? __(
							// phpcs:ignore Generic.Files.LineLength.TooLong
							'Event ID "%1$d" does not allow anonymous RSVPs, so the RSVP for User ID "%2$d" was not saved.',
							'gatherpress'
						)
						/* translators: %1$d: event ID, %2$d: user ID. */
						: __( 'The RSVP for Event ID "%1$d" could not be saved for User ID "%2$d".', 'gatherpress' ),
					$event_id,
					$user_id
				)
			);

			return; // @phpstan-ignore deadCode.unreachable
		}

		self::success(
			sprintf(
				/* translators: %1$d: event ID, %2$s: attendance status, %3$d: user ID. */
				__(
					'The RSVP status for Event ID "%1$d" has been successfully set to "%2$s" for User ID "%3$d".',
					'gatherpress'
				),
				$event_id,
				$response['status'],
				$user_id
			),
		);
	}

	/**
	 * Counts every event's approved RSVPs again, for sorting the events list by RSVPs.
	 *
	 * GatherPress keeps the counts current. Run this after changing RSVPs directly in the database.
	 *
	 * ## EXAMPLES
	 *
	 *    # Count every event's RSVPs again.
	 *    $ wp gatherpress event recount-rsvps
	 *    Success: The RSVPs of every event have been counted again.
	 *
	 * @subcommand recount-rsvps
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function recount_rsvps(): void {
		if ( ! Rsvp_Counts::get_instance()->fill( true ) ) {
			self::error( __( 'The RSVPs could not be counted.', 'gatherpress' ) );

			return; // @phpstan-ignore deadCode.unreachable
		}

		self::success( __( 'The RSVPs of every event have been counted again.', 'gatherpress' ) );
	}
}
