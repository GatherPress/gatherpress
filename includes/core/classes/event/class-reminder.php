<?php
/**
 * Event reminder emails.
 *
 * @package GatherPress\Core\Event
 * @since 0.37.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use WP_Query;

/**
 * Class Reminder.
 *
 * Emails attendees a reminder before an event starts. An hourly sweep finds
 * the events starting within the reminder window and queues each one's
 * reminder once, through Email.
 *
 * @since 0.37.0
 */
final class Reminder {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Post meta key holding, for each reminder timing, the start it was last queued for.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const SENT_META_KEY = 'gatherpress_event_reminder_sent';

	/**
	 * Post meta key holding, for each occurrence of a repeating event, the start each reminder timing was queued for.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const SENT_OCCURRENCES_META_KEY = 'gatherpress_event_reminder_sent_occurrences';

	/**
	 * WP-Cron hook name for the hourly reminder sweep.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	const SWEEP_ACTION = 'gatherpress_event_reminder_sweep';

	/**
	 * How many events the sweep reads at a time.
	 *
	 * @since 0.37.0
	 *
	 * @var int
	 */
	const BATCH_SIZE = 100;

	/**
	 * Class constructor.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'init', array( $this, 'schedule_sweep' ) );
		add_action( self::SWEEP_ACTION, array( $this, 'sweep' ) );
	}

	/**
	 * Whether reminder emails are turned on for the site.
	 *
	 * @since 0.37.0
	 *
	 * @return bool True when reminders are on.
	 */
	public function is_enabled(): bool {
		return (bool) Settings::get_instance()->get( 'enable_event_reminders' );
	}

	/**
	 * The timings a reminder can go out at, keyed by name.
	 *
	 * Each one gets a checkbox under Notifications, so an event can be
	 * reminded more than once, for example a day before and an hour before.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, array{label: string, seconds: int, default: bool}> Each timing's checkbox
	 *         label, seconds before the start, and whether it is checked by default.
	 */
	public function get_timings(): array {
		/**
		 * Filters the timings an event reminder can go out at.
		 *
		 * Lets a site add a timing, such as a week before, or remove one. Each
		 * timing gets its own checkbox under Settings > RSVP > Notifications.
		 * The sweep runs hourly, so a reminder goes out within an hour after
		 * its time.
		 *
		 * @since 0.37.0
		 *
		 * @param array<string, array{label: string, seconds: int, default: bool}> $timings Each timing's
		 *        checkbox label, seconds before the start, and whether it is checked by default, keyed by name.
		 *
		 * @return array<string, array{label: string, seconds: int, default: bool}> The timings.
		 */
		return (array) apply_filters(
			'gatherpress_event_reminder_timings',
			array(
				'day_before'  => array(
					'label'   => __( 'A day before', 'gatherpress' ),
					'seconds' => DAY_IN_SECONDS,
					'default' => true,
				),
				'hour_before' => array(
					'label'   => __( 'An hour before', 'gatherpress' ),
					'seconds' => HOUR_IN_SECONDS,
					'default' => false,
				),
			)
		);
	}

	/**
	 * The settings key for a reminder timing's checkbox.
	 *
	 * @since 0.37.0
	 *
	 * @param string $timing A timing name from {@see self::get_timings()}.
	 *
	 * @return string The settings key.
	 */
	public static function get_timing_setting( string $timing ): string {
		return 'event_reminder_' . sanitize_key( $timing );
	}

	/**
	 * The checked reminder timings, as seconds before the start.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, int> Seconds before the start, keyed by timing name.
	 */
	public function get_checked_timings(): array {
		$checked = array();

		foreach ( $this->get_timings() as $timing => $config ) {
			if ( Settings::get_instance()->get( self::get_timing_setting( (string) $timing ) ) ) {
				$checked[ (string) $timing ] = max( 1, $config['seconds'] );
			}
		}

		return $checked;
	}

