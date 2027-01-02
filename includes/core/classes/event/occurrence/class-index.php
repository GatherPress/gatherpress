<?php
/**
 * An index of every event's occurrences, for queries.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Traits\Singleton;
use Throwable;
use WP_Post;

/**
 * Class Index.
 *
 * Keeps one row per occurrence of every event in its own table, so queries
 * can join on an event's occurrences the way they join on any other row. A
 * repeating event has a row per occurrence, and an event without rules has one.
 *
 * The index is a cache. Rules and the saved dates are the source of truth,
 * any event's rows can be rebuilt from them at any time, and nothing should
 * key on a row: per-occurrence pages and RSVPs find an occurrence by the series and its
 * recurrence ID through `Occurrences::find()`, so an occurrence past the horizon needs no row.
 * Rows hold occurrences only, never post content. Past rows are kept as history,
 * and future rows reach only as far as the horizon, so an open-ended series
 * never fills the table. One row past it, marked `past_horizon`, holds the next occurrence
 * going ahead when every one within it is canceled, and only a list that shows
 * each event once reads it.
 *
 * @since TBD
 */
final class Index {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Format of the table name, filled with the site's table prefix.
	 *
	 * @since TBD
	 * @var string
	 */
	const TABLE_FORMAT = '%sgatherpress_occurrence_index';

	/**
	 * Alias of the table in a subquery that asks for an event's occurrences.
	 *
	 * @since TBD
	 * @var string
	 */
	const ALIAS = 'gatherpress_occurrences';

	/**
	 * Alias of the table where a list of each event once joins the occurrence each event shows.
	 *
	 * @since TBD
	 * @var string
	 */
	const SHOWN_ALIAS = 'gatherpress_shown';

	/**
	 * Option holding the schema version a site's index was built with.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_OPTION = 'gatherpress_occurrence_index_schema';

	/**
	 * The current schema version. A site whose option doesn't match builds its index again.
	 *
	 * @since TBD
	 * @var string
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Option used as a lock while a site builds its index.
	 *
	 * @since TBD
	 * @var string
	 */
	const LOCK_OPTION = 'gatherpress_occurrence_index_lock';

	/**
	 * Option set when the whole index has to be built again, so a build running at the time doesn't publish.
	 *
	 * Holds the time it was set, or an empty string while there is none.
	 * Autoloaded, and kept present by every build, so reading it costs no query.
	 *
	 * @since TBD
	 * @var string
	 */
	const STALE_OPTION = 'gatherpress_occurrence_index_stale';

	/**
	 * Seconds after which a build's lock is treated as abandoned, such as by a request that timed out.
	 *
	 * @since TBD
	 * @var int
	 */
	const LOCK_TIMEOUT = 600;

	/**
	 * Option holding the last event a build has expanded, while a build runs.
	 *
	 * @since TBD
	 * @var string
	 */
	const BUILD_OPTION = 'gatherpress_occurrence_index_build_cursor';

	/**
	 * Cron action that expands the next batch of repeating events during a build.
	 *
	 * @since TBD
	 * @var string
	 */
	const BUILD_ACTION = 'gatherpress_event_occurrence_index_build';

	/**
	 * How many repeating events a build or daily run expands per batch.
	 *
	 * @since TBD
	 * @var int
	 */
	const BATCH_SIZE = 50;

	/**
	 * Post statuses whose repeating events the daily run moves forward with the horizon.
	 *
	 * Scheduled events too, since a calendar can show them before they're published.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const EXTEND_STATUSES = array( ...Rules::PUBLISHED_STATUSES, 'future' );

	/**
	 * How long a cron run works through batches before it leaves the rest to the next, in seconds.
	 *
	 * @since TBD
	 * @var int
	 */
	const TIME_LIMIT = 20;

	/**
	 * Seconds a build, or its next batch, can wait for WP-Cron before a page view runs it instead.
	 *
	 * Where WP-Cron doesn't fire, as in WordPress Playground, the build would
	 * otherwise never start or finish, and lists would show each series once. Longer
	 * than a system cron's usual interval, so such a site's page views don't
	 * run its batches.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const BUILD_OVERDUE = 10 * MINUTE_IN_SECONDS;

	/**
	 * Cron action that moves repeating events' rows forward with the horizon.
	 *
	 * Scheduled daily with no arguments, which starts at the first event, and
	 * as single events carrying the post ID the next batch starts after.
	 *
	 * @since TBD
	 * @var string
	 */
	const CRON_ACTION = 'gatherpress_event_occurrence_index_extend';

	/**
	 * Option noting the daily run's progress, for page views to run what WP-Cron doesn't.
	 *
	 * `after`: the event a scheduled next batch starts after, and `since`: when
	 * it was scheduled. `seen`: when a page view first found a run late.
	 * Autoloaded, and kept present once the index is ready, so reading it
	 * costs no query, and it comes from the same snapshot as the cron schedule.
	 *
	 * @since TBD
	 * @var string
	 */
	const EXTEND_OPTION = 'gatherpress_occurrence_index_extend_state';

	/**
	 * Seconds the daily run, or its next batch, can wait before page views take it on.
	 *
	 * Where WP-Cron doesn't fire, open-ended series would otherwise stop at the
	 * horizon of their last build. An hour, longer than a system cron's usual
	 * interval, so such a site's cron runs them, not its page views.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const EXTEND_OVERDUE = HOUR_IN_SECONDS;

	/**
	 * How many months ahead repeating events are indexed, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const HORIZON_MONTHS = 12;

	/**
	 * Events to rebuild at shutdown, by site ID: rule meta changed outside a rule write, or a write failed.
	 *
	 * @since TBD
	 * @var array<int, array<int, true>>
	 */
	protected array $pending = array();

