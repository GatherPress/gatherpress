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
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Schedule;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Schedule_Transaction;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use WP_Comment;
use WP_Error;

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
 * The choices are saved with the schedule, before any RSVP changes, and each is
 * dropped once its occurrence has no RSVPs left to change. So those that can't
 * be saved, or that a request cut short never reached, can be counted and
 * finished later.
 *
 * RSVPs are read and changed in batches. Each choice notes the RSVPs a pass
 * stepped past because they stay where they are (`skip`, by status), and those
 * it couldn't read (`unreadable`), by comment ID, so the next run carries on
 * past them.
 *
 * @since TBD
 *
 * @phpstan-type Entry array{choice: string, start: string, skip?: array<string, int[]>, unreadable?: int[]}
 */
final class Schedule_Change {

	/**
	 * Comment meta key holding the comment ID of the RSVP a moved one was replaced by.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MOVED_TO_META = 'gatherpress_rsvp_moved_to';

	/**
	 * Post meta key holding the choices still to carry out, by the removed occurrence's recurrence ID.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const PENDING_META = '_gatherpress_pending_rsvp_choices';

	/**
	 * Post meta key holding the changes whose attendees are still to be emailed.
	 *
	 * The removed occurrence's recurrence ID, by the comment ID of the RSVP that
	 * was moved or canceled, or is about to be.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const UNSENT_META = '_gatherpress_unsent_rsvp_changes';

	/**
	 * How long one request moves and cancels RSVPs, in seconds, before it leaves the rest to `Schedule_Change_Job`.
	 *
	 * Well under `Lock::TIMEOUT`, so someone who responds meanwhile can
	 * wait for the schedule's lock instead of getting an error.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const TIME_LIMIT = 5;

	/**
	 * How many RSVPs are read and hydrated at once.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const BATCH_SIZE = 200;

	/**
	 * How a removed occurrence's start is saved, with its timezone, since its rule may be gone.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const START_FORMAT = 'Y-m-d H:i:s e';

	/**
	 * The `comment_approved` value of an RSVP that moved to another occurrence.
	 *
	 * On the comment itself, so reading approved RSVPs leaves it out without a join.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MOVED = 'gatherpress-moved';

	/**
	 * The `comment_approved` value of an RSVP canceled with its occurrence. The column holds 20 characters.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CANCELED = 'gatherpress-canceled';

	/**
	 * The `comment_approved` values of RSVPs kept only as a record.
	 *
	 * @since TBD
	 *
	 * @var string[]
	 */
	const RECORDS = array( self::MOVED, self::CANCELED );

	/**
	 * The statuses that hold a place, in the order their RSVPs move, so attendees get the free spots first.
	 *
	 * @since TBD
	 *
	 * @var Status[]
	 */
	const AFFECTED_STATUSES = array( Status::ATTENDING, Status::WAITING_LIST );

	/**
	 * How many RSVPs are loaded at once.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	protected readonly int $batch_size;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int $post_id    The event post ID.
	 * @param int $batch_size Optional. How many RSVPs are loaded at once, at least one. Default `BATCH_SIZE`.
	 */
	public function __construct(
		protected readonly int $post_id,
		int $batch_size = self::BATCH_SIZE
	) {
		$this->batch_size = max( 1, $batch_size );
	}

	/**
	 * Run a schedule change, and carry out the choices for the occurrences it removes once it's saved.
	 *
	 * Call it holding the schedule's lock. The choices are part of the
	 * schedule's write, so the schedule isn't saved without them.
	 *
	 * @since TBD
	 *
	 * @param callable             $write   The write, returning true once saved.
	 * @param array<string, mixed> $choices The choices, as `Schedule_Change_Choice::schema()` describes them.
	 *
	 * @return bool|WP_Error What the write returns.
	 */
	public function follow( callable $write, array $choices ): bool|WP_Error {
		$record = function ( mixed $carried, int $post_id, array $previous ) use ( $choices ): mixed {
			$skip = $this->post_id !== $post_id || false === $carried || is_wp_error( $carried );

			return $skip || $this->record( $previous, $choices ) ? $carried : false;
		};

		// After `Occurrence\Aliases` moves RSVPs with their occurrences at 10, so the rest are the removed ones'.
		add_filter( 'gatherpress_event_rules_write_result', $record, 11, 3 );

		try {
			$written = $write();
		} finally {
			remove_filter( 'gatherpress_event_rules_write_result', $record, 11 );
		}

		// Once the schedule is saved, so an RSVP that can't move doesn't undo it.
		if ( true === $written ) {
			$this->finish();
		}

		return $written;
	}

