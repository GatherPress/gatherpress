<?php
/**
 * Emails attendees when a schedule change moves, removes or brings back the occurrence they RSVP'd to.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Schedule;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Rsvp\Response\Status as Rsvp_Status;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use WP_Post;

/**
 * Class Schedule_Notifier.
 *
 * A change to a repeating event's schedule moves RSVPs with their occurrences,
 * and leaves those of a removed occurrence behind. Either way it's about the
 * attendee's own RSVP, so like the waiting list email it's sent without the
 * organizer, whatever the attendee's event updates opt-in.
 *
 * Each RSVP whose occurrence a write moves or removes gets a record of the
 * occurrence its attendee last heard of. A few minutes after the last change,
 * each record is compared with the RSVP's occurrence by then, so several saves
 * give one email, and a change that was put back gives none.
 *
 * An RSVP whose attendee was told that its occurrence is gone keeps a note of
 * that, so they can be told when a later change brings the occurrence back.
 *
 * @since TBD
 *
 * @phpstan-import-type Recipient from Mailer
 * @phpstan-import-type Payload from Mailer
 * @phpstan-import-type ComposedEmail from Mailer
 * @phpstan-type Moment array{id: string, start: int, end: int, timezone: string, all_day: bool}
 * @phpstan-type Moved array{job: string, from: Moment, to: Moment|null}
 */
final class Schedule_Notifier {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The Mailer type for the email about a moved or removed occurrence.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MAIL_TYPE = 'event_schedule_change';

	/**
	 * Setting that turns the emails off.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const SETTING = 'enable_schedule_change_emails';

	/**
	 * Cron action that compares an event's records and queues the email.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const JOB_HOOK = 'gatherpress_event_schedule_change_notify';

	/**
	 * How long after the last schedule change the email is queued, in seconds, so quick corrections share it.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * RSVP comment meta holding the occurrence the attendee last heard of, until the email about its change is queued.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const HEARD_META_KEY = '_gatherpress_schedule_heard';

	/**
	 * RSVP comment meta holding what the queued email says about the RSVP, until it's sent.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const MOVED_META_KEY = '_gatherpress_schedule_moved';

	/**
	 * RSVP comment meta holding the occurrence the attendee was told is gone, until they're told it's back or moved.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const REMOVED_META_KEY = '_gatherpress_schedule_removed';

	/**
	 * What changed for each person in the batch being sent, by job, so it's looked up once and not for each email.
	 *
	 * @since TBD
	 *
	 * @var array<string, array<int, array{recipient: Recipient, changes: array<int, Moved>}>>
	 */
	private array $batch = array();

	/**
	 * Events whose latest schedule change this class has taken on, until `Change` asks.
	 *
	 * @since TBD
	 *
	 * @var array<int, bool>
	 */
	private array $recorded = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();

