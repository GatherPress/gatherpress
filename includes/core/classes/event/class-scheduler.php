<?php
/**
 * Event scheduler for event start and end actions, cache invalidation, and optional tracking.
 *
 * @package GatherPress\Core\Event
 * @since 0.37.0
 */

namespace GatherPress\Core\Event;

use DateTimeImmutable;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Traits\Singleton;
use WP_Post;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Scheduler.
 *
 * Manages WP-Cron scheduling for event start and end times. When an event
 * starts, fires an action other code can hook. When an event concludes,
 * triggers cache invalidation and custom action hooks. Also optionally tracks upcoming event IDs per post type and
 * runs a daily fallback check.
 *
 * A repeating event starts and ends once per occurrence. Its runs are for its
 * next occurrence, and each run schedules the one after.
 *
 * @since 0.37.0
 */
final class Scheduler {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Action hook fired when an event has ended.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const ENDED_ACTION = 'gatherpress_event_ended';

	/**
	 * Action hook fired when an event starts.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const STARTING_ACTION = 'gatherpress_event_starting';

	/**
	 * WP-Cron hook name for single event start action.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const START_CRON_ACTION = 'gatherpress_event_start_run';

	/**
	 * Post meta key storing the GMT start datetime.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const START_META_KEY = 'gatherpress_datetime_start_gmt';

	/**
	 * WP-Cron hook name for single event end action.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CRON_ACTION = 'gatherpress_event_end_run';

	/**
	 * WP-Cron hook name for daily validation fallback check.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const SWEEP_ACTION = 'gatherpress_event_end_sweep';

	/**
	 * Post meta key storing the GMT end datetime.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const POST_META_KEY = 'gatherpress_datetime_end_gmt';

	/**
	 * Option holding the tracked upcoming event IDs, keyed by post type.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const OPTION_NAME = 'gatherpress_event_upcoming_ids';

	/**
	 * Events whose schedule changed in this request, to schedule again at shutdown, by site ID.
	 *
	 * @since TBD
	 * @var array<int, array<int, true>>
	 */
	private array $pending = array();

	/**
	 * Class constructor.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Registers action hooks for scheduling, post transitions, and cron events.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'transition_post_status', array( $this, 'handle_transition_post_status' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'handle_datetime_meta_change' ), 10, 3 );
		add_action( 'updated_postmeta', array( $this, 'handle_datetime_meta_change' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'handle_before_delete_post' ) );
		add_action( 'added_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'sync_pending' ) );
		add_action( self::START_CRON_ACTION, array( $this, 'handle_start_run' ), 10, 2 );
		add_action( self::CRON_ACTION, array( $this, 'handle_end_run' ), 10, 2 );
		add_action( self::ENDED_ACTION, array( $this, 'invalidate_caches' ) );
		add_action( self::ENDED_ACTION, array( $this, 'handle_ended' ) );
		add_action( self::SWEEP_ACTION, array( $this, 'sweep_ended_events' ) );
		// Priority 11: the event post types register on init at 10, and the check reads them.
		add_action( 'init', array( $this, 'schedule_sweep' ), 11 );
	}

	/**
	 * Schedules the daily sweep for missed event ends, when a post type tracks upcoming events.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function schedule_sweep(): void {
		if ( wp_next_scheduled( self::SWEEP_ACTION ) || ! $this->any_post_type_enabled() ) {
			return;
		}

		wp_schedule_event( time(), 'daily', self::SWEEP_ACTION );
	}

	/**
	 * Handles post status transitions to manage event end scheduling.
	 *
	 * @since 0.37.0
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       The post object.
	 *
	 * @return void
	 */
	public function handle_transition_post_status( string $new_status, string $old_status, WP_Post $post ): void {
		// Only publishing or unpublishing an event changes whether its end is scheduled.
		if (
			$new_status === $old_status
			|| ! in_array( 'publish', array( $new_status, $old_status ), true )
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
		) {
			return;
		}

		$this->sync_event( $post->ID, $new_status );
	}