	/**
	 * Keep the hourly sweep scheduled while reminders are on, and remove it once they are off.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function schedule_sweep(): void {
		$scheduled = false !== wp_next_scheduled( self::SWEEP_ACTION );

		if ( $this->is_enabled() === $scheduled ) {
			return;
		}

		if ( $scheduled ) {
			wp_unschedule_hook( self::SWEEP_ACTION );

			return;
		}

		wp_schedule_event( time(), 'hourly', self::SWEEP_ACTION );
	}

	/**
	 * Queue the reminders of events starting within the longest checked timing.
	 *
	 * Runs hourly, so a reminder goes out within an hour after it is due, and
	 * an event published inside the window still gets one. The events come
	 * from the events table a page at a time, and queue_reminder() sends only
	 * what is due and not yet sent. Repeating events, whose events table row
	 * is only their first occurrence, get a reminder for each occurrence instead.
	 *
	 * @since 0.37.0
	 * @since TBD    Reminds attendees of each occurrence of a repeating event.
	 *
	 * @return void
	 */
	public function sweep(): void {
		$timings = $this->get_checked_timings();

		if ( ! $this->is_enabled() || empty( $timings ) ) {
			return;
		}

		$now  = time();
		$page = 1;

		do {
			$query    = new WP_Query(
				array(
					'post_type'              => get_post_types_by_support( Event::SUPPORT ),
					'post_status'            => 'publish',
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'posts_per_page'         => self::BATCH_SIZE,
					'paged'                  => $page,
					Query::EVENT_QUERY_PARAM => 'upcoming',
					'orderby'                => 'datetime',
					'order'                  => 'ASC',
					// Event queries read a date query against the events table, in site time.
					'date_query'             => array(
						array(
							'column'    => 'datetime_start_gmt',
							'after'     => wp_date( 'Y-m-d H:i:s', $now ),
							'before'    => wp_date( 'Y-m-d H:i:s', $now + max( $timings ) ),
							'inclusive' => true,
						),
					),
				)
			);
			$post_ids = wp_parse_id_list( $query->posts );

			$is_full = self::BATCH_SIZE === count( $post_ids );

			foreach ( $post_ids as $post_id ) {
				// A repeating event's occurrences are reminded below.
				if ( ! Occurrence_Link::get_instance()->applies_to( $post_id ) ) {
					$this->queue_reminder( $post_id );
				}
			}

			++$page;
		} while ( $is_full );

		$this->sweep_repeating( $now, max( $timings ) );
	}

	/**
	 * Queue the reminders of repeating events' occurrences starting within a window.
	 *
	 * Reads only the events with an occurrence in the window where the
	 * occurrence index can tell which those are, and every repeating event
	 * where it can't. Either way, the occurrences themselves come from each
	 * event's rules.
	 *
	 * @since TBD
	 *
	 * @param int $now    The current time.
	 * @param int $window How far ahead to look, in seconds.
	 *
	 * @return void
	 */
	protected function sweep_repeating( int $now, int $window ): void {
		$utc  = new DateTimeZone( 'UTC' );
		$from = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $utc );
		$to   = $from->modify( sprintf( '+%d seconds', $window ) );
		$due  = $this->indexed_in( $from, $to );
		$page = 1;

		// WP_Query ignores an empty `post__in`, which would read every event.
		if ( array() === $due ) {
			return;
		}

