<?php
/**
 * Decides whether an RSVP can hide the attendee's name.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;

/**
 * Class Anonymity.
 *
 * An event, or an occurrence, can stop allowing anonymous RSVPs while people
 * have its page open, or after some RSVPed anonymously. Neither may publish a
 * name its owner asked to hide.
 *
 * @since TBD
 */
final class Anonymity {

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Rsvp $rsvp The RSVPs of the event, or of the occurrence.
	 */
	public function __construct( private readonly Rsvp $rsvp ) {
	}

	/**
	 * Whether the event, or the occurrence, lets people RSVP without showing their name.
	 *
	 * @since TBD
	 *
	 * @return bool True when anonymous RSVPs are allowed.
	 */
	public function is_allowed(): bool {
		return (bool) $this->rsvp->occurrence_meta( 'gatherpress_enable_anonymous_rsvp' );
	}

	/**
	 * Whether someone's request to be anonymous would be refused.
	 *
	 * @since TBD
	 *
	 * @param mixed  $identifier The user ID or email address.
	 * @param string $status     The RSVP status asked for.
	 *
	 * @return bool True when saving it would show their name.
	 */
	public function is_refused_for( mixed $identifier, string $status ): bool {
		return $this->is_refused( $this->rsvp->find( $identifier ), Status::try_from( $status ) );
	}

	/**
	 * Whether a request to be anonymous is refused, given the response already saved.
	 *
	 * @since TBD
	 *
	 * @param State|null $current_response The saved response, if any.
	 * @param Status     $status           The status asked for.
	 *
	 * @return bool True when the event doesn't allow it, unless the person is anonymous already or removes their RSVP.
	 */
	public function is_refused( ?State $current_response, Status $status ): bool {
		return Status::NO_STATUS !== $status && ! $this->constrain( true, $current_response );
	}

	/**
	 * Whether an organizer's change to someone's RSVP asks for it to be anonymous.
	 *
	 * The attendee manager and WP-CLI can change an RSVP without a word on
	 * anonymity. That keeps what the person chose, so their name doesn't show.
	 *
	 * @since TBD
	 *
	 * @param mixed $identifier The user ID or email address.
	 * @param mixed $requested  What the organizer asked for, or null when they didn't say.
	 *
	 * @return int 1 to hide the name, 0 to show it.
	 */
	public function requested_by_organizer( mixed $identifier, mixed $requested ): int {
		return (int) ( $requested ?? $this->rsvp->find( $identifier )?->data->anonymous );
	}

	/**
	 * Whether a response is saved as anonymous.
	 *
	 * Without the option there's no field to choose with, so a change to
	 * someone's RSVP keeps the anonymity it has.
	 *
	 * @since TBD
	 *
	 * @param bool       $requested        Whether the request asks to be anonymous.
	 * @param State|null $current_response The saved response, if any.
	 *
	 * @return bool True to hide the name.
	 */
	public function constrain( bool $requested, ?State $current_response ): bool {
		if ( $this->is_allowed() ) {
			return $requested;
		}

		return null !== $current_response && $current_response->data->anonymous;
	}
}
