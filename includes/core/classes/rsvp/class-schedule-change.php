<?php
/**
 * Moves or cancels the RSVPs of the occurrences a schedule change removed.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Repeat\Rsvp_Choice;
use GatherPress\Core\Event\Repeat\Rsvp_Targets;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;

/**
 * Class Schedule_Change.
 *
 * Carries out what the organizer chose for one event's removed occurrences.
 * An RSVP is never linked to another occurrence: the old one is marked moved
 * or canceled and gives up its status, and a moved one gets a new RSVP on the
 * occurrence it moved to. The old one stays as a record. It isn't anyone's
 * response anymore, even if a later change brings its occurrence back.
 *
 * Only people attending or on the waiting list are affected. Someone who
 * isn't attending has no place to move, and an RSVP waiting for approval
 * isn't one yet.
 *
 * @since TBD
 */
final class Schedule_Change {

	/**
	 * Comment meta key saying what a schedule change did to an RSVP: `MOVED` or `CANCELED`.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const OUTCOME_META = 'gatherpress_rsvp_schedule_change';

	/**
	 * Comment meta key holding the comment ID of the RSVP a moved one was replaced by.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MOVED_TO_META = 'gatherpress_rsvp_moved_to';

	/**
	 * The outcome of an RSVP that moved to another occurrence.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MOVED = 'moved';

	/**
	 * The outcome of an RSVP canceled with its occurrence.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CANCELED = 'canceled';

	/**
	 * The statuses that hold a place, in the order their RSVPs move, so attendees get the free spots first.
	 *
	 * @since TBD
	 *
	 * @var Status[]
	 */
	const AFFECTED_STATUSES = array( Status::ATTENDING, Status::WAITING_LIST );

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 */
	public function __construct( protected readonly int $post_id ) {}

	/**
	 * Move or cancel the RSVPs of the occurrences a schedule change removed, and tell their attendees.
	 *
	 * Call it once the change is saved, holding the schedule's lock. An RSVP
	 * that can't be saved stays on its removed occurrence, as without a choice.
	 *
	 * @since TBD
	 *
	 * @param Rule[]               $previous The rules before the change.
	 * @param array<string, mixed> $choices  The choices, as `Rsvp_Choice::schema()` describes them.
	 *
	 * @return int[] The comment IDs of the RSVPs moved or canceled.
	 */
	public function handle( array $previous, array $choices ): array {
		if ( ! $choices || ! Occurrence_Link::get_instance()->applies_to( $this->post_id ) ) {
			return array();
		}

		$targets = new Rsvp_Targets( $this->post_id, ( new Event( $this->post_id ) )->rules()->all() );
		$moves   = array();
		$changed = array();

		foreach ( $this->removed( $previous ) as $occurrence ) {
			$choice = Rsvp_Choice::for_occurrence( $choices, $occurrence->recurrence_id );
			$states = Rsvp_Choice::KEEP === $choice ? array() : $this->affected( $occurrence->recurrence_id );
			$target = $states ? $targets->find( $choice, $occurrence ) : null;

			foreach ( $states as $state ) {
				$moves[] = array( $state, $target, $occurrence->recurrence_id );
			}
		}

		// Several occurrences can move to one, so everyone attending goes before anyone waiting. The sort is stable.
		usort( $moves, static fn( array $a, array $b ): int => $a[0]->is_waiting_list() <=> $b[0]->is_waiting_list() );

		try {
			foreach ( $moves as list( $state, $target, $recurrence_id ) ) {
				$comment_id = (int) $state->comment->comment_ID;
				$moved_to   = $this->apply( $state, $target );

				if ( null !== $moved_to ) {
					// Before any callback runs, so one that throws doesn't leave its attendee untold.
					$changed[ $comment_id ] = $recurrence_id;

					$this->announce( $comment_id, $moved_to );
				}
			}
		} finally {
			// Even when a callback throws partway, the people already moved or canceled are told.
			if ( $changed ) {
				Schedule_Change_Email::get_instance()->queue( $this->post_id, $changed );
			}
		}

		return array_keys( $changed );
	}

