<?php
/**
 * Emails attendees when a schedule change moves or removes the occurrence they RSVP'd to.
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
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Rsvp\Response\Status as Rsvp_Status;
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
	 * What changed for each person in the batch being sent, by job, so it's looked up once and not for each email.
	 *
	 * @since TBD
	 *
	 * @var array<string, array<int, array{recipient: Recipient, changes: array<int, Moved>}>>
	 */
	private array $batch = array();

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
		add_filter( 'gatherpress_event_rules_written', array( $this, 'record' ), 9, 3 );
		add_action( 'transition_post_status', array( $this, 'resume' ), 10, 3 );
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
	 * @return bool True for a published event that isn't canceled, on a site that sends these emails.
	 */
	public function notifies( int $post_id ): bool {
		return $this->is_enabled()
			&& 'publish' === get_post_status( $post_id )
			&& post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			&& Status::STATUS_CANCELED !== Occurrence_Status::of_series( $post_id );
	}

	/**
	 * Record the occurrence of each RSVP that a schedule change moves or removes.
	 *
	 * Hooked to `gatherpress_event_rules_written`, so it's part of the write and
	 * undone with it. An RSVP that already has a record keeps it, since that's what
	 * its attendee last heard. An event that didn't repeat before has the notice
	 * that offers to tell attendees, see `Change`.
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
		if (
			false === $carried
			|| is_wp_error( $carried )
			|| ! $previous
			|| ! $this->is_enabled()
			|| ! Occurrence_Link::get_instance()->is_ready()
		) {
			return $carried;
		}

		$occurrences = $this->occurrences_of( $post_id, $previous );
		$changed     = $this->changed( $post_id, $previous, array_unique( $occurrences ) );
		$recorded    = false;

		foreach ( $occurrences as $comment_id => $recurrence_id ) {
			if ( ! isset( $changed[ $recurrence_id ] ) ) {
				continue;
			}

			$recorded = true;

			if ( ! get_comment_meta( $comment_id, self::HEARD_META_KEY, true ) ) {
				add_comment_meta( $comment_id, self::HEARD_META_KEY, $changed[ $recurrence_id ], true );
			}
		}

		// An earlier change's records wait for the last change too, even when this one adds none.
		if ( $recorded || false !== wp_next_scheduled( self::JOB_HOOK, array( $post_id ) ) ) {
			$this->schedule( $post_id );
		}

		return $carried;
	}

	/**
	 * Schedule the email for an event published again, whose schedule may have changed as a draft.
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
		if (
			'publish' === $new_status
			&& 'publish' !== $old_status
			&& post_type_supports( $post->post_type, Rsvp::SUPPORT )
			&& $this->with_meta( $post->ID, self::HEARD_META_KEY )
		) {
			$this->schedule( $post->ID );
		}
	}

	/**
	 * Compare an event's records with where its RSVPs are now, and queue the email for those that changed.
	 *
	 * An event taken back to draft keeps its records until it's published again.
	 * Each record is used up here, so a change made while the email is being
	 * sent starts from what this email says.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function notify( int $post_id ): void {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}

		$notifies = $this->notifies( $post_id );
		$job      = wp_generate_uuid4();
		$queued   = false;

		foreach ( $this->with_meta( $post_id, self::HEARD_META_KEY ) as $comment_id ) {
			/**
			 * The occurrence the attendee last heard of.
			 *
			 * @var Moment|string $heard Empty if another request just used it up.
			 */
			$heard = get_comment_meta( $comment_id, self::HEARD_META_KEY, true );
			$moved = $notifies && is_array( $heard ) ? $this->compare( $post_id, $comment_id, $heard ) : null;

			delete_comment_meta( $comment_id, self::HEARD_META_KEY );

			if ( null !== $moved ) {
				$queued = true;
				update_comment_meta( $comment_id, self::MOVED_META_KEY, array( 'job' => $job ) + $moved );
			}
		}

		if ( $queued ) {
			Mailer::get_instance()->queue(
				self::MAIL_TYPE,
				array(
					'post_id' => $post_id,
					'job'     => $job,
				)
			);
		}
	}

	/**
	 * Drop what a finished email said, once every batch is sent.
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

		foreach ( array_keys( $this->moved_in( $payload ) ) as $comment_id ) {
			delete_comment_meta( $comment_id, self::MOVED_META_KEY );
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
		wp_clear_scheduled_hook( self::JOB_HOOK, array( $post_id ) );
		wp_schedule_single_event( time() + self::DELAY, self::JOB_HOOK, array( $post_id ) );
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
		$changed     = array();

		foreach ( $recurrence_ids as $recurrence_id ) {
			$found = array_filter(
				array_map(
					static fn( Rule $rule ): ?Occurrence => $rule->find(
						$recurrence_id,
						$post_id,
						// An override's slug is the recurrence ID in lowercase.
						$statuses[ strtolower( $recurrence_id ) ] ?? Status::STATUS_SCHEDULED
					),
					$previous
				)
			);
			$was   = reset( $found );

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
	 * @param int                  $post_id    The event post ID.
	 * @param int                  $comment_id The RSVP's comment ID.
	 * @param array<string, mixed> $heard      The occurrence the attendee last heard of.
	 * @phpstan-param Moment $heard
	 *
	 * @return array<string, mixed>|null The occurrence it was, `from`, and the one it is, `to`, null for a removed
	 *                                   one. Null when there is nothing to tell.
	 * @phpstan-return array{from: Moment, to: Moment|null}|null
	 */
	protected function compare( int $post_id, int $comment_id, array $heard ): ?array {
		$now  = ( new Event( $post_id ) )->occurrences()->find(
			Occurrence_Link::get_instance()->linked_occurrence( $comment_id, $post_id )
		);
		$same = $now?->start->getTimestamp() === $heard['start'];

		// Someone whose occurrence ended or is canceled has nowhere to be.
		return $same || $now?->is_canceled() || $heard['end'] <= time() ? null : array(
			'from' => $heard,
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
		$moved   = $this->moved_in( $payload );

		if ( ! $moved ) {
			return array();
		}

		$email  = Email::get_instance();
		$ids    = array_intersect( array_keys( $moved ), $this->attending( $post_id ) );
		$rows   = $email->recipients_of( $post_id, $ids );
		$keys   = array();
		$people = array();

		usort( $rows, static fn( array $a, array $b ): int => $a['comment_id'] <=> $b['comment_id'] );

		foreach ( $rows as $row ) {
			$key            = Email::recipient_key( $row );
			$keys[ $key ] ??= $row['comment_id'];

			$people[ $keys[ $key ] ]['recipient'] ??= $row;
			$people[ $keys[ $key ] ]['changes'][]   = $moved[ $row['comment_id'] ];
		}

		return $people;
	}

	/**
	 * Build the email for one person, in their language and timezone.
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
		$changes = $people[ $recipient['comment_id'] ]['changes'] ?? array();
		$moved   = array_filter( array_column( $changes, 'to' ) );
		$title   = get_the_title( $post_id );

		usort( $changes, static fn( array $a, array $b ): int => $a['from']['start'] <=> $b['from']['start'] );

		// With one new date, the email shows it and links to its page. Otherwise the event's own would be another date.
		$single  = 1 === count( $changes ) && $moved ? (string) reset( $moved )['id'] : null;
		$message = $moved
			? __(
				"The schedule changed, and your RSVP moved with it. If a new date doesn't suit you, change your RSVP.",
				'gatherpress'
			)
			: __( 'The schedule changed, and it affects your RSVP.', 'gatherpress' );

		return Email::get_instance()->build_event_email(
			$post_id,
			$message,
			sprintf(
				$moved
					/* translators: %s: Event title. */
					? _x( 'New date for your RSVP to %s', 'Schedule change email subject', 'gatherpress' )
					/* translators: %s: Event title. */
					: _x( 'Your date for %s was removed', 'Schedule change email subject', 'gatherpress' ),
				$title
			),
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
					: __( 'View or change your RSVP', 'gatherpress' ),
			)
		);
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
			'text' => sprintf(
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