	/**
	 * Handles post meta additions and updates for event start and end datetimes.
	 *
	 * @since 0.37.0
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP post meta hook signature.
	 *
	 * @param int    $meta_id   ID of metadata entry.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Metadata key.
	 *
	 * @return void
	 */
	public function handle_datetime_meta_change( int $meta_id, int $object_id, string $meta_key ): void {
		if (
			! in_array( $meta_key, array( self::START_META_KEY, self::POST_META_KEY ), true )
			|| ! $this->is_event( $object_id )
		) {
			return;
		}

		// A schedule change saves both dates part way through, so a repeating event is read once it is done.
		if ( $this->is_repeating( $object_id ) ) {
			$this->sync_later( $object_id );

			return;
		}

		$this->sync_event( $object_id, (string) get_post_status( $object_id ) );
	}

	/**
	 * Notes an event to schedule again when its repeat rules change.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP post meta hook signature.
	 *
	 * @param mixed  $meta_id   The meta ID, or IDs when deleted.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Metadata key.
	 *
	 * @return void
	 */
	public function handle_rule_meta_change( mixed $meta_id, int $object_id, string $meta_key ): void {
		if ( $object_id && Rules::META_KEY === $meta_key ) {
			$this->sync_later( $object_id );
		}
	}

	/**
	 * Schedules an event again at the end of the request.
	 *
	 * A schedule change writes a row per rule and moves occurrences after
	 * them, all in a transaction it can undo, so the event is read once it is done.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function sync_later( int $post_id ): void {
		$this->pending[ get_current_blog_id() ][ $post_id ] = true;
	}

	/**
	 * Schedules the events whose schedule changed in this request.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function sync_pending(): void {
		$current       = get_current_blog_id();
		$pending       = $this->pending;
		$this->pending = array();

		foreach ( $pending as $site_id => $post_ids ) {
			// The schedule may have been written inside switch_to_blog().
			$switched = $site_id !== $current;

			if ( $switched ) {
				switch_to_blog( $site_id );
			}

			foreach ( array_filter( array_keys( $post_ids ), array( $this, 'is_event' ) ) as $post_id ) {
				$this->sync_event( $post_id, (string) get_post_status( $post_id ) );
			}

			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Schedules and tracks the start and end of a published upcoming event, or clears them otherwise.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $status  The event's post status.
	 *
	 * @return void
	 */
	private function sync_event( int $post_id, string $status ): void {
		if ( 'publish' === $status && $this->is_valid_future_event( $post_id ) ) {
			$this->add_start_cron( $post_id );
			$this->add_scheduled_cron( $post_id );
			$this->add_to_tracking( $post_id );

			return;
		}

		// The last occurrence ended, and the run that fires the action for it clears the rest.
		if (
			'publish' === $status
			&& $this->is_repeating( $post_id )
			&& $this->has_due_run( self::CRON_ACTION, $post_id )
		) {
			return;
		}

		$this->clear_start_cron( $post_id );
		$this->clear_scheduled_cron( $post_id );
		$this->remove_from_tracking( $post_id );
		$this->invalidate_caches( $post_id );
	}

	/**
	 * Cleans up scheduled cron and tracking before post deletion.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id Post ID being deleted.
	 *
	 * @return void
	 */
	public function handle_before_delete_post( int $post_id ): void {
		if ( ! $this->is_event( $post_id ) ) {
			return;
		}

		$this->clear_start_cron( $post_id );
		$this->clear_scheduled_cron( $post_id );
		$this->remove_from_tracking( $post_id );
	}

	/**
	 * Schedules a single WP-Cron event for an event's start time.
	 *
	 * Clears any earlier run first, so a changed start moves it. Nothing is
	 * scheduled once the start has passed. For a repeating event, that is the
	 * start of the next occurrence to start.
	 *
	 * @since 0.37.0
	 * @since TBD    Schedules a repeating event's next occurrence.
	 *
	 * @param int $post_id The event post ID to schedule.
	 *
	 * @return void
	 */
	public function add_start_cron( int $post_id ): void {
		if ( $this->is_repeating( $post_id ) ) {
			$next = ( new Event( $post_id ) )->occurrences()->next_start( self::now() );

			$this->schedule_occurrence( self::START_CRON_ACTION, $next, $post_id, (int) $next?->start->getTimestamp() );

			return;
		}

		$this->clear_start_cron( $post_id );

		$start_date      = get_post_meta( $post_id, self::START_META_KEY, true );
		$start_timestamp = is_string( $start_date ) ? strtotime( $start_date ) : false;

		if ( false === $start_timestamp ) {
			return;
		}

		if ( $start_timestamp > time() ) {
			wp_schedule_single_event( $start_timestamp, self::START_CRON_ACTION, array( $post_id ) );
		}
	}