	/**
	 * How many RSVPs to an occurrence a choice would move or cancel.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return int The number of RSVPs.
	 */
	public function count_affected( string $recurrence_id ): int {
		return (int) Query::get_instance()->get_rsvps( $this->query_args( $recurrence_id ) + array( 'count' => true ) );
	}

	/**
	 * What a schedule change did to an RSVP, as organizers read it.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return string The label, or an empty string for any other RSVP.
	 */
	public static function label( int $comment_id ): string {
		return match ( get_comment_meta( $comment_id, self::OUTCOME_META, true ) ) {
			self::MOVED    => __( 'Moved to another occurrence', 'gatherpress' ),
			self::CANCELED => __( 'Canceled with its occurrence', 'gatherpress' ),
			default        => '',
		};
	}

	/**
	 * The RSVP a moved one was replaced by in the end, since a later change can move the replacement too.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The moved RSVP's comment ID.
	 *
	 * @return int The comment ID of the last RSVP in line, or 0 for one that wasn't moved.
	 */
	public static function replacement( int $comment_id ): int {
		$seen = array();
		$next = (int) get_comment_meta( $comment_id, self::MOVED_TO_META, true );

		while ( $next && ! isset( $seen[ $next ] ) ) {
			$seen[ $next ] = true;
			$next          = (int) get_comment_meta( $next, self::MOVED_TO_META, true );
		}

		return (int) array_key_last( $seen );
	}