		// It's about the attendee's own RSVP, so it skips the opt-in, like the waiting list email.
		Mailer::get_instance()->register(
			self::MAIL_TYPE,
			array(
				'context'    => Mailer::CONTEXT_RSVP,
				'recipients' => $this->recipients( ... ),
				'compose'    => $this->compose( ... ),
			)
		);
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Before `Occurrence\Aliases` moves RSVPs at 10, while each is still on the occurrence it was for.
		add_filter( 'gatherpress_event_rules_write_result', array( $this, 'record' ), 9, 3 );
		add_action( 'transition_post_status', array( $this, 'resume' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'resume_deleted' ), 10, 2 );
		add_action( 'set_object_terms', array( $this, 'resume_reinstated' ), 10, 4 );
		add_action( self::JOB_HOOK, array( $this, 'notify' ) );
		add_action( 'gatherpress_email_completed', array( $this, 'forget_sent' ), 10, 2 );
	}

	/**
	 * Whether the site sends these emails.
	 *
	 * @since TBD
	 *
	 * @return bool True unless they're turned off under Notifications.
	 */
	public function is_enabled(): bool {
		return (bool) Settings::get_instance()->get( self::SETTING );
	}

	/**
	 * Whether a schedule change to an event emails its attendees.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a published or private event that isn't canceled, on a site that sends these emails.
	 */
	public function notifies( int $post_id ): bool {
		return $this->is_enabled()
			&& in_array( get_post_status( $post_id ), Event::PUBLISHED_STATUSES, true )
			&& post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			&& Status::STATUS_CANCELED !== Occurrence_Status::of_series( $post_id );
	}

	/**
	 * Record the occurrence of each RSVP that a schedule change moves, removes or brings back.
	 *
	 * Hooked to `gatherpress_event_rules_write_result`, so it's part of the write and
	 * undone with it. An RSVP that already has a record keeps it, since that's what
	 * its attendee last heard. An event that didn't repeat before, or no longer does,
	 * has the notice that offers to tell attendees, see `Change`, which leaves out
	 * the dates of a change taken on here. One that no longer does is taken on
	 * when that puts back its first occurrence, which had moved on its own.
	 *
	 * @since TBD
	 *
	 * @param mixed  $carried  True so far, or why something couldn't follow the write.
	 * @param int    $post_id  The event post ID.
	 * @param Rule[] $previous The rules before the write.
	 *
	 * @return mixed What was passed, since a failure here is no reason to refuse the change.
	 */
	public function record( mixed $carried, int $post_id, array $previous ): mixed {
		unset( $this->recorded[ $post_id ] );

		if (
			false === $carried
			|| is_wp_error( $carried )
			|| ! $previous
			|| ! $this->is_enabled()
			|| ! Occurrence_Link::get_instance()->is_ready()
			|| ! ( new Event( $post_id ) )->occurrences()->has_moves_to_report()
		) {
			return $carried;
		}

		$this->recorded[ $post_id ] = true;

		$occurrences = $this->occurrences_of( $post_id, $previous );
		$changed     = $this->changed( $post_id, $previous, array_unique( $occurrences ) );
		$heard       = $this->returned( $post_id, $previous );

		foreach ( $occurrences as $comment_id => $recurrence_id ) {
			if ( isset( $changed[ $recurrence_id ] ) ) {
				$heard[ $comment_id ] = $changed[ $recurrence_id ];
			}
		}

		foreach ( $heard as $comment_id => $moment ) {
			if ( ! get_comment_meta( $comment_id, self::HEARD_META_KEY, true ) ) {
				add_comment_meta( $comment_id, self::HEARD_META_KEY, $moment, true );
			}
		}

		// An earlier change's records wait for the last change too, even when this one adds none.
		if ( $heard || false !== wp_next_scheduled( self::JOB_HOOK, array( $post_id ) ) ) {
			$this->schedule( $post_id );
		}

		return $carried;
	}

	/**
	 * Whether attendees of an occurrence are emailed when it moves on its own.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, before it moves.
	 *
	 * @return bool True for an occurrence still to come of an event whose attendees are emailed.
	 */
	public function notifies_of_move( Occurrence $occurrence ): bool {
		return $this->notifies( $occurrence->series_post_id ) && $this->records_move( $occurrence );
	}

	/**
	 * Whether an occurrence's move is recorded, to email its attendees now or once its event is published.
	 *
	 * Not for one kept in a canceled event, whose emails wait until the event
	 * isn't canceled, while the occurrence goes ahead.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, before it moves.
	 *
	 * @return bool True unless it or its event is canceled, it has ended, or the emails are turned off.
	 */
	private function records_move( Occurrence $occurrence ): bool {
		return $this->is_enabled() && $occurrence->is_still_attended();
	}

	/**
	 * Record an occurrence that moved on its own, for each RSVP to it.
	 *
	 * As for a schedule change, and compared with it, so moving an occurrence twice, or
	 * back, tells attendees of the result once. Not when only its length changed,
	 * which moves nobody's date, and not when `records_move()` says no.
	 * `Change` offers to tell attendees of those instead.
	 *
	 * @since TBD
	 *
	 * @param int        $override_id The post ID of the occurrence's override.
	 * @param Occurrence $was         The occurrence before.
	 * @param Occurrence $now         The occurrence now.
	 *
	 * @return void
	 */
	public function record_move( int $override_id, Occurrence $was, Occurrence $now ): void {
		$post_id = $was->series_post_id;

		if (
			$was->start->getTimestamp() === $now->start->getTimestamp()
			|| ! $this->records_move( $was )
			|| ! Occurrence_Link::get_instance()->is_ready()
		) {
			return;
		}

		$this->recorded[ $override_id ] = true;

		$rules = ( new Event( $post_id ) )->rules()->all();
		// An import brings the date the occurrence already had, so its attendees have nothing to hear.
		$affected = did_action( 'import_start' ) > did_action( 'import_end' )
			? array()
			: array_keys( $this->occurrences_of( $post_id, $rules ), $was->recurrence_id, true );

		foreach ( $affected as $comment_id ) {
			// Read from the database, since the email of an earlier move can have used up a record this request cached.
			wp_cache_delete( $comment_id, 'comment_meta' );

			if ( ! get_comment_meta( $comment_id, self::HEARD_META_KEY, true ) ) {
				add_comment_meta( $comment_id, self::HEARD_META_KEY, self::moment( $was ), true );
			}
		}

		if ( $affected ) {
			$this->schedule( $post_id );
		}
	}

	/**
	 * Whether this class took on an event's latest schedule change, or an occurrence's move, asked once per change.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID, or the ID of an occurrence's override.
	 *
	 * @return bool True when the attendees it affects are emailed.
	 */
	public function take_recorded( int $post_id ): bool {
		$recorded = isset( $this->recorded[ $post_id ] );

		unset( $this->recorded[ $post_id ] );

		return $recorded;
	}

	/**
	 * The RSVPs whose occurrence a schedule change brings back, after an email said or is about to say that it's gone.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event post ID.
	 * @param Rule[] $previous The rules before the change.
	 *
	 * @return array<int, array<string, mixed>> The occurrence that email is about, by RSVP comment ID.
	 * @phpstan-return array<int, Moment>
	 */
	protected function returned( int $post_id, array $previous ): array {
		$gone = array();

		foreach ( $this->with_meta( $post_id, self::REMOVED_META_KEY ) as $comment_id ) {
			$gone[ $comment_id ] = get_comment_meta( $comment_id, self::REMOVED_META_KEY, true );
		}

		foreach ( $this->with_meta( $post_id, self::MOVED_META_KEY ) as $comment_id ) {
			$unsent = get_comment_meta( $comment_id, self::MOVED_META_KEY, true );

			if ( is_array( $unsent ) && null === $unsent['to'] ) {
				$gone[ $comment_id ] = $unsent['from'];
			}
		}

		$gone = array_filter( $gone );

		if ( ! $gone ) {
			return array();
		}

		$occurrences = ( new Event( $post_id ) )->occurrences();
		$linked      = Occurrence_Link::get_instance()->linked_occurrences( array_keys( $gone ) );
		$back        = array_filter(
			array_unique( $linked ),
			static function ( string $recurrence_id ) use ( $occurrences, $post_id, $previous ): bool {
				foreach ( $previous as $rule ) {
					if ( $rule->find( $recurrence_id, $post_id, Status::STATUS_SCHEDULED ) ) {
						return false;
					}
				}

				return null !== $occurrences->find( $recurrence_id );
			}
		);

		return array_intersect_key( $gone, array_intersect( $linked, $back ) );
	}

	/**
	 * Drop what there is to tell about an occurrence that came back, once its attendee changes their RSVP to it.
	 *
	 * An occurrence takes no changes while it's gone, so they know that it's back.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return void
	 */
	public function forget_returned( int $comment_id ): void {
		if ( ! metadata_exists( 'comment', $comment_id, self::REMOVED_META_KEY ) ) {
			return;
		}

		foreach ( array( self::HEARD_META_KEY, self::MOVED_META_KEY, self::REMOVED_META_KEY ) as $meta_key ) {
			delete_comment_meta( $comment_id, $meta_key );
		}
	}

	/**
	 * Whether any attendee would be emailed about some occurrences, before a change is saved.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id        The event post ID.
	 * @param Rule[]   $previous       The event's rules, before the change.
	 * @param string[] $recurrence_ids The occurrences the change would move or remove.
	 * @param string[] $returning      Optional. The occurrences the change would add. Default empty.
	 *
	 * @return bool True when someone is attending one of them or on its waiting list, and for one the change would
	 *              add, was told that it's gone.
	 */
	public function would_email(
		int $post_id,
		array $previous,
		array $recurrence_ids,
		array $returning = array()
	): bool {
		return $previous
			&& ( $recurrence_ids || $returning )
			&& $this->notifies( $post_id )
			&& (
				array_intersect( $this->occurrences_of( $post_id, $previous ), $recurrence_ids )
				|| array_intersect( $this->told_gone( $post_id ), $returning )
			);
	}

	/**
	 * The occurrence of each attending or waiting RSVP whose attendee was told that it's gone.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, string> The recurrence IDs, by RSVP comment ID.
	 */
	protected function told_gone( int $post_id ): array {
		$told = $this->with_meta( $post_id, self::REMOVED_META_KEY );
		$ids  = $told ? array_intersect( $told, $this->attending( $post_id ) ) : array();

		return $ids ? Occurrence_Link::get_instance()->linked_occurrences( array_values( $ids ) ) : array();
	}

	/**
	 * Schedule the email for an event published again, whose schedule may have changed as a draft.
	 *
	 * Also when an occurrence's override is published or unpublished, since the
	 * occurrence can have been canceled by it.
	 *
	 * @since TBD
	 *
	 * @param string  $new_status The post's new status.
	 * @param string  $old_status The post's old status.
	 * @param WP_Post $post       The post.
	 *
	 * @return void
	 */
	public function resume( string $new_status, string $old_status, WP_Post $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}

		if ( Overrides::POST_TYPE === $post->post_type ) {
			$this->resume_event( $post->post_parent );
		} elseif ( in_array( $new_status, Event::PUBLISHED_STATUSES, true ) ) {
			$this->resume_event( $post->ID );
		}
	}

	/**
	 * Schedule the email for an event when an occurrence's override, which can have canceled it, is deleted.
	 *
	 * @since TBD
	 *
	 * @param int     $post_id The deleted post's ID, unused, but part of the action's signature.
	 * @param WP_Post $post    The deleted post.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @return void
	 */
	public function resume_deleted( int $post_id, WP_Post $post ): void {
		if ( Overrides::POST_TYPE === $post->post_type ) {
			$this->resume_event( $post->post_parent );
		}
	}

	/**
	 * Schedule the email for an event, or an occurrence, that is no longer canceled.
	 *
	 * Hooked to `set_object_terms`. Records are kept while the event or the RSVP's new
	 * occurrence is canceled, since a new date means nothing until it's back on.
	 *
	 * @since TBD
	 *
	 * @param int    $object_id The object whose terms were set.
	 * @param array  $terms     The terms, unused.
	 * @param array  $tt_ids    The term taxonomy IDs, unused.
	 * @param string $taxonomy  The taxonomy.
	 * @phpstan-param array<int|string> $terms
	 * @phpstan-param int[] $tt_ids
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @return void
	 */
	public function resume_reinstated( int $object_id, array $terms, array $tt_ids, string $taxonomy ): void {
		if ( Event::TAXONOMY_STATUS !== $taxonomy ) {
			return;
		}

		// An occurrence's status is on its override, a child of the event.
		$this->resume_event(
			Overrides::POST_TYPE === get_post_type( $object_id )
				? (int) wp_get_post_parent_id( $object_id )
				: $object_id
		);
	}

	/**
	 * Schedule an event's comparison if it has records waiting and its attendees can be told.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	protected function resume_event( int $post_id ): void {
		if ( $this->notifies( $post_id ) && $this->with_meta( $post_id, self::HEARD_META_KEY ) ) {
			$this->schedule( $post_id );
		}
	}

	/**
	 * Compare an event's records with where its RSVPs are now, and queue the email for those that changed.
	 *
	 * An event taken back to draft keeps its records until it's published again,
	 * and a canceled one until it isn't. Holds the event's rules lock, so a
	 * save at the same moment is compared whole, and its record isn't dropped.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function notify( int $post_id ): void {
		if (
			! in_array( get_post_status( $post_id ), Event::PUBLISHED_STATUSES, true )
			|| ( $this->is_enabled() && ! $this->notifies( $post_id ) )
		) {
			return;
		}

		// Someone whose RSVP is still to be moved gets the email about that instead of this one.
		$done = ( new Event( $post_id ) )->rules()->locked(
			fn(): bool => ! Schedule_Change_Job::get_instance()->is_scheduled( $post_id )
				&& $this->queue_changes( $post_id )
		);

		// Another save held the lock, or those RSVPs or the queue weren't ready, so the records are still there.
		if ( true !== $done ) {
			$this->schedule( $post_id );
		}
	}

	/**
	 * Turn an event's records into a queued email.
	 *
	 * A record is used up once the email is queued, so a later change starts from
	 * what this email says.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool False when the email couldn't be queued.
	 */
	protected function queue_changes( int $post_id ): bool {
		$ids   = $this->with_meta( $post_id, self::HEARD_META_KEY );
		$job   = wp_generate_uuid4();
		$moved = array();
		$done  = array();

		// Turned off since, so nobody is told.
		$now = $ids && $this->is_enabled() ? $this->occurrences_now( $post_id, $ids ) : array();

		foreach ( $ids as $comment_id ) {
			$occurrence = $now[ $comment_id ] ?? null;

			// Told once it's back on, see `resume_event()`, unless it has passed by now.
			if ( $occurrence?->is_canceled() && $occurrence->end->getTimestamp() > time() ) {
				continue;
			}

			$done[] = $comment_id;
			$change = $this->is_enabled() ? $this->compare( $comment_id, $occurrence ) : null;

			if ( null !== $change ) {
				$moved[ $comment_id ] = array( 'job' => $job ) + $change;
			}
		}

		foreach ( $moved as $comment_id => $change ) {
			update_comment_meta( $comment_id, self::MOVED_META_KEY, $change );
		}

		$payload = array(
			'post_id' => $post_id,
			'job'     => $job,
		);

		if ( $moved && ! Mailer::get_instance()->queue( self::MAIL_TYPE, $payload ) ) {
			return false;
		}

		foreach ( $done as $comment_id ) {
			delete_comment_meta( $comment_id, self::HEARD_META_KEY );
		}

		return true;
	}

	/**
	 * The occurrence each of some RSVPs is for now.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id The event post ID.
	 * @param int[] $ids     The RSVPs' comment IDs, at least one.
	 *
	 * @return array<int, Occurrence|null> The occurrences, by comment ID, null for one no longer on the schedule.
	 */
	protected function occurrences_now( int $post_id, array $ids ): array {
		$links       = Occurrence_Link::get_instance();
		$occurrences = ( new Event( $post_id ) )->occurrences();
		$linked      = $links->linked_occurrences( $ids )
			+ array_fill_keys( $ids, $links->first_occurrence( $post_id ) );
		$found       = array();

		// Many RSVPs share an occurrence, so each is found once.
		foreach ( array_unique( $linked ) as $recurrence_id ) {
			$found[ $recurrence_id ] = $occurrences->find( $recurrence_id );
		}

		return array_map( static fn( string $recurrence_id ): ?Occurrence => $found[ $recurrence_id ], $linked );
	}

	/**
	 * Drop what a finished email said about anyone it didn't go to, such as someone who canceled their RSVP.
	 *
	 * An event taken back to draft or canceled before the email went out gets those
	 * records back, so they're told once it's published or back on. So does an RSVP
	 * the email left out for now, see `held()`.
	 *
	 * @since TBD
	 *
	 * @param string               $type    The mail type.
	 * @param array<string, mixed> $payload The email's payload.
	 *
	 * @return void
	 */
	public function forget_sent( string $type, array $payload ): void {
		if ( self::MAIL_TYPE !== $type ) {
			return;
		}

		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$waits   = $this->is_enabled() && ! $this->notifies( $post_id );
		$moved   = $this->moved_in( $payload );
		$held    = $this->held( $post_id, $moved );

		// Still here when an RSVP provider told them its own way, without composing the email. That can't be told
		// apart from someone who refuses the email, who would refuse a later one too.
		$told = array();

		foreach ( $this->people( $payload ) as $person ) {
			$told += $person['changes'];
		}

		foreach ( $moved as $comment_id => $change ) {
			if ( isset( $told[ $comment_id ] ) ) {
				$this->mark_told( $comment_id, $change );
				continue;
			}

			if ( $waits || in_array( $comment_id, $held, true ) ) {
				// Starts from what they last heard, even if a later change left a record too.
				update_comment_meta( $comment_id, self::HEARD_META_KEY, $change['from'] );
			}

			delete_comment_meta( $comment_id, self::MOVED_META_KEY, $change );
		}
	}

	/**
	 * The RSVPs a queued email leaves out for now, since what it says about them may no longer hold.
	 *
	 * Those with a record of a newer change, whose own comparison starts from what
	 * the attendee last heard, and those whose new occurrence was canceled since,
	 * who are told once it's back on.
	 *
	 * @since TBD
	 *
	 * @param int                              $post_id The event post ID.
	 * @param array<int, array<string, mixed>> $moved   What the email says about each RSVP, by comment ID.
	 * @phpstan-param array<int, Moved> $moved
	 *
	 * @return int[] The comment IDs.
	 */
	protected function held( int $post_id, array $moved ): array {
		if ( ! $moved ) {
			return array();
		}

		$statuses = Occurrence_Status::of_occurrences( $post_id );
		$canceled = array_filter(
			$moved,
			static fn( array $change ): bool => null !== $change['to']
				&& Status::STATUS_CANCELED === ( $statuses[ strtolower( $change['to']['id'] ) ] ?? '' )
		);

		return array_merge( array_keys( $canceled ), $this->with_meta( $post_id, self::HEARD_META_KEY ) );
	}

	/**
	 * Use up what an email says about an RSVP, and note whether its attendee now knows its occurrence as gone.
	 *
	 * A newer change can have dropped or replaced what it says after the batch was
	 * looked up. Then this is what they heard last, so it's compared again.
	 *
	 * @since TBD
	 *
	 * @param int                  $comment_id The RSVP's comment ID.
	 * @param array<string, mixed> $change     The RSVP's old and new occurrence.
	 * @phpstan-param Moved $change
	 *
	 * @return void
	 */
	protected function mark_told( int $comment_id, array $change ): void {
		// Only this email's, since a later one can have replaced it.
		if ( ! delete_comment_meta( $comment_id, self::MOVED_META_KEY, $change ) ) {
			// What replaced it starts from before this email, so the comparison makes a new one if it's needed.
			delete_comment_meta( $comment_id, self::MOVED_META_KEY );
			update_comment_meta( $comment_id, self::HEARD_META_KEY, $change['to'] ?? $change['from'] );
			$this->schedule( (int) get_comment( $comment_id )?->comment_post_ID );
		}

		if ( null === $change['to'] ) {
			update_comment_meta( $comment_id, self::REMOVED_META_KEY, $change['from'] );
		} else {
			delete_comment_meta( $comment_id, self::REMOVED_META_KEY );
		}
	}

	/**
	 * Schedule an event's comparison, or put it off again after another change.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	protected function schedule( int $post_id ): void {
		$time = time() + self::DELAY;

		// Cleared first, since WordPress refuses a second one within ten minutes.
		wp_clear_scheduled_hook( self::JOB_HOOK, array( $post_id ) );

		// WP-Cron can fail transiently, so try once more, as `Mailer` does.
		if ( ! wp_schedule_single_event( $time, self::JOB_HOOK, array( $post_id ) ) ) {
			wp_schedule_single_event( $time, self::JOB_HOOK, array( $post_id ) );
		}
	}

	/**
	 * The occurrence each attending or waiting RSVP was for before a schedule change.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event post ID.
	 * @param Rule[] $previous The rules before the change, at least one.
	 *
	 * @return array<int, string> The recurrence IDs, by RSVP comment ID.
	 */
	protected function occurrences_of( int $post_id, array $previous ): array {
		$ids = $this->attending( $post_id );

		if ( ! $ids ) {
			return array();
		}

		$first = null;

		foreach ( $previous as $rule ) {
			$occurrence = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );
			$first      = null === $first || $occurrence->start < $first->start ? $occurrence : $first;
		}

		// An RSVP without a row is the first occurrence's.
		return Occurrence_Link::get_instance()->linked_occurrences( $ids )
			+ array_fill_keys( $ids, (string) $first?->recurrence_id );
	}

	/**
	 * The occurrences a schedule change moved or removed, as they were.
	 *
	 * One that already ended, or was canceled on its own, is left out, since
	 * nobody is going to it.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id        The event post ID.
	 * @param Rule[]   $previous       The rules before the change.
	 * @param string[] $recurrence_ids The occurrences to check.
	 *
	 * @return array<int|string, array<string, mixed>> Each changed occurrence, by recurrence ID.
	 * @phpstan-return array<int|string, Moment>
	 */
	protected function changed( int $post_id, array $previous, array $recurrence_ids ): array {
		$occurrences = ( new Event( $post_id ) )->occurrences();
		$statuses    = Occurrence_Status::of_occurrences( $post_id );
		// One that moved on its own was at that date, and keeps it when this change carries it along.
		$schedule = new Schedule( $post_id, $previous, Status::STATUS_SCHEDULED, Move::of_occurrences( $post_id ) );
		$changed  = array();

		foreach ( $recurrence_ids as $recurrence_id ) {
			// An override's slug is the recurrence ID in lowercase.
			$status = $statuses[ strtolower( $recurrence_id ) ] ?? Status::STATUS_SCHEDULED;
			$was    = $schedule->find( $recurrence_id )?->with_status( $status );

			if ( ! $was || $was->is_canceled() || $was->end->getTimestamp() <= time() ) {
				continue;
			}

			// By its moment, since a change of timezone keeps the ID.
			if ( $occurrences->find( $recurrence_id )?->start->getTimestamp() !== $was->start->getTimestamp() ) {
				$changed[ $recurrence_id ] = self::moment( $was );
			}
		}

		return $changed;
	}

	/**
	 * What happened to an RSVP's occurrence since its attendee last heard of it.
	 *
	 * @since TBD
	 *
	 * @param int             $comment_id The RSVP's comment ID.
	 * @param Occurrence|null $now        The occurrence it's for now, or null when that's no longer on the schedule.
	 *
	 * @return array<string, mixed>|null The occurrence it was, `from`, and the one it is, `to`, null for a removed
	 *                                   one. Null when there is nothing to tell.
	 * @phpstan-return array{from: Moment, to: Moment|null}|null
	 */
	protected function compare( int $comment_id, ?Occurrence $now ): ?array {
		/**
		 * The occurrence the attendee last heard of.
		 *
		 * @var Moment $heard
		 */
		$heard = get_comment_meta( $comment_id, self::HEARD_META_KEY, true );
		$start = $now?->start->getTimestamp();
		$ends  = min( $heard['end'], $now?->end->getTimestamp() ?? $heard['end'] );

		/**
		 * The occurrence the attendee was told is gone, if they were.
		 *
		 * @var Moment|string $gone
		 */
		$gone = get_comment_meta( $comment_id, self::REMOVED_META_KEY, true );

		/**
		 * What an earlier email says about the RSVP, if it's still being sent.
		 *
		 * @var Moved|string $unsent
		 */
		$unsent = get_comment_meta( $comment_id, self::MOVED_META_KEY, true );

		// This email replaces that one, so it starts from the same occurrence.
		$from  = is_array( $unsent ) ? $unsent['from'] : $heard;
		$from  = is_array( $gone ) ? $gone : $from;
		$knows = is_array( $gone ) ? null : $from['start'];

		// Back to what they know, so that email has nothing left to say either.
		if ( $start === $knows ) {
			delete_comment_meta( $comment_id, self::MOVED_META_KEY );

			return null;
		}

		// It ended, so they have nowhere to be. An unsent email that is right again is still queued anew, since
		// its batches can have left this RSVP out while its record waited.
		if ( $ends <= time() ) {
			return null;
		}

		return array(
			'from' => $from,
			'to'   => $now ? self::moment( $now ) : null,
		);
	}

	/**
	 * An occurrence as plain data, to store.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return array<string, mixed> Its ID, start, end and timezone, and whether it lasts all day.
	 * @phpstan-return Moment
	 */
	protected static function moment( Occurrence $occurrence ): array {
		return array(
			'id'       => $occurrence->recurrence_id,
			'start'    => $occurrence->start->getTimestamp(),
			'end'      => $occurrence->end->getTimestamp(),
			'timezone' => $occurrence->start->getTimezone()->getName(),
			'all_day'  => $occurrence->is_all_day,
		);
	}

	/**
	 * A stored occurrence's date and time, for the recipient whose context is active.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $moment  The stored occurrence.
	 * @param bool                 $zoned   Optional. Whether to name the timezone, which an all-day occurrence never
	 *                                      does. Default false.
	 * @phpstan-param Moment $moment
	 *
	 * @return string The date and time.
	 */
	protected static function label( int $post_id, array $moment, bool $zoned = false ): string {
		$zone  = new DateTimeZone( $moment['timezone'] );
		$label = ( new Occurrence(
			$post_id,
			$moment['id'],
			( new DateTimeImmutable( '@' . $moment['start'] ) )->setTimezone( $zone ),
			( new DateTimeImmutable( '@' . $moment['end'] ) )->setTimezone( $zone ),
			$moment['all_day']
		) )->label();

		return $zoned && ! $moment['all_day']
			? $label . ' ' . wp_date( 'T', $moment['start'], Occurrence::viewer_timezone( $zone ) )
			: $label;
	}

	/**
	 * An event's approved RSVPs that are attending or on the waiting list, on any occurrence.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $args    Optional. More arguments for the query.
	 *
	 * @return int[] The comment IDs.
	 */
	protected function attending( int $post_id, array $args = array() ): array {
		return array_map(
			'intval',
			Rsvp_Query::get_instance()->get_rsvps(
				$args + array(
					'post_id'   => $post_id,
					'status'    => 'approve',
					'fields'    => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One event's RSVPs.
					'tax_query' => array(
						array(
							'taxonomy' => Rsvp_Status::TAXONOMY,
							'field'    => 'slug',
							'terms'    => array( 'attending', 'waiting_list' ),
						),
					),
				)
			)
		);
	}

	/**
	 * An event's RSVPs with one of this class's meta keys, whatever their status.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event post ID.
	 * @param string $meta_key The meta key.
	 *
	 * @return int[] The comment IDs.
	 */
	protected function with_meta( int $post_id, string $meta_key ): array {
		return array_map(
			'intval',
			Rsvp_Query::get_instance()->get_rsvps(
				array(
					'post_id'  => $post_id,
					'status'   => 'any',
					'fields'   => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One event's RSVPs.
					'meta_key' => $meta_key,
				)
			)
		);
	}

	/**
	 * What a queued email says about each RSVP it's for.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $payload The email's payload: its `post_id` and `job`.
	 *
	 * @return array<int, array<string, mixed>> Each RSVP's old and new occurrence, by comment ID.
	 * @phpstan-return array<int, Moved>
	 */
	protected function moved_in( array $payload ): array {
		$moved = array();

		foreach ( $this->with_meta( (int) ( $payload['post_id'] ?? 0 ), self::MOVED_META_KEY ) as $comment_id ) {
			/**
			 * What the email says about the RSVP.
			 *
			 * @var Moved|string $change Empty if another request just dropped it.
			 */
			$change = get_comment_meta( $comment_id, self::MOVED_META_KEY, true );

			if ( is_array( $change ) && ( $payload['job'] ?? '' ) === $change['job'] ) {
				$moved[ $comment_id ] = $change;
			}
		}

		return $moved;
	}

	/**
	 * Who a queued email goes to: each person once, however many of their RSVPs changed.
	 *
	 * Looked up when each batch runs, so someone who canceled their RSVP since is left out.
	 *
	 * @since TBD
	 *
	 * @param array $payload The email's payload.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, Recipient> The recipient rows.
	 */
	protected function recipients( array $payload ): array {
		$people = $this->people( $payload );

		// Only this batch's, since a cron request can run several jobs.
		$this->batch = array( (string) ( $payload['job'] ?? '' ) => $people );

		return array_column( $people, 'recipient' );
	}

	/**
	 * The people a queued email goes to, each with what changed for them.
	 *
	 * Nobody, if the event was taken back to draft or canceled, or the setting turned off, since it was queued.
	 * An RSVP the email shouldn't mention for now is left out, see `held()`.
	 *
	 * @since TBD
	 *
	 * @param array $payload The email's payload.
	 * @phpstan-param Payload $payload
	 *
	 * @return array<int, array<string, mixed>> Each person's recipient row and changes, by the comment ID in the row.
	 * @phpstan-return array<int, array{recipient: Recipient, changes: array<int, Moved>}>
	 */
	protected function people( array $payload ): array {
		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$moved   = $this->notifies( $post_id ) ? $this->moved_in( $payload ) : array();

		if ( ! $moved ) {
			return array();
		}

		$email  = Email::get_instance();
		$ids    = array_diff(
			array_intersect( array_keys( $moved ), $this->attending( $post_id ) ),
			$this->held( $post_id, $moved )
		);
		$rows   = $email->recipients_of( $post_id, $ids );
		$keys   = array();
		$people = array();

		usort( $rows, static fn( array $a, array $b ): int => $a['comment_id'] <=> $b['comment_id'] );

		foreach ( $rows as $row ) {
			$key            = Email::recipient_key( $row );
			$keys[ $key ] ??= $row['comment_id'];

			$people[ $keys[ $key ] ]['recipient']                   ??= $row;
			$people[ $keys[ $key ] ]['changes'][ $row['comment_id'] ] = $moved[ $row['comment_id'] ];
		}

		return $people;
	}

	/**
	 * Build the email for one person, in their language and timezone.
	 *
	 * Uses up what it says, so a later batch, or a batch that runs again, doesn't tell them twice.
	 *
	 * @since TBD
	 *
	 * @param array $recipient The recipient row.
	 * @param array $payload   The email's payload.
	 * @phpstan-param Recipient $recipient
	 * @phpstan-param Payload $payload
	 *
	 * @return array{subject: string, body: string, headers: array<int, string>} The email.
	 */
	protected function compose( array $recipient, array $payload ): array {
		$post_id = (int) ( $payload['post_id'] ?? 0 );
		$people  = $this->batch[ $payload['job'] ?? '' ] ?? $this->people( $payload );

		foreach ( $people[ $recipient['comment_id'] ]['changes'] ?? array() as $comment_id => $change ) {
			$this->mark_told( $comment_id, $change );
		}

		// Someone a site adds to the email has no RSVP it's about, so they get every change.
		$changes = $people[ $recipient['comment_id'] ]['changes']
			?? array_values( array_unique( array_merge( ...array_column( $people, 'changes' ) ), SORT_REGULAR ) );
		$dates   = array_filter( array_column( $changes, 'to' ) );
		$title   = get_the_title( $post_id );

		usort( $changes, static fn( array $a, array $b ): int => $a['from']['start'] <=> $b['from']['start'] );

		// With one new date, the email shows it and links to its page. Otherwise the event's own would be another date.
		$single = 1 === count( $changes ) && $dates ? (string) reset( $dates )['id'] : null;

		// As in `build_event_email()`, which leaves out a private event's links.
		$linked = 'private' !== get_post_status( $post_id );

		list( $subject, $message ) = self::wording( $changes, $linked );

		return Email::get_instance()->build_event_email(
			$post_id,
			$message,
			sprintf( $subject, $title ),
			true,
			array(
				'recurrence_id'       => $single,
				'show_date'           => null !== $single,
				'show_calendar_links' => null !== $single,
				'changes'             => array_map(
					static fn( array $change ): array => self::describe( $post_id, $change ),
					$changes
				),
				'rsvp_button_label'   => null === $single
					? __( 'View the event', 'gatherpress' )
					: Email::strings( $post_id )['change_rsvp_button'],
			)
		);
	}

	/**
	 * Whether an occurrence is back when it was, which is only told to someone who heard that it was gone.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $change The RSVP's old and new occurrence.
	 * @phpstan-param Moved $change
	 *
	 * @return bool True when it's back.
	 */
	protected static function is_back( array $change ): bool {
		return null !== $change['to'] && $change['to']['start'] === $change['from']['start'];
	}

	/**
	 * The subject and message of an email, by what its changes have in common.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $changes Each RSVP's old and new occurrence.
	 * @param bool                             $linked  Whether the email links to the event. Without a link to change
	 *                                                  an RSVP, as for a private event, it says to ask the organizer.
	 * @phpstan-param array<int, Moved> $changes
	 *
	 * @return array{0: string, 1: string} The subject, with a placeholder for the event's title, and the message.
	 */
	protected static function wording( array $changes, bool $linked ): array {
		$back     = count( array_filter( $changes, self::is_back( ... ) ) );
		$moved    = count( array_filter( array_column( $changes, 'to' ) ) ) - $back;
		$affected = __( 'The schedule changed, and it affects your RSVP.', 'gatherpress' );
		$new_date = $linked
			? __(
				"The schedule changed, and your RSVP moved with it. If a new date doesn't suit you, change your RSVP.",
				'gatherpress'
			)
			: __(
				"The schedule changed, and your RSVP moved with it. If a new date doesn't suit you, ask the organizer.",
				'gatherpress'
			);
		$returned = $linked
			? __(
				"The schedule changed again, and your RSVP still stands. If you can't make it, change your RSVP.",
				'gatherpress'
			)
			: __(
				"The schedule changed again, and your RSVP still stands. If you can't make it, tell the organizer.",
				'gatherpress'
			);

		return match ( true ) {
			0 < $moved => array(
				/* translators: %s: Event title. */
				_x( 'New date for your RSVP to %s', 'Schedule change email subject', 'gatherpress' ),
				$new_date,
			),
			0 === $back => array(
				/* translators: %s: Event title. */
				_x( 'Your date for %s was removed', 'Schedule change email subject', 'gatherpress' ),
				$affected,
			),
			count( $changes ) === $back => array(
				/* translators: %s: Event title. */
				_x( 'Your date for %s is back on', 'Schedule change email subject', 'gatherpress' ),
				$returned,
			),
			default => array(
				/* translators: %s: Event title. */
				_x( 'Your RSVP for %s changed', 'Schedule change email subject', 'gatherpress' ),
				$affected,
			),
		};
	}

	/**
	 * One change in words, with a link to the new date's page.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $change  The RSVP's old and new occurrence.
	 * @phpstan-param Moved $change
	 *
	 * @return array{text: string, url: string} The words, and the page, empty for a removed occurrence.
	 */
	protected static function describe( int $post_id, array $change ): array {
		$to = $change['to'];
		// A change of timezone alone can leave the date and time reading the same.
		$zoned = null !== $to && $to['timezone'] !== $change['from']['timezone'];
		$from  = self::label( $post_id, $change['from'], $zoned );

		if ( null === $to ) {
			return array(
				/* translators: %s: Date and time of an occurrence. */
				'text' => sprintf( __( '%s is no longer on the schedule.', 'gatherpress' ), $from ),
				'url'  => '',
			);
		}

		return array(
			'text' => self::is_back( $change )
				/* translators: %s: Date and time of an occurrence. */
				? sprintf( __( '%s is back on the schedule.', 'gatherpress' ), $from )
				: sprintf(
					/* translators: 1: Old date and time of an occurrence. 2: New date and time. */
					__( '%1$s moved to %2$s.', 'gatherpress' ),
					$from,
					self::label( $post_id, $to, $zoned )
				),
			'url'  => (string) Occurrence_Link::get_instance()->with_occurrence(
				$post_id,
				(string) $to['id'],
				static fn(): string => (string) get_permalink( $post_id )
			),
		);
	}
}