	/**
	 * Clears any scheduled event start cron job for a given event.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id Post ID to clear scheduling for.
	 *
	 * @return void
	 */
	public function clear_start_cron( int $post_id ): void {
		$this->clear_runs( self::START_CRON_ACTION, $post_id );
	}

	/**
	 * Handles the WP-Cron execution at an event's start time.
	 *
	 * @since 0.37.0
	 * @since TBD    Handles an occurrence of a repeating event, and schedules the next one.
	 *
	 * @param int    $post_id       The ID of the event that is starting.
	 * @param string $recurrence_id The recurrence ID of the occurrence that is starting, for a repeating event.
	 *
	 * @return void
	 */
	public function handle_start_run( int $post_id, string $recurrence_id = '' ): void {
		if ( 'publish' !== get_post_status( $post_id ) || ! $this->is_valid_future_event( $post_id ) ) {
			return;
		}

		$starting = array( '' );

		if ( $this->is_repeating( $post_id ) ) {
			$starting = $this->started_since( $post_id, $recurrence_id );

			// WP-Cron has done this already, but a replacement for it may not, and a due run holds back the next.
			wp_clear_scheduled_hook( self::START_CRON_ACTION, array( $post_id, $recurrence_id ) );

			// Before the action, so a listener that fails doesn't stop the occurrences after this one.
			$this->sync_event( $post_id, 'publish' );
		}

		foreach ( $starting as $starting_id ) {
			$this->fire_starting( $post_id, $starting_id );
		}
	}

	/**
	 * Fires the action for an event, or one of its occurrences, that is starting.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID, or an empty string for a one-off event.
	 *
	 * @return void
	 */
	private function fire_starting( int $post_id, string $recurrence_id ): void {
		/**
		 * Fires when an event starts, for code that acts on it then.
		 *
		 * Runs through WP-Cron at the start time, so on a quiet site it can run
		 * a little late. Changing the start moves the run, and unpublishing,
		 * trashing or deleting the event cancels it. An event published after
		 * its start does not fire it.
		 *
		 * A repeating event fires it once for each occurrence, except those that
		 * are canceled. A canceled event that doesn't repeat still fires it.
		 *
		 * @example
		 * ```php
		 * add_action(
		 *     'gatherpress_event_starting',
		 *     static function ( int $post_id, string $recurrence_id ): void {
		 *         // Post the event, or its occurrence, to a chat channel.
		 *     },
		 *     10,
		 *     2
		 * );
		 * ```
		 *
		 * @since 0.37.0
		 * @since TBD Fires for each occurrence of a repeating event, and added the `$recurrence_id` parameter.
		 *
		 * @param int    $post_id       The post ID of the event that is starting.
		 * @param string $recurrence_id The recurrence ID of the occurrence that is starting, such as
		 *                              `20261211T200000`, or an empty string for an event that doesn't repeat.
		 */
		do_action( 'gatherpress_event_starting', $post_id, $recurrence_id );
	}

	/**
	 * Schedules a single WP-Cron event for when an event reaches its end time.
	 *
	 * For a repeating event, that is the end of the next occurrence to end.
	 *
	 * @since 0.37.0
	 * @since TBD    Schedules a repeating event's next occurrence.
	 *
	 * @param int $post_id The event post ID to schedule.
	 *
	 * @return void
	 */
	public function add_scheduled_cron( int $post_id ): void {
		if ( $this->is_repeating( $post_id ) ) {
			$next = ( new Event( $post_id ) )->occurrences()->next_end( self::now() );

			// One second late, as below.
			$this->schedule_occurrence( self::CRON_ACTION, $next, $post_id, (int) $next?->end->getTimestamp() + 1 );

			return;
		}

		$end_date      = get_post_meta( $post_id, self::POST_META_KEY, true );
		$end_timestamp = is_string( $end_date ) ? strtotime( $end_date ) : false;

		if ( false === $end_timestamp || $end_timestamp <= time() ) {
			return;
		}

		$this->clear_scheduled_cron( $post_id );

		// One second late: Event::has_event_past() needs time() to be strictly after the end.
		wp_schedule_single_event( $end_timestamp + 1, self::CRON_ACTION, array( $post_id ) );
	}