	/**
	 * Point the RSVPs moved to one that is about to be deleted at the one that replaced it.
	 *
	 * Hooked to `delete_comment`. Its own link is deleted with it.
	 *
	 * @since TBD
	 *
	 * @param int|string $comment_id The comment ID.
	 *
	 * @return void
	 */
	public static function relink( $comment_id ): void {
		$next = (int) get_comment_meta( (int) $comment_id, self::MOVED_TO_META, true );

		if ( ! $next ) {
			return;
		}

		// phpcs:disable WordPress.DB.SlowDBQuery -- Only as a moved RSVP is deleted, on its own event's RSVPs.
		$earlier = Query::get_instance()->get_rsvps(
			array(
				'post_id'    => (int) get_comment( (int) $comment_id )?->comment_post_ID,
				'status'     => 'any',
				'fields'     => 'ids',
				'meta_query' => array(
					array(
						'key'   => self::MOVED_TO_META,
						'value' => (string) (int) $comment_id,
					),
				),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		foreach ( (array) $earlier as $id ) {
			update_comment_meta( (int) $id, self::MOVED_TO_META, $next );
		}
	}

	/**
	 * A comment meta query that leaves out moved and canceled RSVPs.
	 *
	 * @since TBD
	 *
	 * @return array<string, string> The meta query clause.
	 */
	public static function exclusion(): array {
		return array(
			'key'     => self::OUTCOME_META,
			'compare' => 'NOT EXISTS',
		);
	}

	/**
	 * The upcoming occurrences with RSVPs that the event had before the change and doesn't have now.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $previous The rules before the change.
	 *
	 * @return Occurrence[] The occurrences, in start order.
	 */
	protected function removed( array $previous ): array {
		$occurrences = ( new Event( $this->post_id ) )->occurrences();
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$removed     = array();

		foreach ( Occurrence_Link::get_instance()->occurrences_with_rsvps( $this->post_id ) as $id ) {
			if ( null !== $occurrences->find( $id ) ) {
				continue;
			}

			// An occurrence an earlier change removed isn't this change's to decide on.
			foreach ( $previous as $rule ) {
				$occurrence = $rule->find( $id, $this->post_id, Event_Status::STATUS_SCHEDULED );

				if ( $occurrence && $occurrence->start > $now ) {
					$removed[] = $occurrence;
					break;
				}
			}
		}

		return $removed;
	}

	/**
	 * The RSVPs to an occurrence that hold a place, attendees first, each in the order they were made.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return State[] The RSVPs.
	 */
	protected function affected( string $recurrence_id ): array {
		// Not through `Storage`, which reads no RSVPs for an occurrence the event no longer has.
		$comments = Query::get_instance()->get_rsvps( $this->query_args( $recurrence_id ) );
		$states   = array_values( Storage::hydrate_many( (array) $comments ) );

		usort(
			$states,
			static fn( State $a, State $b ): int => array(
				(int) $a->is_waiting_list(),
				$a->data->timestamp,
				(int) $a->comment->comment_ID,
			) <=> array(
				(int) $b->is_waiting_list(),
				$b->data->timestamp,
				(int) $b->comment->comment_ID,
			)
		);

		return $states;
	}

	/**
	 * The query for an occurrence's approved RSVPs that hold a place.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return array<string, mixed> The query arguments.
	 */
	protected function query_args( string $recurrence_id ): array {
		return array(
			'post_id'                  => $this->post_id,
			'status'                   => 'approve',
			Occurrence_Link::QUERY_VAR => $recurrence_id,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One event's RSVPs.
			'tax_query'                => array(
				array(
					'taxonomy' => Status::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array_column( self::AFFECTED_STATUSES, 'value' ),
				),
			),
		);
	}

	/**
	 * Move an RSVP to an occurrence, or cancel it when there is none that can take it.
	 *
	 * @since TBD
	 *
	 * @param State           $state  The RSVP.
	 * @param Occurrence|null $target The occurrence to move it to, or null to cancel it.
	 *
	 * @return int|null The comment ID of the RSVP that replaces it, 0 when it was canceled, or null when the old one
	 *                  was left as it was: it's no longer approved, or the new one couldn't be saved.
	 */
	protected function apply( State $state, ?Occurrence $target ): ?int {
		$comment_id = (int) $state->comment->comment_ID;

		// Read again, since a moderator can hold or trash an RSVP while the ones before it are moved.
		clean_comment_cache( $comment_id );

		if ( 'approved' !== wp_get_comment_status( $comment_id ) ) {
			return null;
		}

		$moved_to = $target ? $this->move( $state, $target ) : 0;

		if ( null !== $moved_to ) {
			$this->mark( $comment_id, $moved_to );
		}

		return $moved_to;
	}

	/**
	 * Give an RSVP's attendee an RSVP to another occurrence, unless they have one.
	 *
	 * The new RSVP follows the occurrence's own rules, so it goes on the
	 * waiting list when the occurrence is full. It is made as the organizer,
	 * since the RSVP window is for people responding.
	 *
	 * @since TBD
	 *
	 * @param State      $state  The RSVP.
	 * @param Occurrence $target The occurrence.
	 *
	 * @return int|null The comment ID of the attendee's RSVP to the occurrence, 0 when they get none there, or
	 *                  null when it couldn't be saved.
	 */
	protected function move( State $state, Occurrence $target ): ?int {
		return ( new Rsvp( $this->post_id, $target->recurrence_id ) )->as_organizer()->locked(
			function ( Rsvp $rsvp ) use ( $state, $target ): ?int {
				$identity = $this->stored_identity( $state );
				$existing = ( new Storage( $this->post_id, $target->recurrence_id ) )
					->get( $identity, $state->provider, 'any' );

				// What they answered for that occurrence stands, even one that waits for approval or was refused.
				if ( $existing ) {
					return $this->holds_place( $existing ) ? (int) $existing->comment->comment_ID : 0;
				}

				if ( ! $this->can_take( $rsvp, $state, $target ) ) {
					return 0;
				}

				$data  = new Data( $identity, Status::ATTENDING, $state->data->guests, $state->data->anonymous );
				$saved = $rsvp->process( new Intent( $data, $state->provider ) );

				if ( null === $saved ) {
					return null;
				}

				$this->copy_meta( (int) $state->comment->comment_ID, (int) $saved->comment->comment_ID );

				return (int) $saved->comment->comment_ID;
			}
		);
	}

	/**
	 * Whether an RSVP has a place, or will have one once it's approved.
	 *
	 * @since TBD
	 *
	 * @param State $state The RSVP.
	 *
	 * @return bool True for one attending or on the waiting list that is neither spam nor in the trash.
	 */
	protected function holds_place( State $state ): bool {
		return in_array( $state->data->status, self::AFFECTED_STATUSES, true )
			&& in_array( (string) $state->comment->comment_approved, array( '0', '1' ), true );
	}

	/**
	 * Whether an occurrence can take an RSVP.
	 *
	 * An occurrence can have RSVP settings of its own. One that doesn't allow
	 * anonymous RSVPs would publish the name of someone who asked to hide it.
	 *
	 * @since TBD
	 *
	 * @param Rsvp       $rsvp   The occurrence's RSVPs.
	 * @param State      $state  The RSVP to move.
	 * @param Occurrence $target The occurrence.
	 *
	 * @return bool True when it can.
	 */
	protected function can_take( Rsvp $rsvp, State $state, Occurrence $target ): bool {
		return $rsvp->is_enabled() && (
			! $state->data->anonymous
			|| Occurrence_Link::get_instance()->with_occurrence(
				$this->post_id,
				$target->recurrence_id,
				fn(): bool => (bool) get_post_meta( $this->post_id, 'gatherpress_enable_anonymous_rsvp', true )
			)
		);
	}

	/**
	 * Whose RSVP it is, with the name it was saved with.
	 *
	 * The name read for whoever saves the schedule can hide an anonymous attendee's.
	 *
	 * @since TBD
	 *
	 * @param State $state The RSVP.
	 *
	 * @return Identity The identity.
	 */
	protected function stored_identity( State $state ): Identity {
		$identity = new Identity( $state->data->identity->type, $state->data->identity->value );
		$stored   = Comment_Access::get_stored_comment( (int) $state->comment->comment_ID );
		$name     = (string) $stored?->comment_author;

		if ( '' !== $name ) {
			$identity->display_name = $name;
		}

		return $identity;
	}

	/**
	 * Copy what the attendee entered in the RSVP form to their new RSVP.
	 *
	 * @since TBD
	 *
	 * @param int $from The old RSVP's comment ID.
	 * @param int $to   The new RSVP's comment ID.
	 *
	 * @return void
	 */
	protected function copy_meta( int $from, int $to ): void {
		foreach ( (array) get_comment_meta( $from ) as $key => $values ) {
			$key = (string) $key;

			if ( 'gatherpress_event_updates_opt_in' === $key || str_starts_with( $key, 'gatherpress_custom_' ) ) {
				// Read without a key, values come serialized, and saving unslashes them.
				update_comment_meta( $to, $key, wp_slash( maybe_unserialize( $values[0] ) ) );
			}
		}
	}

	/**
	 * Mark an RSVP moved or canceled, and take away its status, so nothing counts it as a response.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 * @param int $moved_to   The comment ID of the RSVP that replaces it, or 0 for none.
	 *
	 * @return void
	 */
	protected function mark( int $comment_id, int $moved_to ): void {
		update_comment_meta( $comment_id, self::OUTCOME_META, $moved_to ? self::MOVED : self::CANCELED );

		if ( $moved_to ) {
			update_comment_meta( $comment_id, self::MOVED_TO_META, $moved_to );
		}

		wp_delete_object_term_relationships( $comment_id, Status::TAXONOMY );
		clean_comment_cache( $comment_id );
		Cache::delete( $this->post_id );
	}

	/**
	 * Tell other code an RSVP was moved or canceled.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 * @param int $moved_to   The comment ID of the RSVP that replaces it, or 0 for none.
	 *
	 * @return void
	 */
	protected function announce( int $comment_id, int $moved_to ): void {
		$outcome = $moved_to ? self::MOVED : self::CANCELED;

		/**
		 * Fires after a schedule change moved or canceled an RSVP, because it removed the RSVP's occurrence.
		 *
		 * @since TBD
		 *
		 * @param int    $comment_id The comment ID of the RSVP to the removed occurrence.
		 * @param string $outcome    `moved` or `canceled`.
		 * @param int    $moved_to   The comment ID of the attendee's RSVP to the occurrence it moved to, or 0.
		 * @param int    $post_id    The event post ID.
		 */
		do_action( 'gatherpress_rsvp_schedule_changed', $comment_id, $outcome, $moved_to, $this->post_id );
	}
}