		do {
			$query = new WP_Query(
				array(
					'post_type'                 => get_post_types_by_support( Event::SUPPORT ),
					'post_status'               => 'publish',
					'fields'                    => 'ids',
					'post__in'                  => $due ?? array(),
					'no_found_rows'             => true,
					'posts_per_page'            => self::BATCH_SIZE,
					'paged'                     => $page,
					// A stable order, so events saved in the same second don't move between pages.
					'orderby'                   => 'ID',
					'order'                     => 'ASC',
					Query::PER_OCCURRENCE_PARAM => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'meta_query'                => array(
						array(
							'key'     => Rules::META_KEY,
							'compare' => 'EXISTS',
						),
					),
				)
			);
			$post_ids = wp_parse_id_list( $query->posts );
			$is_full  = self::BATCH_SIZE === count( $post_ids );

			// The query reads only IDs, and each event's post and meta are needed below.
			_prime_post_caches( $post_ids, false );

			foreach ( array_filter( $post_ids, array( Occurrence_Link::get_instance(), 'applies_to' ) ) as $post_id ) {
				foreach ( ( new Event( $post_id ) )->occurrences()->starting_in( $from, $to ) as $occurrence ) {
					$this->queue_occurrence_reminder( $post_id, $occurrence );
				}
			}

			++$page;
		} while ( $is_full );
	}

	/**
	 * The events that can have an occurrence starting in a range, from the occurrence index.
	 *
	 * Includes the events whose last write to the index failed, since their
	 * rows can be missing, and events that don't repeat.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $from Start of the range, in UTC.
	 * @param DateTimeImmutable $to   End of the range, exclusive, in UTC.
	 *
	 * @return int[]|null The events' post IDs, or null if the index can't tell: it isn't ready, doesn't reach the end
	 *                    of the range, or couldn't be read.
	 */
	protected function indexed_in( DateTimeImmutable $from, DateTimeImmutable $to ): ?array {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		// Rows reach the horizon as it was at the last daily run, so count it from a week ago in case that ran late.
		if ( ! $index->is_ready() || $to > $index->horizon( $from->modify( '-1 week' ) ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned cache table, once an hour.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i
				WHERE past_horizon = 0 AND datetime_start_gmt >= %s AND datetime_start_gmt < %s',
				Occurrence_Index::table(),
				$from->format( Event::DATETIME_FORMAT ),
				$to->format( Event::DATETIME_FORMAT )
			)
		);

		if ( $wpdb->last_error ) {
			return null;
		}

		return wp_parse_id_list( array_merge( $post_ids, array_keys( Index_Retries::all() ) ) );
	}

	/**
	 * Queue the reminder for one occurrence of a repeating event, to that occurrence's attendees.
	 *
	 * Works like queue_reminder(), with what was sent recorded per occurrence, so
	 * one occurrence's reminder doesn't stop another's.
	 *
	 * @since TBD
	 *
	 * @param int        $post_id    Event post ID.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return void
	 */
	public function queue_occurrence_reminder( int $post_id, Occurrence $occurrence ): void {
		$recurrence_id = $occurrence->recurrence_id;
		$start         = $occurrence->start->setTimezone( new DateTimeZone( 'UTC' ) )->format( Event::DATETIME_FORMAT );
		$records       = get_post_meta( $post_id, self::SENT_OCCURRENCES_META_KEY, true );
		$records       = is_array( $records ) ? $records : array();
		$due           = $this->get_due_timings( $start, $this->sent_for( $post_id, $start, $recurrence_id ) );

		if (
			empty( $due )
			|| ! $this->is_enabled()
			|| ! ( new Rsvp( $post_id, $recurrence_id ) )->is_enabled()
			|| $occurrence->is_canceled()
			|| ! Email::get_instance()->queue_reminder_email( $post_id, $start, $recurrence_id )
		) {
			return;
		}

		foreach ( $due as $timing ) {
			$records[ $recurrence_id ][ $timing ] = $start;
		}

		// Each timing's entry can go once the start it was sent for has passed, and an occurrence's record with them.
		$upcoming = static fn( mixed $sent ): array => is_array( $sent )
			? array_filter( $sent, static fn( mixed $at ): bool => strtotime( (string) $at ) > time() )
			: array();

		update_post_meta( $post_id, self::SENT_OCCURRENCES_META_KEY, array_filter( array_map( $upcoming, $records ) ) );
	}

	/**
	 * Queue the reminder for an event about to start.
	 *
	 * Sends one email when any checked timing is due for the event's start
	 * and has not been sent for it. When several are due at once, such as an
	 * event published an hour before it starts, one email covers them all.
	 * The start each timing was sent for is stored, so the next sweep sends
	 * nothing for the same start, while a moved start can send again. An
	 * event that has already started, or has been canceled, gets nothing.
	 *
	 * @since 0.37.0
	 * @since TBD    Counts a reminder sent while the event repeated.
	 *
	 * @param int $post_id Event post ID.
	 *
	 * @return void
	 */
	public function queue_reminder( int $post_id ): void {
		$start = (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true );
		$sent  = get_post_meta( $post_id, self::SENT_META_KEY, true );
		$sent  = is_array( $sent ) ? $sent : array();
		$due   = $this->get_due_timings( $start, $this->sent_for( $post_id, $start ) );

		if (
			empty( $due )
			|| ! $this->is_enabled()
			|| ! ( new Rsvp( $post_id ) )->is_enabled()
			|| ( new Status( $post_id ) )->is_canceled()
		) {
			return;
		}

		if ( ! Email::get_instance()->queue_reminder_email( $post_id, $start ) ) {
			return;
		}

		foreach ( $due as $timing ) {
			$sent[ $timing ] = $start;
		}

		update_post_meta( $post_id, self::SENT_META_KEY, $sent );
	}

	/**
	 * The reminders already sent for a start, whichever record holds them.
	 *
	 * A one-off event's reminders and a repeating event's occurrences' are kept
	 * apart, so an event that starts or stops repeating would otherwise be
	 * reminded again for a start it was already reminded of. For an occurrence,
	 * only its own record counts, under its ID or one a schedule change
	 * moved to it, since another occurrence can share its start.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id Event post ID.
	 * @param string      $start   The start, in UTC.
	 * @param string|null $recurrence_id    The occurrence of a repeating event, or null for a one-off event.
	 *
	 * @return array<string, string> The timings sent, each with the start it was sent for.
	 */
	private function sent_for( int $post_id, string $start, ?string $recurrence_id = null ): array {
		$link    = Occurrence_Link::get_instance();
		$single  = get_post_meta( $post_id, self::SENT_META_KEY, true );
		$records = get_post_meta( $post_id, self::SENT_OCCURRENCES_META_KEY, true );
		$records = is_array( $records ) ? $records : array();
		$sent    = array();

		// The one-off record under 0, which no recurrence ID is. An all-day occurrence's is read back as an integer
		// key.
		foreach ( array( 0 => $single ) + $records as $key => $record ) {
			$record = is_array( $record )
				? array_filter( $record, static fn( mixed $at ): bool => $at === $start )
				: array();

			// An occurrence's record counts under its ID or one moved to it. The ID is only followed for a record that
			// holds this start, since following it builds the event.
			if (
				$record
				&& ( null === $recurrence_id || 0 === $key || (string) $key === $recurrence_id
					|| $link->current_id( $post_id, (string) $key ) === $recurrence_id )
			) {
				$sent += $record;
			}
		}

		return $sent;
	}

	/**
	 * The checked timings due for a start and not yet sent for it.
	 *
	 * @since 0.37.0
	 *
	 * @param string                $start The event's GMT start.
	 * @param array<string, string> $sent  The start each timing was last sent for.
	 *
	 * @return string[] Timing names.
	 */
	private function get_due_timings( string $start, array $sent ): array {
		$until_start = (int) strtotime( $start ) - time();

		if ( $until_start <= 0 ) {
			return array();
		}

		return array_keys(
			array_filter(
				$this->get_checked_timings(),
				static fn( int $seconds, string $timing ): bool => $until_start <= $seconds
					&& ( $sent[ $timing ] ?? '' ) !== $start,
				ARRAY_FILTER_USE_BOTH
			)
		);
	}
}