	/**
	 * Move or cancel the RSVPs still to be changed, and tell their attendees.
	 *
	 * Call it holding the schedule's lock. An RSVP that can't be saved stays on
	 * its removed occurrence, and its choice stays to be carried out by the next
	 * call, on the schedule as it is by then. So does an email that can't be
	 * queued.
	 *
	 * When there are too many for the time it has, or it's cut short,
	 * `Schedule_Change_Job` carries on. The emails wait for the last RSVP, so
	 * each person gets one.
	 *
	 * @since TBD
	 *
	 * @param int $seconds Optional. How long it can take before it leaves the rest to the job. Default `TIME_LIMIT`.
	 *
	 * @return int[] The comment IDs of the RSVPs moved or canceled.
	 */
	public function finish( int $seconds = self::TIME_LIMIT ): array {
		$job = Schedule_Change_Job::get_instance();

		// Before anything that takes long, since a request that is cut short can't.
		if ( $this->pending() && ! $job->is_scheduled( $this->post_id ) ) {
			$job->check_later( $this->post_id );
		}

		return $this->resume( $seconds );
	}

	/**
	 * Do what `finish()` does, for the job, which sees to its own next run.
	 *
	 * An event in the trash is left as it is, since its RSVPs are in the trash
	 * with it, and would count as done.
	 *
	 * @since TBD
	 *
	 * @param int $seconds Optional. How long it can take before it leaves the rest to the job. Default `TIME_LIMIT`.
	 *
	 * @return int[] The comment IDs of the RSVPs moved or canceled.
	 */
	public function resume( int $seconds = self::TIME_LIMIT ): array {
		if ( 'trash' === get_post_status( $this->post_id ) ) {
			return array();
		}

		$job     = Schedule_Change_Job::get_instance();
		$pending = Occurrence_Link::get_instance()->applies_to( $this->post_id ) ? $this->pending() : array();
		$changed = array();
		$paused  = false;

		// A new pass reads every RSVP again, so it counts the unreadable ones afresh.
		foreach ( $pending as $id => $entry ) {
			if ( empty( $entry['skip'] ) ) {
				unset( $pending[ $id ]['unreadable'] );
			}
		}

		try {
			$paused = $pending && ! $this->carry_out( $pending, $seconds, $changed );
		} finally {
			// Even when a callback throws partway, the people already moved or canceled are told.
			if ( $pending ) {
				wp_update_comment_count( $this->post_id );
			}

			if ( $paused ) {
				$this->save_pending( $pending );
			} else {
				$this->tell( $changed );
				$this->forget_finished( $pending );
			}
		}

		if ( $paused ) {
			$job->carry_on( $this->post_id );
		} else {
			$job->clear( $this->post_id );
		}

		return array_keys( $changed );
	}

	/**
	 * Move or cancel RSVPs, as many as there is time for.
	 *
	 * Several occurrences can move to one, so those of everyone attending go
	 * before those of anyone waiting.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, array<string, mixed>> $pending The choices, by recurrence ID. Notes how far it got.
	 * @param int                                     $seconds How long it can take.
	 * @param array<int, string>                      $changed Filled with the removed occurrence of each RSVP it
	 *                                                         changed, by comment ID.
	 * @phpstan-param array<int|string, Entry> $pending
	 *
	 * @return bool False when it ran out of time.
	 */
	protected function carry_out( array &$pending, int $seconds, array &$changed ): bool {
		$end     = microtime( true ) + $seconds;
		$targets = new Schedule_Change_Targets( $this->post_id, ( new Event( $this->post_id ) )->rules()->all() );
		$tried   = false;

		foreach ( self::AFFECTED_STATUSES as $status ) {
			foreach ( array_keys( $pending ) as $id ) {
				$stop = $this->carry_out_batches(
					(string) $id,
					$status,
					$pending[ $id ],
					$targets,
					$end,
					$tried,
					$changed
				);

				if ( null !== $stop ) {
					return $stop;
				}
			}
		}

		return true;
	}