	/**
	 * Clears any scheduled event end cron job for a given event.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id Post ID to clear scheduling for.
	 *
	 * @return void
	 */
	public function clear_scheduled_cron( int $post_id ): void {
		$this->clear_runs( self::CRON_ACTION, $post_id );
	}

	/**
	 * Schedules the run for an occurrence of a repeating event, in place of the event's earlier one.
	 *
	 * A run that is already due is left to WP-Cron. It is for an occurrence
	 * that has just started or ended, and it schedules the next one.
	 *
	 * @since TBD
	 *
	 * @param string          $hook       The WP-Cron hook name.
	 * @param Occurrence|null $occurrence The occurrence, or null when there is none left to schedule.
	 * @param int             $post_id    The event post ID.
	 * @param int             $timestamp  When to run.
	 *
	 * @return void
	 */
	private function schedule_occurrence( string $hook, ?Occurrence $occurrence, int $post_id, int $timestamp ): void {
		if ( $this->has_due_run( $hook, $post_id ) ) {
			return;
		}

		$this->clear_runs( $hook, $post_id );

		if ( $occurrence ) {
			wp_schedule_single_event( $timestamp, $hook, array( $post_id, $occurrence->recurrence_id ) );
		}
	}

	/**
	 * Whether WP-Cron has a run of a hook for an event that is due and hasn't run yet.
	 *
	 * @since TBD
	 *
	 * @param string $hook    The WP-Cron hook name.
	 * @param int    $post_id The event post ID.
	 *
	 * @return bool True when it has.
	 */
	private function has_due_run( string $hook, int $post_id ): bool {
		$times = array_column( $this->runs( $hook, $post_id ), 'timestamp' );

		return $times && min( $times ) <= time();
	}

	/**
	 * Clears an event's scheduled runs of a hook, whichever occurrence they are for.
	 *
	 * @since TBD
	 *
	 * @param string $hook    The WP-Cron hook name.
	 * @param int    $post_id The event post ID.
	 *
	 * @return void
	 */
	private function clear_runs( string $hook, int $post_id ): void {
		foreach ( $this->runs( $hook, $post_id ) as $run ) {
			wp_unschedule_event( $run['timestamp'], $hook, $run['args'] );
		}
	}