	/**
	 * Whether this request is building the index, so rebuilds run before it's ready.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $building = false;

	/**
	 * The value this request wrote to the build lock, so it only releases its own.
	 *
	 * @since TBD
	 * @var string
	 */
	protected string $lock_token = '';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hooks that keep the index current.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Once every plugin has loaded, so a batch run where WP-Cron is late sees their filters on the occurrences.
		add_action( 'wp_loaded', array( $this, 'maybe_install' ) );
		// Priority 11: after the install above, since scheduling is skipped until the index exists.
		add_action( 'wp_loaded', array( $this, 'schedule_extend' ), 11 );
		add_action( 'gatherpress_event_datetimes_saved', array( $this, 'rebuild' ) );
		add_action( 'deleted_post', array( $this, 'delete' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_rule_meta_change' ), 10, 3 );
		add_action( 'delete_post_meta', array( $this, 'handle_rule_meta_bulk_delete' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'rebuild_pending' ) );
		add_action( self::CRON_ACTION, array( $this, 'run_extend' ) );
		add_action( self::BUILD_ACTION, array( $this, 'run_build' ) );
		add_action( Index_Retries::ACTION, array( $this, 'retry_failed' ) );
	}

	/**
	 * The current site's index table name.
	 *
	 * @since TBD
	 *
	 * @return string The table name.
	 */
	public static function table(): string {
		global $wpdb;

		return sprintf( self::TABLE_FORMAT, $wpdb->prefix );
	}

	/**
	 * Whether the current site's index has been built, so queries can join it.
	 *
	 * A failed write of one event's rows leaves the index ready, and that event
	 * is retried. A failure that can't be fixed that way flags the index stale,
	 * and only a build clears the flag, when it starts. So whichever of a build
	 * and such a failure lands last, the index isn't ready while the flag is set.
	 *
	 * @since TBD
	 *
	 * @return bool True once the index is built with the current schema and hasn't gone stale since.
	 */
	public function is_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION )
			&& '' === get_option( self::STALE_OPTION, '' );
	}

	/**
	 * See that the current site's index gets built if it isn't ready.
	 *
	 * Checked on every request rather than only on an admin visit, and each
	 * site of a network builds its own. The request only schedules the build,
	 * or a batch that was lost to a run PHP stopped, so no viewer waits for it.
	 *
	 * It does the work itself in three cases. A site without events, such as a
	 * new one, has nothing to wait for. Where WP-Cron doesn't fire, as in
	 * WordPress Playground, the build is due for longer than `BUILD_OVERDUE`,
	 * and a page view then runs one batch and schedules the next. And a build that can't be
	 * scheduled would never run.
	 *
	 * Nothing happens while another request holds the lock, or for
	 * `LOCK_TIMEOUT` after a build that failed, which keeps its lock.
	 *
	 * Hooked to `wp_loaded`, so every plugin's filters on the occurrences are in place.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( $this->is_ready() || $this->is_locked() ) {
			return;
		}

		$due       = wp_next_scheduled( self::BUILD_ACTION );
		$scheduled = false === $due
			? $this->has_events() && wp_schedule_single_event( time(), self::BUILD_ACTION )
			: time() - $due < self::BUILD_OVERDUE;

		if ( $scheduled ) {
			return;
		}

		if ( false !== $due ) {
			wp_unschedule_event( $due, self::BUILD_ACTION );
		}

		if ( $this->start_build() ) {
			$this->build_batch();
		}
	}

	/**
	 * Start a build, unless one is under way: empty the index, and copy every event in with one statement.
	 *
	 * The index is ready only once `build_batch()` has expanded the events
	 * with rules too, so queries never use a partial one. A build that fails
	 * or stops keeps its lock, so the next attempt waits out `LOCK_TIMEOUT`
	 * rather than running on every request.
	 *
	 * @since TBD
	 *
	 * @return bool True if there is a build to run batches of.
	 */
	protected function start_build(): bool {
		if ( null !== $this->stored( self::BUILD_OPTION ) ) {
			return true;
		}

		// Only one request builds.
		if ( ! $this->lock() ) {
			return false;
		}

		$started        = false;
		$this->building = true;

		try {
			// Unready for the whole build, so a build that stops leaves nothing to skip the retry.
			delete_option( self::SCHEMA_OPTION );
			// Deleted first, since an update is skipped when this request's cached copy is already empty,
			// even if another request has set the flag since. Then present and empty, so reading it costs no query.
			delete_option( self::STALE_OPTION );
			update_option( self::STALE_OPTION, '', true );
			// A daily run left mid-way would continue over the new index, which the build makes whole anyway.
			update_option( self::EXTEND_OPTION, array(), true );
			// The build writes every event again. One whose write fails from here on is listed anew.
			Index_Retries::clear();
			$this->create_table();

			// The index is a cache of the rules and occurrences, so a build starts empty.
			if ( $this->clear() && $this->copy_events() ) {
				update_option( self::BUILD_OPTION, '0', false );
				$this->unlock();

				$started = true;
			}
		} finally {
			$this->building = false;
		}

		return $started;
	}

	/**
	 * Whether the site has any event to index.
	 *
	 * @since TBD
	 *
	 * @return bool True if it has.
	 */
	protected function has_events(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only when a build is needed.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i LIMIT 1', Event::table() ) );
	}

	/**
	 * Start a build if none is under way, and run its batches until it is done or the time is up.
	 *
	 * Hooked to `BUILD_ACTION`. Nothing happens once the index is ready, as when
	 * two requests each scheduled the build. A site with thousands of repeating events
	 * would otherwise wait for a cron run per batch, which takes hours where
	 * cron runs every few minutes.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function run_build(): void {
		if ( $this->is_ready() || ! $this->start_build() ) {
			return;
		}

		$this->run_batches(
			function (): bool {
				$before = $this->stored( self::BUILD_OPTION );

				$this->build_batch();

				$after = $this->stored( self::BUILD_OPTION );

				// The same event as before means another request holds the lock, so the build is left to it.
				return null !== $after && $after !== $before;
			},
			microtime( true ) + self::TIME_LIMIT
		);
	}

	/**
	 * Run batches while more remain, until the time is up.
	 *
	 * Each batch has scheduled the next by the time it ends, so a run with no
	 * time left leaves the rest to cron. So does a daily run that PHP stops. A
	 * build stopped mid-batch still holds its lock, so it goes on once that
	 * times out.
	 *
	 * What this request has cached goes between batches. WordPress saves every
	 * scheduled event as one option, so scheduling a batch from an old copy
	 * would drop the events other requests have scheduled since.
	 *
	 * @since TBD
	 *
	 * @param callable $batch Runs a batch, and returns whether to go on with the next.
	 * @param float    $end   When to start no more batches, as `microtime( true )` gives it.
	 *
	 * @return void
	 */
	protected function run_batches( callable $batch, float $end ): void {
		$more = $batch();

		while ( $more && microtime( true ) < $end ) {
			wp_cache_flush_runtime();

			$more = $batch();
		}
	}

	/**
	 * Expand the next batch of events with rules, and publish the index after the last.
	 *
	 * Run by `run_build()`, and by `maybe_install()` where WP-Cron is late.
	 * Each batch schedules the next while more remain. A batch whose
	 * writes fail, or that finds the index went stale, ends the build and
	 * keeps the lock, so the next build waits out `LOCK_TIMEOUT`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function build_batch(): void {
		// Read under the lock, so the cursor belongs to the build this request holds.
		$after = $this->lock() ? $this->stored( self::BUILD_OPTION ) : false;

		if ( null === $after ) {
			$this->unlock();
		}

		if ( ! is_string( $after ) ) {
			return;
		}

		$this->building = true;

		try {
			// One past the batch, so a full last batch publishes the index rather than leaving an empty one to cron.
			$found   = $this->repeating( (int) $after, false, self::BATCH_SIZE + 1 );
			$batch   = null === $found ? null : array_slice( $found, 0, self::BATCH_SIZE );
			$written = null !== $batch && $this->rebuild_all( $batch ) && ! $this->went_stale();

			// A batch that ran past the timeout leaves the build to the request that took its lock over.
			if ( ! $this->holds_lock() ) {
				return;
			}

			// A failed batch ends the build and keeps the lock, so the next one waits out the timeout.
			if ( null === $batch || ! $written ) {
				delete_option( self::BUILD_OPTION );

				return;
			}

			$more = count( $found ) > self::BATCH_SIZE;

			if ( $more ) {
				update_option( self::BUILD_OPTION, (string) end( $batch ), false );
			} else {
				delete_option( self::BUILD_OPTION );
				update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
				// The batch before this one scheduled it, and a cron run may have gone straight on to it.
				wp_clear_scheduled_hook( self::BUILD_ACTION );
			}

			$this->unlock();

			if ( $more ) {
				wp_schedule_single_event( time(), self::BUILD_ACTION );
			}
		} finally {
			$this->building = false;
		}
	}

	/**
	 * Whether a request is building the index, or a build failed less than `LOCK_TIMEOUT` ago.
	 *
	 * @since TBD
	 *
	 * @return bool True while the lock is held.
	 */
	protected function is_locked(): bool {
		$held = $this->stored( self::LOCK_OPTION );

		return null !== $held && time() - (int) $held < self::LOCK_TIMEOUT;
	}

	/**
	 * Take the build lock, or a lock left by a build that never finished.
	 *
	 * Written with `INSERT IGNORE`, so of two requests at once only one gets
	 * it. An abandoned lock is replaced only if it still holds the value this
	 * request read, so of two requests taking it over only one gets it.
	 *
	 * @since TBD
	 *
	 * @return bool True if this request holds the lock.
	 */
	protected function lock(): bool {
		global $wpdb;

		$token = $this->lock_value();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic lock, as WP_Upgrader::create_lock() takes one.
		$taken = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$wpdb->options,
				self::LOCK_OPTION,
				$token,
				'no'
			)
		);

		if ( ! $taken ) {
			$held = $this->stored( self::LOCK_OPTION );

			if ( null === $held || time() - (int) $held < self::LOCK_TIMEOUT ) {
				return false;
			}

			$taken = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
					$wpdb->options,
					$token,
					self::LOCK_OPTION,
					$held
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			wp_cache_delete( self::LOCK_OPTION, 'options' );
		}

		if ( 1 !== $taken ) {
			return false;
		}

		$this->lock_token = $token;

		return true;
	}

	/**
	 * Renew the build lock if this request still holds it, rather than having lost it to a takeover.
	 *
	 * Checking and renewing are one statement, so the lock is fresh for a
	 * full `LOCK_TIMEOUT` after this returns true, however close to expiring
	 * it was before.
	 *
	 * @since TBD
	 *
	 * @return bool True if this request holds the lock.
	 */
	protected function holds_lock(): bool {
		global $wpdb;

		$token = $this->lock_value();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Renewing the lock taken above.
		$renewed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				$token,
				self::LOCK_OPTION,
				$this->lock_token
			)
		);
		wp_cache_delete( self::LOCK_OPTION, 'options' );

		if ( 1 !== $renewed ) {
			return false;
		}

		$this->lock_token = $token;

		return true;
	}

	/**
	 * A new value for the build lock: when it was taken, and a token only this request knows.
	 *
	 * @since TBD
	 *
	 * @return string The value.
	 */
	protected function lock_value(): string {
		return sprintf( '%d:%s', time(), wp_generate_uuid4() );
	}

	/**
	 * Release the build lock, if this request still holds it.
	 *
	 * A batch that ran past `LOCK_TIMEOUT` may have lost its lock to another
	 * request, which keeps it.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function unlock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releasing the lock taken above.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				self::LOCK_OPTION,
				$this->lock_token
			)
		);
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$this->lock_token = '';
	}

	/**
	 * An option's value, read from its row.
	 *
	 * The lock, build and stale options are set by other requests, and a
	 * persistent object cache can still list one as missing after this site
	 * deleted it, so `get_option()` can't be trusted for them.
	 *
	 * @since TBD
	 *
	 * @param string $name The option name.
	 *
	 * @return string|null The value, or null if there is no row.
	 */
	protected function stored( string $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have set it since this one cached its options.
		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name )
		);

		return null === $value ? null : (string) $value;
	}

	/**
	 * Create or update the current site's index table.
	 *
	 * The primary key is the event, the occurrence's recurrence ID and its
	 * start, so an occurrence is stored once however often it is written.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function create_table(): void {
		global $wpdb;

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
					post_id bigint(20) unsigned NOT NULL default '0',
					recurrence_id varchar(15) NOT NULL default '',
					datetime_start datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_start_gmt datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_end datetime NOT NULL default '0000-00-00 00:00:00',
					datetime_end_gmt datetime NOT NULL default '0000-00-00 00:00:00',
					timezone varchar(64) NOT NULL default '',
					status varchar(200) NOT NULL default '',
					past_horizon tinyint(1) unsigned NOT NULL default '0',
					venue_term_id bigint(20) NOT NULL default '0',
					PRIMARY KEY  (post_id,recurrence_id,datetime_start_gmt),
					KEY datetime_start_gmt (datetime_start_gmt),
					KEY datetime_end_gmt (datetime_end_gmt)
				) {$charset_collate};";

		// Loading WordPress core file for dbDelta function, not importing a class.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // NOSONAR.

		dbDelta( $sql );
	}

	/**
	 * Fill the index from the events table.
	 *
	 * An event without rules is exactly its row in the events table, so one
	 * statement copies all of them, building each recurrence ID from its local start
	 * with string functions that MySQL, MariaDB and SQLite share. Each row starts
	 * with its post type's default status. Events with statuses of their own get
	 * them after, since which of several an event shows is known only to PHP.
	 *
	 * @since TBD
	 *
	 * @return bool True once copied, including when there is nothing to copy; false if the query failed.
	 */
	protected function copy_events(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Building a plugin-owned cache table; every piece is prepared.
		$copied = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
					(post_id, recurrence_id, datetime_start, datetime_start_gmt,
					datetime_end, datetime_end_gmt, timezone, status)
				SELECT e.post_id,
					IF(
						COALESCE( m.all_day, 0 ),
						SUBSTR( REPLACE( e.datetime_start, %s, %s ), 1, 8 ),
						REPLACE( REPLACE( REPLACE( e.datetime_start, %s, %s ), %s, %s ), %s, %s )
					),
					e.datetime_start, e.datetime_start_gmt, e.datetime_end, e.datetime_end_gmt,
					COALESCE( e.timezone, %s ), ',
				self::table(),
				'-',
				'',
				'-',
				'',
				':',
				'',
				' ',
				'T',
				''
			) . Index_Status::default_sql() . $wpdb->prepare(
				' FROM %i e
				LEFT JOIN %i p ON p.ID = e.post_id
				LEFT JOIN (
					SELECT post_id, MAX( meta_value NOT IN ( %s, %s ) ) AS all_day
					FROM %i WHERE meta_key = %s GROUP BY post_id
				) m ON m.post_id = e.post_id',
				Event::table(),
				$wpdb->posts,
				'',
				'0',
				$wpdb->postmeta,
				'gatherpress_is_all_day'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $copied && Index_Status::write_all();
	}

	/**
	 * The next events with rules, by post ID.
	 *
	 * @since TBD
	 *
	 * @param int  $after          List events after this post ID.
	 * @param bool $extended_only  Whether to list only events the daily run extends, see `EXTEND_STATUSES`.
	 * @param int  $limit          How many to list.
	 *
	 * @return int[]|null Up to `$limit` post IDs, in order, or null if the query failed.
	 */
	protected function repeating( int $after, bool $extended_only, int $limit = self::BATCH_SIZE ): ?array {
		global $wpdb;

		$statuses = '';

		if ( $extended_only ) {
			$placeholders = implode( ', ', array_fill( 0, count( self::EXTEND_STATUSES ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per status.
			$statuses = $wpdb->prepare(
				" INNER JOIN %i p ON p.ID = e.post_id AND p.post_status IN ( {$placeholders} )",
				$wpdb->posts,
				...self::EXTEND_STATUSES
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// Walking the events table's primary key in order stops after a batch, with no sort.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Listing events with rules; $statuses is prepared above.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT e.post_id FROM %i e', Event::table() ) . $statuses . $wpdb->prepare(
				' WHERE e.post_id > %d
				AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = e.post_id AND m.meta_key = %s )
				ORDER BY e.post_id LIMIT %d',
				$after,
				$wpdb->postmeta,
				Rules::META_KEY,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		if ( $wpdb->last_error ) {
			return null;
		}

		return array_map( 'intval', $post_ids );
	}

	/**
	 * Rebuild events for a build. A failed rebuild doesn't stop the others.
	 *
	 * An event whose rebuild throws, such as by a plugin's filter on the
	 * occurrences, is listed for a retry and doesn't fail the build. The next
	 * build would meet the same error, so the index would never be ready.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The events' post IDs.
	 *
	 * @return bool True if every rebuild was written or threw, false if a query failed.
	 */
	protected function rebuild_all( array $post_ids ): bool {
		$written = true;

		foreach ( $post_ids as $post_id ) {
			$rebuilt = $this->attempt( $post_id, fn(): bool => $this->rebuild_rows( $post_id ) )
				|| ( Index_Retries::all()[ $post_id ]['threw'] ?? false );
			$written = $rebuilt && $written;
		}

		return $written;
	}

	/**
	 * Rebuild an event's rows from its rules or saved dates.
	 *
	 * A published event with rules keeps its past rows, since a schedule
	 * change never touches occurrences before tomorrow, and rebuilds from today on,
	 * or from its last indexed occurrence if that is earlier. Any other event
	 * rebuilds in full.
	 *
	 * It also runs while any request is building the index, since queries
	 * don't use the index until it's ready, so an event saved mid-build keeps
	 * its rows current.
	 *
	 * An event listed for a retry also rebuilds in full, since any of its rows
	 * can be missing, and is taken off the list once written.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	public function rebuild( int $post_id ): void {
		$listed  = isset( Index_Retries::all()[ $post_id ] );
		$written = $this->attempt( $post_id, fn(): bool => $this->rebuild_rows( $post_id, $listed ) );

		if ( $listed && $written ) {
			Index_Retries::remove( $post_id );
			// A list cached since the failure may lack the event.
			wp_cache_set_posts_last_changed();
		}
	}

	/**
	 * Write an event's rows, and list the event for a retry if that fails, so no other event is affected.
	 *
	 * An error thrown, such as by a plugin's filter on the occurrences, is
	 * logged rather than passed on, so it stops neither a save nor the events after it.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param callable $write   Writes the rows, and returns whether it worked.
	 *
	 * @return bool True if written.
	 */
	protected function attempt( int $post_id, callable $write ): bool {
		$threw = false;

		try {
			$written = $write();
		} catch ( Throwable $error ) {
			$written = false;
			$threw   = true;

			// Logged on every site, since the plugin at fault has no other sign of it.
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				sprintf(
					'GatherPress: the occurrences of event %d could not be indexed: %s in %s:%d',
					$post_id,
					$error->getMessage(),
					$error->getFile(),
					$error->getLine()
				)
			);
		}

		if ( $written ) {
			return true;
		}

		if ( Index_Retries::add( $post_id, $threw ) ) {
			// Kept here too, since a schedule change that is undone takes the list's change with it.
			$this->pending[ get_current_blog_id() ][ $post_id ] = true;
		} else {
			$this->invalidate();
		}

		return false;
	}

	/**
	 * Retry the events whose writes failed, while they are within the limit.
	 *
	 * Hooked to `Index_Retries::ACTION`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function retry_failed(): void {
		$this->retry( array_keys( Index_Retries::due() ) );
	}

	/**
	 * Rebuild listed events, up to a batch of them, and schedule the next retry if any are left.
	 *
	 * Only these retries count toward the limit, not one at the end of a
	 * request, so several saves of an event in a short time don't use it up.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The events' post IDs.
	 *
	 * @return void
	 */
	protected function retry( array $post_ids ): void {
		foreach ( array_slice( $post_ids, 0, self::BATCH_SIZE ) as $post_id ) {
			$this->rebuild( $post_id );

			// Not tried again when this request ends.
			unset( $this->pending[ get_current_blog_id() ][ $post_id ] );

			if ( ! Index_Retries::count_failure( $post_id ) ) {
				$this->invalidate();
			}
		}

		Index_Retries::schedule();
	}

	/**
	 * Rebuild an event's rows, as `rebuild()` does, saying whether it worked.
	 *
	 * @since TBD
	 *
	 * @param int  $post_id The event's post ID.
	 * @param bool $full    Optional. Whether to write its past rows again too.
	 *
	 * @return bool True if written, or if there is no index to write yet; false if a write failed.
	 */
	protected function rebuild_rows( int $post_id, bool $full = false ): bool {
		unset( $this->pending[ get_current_blog_id() ][ $post_id ] );

		if ( ! $this->is_writable() ) {
			return true;
		}

		$event = new Event( $post_id );
		$data  = $event->post ? $event->get_saved_datetime() : array();
		$first = empty( $data['datetime_start_gmt'] ) ? null : $this->utc( $data['datetime_start_gmt'] );
		$from  = $full ? null : $this->rebuild_from( $event );

		$rows    = new Index_Rows( $post_id );
		$written = $rows->delete_past_horizon() && $rows->delete( $from );

		if ( $first ) {
			$end     = $this->rows_end( $event );
			$written = $rows->insert_between( max( $first, $from ?? $first ), $end ) && $written;
			// One can have moved to before the range above, or from there, where rows are kept.
			$written = $rows->place_moved( $end ) && $written;
			// Rows kept from before `$from` too, as a plugin can change which statuses there are.
			$written = Index_Status::write( $post_id ) && $written;
			$written = $rows->insert_past_horizon( $end ) && $written;
		}

		return $written;
	}

	/**
	 * Write the status each of an event's occurrences shows, and where those that moved are, after one of them may
	 * have changed.
	 *
	 * A repeating event's rows are brought up to the horizon too. They end where
	 * the last daily run left them, and an occurrence since then would be passed
	 * when the next one going ahead past the horizon is stored.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string[] $keys    Optional. Recurrence IDs of occurrences whose overrides changed, which can have moved
	 *                          them, or put them back.
	 *
	 * @return void
	 */
	public function refresh_statuses( int $post_id, array $keys = array() ): void {
		if ( ! $this->is_writable() ) {
			return;
		}

		$event = new Event( $post_id );

		$this->attempt(
			$post_id,
			fn(): bool => $event->rules()->all()
				? $this->extend_rows( $post_id, $keys )
				: Index_Status::write( $post_id )
		);

		// The lists' SQL doesn't name the occurrences canceled, so a cached result would still be found.
		wp_cache_set_posts_last_changed();
	}

	/**
	 * Whether rebuilds write to the index: once it's ready, or while a request builds it.
	 *
	 * @since TBD
	 *
	 * @return bool True if rebuilds write.
	 */
	protected function is_writable(): bool {
		// A build publishes the schema before it releases the lock, so reading in this order misses neither.
		return $this->building
			|| null !== $this->stored( self::LOCK_OPTION )
			|| null !== $this->stored( self::BUILD_OPTION )
			|| self::SCHEMA_VERSION === $this->stored( self::SCHEMA_OPTION );
	}

	/**
	 * Rebuild the events whose rule meta changed outside a rule write, and retry those whose write failed.
	 *
	 * Hooked to `shutdown`. A rule write rebuilds its event when it saves the
	 * occurrences, but rows written directly, such as by an import, need this.
	 * What made a write fail, such as a lock another request held, has often
	 * passed by then.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function rebuild_pending(): void {
		$current = get_current_blog_id();

		foreach ( $this->pending as $site_id => $post_ids ) {
			// The meta may have been written inside switch_to_blog().
			$switched = $site_id !== $current;

			if ( $switched ) {
				switch_to_blog( $site_id );
			}

			foreach ( array_keys( $post_ids ) as $post_id ) {
				$this->rebuild( $post_id );
			}

			if ( $switched ) {
				restore_current_blog();
			}
		}

		$this->pending = array();
	}

	/**
	 * Note an event to rebuild when its rule meta changes.
	 *
	 * Hooked to `added_post_meta`, `updated_post_meta` and `deleted_post_meta`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param mixed  $meta_id   The meta ID, or IDs when deleted. Required by the hook's signature.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 *
	 * @return void
	 */
	public function handle_rule_meta_change( mixed $meta_id, int $object_id, string $meta_key ): void {
		if ( $object_id && Rules::META_KEY === $meta_key ) {
			$this->pending[ get_current_blog_id() ][ $object_id ] = true;
		}
	}

	/**
	 * Note the events to rebuild before their rule meta is deleted for every post at once.
	 *
	 * Hooked to `delete_post_meta`. `delete_post_meta_by_key()` fires the
	 * delete hooks once with no post ID, so the events are read from the
	 * meta IDs while the rows still exist.
	 *
	 * @since TBD
	 *
	 * @param mixed  $meta_ids  The meta IDs to delete.
	 * @param int    $object_id The post ID, or 0 for a delete across every post.
	 * @param string $meta_key  The meta key.
	 *
	 * @return void
	 */
	public function handle_rule_meta_bulk_delete( mixed $meta_ids, int $object_id, string $meta_key ): void {
		global $wpdb;

		$meta_ids = array_map( 'intval', (array) $meta_ids );

		if ( $object_id || Rules::META_KEY !== $meta_key || ! $meta_ids ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $meta_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per meta ID.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM %i WHERE meta_id IN ( {$placeholders} )",
				$wpdb->postmeta,
				...$meta_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Without the events, their rows can't be fixed, so the index is built again.
		if ( $wpdb->last_error ) {
			$this->invalidate();

			return;
		}

		foreach ( $post_ids as $post_id ) {
			$this->pending[ get_current_blog_id() ][ (int) $post_id ] = true;
		}
	}

	/**
	 * Run the daily run's batches until it is done or the time is up.
	 *
	 * Hooked to `CRON_ACTION`: daily, which starts at the first event, and as
	 * the single events each batch schedules for the next.
	 *
	 * @since TBD
	 *
	 * @param int $after Start after this post ID.
	 *
	 * @return void
	 */
	public function run_extend( int $after = 0 ): void {
		$this->run_batches(
			function () use ( &$after ): bool {
				$this->extend( $after );

				if ( 0 < $after ) {
					// After the batch rather than before, so one that PHP stops is still scheduled.
					wp_clear_scheduled_hook( self::CRON_ACTION, array( $after ) );
				}

				$after = (int) ( get_option( self::EXTEND_OPTION )['after'] ?? 0 );

				return 0 < $after;
			},
			microtime( true ) + self::TIME_LIMIT
		);
	}

	/**
	 * Move a batch of published, private and scheduled repeating events' rows forward to the horizon.
	 *
	 * Each full batch schedules the next, which `EXTEND_OPTION` notes so
	 * a page view can run one WP-Cron doesn't. Only occurrences after an event's
	 * last row are added, so a run that stops leaves nothing to undo, and
	 * the next day's run adds what it missed. Drafts and trashed events
	 * aren't listed, and rebuild when they're saved. The first batch also
	 * retries events whose writes failed.
	 *
	 * @since TBD
	 *
	 * @param int $after Start after this post ID.
	 *
	 * @return void
	 */
	public function extend( int $after = 0 ): void {
		// A run that stops leaves no batch for page views to retry; the next day's run adds what it missed.
		update_option( self::EXTEND_OPTION, array(), true );

		if ( ! $this->is_writable() ) {
			return;
		}

		if ( 0 === $after ) {
			// Those past the limit too, whose filter may have been fixed since.
			$this->retry( array_keys( Index_Retries::all() ) );
		}

		$batch = $this->repeating( $after, true );

		if ( null === $batch ) {
			return;
		}

		foreach ( $batch as $post_id ) {
			$this->attempt( $post_id, fn(): bool => $this->extend_rows( $post_id ) );
		}

		// New occurrences change what a cached date-window query finds, and WordPress keys that cache on posts
		// changing.
		wp_cache_set_posts_last_changed();

		if ( self::BATCH_SIZE !== count( $batch ) ) {
			return;
		}

		$next = (int) end( $batch );

		// Noted before it is scheduled, so the next batch can't run and clear the note before it is written.
		update_option(
			self::EXTEND_OPTION,
			array(
				'after' => $next,
				'since' => time(),
			),
			true
		);
		wp_schedule_single_event( time(), self::CRON_ACTION, array( $next ) );
	}

	/**
	 * Add an event's occurrences from its last row up to the horizon.
	 *
	 * Rows past the horizon, left by a longer one, are deleted, and the one
	 * for the next occurrence going ahead is stored again if still needed. The
	 * statuses are written again, which corrects any that two changes at once
	 * left out of date. An event without rows is rebuilt.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string[] $keys    Optional. Recurrence IDs of occurrences to store again, since they may have moved.
	 *
	 * @return bool True if written.
	 */
	protected function extend_rows( int $post_id, array $keys = array() ): bool {
		$rows = new Index_Rows( $post_id );
		$last = $rows->last_start();

		if ( ! $last ) {
			return $this->rebuild_rows( $post_id );
		}

		$event = new Event( $post_id );
		$end   = $this->rows_end( $event );
		$next  = $last->modify( '+1 second' );

		// One read finds whether any occurrence follows, so a series that ended isn't read a month at a time every day.
		$ahead = $next < $end && array() !== $event->occurrences()->starting_in( $next, $end );

		// The row past the horizon goes first, since the horizon may have reached its occurrence.
		return $rows->delete_past_horizon()
			&& $rows->delete( $end )
			&& ( ! $ahead || $rows->insert_between( $next, $end ) )
			// After the rows above, which start from the last one stored: a moved occurrence can be later.
			&& $rows->place_moved( $end, $keys )
			&& Index_Status::write( $post_id )
			&& $rows->insert_past_horizon( $end );
	}

	/**
	 * Schedule the daily extension once the index exists, and run it, or its next batch, where WP-Cron hasn't.
	 *
	 * The daily run is late once `EXTEND_OVERDUE` after it was due, and a
	 * batch once `EXTEND_OVERDUE` after it was scheduled. WP-Cron spawns at
	 * the end of a page view, after this runs, so the first page view to find
	 * a run late only notes it, and one `BUILD_OVERDUE` later runs it if it is
	 * still late. A daily run moves to a day from now.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function schedule_extend(): void {
		if ( ! $this->is_ready() ) {
			return;
		}

		$note = get_option( self::EXTEND_OPTION );

		if ( ! is_array( $note ) ) {
			// Present from here on, so reading it costs no query.
			update_option( self::EXTEND_OPTION, array(), true );
			$note = array();
		}

		$after = isset( $note['after'] ) ? (int) $note['after'] : null;
		$daily = wp_next_scheduled( self::CRON_ACTION );

		if ( null === $after && false === $daily ) {
			wp_schedule_event( time(), 'daily', self::CRON_ACTION );

			return;
		}

		$since = null === $after ? (int) $daily : (int) ( $note['since'] ?? 0 );

		if ( time() - $since < self::EXTEND_OVERDUE ) {
			return;
		}

		if ( ! isset( $note['seen'] ) ) {
			update_option( self::EXTEND_OPTION, array_merge( $note, array( 'seen' => time() ) ), true );

			return;
		}

		if ( time() - (int) $note['seen'] < self::BUILD_OVERDUE ) {
			return;
		}

		if ( null !== $after ) {
			wp_clear_scheduled_hook( self::CRON_ACTION, array( $after ) );
		} elseif ( 0 < (int) wp_clear_scheduled_hook( self::CRON_ACTION ) ) {
			// Every daily event goes, so two scheduled by requests at once become one.
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_ACTION );
		} else {
			return;
		}

		$this->extend( (int) $after );
	}

	/**
	 * Delete an event's rows.
	 *
	 * Hooked to `deleted_post`. Posts of types without event dates are skipped,
	 * and so is an index that isn't built, whose table may not exist yet.
	 *
	 * @since TBD
	 *
	 * @param int          $post_id The post ID.
	 * @param WP_Post|null $post    The deleted post, which `deleted_post` passes once its row is gone.
	 *
	 * @return void
	 */
	public function delete( int $post_id, ?WP_Post $post = null ): void {
		if (
			! post_type_supports( (string) get_post_type( $post ?? $post_id ), Event::SUPPORT )
			|| ! $this->is_writable()
		) {
			return;
		}

		$this->attempt( $post_id, static fn(): bool => ( new Index_Rows( $post_id ) )->delete() );
	}

	/**
	 * Mark the whole index unready, so queries stop using it and it's built again.
	 *
	 * For a failure that retrying known events can't fix: the events aren't
	 * known, they couldn't be listed, or one has failed `Index_Retries::LIMIT`
	 * retries. Until the build is done, every list falls back to the events
	 * table, where a running series shows as past, so a failed write of one
	 * event goes through `attempt()` instead. Recording the failure also stops
	 * a build that is running in another request from publishing.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function invalidate(): void {
		delete_option( self::SCHEMA_OPTION );
		update_option( self::STALE_OPTION, (string) time(), true );
	}

	/**
	 * Empty the index before a build, if this request holds the lock.
	 *
	 * The delete checks the lock in the same statement, so a request that
	 * lost the lock to a takeover, however late, can't empty an index that
	 * another build has published since.
	 *
	 * @since TBD
	 *
	 * @return bool True if emptied and this request still holds the lock.
	 */
	protected function clear(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Emptying a plugin-owned cache table.
		$cleared = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE EXISTS ( SELECT 1 FROM %i WHERE option_name = %s AND option_value = %s )',
				self::table(),
				$wpdb->options,
				self::LOCK_OPTION,
				$this->lock_token
			)
		);

		return false !== $cleared && $this->holds_lock();
	}

	/**
	 * Whether a write failed since this build started, in any request.
	 *
	 * Read from the database, since another request sets it.
	 *
	 * @since TBD
	 *
	 * @return bool True if the index went stale.
	 */
	protected function went_stale(): bool {
		return '' !== (string) $this->stored( self::STALE_OPTION );
	}

	/**
	 * How far ahead repeating events are indexed.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable|null $from Where to count from, or null for now.
	 *
	 * @return DateTimeImmutable The moment, in UTC unless `$from` is in another timezone.
	 */
	public function horizon( ?DateTimeImmutable $from = null ): DateTimeImmutable {
		/**
		 * Filters how many months ahead repeating events are indexed for queries.
		 *
		 * Lists and calendars show a repeating event's occurrences up to this far
		 * ahead. A longer horizon stores more rows; occurrences beyond it still
		 * resolve by recurrence ID for per-occurrence pages, show on calendars as projected occurrences, and
		 * take no RSVPs until the horizon reaches them. The Repeat schedule
		 * panel's change preview lists occurrences this far ahead of the first occurrence
		 * it compares.
		 *
		 * @since TBD
		 *
		 * @param int $months The number of months. Defaults to 12.
		 *
		 * @return int The number of months, at least 1.
		 */
		$months = (int) apply_filters( 'gatherpress_event_occurrence_index_horizon', self::HORIZON_MONTHS );

		return ( $from ?? $this->utc( 'now' ) )->modify( sprintf( '+%d months', max( 1, $months ) ) );
	}

	/**
	 * Where a rebuild starts.
	 *
	 * A published event with rules starts today, or at its last indexed occurrence
	 * if that is earlier, so a gap left while the cron didn't run is filled.
	 * Any other event, or one not indexed yet, rebuilds in full.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return DateTimeImmutable|null Where to start, in UTC, or null to rebuild in full.
	 */
	protected function rebuild_from( Event $event ): ?DateTimeImmutable {
		$post_id   = $event->post->ID ?? 0;
		$published = in_array( get_post_status( $post_id ), Rules::PUBLISHED_STATUSES, true );

		if ( ! $published || ! $event->rules()->all() ) {
			return null;
		}

		$last = ( new Index_Rows( $post_id ) )->last_start();

		return $last ? min( $this->utc( 'today' ), $last ) : null;
	}

	/**
	 * Where an event's rows end: the horizon, or just after its first occurrence starts if that is later.
	 *
	 * The first occurrence is indexed even past the horizon, and no later one is.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return DateTimeImmutable The moment, in UTC.
	 */
	protected function rows_end( Event $event ): DateTimeImmutable {
		$first   = $event->occurrences()->first_start();
		$horizon = $this->horizon();

		return $first
			? max( $horizon, $first->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '+1 second' ) )
			: $horizon;
	}

	/**
	 * A moment in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $datetime The moment, such as a stored GMT datetime or `now`.
	 *
	 * @return DateTimeImmutable The moment.
	 */
	protected function utc( string $datetime ): DateTimeImmutable {
		return new DateTimeImmutable( $datetime, new DateTimeZone( 'UTC' ) );
	}
}