	/**
	 * Move or cancel one removed occurrence's RSVPs with a status, a batch at a time.
	 *
	 * @since TBD
	 *
	 * @param string                  $recurrence_id The occurrence's recurrence ID.
	 * @param Status                  $status        The status.
	 * @param array<string, mixed>    $entry         Its choice, which notes what stays.
	 * @param Schedule_Change_Targets $targets       Finds where they can move.
	 * @param float                   $end           When the time is up, as `microtime( true )` gives it.
	 * @param bool                    $tried         Whether one was tried yet. Set once one is.
	 * @param array<int, string>      $changed       Gets the removed occurrence of each RSVP it changed, by comment ID.
	 * @phpstan-param Entry $entry
	 *
	 * @return bool|null Null once none is left to try, or what `carry_out()` returns when it stops here.
	 */
	protected function carry_out_batches(
		string $recurrence_id,
		Status $status,
		array &$entry,
		Schedule_Change_Targets $targets,
		float $end,
		bool &$tried,
		array &$changed
	): ?bool {
		$full = true;

		while ( $full ) {
			// Not before one was tried, so each run gets further.
			if ( $tried && microtime( true ) >= $end ) {
				return false;
			}

			$comments = $this->batch( $recurrence_id, $status, $entry['skip'][ $status->value ] ?? array() );
			$full     = count( $comments ) === $this->batch_size;

			if ( ! $comments ) {
				return null;
			}

			$moves = $this->moves( $recurrence_id, $entry, $comments, $targets );

			// Without a note of who to email, they stay as they are, for a retry.
			if ( $moves && ! $this->expect( $moves ) ) {
				return true;
			}

			foreach ( $comments as $comment ) {
				if ( $tried && microtime( true ) >= $end ) {
					return false;
				}

				$tried = true;

				$comment_id = (int) $comment->comment_ID;

				$this->attempt( $comment_id, $moves[ $comment_id ] ?? null, $status, $entry, $changed );
			}
		}

		return null;
	}

	/**
	 * Move or cancel one RSVP of a batch, or step past it when it stays where it is.
	 *
	 * @since TBD
	 *
	 * @param int                  $comment_id The RSVP's comment ID.
	 * @param array|null           $move       The RSVP as `moves()` returns it, or null when it can't be read.
	 * @param Status               $status     The status the batch was read by.
	 * @param array<string, mixed> $entry      Its occurrence's choice, which notes what stays.
	 * @param array<int, string>   $changed    Gets the removed occurrence of an RSVP it changed, by comment ID.
	 * @phpstan-param array{0: State, 1: Occurrence|null, 2: string}|null $move
	 * @phpstan-param Entry $entry
	 *
	 * @return void
	 */
	protected function attempt(
		int $comment_id,
		?array $move,
		Status $status,
		array &$entry,
		array &$changed
	): void {
		if ( $move ) {
			list( $state, $target, $recurrence_id ) = $move;

			$moved_to = $this->apply( $state, $target );

			if ( null !== $moved_to ) {
				// Before any callback runs, so one that throws doesn't leave its attendee untold.
				$changed[ $comment_id ] = $recurrence_id;

				$this->announce( $comment_id, $moved_to );

				return;
			}

			// One that was held or trashed meanwhile has left the query, so it isn't stepped past.
			if ( 'approved' !== wp_get_comment_status( $comment_id ) ) {
				return;
			}
		} else {
			$entry['unreadable'][] = $comment_id;
		}

		$entry['skip'][ $status->value ][] = $comment_id;
	}

	/**
	 * Save which RSVPs are about to change, with those whose attendees are still to be emailed.
	 *
	 * So the people already moved or canceled when the request is cut short are
	 * emailed later. Those that aren't are left out when it's read.
	 *
	 * @since TBD
	 *
	 * @param array $moves The RSVPs, as `moves()` returns them.
	 * @phpstan-param array<int, array{0: State, 1: Occurrence|null, 2: string}> $moves
	 *
	 * @return bool False when they can't be saved.
	 */
	protected function expect( array $moves ): bool {
		$expected = array();

		foreach ( $moves as list( $state, , $recurrence_id ) ) {
			$expected[ (int) $state->comment->comment_ID ] = $recurrence_id;
		}

		$stored    = get_post_meta( $this->post_id, self::UNSENT_META, true );
		$expected += is_array( $stored ) ? $stored : array();

		update_post_meta( $this->post_id, self::UNSENT_META, $expected );

		// Read back, since saving what is there already gives false too.
		return get_post_meta( $this->post_id, self::UNSENT_META, true ) === $expected;
	}