	/**
	 * An event's scheduled runs of a hook, whichever occurrence they are for.
	 *
	 * @since TBD
	 *
	 * @param string $hook    The WP-Cron hook name.
	 * @param int    $post_id The event post ID.
	 *
	 * @return array<int, array{timestamp: int, args: list<mixed>}> When each one runs, and its arguments.
	 */
	private function runs( string $hook, int $post_id ): array {
		$runs = array();

		// `wp_next_scheduled()` needs the exact arguments, and these have the recurrence ID.
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks[ $hook ] ?? array() as $run ) {
				if ( ( $run['args'][0] ?? 0 ) === $post_id ) {
					$runs[] = array(
						'timestamp' => (int) $timestamp,
						'args'      => array_values( $run['args'] ),
					);
				}
			}
		}

		return $runs;
	}

	/**
	 * The occurrences that started since one did and are still under way, without canceled ones.
	 *
	 * WP-Cron can run late, so another one may have started since the run was due.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The recurrence ID of the occurrence the run is for.
	 *
	 * @return string[] Their recurrence IDs, empty when the event no longer has the occurrence or it moved to later.
	 */
	private function started_since( int $post_id, string $recurrence_id ): array {
		$now         = self::now();
		$occurrences = ( new Event( $post_id ) )->occurrences();
		$start       = $occurrences->find( $recurrence_id )?->start;
		$under_way   = $start ? $occurrences->in_range( $now, $now->modify( '+1 second' ) ) : array();

		return self::active_ids(
			array_filter( $under_way, static fn( Occurrence $occurrence ): bool => $occurrence->start >= $start )
		);
	}

	/**
	 * The occurrences that ended since one did, without canceled ones.
	 *
	 * WP-Cron can run late, so another one may have ended since the run was due.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The recurrence ID of the occurrence the run is for.
	 *
	 * @return string[] Their recurrence IDs, empty when the event no longer has the occurrence or it moved to later.
	 */
	private function ended_since( int $post_id, string $recurrence_id ): array {
		$now         = self::now();
		$occurrences = ( new Event( $post_id ) )->occurrences();
		$first       = $occurrences->find( $recurrence_id );
		$page        = $first ? $occurrences->in_range( $first->end, $now ) : array();
		$ended       = $page;

		// A range returns only so many, so a run that is very late reads on from the last one.
		while ( isset( $page[ Occurrences::MAX_OCCURRENCES - 1 ] ) ) {
			$page  = $occurrences->starting_in( end( $page )->start->modify( '+1 second' ), $now );
			$ended = array_merge( $ended, $page );
		}

		return self::active_ids(
			array_filter( $ended, static fn( Occurrence $occurrence ): bool => $occurrence->end < $now )
		);
	}

	/**
	 * The recurrence IDs of the occurrences that aren't canceled.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences.
	 *
	 * @return string[] The recurrence IDs.
	 */
	private static function active_ids( array $occurrences ): array {
		$active = array_filter(
			$occurrences,
			static fn( Occurrence $occurrence ): bool => ! $occurrence->is_canceled()
		);

		return array_values(
			array_map( static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id, $active )
		);
	}

	/**
	 * The current time, to the second as dates are stored.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The time.
	 */
	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable( '@' . time() );
	}

	/**
	 * Handles the WP-Cron execution when an event's end time arrives.
	 *
	 * Validates that the event has ended and fires the main action hook.
	 *
	 * @since 0.37.0
	 * @since TBD    Handles an occurrence of a repeating event, and schedules the next one.
	 *
	 * @param int    $post_id       The ID of the event that ended.
	 * @param string $recurrence_id The recurrence ID of the occurrence that ended, for a repeating event.
	 *
	 * @return void
	 */
	public function handle_end_run( int $post_id, string $recurrence_id = '' ): void {
		$ended = $this->is_valid_past_event( $post_id ) ? array( '' ) : array();

		if ( $this->is_repeating( $post_id ) ) {
			$ended = $this->ended_since( $post_id, $recurrence_id );

			// As for the start, so this run doesn't hold back the next.
			wp_clear_scheduled_hook( self::CRON_ACTION, array( $post_id, $recurrence_id ) );

			// Before the action, so a listener that fails doesn't stop the occurrences after this one.
			$this->sync_event( $post_id, (string) get_post_status( $post_id ) );

			// A canceled occurrence doesn't fire the action, and it is past now all the same.
			$this->invalidate_caches( $post_id );
		}

		foreach ( $ended as $ended_id ) {
			$this->fire_ended( $post_id, $ended_id );
		}
	}

	/**
	 * Fires the action for an event, or one of its occurrences, that ended.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID, or an empty string for a one-off event.
	 *
	 * @return void
	 */
	private function fire_ended( int $post_id, string $recurrence_id ): void {
		/**
		 * Fires when an event reaches its end time.
		 *
		 * Central hook for event end processing and the transition from upcoming to past.
		 * Triggered automatically via WP-Cron when an event reaches its scheduled end time,
		 * or via the daily fallback tracking validator for any missed events.
		 *
		 * A repeating event fires it once for each occurrence, except those that are
		 * canceled, so the event can still have occurrences to come. A canceled event
		 * that doesn't repeat still fires it.
		 *
		 * Common use cases:
		 * - Purging custom caches (object caches, external full-page or CDN/Varnish caches).
		 * - Sending post-event follow-up emails, thank-you notes, or attendee surveys.
		 * - Syncing event completion with external calendar services, CRM, or attendance trackers.
		 * - Adjusting post metadata, archiving event assets, or updating summary statistics.
		 *
		 * @example
		 * ```php
		 * // Purge external cache and trigger post-event workflows when an event concludes:
		 * add_action(
		 *     'gatherpress_event_ended',
		 *     static function ( int $post_id, string $recurrence_id ): void {
		 *         wp_cache_delete( "my_custom_cache_{$post_id}_{$recurrence_id}", 'my_plugin' );
		 *     },
		 *     10,
		 *     2
		 * );
		 * ```
		 *
		 * @since 0.37.0
		 * @since TBD Fires for each occurrence of a repeating event, and added the `$recurrence_id` parameter.
		 *
		 * @param int    $post_id       The post ID of the event that ended.
		 * @param string $recurrence_id The recurrence ID of the occurrence that ended, such as
		 *                              `20261211T200000`, or an empty string for an event that doesn't repeat.
		 */
		do_action( 'gatherpress_event_ended', $post_id, $recurrence_id );
	}

	/**
	 * Clears the end run and the tracking of an event that ended.
	 *
	 * A repeating event keeps both until its last occurrence ends.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The ID of the event that ended.
	 *
	 * @return void
	 */
	public function handle_ended( int $post_id ): void {
		if ( $this->is_repeating( $post_id ) && $this->is_valid_future_event( $post_id ) ) {
			return;
		}

		$this->clear_scheduled_cron( $post_id );
		$this->remove_from_tracking( $post_id );
	}

	/**
	 * Invalidates object caches and WordPress core post cache for an ended event.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The ID of the event to invalidate caches for.
	 *
	 * @return void
	 */
	public function invalidate_caches( int $post_id ): void {
		$default_keys = array(
			"gatherpress_event_{$post_id}",
			'gatherpress_upcoming_events',
			'gatherpress_past_events',
		);

		/**
		 * Filters cache keys to invalidate when an event ends.
		 *
		 * @since 0.37.0
		 *
		 * @param array<string>|mixed $cache_keys Array of cache keys to invalidate.
		 * @param int                 $post_id    The event post ID.
		 */
		$cache_keys = apply_filters(
			'gatherpress_event_end_cache_keys',
			$default_keys,
			$post_id
		);

		$cache_keys = array_filter(
			is_array( $cache_keys ) ? $cache_keys : $default_keys,
			static fn( mixed $key ): bool => is_string( $key ) && '' !== $key
		);

		foreach ( $cache_keys as $key ) {
			wp_cache_delete( $key, 'gatherpress' );
		}

		clean_post_cache( $post_id );
	}

	/**
	 * Checks if upcoming events tracking is enabled for a given post type.
	 *
	 * Tracked post types keep their published upcoming event IDs in the
	 * `gatherpress_event_upcoming_ids` option, keyed by post type. An ID is
	 * removed when its event ends, is unpublished or is deleted, so the list
	 * can feed a `post__in` query instead of a `meta_query` on the dates. A
	 * repeating event's ID is removed when its last occurrence ends.
	 *
	 * @since 0.37.0
	 *
	 * @param string $post_type The post type slug to check.
	 *
	 * @return bool True if tracking is enabled, false otherwise.
	 */
	public function is_tracker_enabled( string $post_type ): bool {
		/**
		 * Filters whether the upcoming event IDs of every post type with event dates are tracked.
		 *
		 * Tracked IDs are stored in the `gatherpress_event_upcoming_ids` option as
		 * `array<string, int[]>`, keyed by post type, and checked by a daily sweep
		 * that fires `gatherpress_event_ended` for any end that WP-Cron missed.
		 * Read them with `Scheduler::get_tracked_ids()`. To track a single post type,
		 * use `gatherpress_event_upcoming_tracking_enabled_{$post_type}` instead.
		 *
		 * @example
		 * ```php
		 * add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );
		 *
		 * // Query the upcoming events without a meta_query:
		 * $upcoming_ids = \GatherPress\Core\Event\Scheduler::get_instance()->get_tracked_ids( 'gatherpress_event' );
		 *
		 * if ( ! empty( $upcoming_ids ) ) {
		 *     $query = new WP_Query(
		 *         array(
		 *             'post_type' => 'gatherpress_event',
		 *             'post__in'  => $upcoming_ids,
		 *         )
		 *     );
		 * }
		 * ```
		 *
		 * @since 0.37.0
		 *
		 * @param bool $enabled Whether tracking is enabled. Default false.
		 */
		if ( apply_filters( 'gatherpress_event_upcoming_tracking_enabled', false ) ) {
			return true;
		}

		/**
		 * Filters whether the upcoming event IDs of one post type are tracked.
		 *
		 * The dynamic part of the name is the post type slug. A tracked post type gets
		 * its own `gatherpress_event_upcoming_ids` entry, keyed by its slug, read with
		 * `Scheduler::get_tracked_ids( $post_type )`.
		 *
		 * @example
		 * ```php
		 * // Track only the default event post type:
		 * add_filter( 'gatherpress_event_upcoming_tracking_enabled_gatherpress_event', '__return_true' );
		 * ```
		 *
		 * @since 0.37.0
		 *
		 * @param bool   $enabled   Whether tracking is enabled for this post type. Default false.
		 * @param string $post_type The post type being checked.
		 */
		return (bool) apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
			"gatherpress_event_upcoming_tracking_enabled_{$post_type}",
			false,
			$post_type
		);
	}

	/**
	 * Checks whether at least one supporting post type has tracking enabled.
	 *
	 * @since 0.37.0
	 *
	 * @return bool True if at least one post type has tracking enabled.
	 */
	public function any_post_type_enabled(): bool {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			if ( $this->is_tracker_enabled( $post_type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Adds an event post ID to the upcoming tracking for its post type.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The event post ID to track.
	 *
	 * @return void
	 */
	public function add_to_tracking( int $post_id ): void {
		$post_type = $this->tracked_post_type( $post_id );

		if ( '' === $post_type ) {
			return;
		}

		$tracked_ids   = $this->get_tracked_ids( $post_type );
		$tracked_ids[] = $post_id;

		$this->set_tracked_ids( $post_type, array_unique( $tracked_ids ) );
		$this->schedule_sweep();
	}

	/**
	 * Removes an event post ID from the upcoming tracking for its post type.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The event post ID to remove from tracking.
	 *
	 * @return void
	 */
	public function remove_from_tracking( int $post_id ): void {
		$post_type = $this->tracked_post_type( $post_id );

		if ( '' === $post_type ) {
			return;
		}

		$this->remove_tracked_id( $post_id, $post_type );
	}

	/**
	 * Returns the post type of an event whose upcoming IDs are tracked.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string The post type, or an empty string when the post is not a tracked event.
	 */
	private function tracked_post_type( int $post_id ): string {
		$post_type = (string) get_post_type( $post_id );

		return $this->is_event( $post_id ) && $this->is_tracker_enabled( $post_type ) ? $post_type : '';
	}

	/**
	 * Removes a post ID from the tracked IDs of a post type.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $post_id   The post ID to remove.
	 * @param string $post_type The post type slug.
	 *
	 * @return void
	 */
	public function remove_tracked_id( int $post_id, string $post_type ): void {
		$this->set_tracked_ids(
			$post_type,
			array_diff( $this->get_tracked_ids( $post_type ), array( $post_id ) )
		);
	}

	/**
	 * Retrieves and normalizes the tracked upcoming event IDs of a post type.
	 *
	 * @since 0.37.0
	 *
	 * @param string $post_type The post type slug.
	 *
	 * @return array<int> Array of positive integer post IDs.
	 */
	public function get_tracked_ids( string $post_type ): array {
		$raw = $this->get_tracking()[ $post_type ] ?? array();

		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					static function ( mixed $value ): int {
						return is_scalar( $value ) ? (int) $value : 0;
					},
					$raw
				),
				static fn( int $id ): bool => $id > 0
			)
		);
	}

	/**
	 * Stores the tracked upcoming event IDs of a post type.
	 *
	 * @since 0.37.0
	 *
	 * @param string     $post_type The post type slug.
	 * @param array<int> $ids       The post IDs.
	 *
	 * @return void
	 */
	private function set_tracked_ids( string $post_type, array $ids ): void {
		$tracking               = $this->get_tracking();
		$tracking[ $post_type ] = array_values( $ids );

		update_option( self::OPTION_NAME, $tracking, false );
	}

	/**
	 * Returns the stored tracking, keyed by post type.
	 *
	 * @since 0.37.0
	 *
	 * @return array<mixed> The option value, or an empty array when it is not an array.
	 */
	private function get_tracking(): array {
		$tracking = get_option( self::OPTION_NAME, array() );

		return is_array( $tracking ) ? $tracking : array();
	}

	/**
	 * Daily fallback check to detect events whose end time passed without being processed.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function sweep_ended_events(): void {
		$post_types = array_filter(
			get_post_types_by_support( Event::SUPPORT ),
			array( $this, 'is_tracker_enabled' )
		);

		foreach ( $post_types as $post_type ) {
			foreach ( $this->get_tracked_ids( $post_type ) as $post_id ) {
				$this->sweep_tracked_id( $post_id, $post_type );
			}
		}
	}

	/**
	 * Drops a tracked ID that no longer belongs to its post type, or ends it if its event is past.
	 *
	 * Each run of a repeating event schedules the next, so one that was lost is scheduled again here.
	 *
	 * @since 0.37.0
	 * @since TBD    Schedules a repeating event's next occurrence when its run was lost.
	 *
	 * @param int    $post_id   The tracked post ID.
	 * @param string $post_type The post type it is tracked under.
	 *
	 * @return void
	 */
	private function sweep_tracked_id( int $post_id, string $post_type ): void {
		if ( get_post_type( $post_id ) !== $post_type ) {
			$this->remove_tracked_id( $post_id, $post_type );

			return;
		}

		if ( $this->is_repeating( $post_id ) && $this->is_valid_future_event( $post_id ) ) {
			$this->sync_event( $post_id, (string) get_post_status( $post_id ) );

			return;
		}

		// WP-Cron still has a repeating event's last run, which would fire the action a second time.
		$is_waiting = $this->is_repeating( $post_id ) && $this->has_due_run( self::CRON_ACTION, $post_id );

		if ( ! $is_waiting && $this->is_valid_past_event( $post_id ) ) {
			// Once every occurrence of a repeating event has ended, the primary one is the last.
			$last = $this->is_repeating( $post_id ) ? ( new Event( $post_id ) )->occurrences()->primary() : null;

			$this->handle_end_run( $post_id, $last->recurrence_id ?? '' );
		}
	}

	/**
	 * Checks whether a post ID belongs to a post type with event dates.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id Post ID to check.
	 *
	 * @return bool True if the post is an event, false otherwise.
	 */
	public function is_event( int $post_id ): bool {
		return post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT );
	}

	/**
	 * Checks whether a post ID belongs to an event with repeat rules.
	 *
	 * @since TBD
	 *
	 * @param int $post_id Post ID to check.
	 *
	 * @return bool True if the event repeats, false otherwise.
	 */
	private function is_repeating( int $post_id ): bool {
		return $this->is_event( $post_id ) && array() !== ( new Event( $post_id ) )->rules()->all();
	}

	/**
	 * Checks whether an event has ended: every occurrence of it, for a repeating event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True if it has ended, false otherwise.
	 */
	private function has_ended( int $post_id ): bool {
		$event = new Event( $post_id );

		return $this->is_repeating( $post_id )
			? null === $event->occurrences()->next_end( self::now() )
			: $event->has_event_past();
	}

	/**
	 * Validates whether a post ID belongs to an existing future event.
	 *
	 * @since 0.37.0
	 * @since TBD    A repeating event is a future one until its last occurrence ends.
	 *
	 * @param int $post_id Post ID to check.
	 *
	 * @return bool True if post is a valid future event, false otherwise.
	 */
	public function is_valid_future_event( int $post_id ): bool {
		return $this->is_event( $post_id ) && ! $this->has_ended( $post_id );
	}

	/**
	 * Validates whether a post ID belongs to an existing past event.
	 *
	 * @since 0.37.0
	 * @since TBD    A repeating event is a past one once its last occurrence ends.
	 *
	 * @param int $post_id Post ID to check.
	 *
	 * @return bool True if post is a valid past event, false otherwise.
	 */
	public function is_valid_past_event( int $post_id ): bool {
		return $this->is_event( $post_id ) && $this->has_ended( $post_id );
	}
}