	/**
	 * Whether anything is left to do, whatever the state of the event.
	 *
	 * @since TBD
	 *
	 * @return bool True when choices or unsent emails are saved.
	 */
	public function is_left(): bool {
		return metadata_exists( 'post', $this->post_id, self::PENDING_META )
			|| metadata_exists( 'post', $this->post_id, self::UNSENT_META );
	}

	/**
	 * Whether the RSVPs left to change are still being moved or canceled in the background.
	 *
	 * @since TBD
	 *
	 * @return bool True while the job is scheduled.
	 */
	public function carries_on(): bool {
		return Schedule_Change_Job::get_instance()->is_scheduled( $this->post_id );
	}

	/**
	 * How many RSVPs a schedule change should have moved or canceled, but couldn't.
	 *
	 * @since TBD
	 *
	 * @return int The number of RSVPs.
	 */
	public function unfinished(): int {
		$pending = $this->pending();
		$left    = $pending ? $this->left( $pending ) : array();

		// When they can't be counted, there is at least one for each occurrence.
		return null === $left ? count( $pending ) : array_sum( $left );
	}

	/**
	 * How many RSVPs were moved or canceled without their attendees being emailed.
	 *
	 * @since TBD
	 *
	 * @return int The number of RSVPs, or 0 while the job is still to email them.
	 */
	public function unsent(): int {
		return $this->carries_on() ? 0 : count( $this->untold() );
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
		return match ( get_comment( $comment_id )?->comment_approved ) {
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
	 * Queue the email about RSVPs that were moved or canceled, with those an earlier try couldn't queue.
	 *
	 * @since TBD
	 *
	 * @param array<int, string> $changed The removed occurrence each RSVP was for, by the RSVP's comment ID.
	 *
	 * @return void
	 */
	protected function tell( array $changed ): void {
		$email  = Schedule_Change_Email::get_instance();
		$untold = $this->untold( $changed );
		$told   = ! $untold;
		$note   = static function ( string $type ) use ( &$told ): void {
			$told = $told || Schedule_Change_Email::TYPE === $type;
		};

		// First, so the email counts as queued even when another callback throws, and isn't queued again.
		add_action( 'gatherpress_email_queued', $note, PHP_INT_MIN );

		try {
			if ( $untold ) {
				$email->queue( $this->post_id, $untold );
			}
		} finally {
			remove_action( 'gatherpress_email_queued', $note, PHP_INT_MIN );

			// Kept when a callback throws before that, since the RSVPs aren't changed again.
			if ( $told ) {
				delete_post_meta( $this->post_id, self::UNSENT_META );
			} else {
				update_post_meta( $this->post_id, self::UNSENT_META, $untold );
			}
		}
	}

	/**
	 * The changes whose attendees are still to be emailed, without those there is nothing left to say about.
	 *
	 * Those are RSVPs that are gone or were restored, that have nobody to
	 * email, or whose removed occurrence and the one they moved to have
	 * both started.
	 *
	 * @since TBD
	 *
	 * @param array<int, string> $changed Optional. Changes to add to those saved. Default empty.
	 *
	 * @return array<int, string> The removed occurrence each RSVP was for, by the RSVP's comment ID.
	 */
	protected function untold( array $changed = array() ): array {
		$stored = get_post_meta( $this->post_id, self::UNSENT_META, true );
		$stored = $changed + ( is_array( $stored ) ? $stored : array() );

		_prime_comment_caches( array_keys( $stored ) );

		return array_filter(
			$stored,
			fn( mixed $recurrence_id, int|string $comment_id ): bool => is_string( $recurrence_id )
				&& '' !== self::label( (int) $comment_id )
				&& Schedule_Change_Email::get_instance()->reaches( (int) $comment_id )
				&& $this->is_news( (int) $comment_id, $recurrence_id ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Whether a change to an RSVP still matters to its attendee.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id    The RSVP's comment ID.
	 * @param string $recurrence_id The removed occurrence it was for.
	 *
	 * @return bool True until that occurrence, and the one the RSVP moved to, have started.
	 */
	protected function is_news( int $comment_id, string $recurrence_id ): bool {
		$link     = Occurrence_Link::get_instance();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$is_ahead = fn( string $id ): bool => $link->occurrence_for( $this->post_id, $id )?->start > $now;

		// Only looks up the one it moved to when it has to.
		if ( $is_ahead( $recurrence_id ) ) {
			return true;
		}

		$moved_to = self::replacement( $comment_id );

		return $moved_to && $is_ahead( $link->linked_occurrence( $moved_to, $this->post_id ) );
	}

	/**
	 * Save the choices for the occurrences a schedule change removed, with those still to be carried out.
	 *
	 * @since TBD
	 *
	 * @param Rule[]               $previous The rules before the change.
	 * @param array<string, mixed> $choices  The choices, as `Schedule_Change_Choice::schema()` describes them.
	 *
	 * @return bool False when the RSVPs can't be read or the choices can't be saved.
	 */
	protected function record( array $previous, array $choices ): bool {
		// The schedule changes where RSVPs can go, so every one is tried again.
		$pending = array_map(
			static fn( array $entry ): array => array(
				'choice' => $entry['choice'],
				'start'  => $entry['start'],
			),
			$this->pending()
		);
		$applies = ( $choices || $pending ) && Occurrence_Link::get_instance()->applies_to( $this->post_id );
		$counts  = $applies ? $this->counts() : array();

		if ( null === $counts ) {
			return false;
		}

		foreach ( $this->removed( $previous, array_map( 'strval', array_keys( $counts ) ) ) as $occurrence ) {
			$choice = Schedule_Change_Choice::for_occurrence( $choices, $occurrence->recurrence_id );

			// An occurrence that came back and is removed again gets this change's choice, not an earlier one's.
			unset( $pending[ $occurrence->recurrence_id ] );

			if ( Schedule_Change_Choice::KEEP !== $choice ) {
				$pending[ $occurrence->recurrence_id ] = array(
					'choice' => $choice->value,
					'start'  => $occurrence->start->format( self::START_FORMAT ),
				);
			}
		}

		return $this->save_pending( $pending );
	}

	/**
	 * The choices still to be carried out, without those for occurrences that are back on the schedule or have passed.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, array<string, string>> The choices, by recurrence ID, in occurrence order.
	 * @phpstan-return array<int|string, Entry>
	 */
	protected function pending(): array {
		$stored = get_post_meta( $this->post_id, self::PENDING_META, true );

		if ( ! $stored || ! is_array( $stored ) ) {
			return array();
		}

		$occurrences = ( new Event( $this->post_id ) )->occurrences();
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$pending     = array_filter(
			$stored,
			static fn( mixed $entry, int|string $id ): bool => is_array( $entry )
				&& isset( $entry['choice'], $entry['start'] )
				&& null !== Schedule_Change_Choice::tryFrom( $entry['choice'] )
				&& date_create_immutable( $entry['start'] ) > $now
				&& null === $occurrences->find( (string) $id ),
			ARRAY_FILTER_USE_BOTH
		);

		// A recurrence ID starts with its day.
		ksort( $pending, SORT_STRING );

		return $pending;
	}

	/**
	 * Whether the RSVPs of a removed occurrence are still to be moved or canceled.
	 *
	 * Also when they couldn't be saved, and wait for a retry.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return bool True until its choice is carried out, or no longer applies.
	 */
	public function is_pending( string $recurrence_id ): bool {
		return isset( $this->pending()[ $recurrence_id ] );
	}

	/**
	 * Save the choices still to be carried out.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, array<string, string>> $pending The choices, by recurrence ID.
	 * @phpstan-param array<int|string, Entry> $pending
	 *
	 * @return bool False when they can't be saved.
	 */
	protected function save_pending( array $pending ): bool {
		if ( $pending ) {
			update_post_meta( $this->post_id, self::PENDING_META, $pending );
		} else {
			delete_post_meta( $this->post_id, self::PENDING_META );
		}

		$expected = $pending ? $pending : '';

		// Read back, since saving what is there already gives false too.
		return get_post_meta( $this->post_id, self::PENDING_META, true ) === $expected;
	}

	/**
	 * Drop the choices of occurrences with no RSVPs left to change.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, array<string, string>> $pending The choices, by recurrence ID.
	 * @phpstan-param array<int|string, Entry> $pending
	 *
	 * @return void
	 */
	protected function forget_finished( array $pending ): void {
		$left = $pending ? $this->left( $pending ) : null;

		// Without a count, or any to count, none is known to be finished.
		if ( null === $left ) {
			return;
		}

		$unfinished = array_intersect_key( $pending, $left );

		// The next run starts from the top, to try again what stayed.
		foreach ( array_keys( $unfinished ) as $id ) {
			unset( $unfinished[ $id ]['skip'] );
		}

		$this->save_pending( $unfinished );
	}

	/**
	 * How many RSVPs each occurrence has left to change.
	 *
	 * Without those the last pass couldn't read as anyone's, such as from a
	 * deleted account, that are still left. They stay as they are, and trying
	 * again wouldn't change that. Nothing is loaded to count them.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, array<string, mixed>> $pending The choices, by recurrence ID.
	 * @phpstan-param array<int|string, Entry> $pending
	 *
	 * @return array<int|string, int>|null The counts by recurrence ID, for occurrences that have any left, or null when
	 *                                     they can't be read.
	 */
	protected function left( array $pending ): ?array {
		$counts = $this->counts();

		if ( null === $counts ) {
			return null;
		}

		$left = array_intersect_key( $counts, $pending );

		foreach ( $left as $id => $count ) {
			$unreadable  = $this->count_left( (string) $id, $pending[ $id ]['unreadable'] ?? array() );
			$left[ $id ] = max( 0, $count - $unreadable );
		}

		return array_filter( $left );
	}

	/**
	 * How many of some RSVPs to an occurrence are still approved and hold a place.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param int[]  $comment_ids   The RSVPs' comment IDs.
	 *
	 * @return int The number of RSVPs.
	 */
	protected function count_left( string $recurrence_id, array $comment_ids ): int {
		if ( ! $comment_ids ) {
			return 0;
		}

		return (int) Query::get_instance()->get_rsvps(
			array(
				'count'       => true,
				'comment__in' => $comment_ids,
			) + $this->query_args( $recurrence_id, ...self::AFFECTED_STATUSES )
		);
	}

	/**
	 * The next approved RSVPs to an occurrence with a status, in the order they were made.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param Status $status        The status.
	 * @param int[]  $stay          The comment IDs of those to leave out, as they stay where they are.
	 *
	 * @return WP_Comment[] Up to a batch of comments.
	 */
	protected function batch( string $recurrence_id, Status $status, array $stay ): array {
		// Not through `Storage`, which reads no RSVPs for an occurrence the event no longer has.
		$comments = (array) Query::get_instance()->get_rsvps(
			array(
				'number'          => $this->batch_size,
				'comment__not_in' => $stay,
				'orderby'         => array(
					'comment_date' => 'ASC',
					'comment_ID'   => 'ASC',
				),
			) + $this->query_args( $recurrence_id, $status )
		);

		return array_values(
			array_filter( $comments, static fn( mixed $comment ): bool => $comment instanceof WP_Comment )
		);
	}

	/**
	 * How many RSVPs that hold a place each occurrence has.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, int>|null The counts by recurrence ID, for occurrences that have any, or null when
	 *                                     they can't be read.
	 */
	protected function counts(): ?array {
		$counts = Occurrence_Link::get_instance()->count_rsvps( $this->post_id, self::AFFECTED_STATUSES );

		// Not array_column(), which drops the IDs.
		$matching = array_map( static fn( array $count ): int => $count['matching'], $counts ?? array() );

		return null === $counts ? null : array_filter( $matching );
	}

	/**
	 * A batch of RSVPs to change, each with the occurrence it moves to.
	 *
	 * @since TBD
	 *
	 * @param string                  $recurrence_id Their removed occurrence's recurrence ID.
	 * @param array<string, mixed>    $entry         Its choice.
	 * @param WP_Comment[]            $comments      The RSVPs.
	 * @param Schedule_Change_Targets $targets       Finds where they can move.
	 * @phpstan-param Entry $entry
	 *
	 * @return array<int, array{0: State, 1: Occurrence|null, 2: string}> Each RSVP, the occurrence it moves to or null
	 *                                                                    to cancel it, and its removed occurrence's ID,
	 *                                                                    by comment ID. Without those that can't be
	 *                                                                    read.
	 */
	protected function moves(
		string $recurrence_id,
		array $entry,
		array $comments,
		Schedule_Change_Targets $targets
	): array {
		$states = Storage::hydrate_many( $comments );

		if ( ! $states ) {
			return array();
		}

		$start   = new DateTimeImmutable( $entry['start'] );
		$all_day = 8 === strlen( $recurrence_id );
		$removed = new Occurrence( $this->post_id, $recurrence_id, $start, $start, $all_day );
		$target  = $targets->find( Schedule_Change_Choice::from( $entry['choice'] ), $removed );

		return array_map(
			static fn( State $state ): array => array( $state, $target, $recurrence_id ),
			$states
		);
	}

	/**
	 * The upcoming occurrences, of some with RSVPs, that the event had before the change and doesn't have now.
	 *
	 * @since TBD
	 *
	 * @param Rule[]   $previous The rules before the change.
	 * @param string[] $ids      The recurrence IDs of occurrences with RSVPs.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function removed( array $previous, array $ids ): array {
		$occurrences = ( new Event( $this->post_id ) )->occurrences();
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$moves       = Move::of_occurrences( $this->post_id );
		$schedule    = new Schedule( $this->post_id, $previous, Event_Status::STATUS_SCHEDULED, $moves );
		$removed     = array();

		foreach ( $ids as $id ) {
			if ( null !== $occurrences->find( $id ) ) {
				continue;
			}

			// An occurrence an earlier change removed isn't this change's to decide on.
			$occurrence = $schedule->find( $id );

			if ( $occurrence && $occurrence->start > $now ) {
				$removed[] = $occurrence;
			}
		}

		return $removed;
	}

	/**
	 * The query for an occurrence's approved RSVPs with any of some statuses.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param Status ...$statuses   The statuses.
	 *
	 * @return array<string, mixed> The query arguments.
	 */
	protected function query_args( string $recurrence_id, Status ...$statuses ): array {
		return array(
			'post_id'                  => $this->post_id,
			'status'                   => 'approve',
			Occurrence_Link::QUERY_VAR => $recurrence_id,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One event's RSVPs.
			'tax_query'                => array(
				array(
					'taxonomy' => Status::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array_map( static fn( Status $status ): string => $status->value, $statuses ),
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
	 *                  was left as it was: it's no longer approved, or the change couldn't be saved.
	 */
	protected function apply( State $state, ?Occurrence $target ): ?int {
		$comment_id = (int) $state->comment->comment_ID;

		// Read again, since a moderator can hold or trash an RSVP while the ones before it are moved.
		clean_comment_cache( $comment_id );

		if ( 'approved' !== wp_get_comment_status( $comment_id ) ) {
			return null;
		}

		if ( ! $target ) {
			return $this->together( $comment_id, static fn(): int => 0 );
		}

		// The locks go around the transaction, so nobody counts the free spots before the new RSVP can be seen.
		return ( new Rsvp( $this->post_id, $target->recurrence_id ) )->locked(
			fn(): ?int => $this->together( $comment_id, fn(): ?int => $this->move( $state, $target ) )
		);
	}

	/**
	 * Replace an RSVP and mark it as one write.
	 *
	 * So a failure leaves it as it was, and its attendee without a second one.
	 *
	 * On a database without transactions, a new RSVP can be left without its
	 * link, and the next try uses it.
	 *
	 * @since TBD
	 *
	 * @param int              $comment_id The RSVP's comment ID.
	 * @param callable(): ?int $replace  Makes the RSVP that replaces it, and returns what `move()` does.
	 *
	 * @return int|null What `$replace` returned, or null when nothing was saved.
	 */
	protected function together( int $comment_id, callable $replace ): ?int {
		$moved_to = null;
		$saved    = false;

		try {
			$saved = ( new Schedule_Transaction( $this->post_id ) )->run(
				function () use ( $comment_id, $replace, &$moved_to ): bool {
					$moved_to = $replace();

					return null !== $moved_to && $this->mark( $comment_id, $moved_to );
				}
			);
		} finally {
			// What was read during the write may have been undone.
			if ( true !== $saved ) {
				$this->forget_undone( array_filter( array( $comment_id, $moved_to ) ) );
			}
		}

		return true === $saved ? $moved_to : null;
	}

	/**
	 * Drop what is cached about RSVPs whose change was undone.
	 *
	 * @since TBD
	 *
	 * @param int[] $comment_ids The RSVPs' comment IDs.
	 *
	 * @return void
	 */
	protected function forget_undone( array $comment_ids ): void {
		foreach ( $comment_ids as $comment_id ) {
			wp_cache_delete( $comment_id, 'comment_meta' );
			clean_object_term_cache( $comment_id, 'comment' );
		}

		clean_comment_cache( $comment_ids );
		( new Cache( $this->post_id ) )->delete();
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
					->get( $identity, $state->provider, array( 'approve', 'hold', 'spam', 'trash' ) );

				// What they answered for that occurrence stands, even one that waits for approval or was refused. An
				// approved one without a status isn't an answer, but one an earlier try couldn't save in full.
				if ( $existing && ! $this->is_partly_saved( $existing ) ) {
					return $this->holds_place( $existing ) ? (int) $existing->comment->comment_ID : 0;
				}

				// One saved in part can be the attendee's own, so a name it hides stays hidden.
				$anonymous = $state->data->anonymous || ( $existing && $existing->data->anonymous );

				if ( ! $this->can_take( $rsvp, $anonymous, $target ) ) {
					return 0;
				}

				$data  = new Data( $identity, Status::ATTENDING, $state->data->guests, $anonymous );
				$saved = $rsvp->process( new Intent( $data, $state->provider ) );

				// Saved without its status, it isn't a place anyone has.
				if ( null === $saved || ! $this->holds_place( $saved ) ) {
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
	 * Whether an RSVP was saved without its status.
	 *
	 * @since TBD
	 *
	 * @param State $state The RSVP.
	 *
	 * @return bool True for an approved one without a status.
	 */
	protected function is_partly_saved( State $state ): bool {
		return Status::NO_STATUS === $state->data->status && '1' === (string) $state->comment->comment_approved;
	}

	/**
	 * Whether an occurrence can take an RSVP.
	 *
	 * An occurrence can have RSVP settings of its own. One that doesn't allow
	 * anonymous RSVPs would publish the name of someone who asked to hide it.
	 *
	 * @since TBD
	 *
	 * @param Rsvp       $rsvp      The occurrence's RSVPs.
	 * @param bool       $anonymous Whether the RSVP hides its attendee's name.
	 * @param Occurrence $target    The occurrence.
	 *
	 * @return bool True when it can.
	 */
	protected function can_take( Rsvp $rsvp, bool $anonymous, Occurrence $target ): bool {
		return $rsvp->is_enabled() && (
			! $anonymous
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
	 * The link to its new RSVP goes first, and the RSVP isn't marked without it:
	 * its attendee would be told it was canceled.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 * @param int $moved_to   The comment ID of the RSVP that replaces it, or 0 for none.
	 *
	 * @return bool False when it can't be saved, and the caller undoes what was.
	 */
	protected function mark( int $comment_id, int $moved_to ): bool {
		global $wpdb;

		if ( $moved_to ) {
			update_comment_meta( $comment_id, self::MOVED_TO_META, $moved_to );
		} else {
			// One that an earlier try left, for an RSVP its attendee has canceled since.
			delete_comment_meta( $comment_id, self::MOVED_TO_META );
		}

		// Read back, since saving the link that is there already gives false too.
		if ( (int) get_comment_meta( $comment_id, self::MOVED_TO_META, true ) !== $moved_to ) {
			return false;
		}

		// Not wp_update_comment(), which would write back the name get_comment() hides for an anonymous attendee.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row by primary key. Its cache is cleared below.
		$marked = $wpdb->update(
			$wpdb->comments,
			array( 'comment_approved' => $moved_to ? self::MOVED : self::CANCELED ),
			array( 'comment_ID' => $comment_id )
		);

		if ( false === $marked ) {
			return false;
		}

		wp_delete_object_term_relationships( $comment_id, Status::TAXONOMY );
		clean_comment_cache( $comment_id );
		( new Cache( $this->post_id ) )->delete();
		Counts::get_instance()->mark( $this->post_id );

		return true;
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
		 * @param string $outcome    `Schedule_Change::MOVED` or `Schedule_Change::CANCELED`.
		 * @param int    $moved_to   The comment ID of the attendee's RSVP to the occurrence it moved to, or 0.
		 * @param int    $post_id    The event post ID.
		 */
		do_action( 'gatherpress_rsvp_schedule_changed', $comment_id, $outcome, $moved_to, $this->post_id );
	}
}
