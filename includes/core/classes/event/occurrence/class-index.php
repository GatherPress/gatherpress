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
 * key through `Occurrences::find()`, so an occurrence past the horizon needs no row.
 * Rows hold occurrences only, never post content. Past rows are kept as history,
 * and future rows reach only as far as the horizon, so an open-ended series
 * never fills the table.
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
	 * Option set when a write to the index fails, so a build running at the time doesn't publish.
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
	const BUILD_OPTION = 'gatherpress_occurrence_index_build';

	/**
	 * Cron action that expands the next batch of repeating events during a build.
	 *
	 * @since TBD
	 * @var string
	 */
	const BUILD_ACTION = 'gatherpress_event_occurrence_index_build';

	/**
	 * How many repeating events a build or daily run expands per request.
	 *
	 * @since TBD
	 * @var int
	 */
	const BATCH_SIZE = 50;

	/**
	 * Seconds a scheduled build batch can wait before a page view runs it instead.
	 *
	 * Where WP-Cron doesn't fire, as in WordPress Playground, the build would
	 * otherwise never finish, and lists would show each series once. Longer
	 * than a system cron's usual interval, so such a site's visitors don't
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
	const EXTEND_OPTION = 'gatherpress_occurrence_index_extend';

	/**
	 * Seconds the daily run, or its next batch, can wait before page views take it on.
	 *
	 * Where WP-Cron doesn't fire, open-ended series would otherwise stop at the
	 * horizon of their last build. An hour, longer than a system cron's usual
	 * interval, so such a site's cron runs them, not its visitors.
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
	 * Events whose rule meta changed outside a rule write, to rebuild at shutdown, by site ID.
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
		// Once every plugin has loaded, so a build batch run in the request sees their filters on the occurrences.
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
		add_action( self::CRON_ACTION, array( $this, 'extend' ) );
		add_action( self::BUILD_ACTION, array( $this, 'build_batch' ) );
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
	 * Join the occurrence each row of a one-row-per-event list shows, which also filters and orders the list.
	 *
	 * An event is upcoming while any of its occurrences is, and past once any of
	 * them is, so a running series is in both lists. Each row joins the
	 * occurrence it shows, the event's next in an upcoming list, its latest in a
	 * past one, and its earliest within the month or window of a list of every
	 * event, and the list orders by it, so the Event Date block shows that
	 * occurrence rather than a series' first. Events that share one are ordered
	 * by ID, so pages don't repeat or skip one.
	 *
	 * A `primary` list keeps every event, and joins the occurrence the event
	 * shows by default: its next that hasn't ended, or its latest once all
	 * have. An event without one keeps its row, without one joined.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $pieces  The query's SQL clauses.
	 * @param string                $type    `upcoming`, `past`, `all` or `primary`.
	 * @param string                $column  The index column to compare.
	 * @param string                $current Now, in GMT.
	 * @param string                $order   `ASC` or `DESC`.
	 * @param string                $within  A condition on the index the shown occurrence also meets, such as
	 *                                       a date window's.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_shown_occurrence(
		array $pieces,
		string $type,
		string $column,
		string $current,
		string $order,
		string $within = ''
	): array {
		global $wpdb;

		$alias = self::ALIAS;
		$shown = self::SHOWN_ALIAS;

		// An occurrence's start, always 19 characters, then its key: sorts as the occurrences do, and names one row
		// even when imported rules in two timezones give two occurrences one key.
		$occurrence = $wpdb->prepare( 'CONCAT( %i.datetime_start_gmt, %i.recurrence_id )', $alias, $alias );

		// Each list's date condition, and the matching occurrence it shows: the next upcoming, the latest past, for
		// every event the earliest, which `$within` limits to its month or window, and for the primary one the
		// next that hasn't ended, or else the latest.
		$lists = array(
			'upcoming' => array(
				$wpdb->prepare( ' AND %i.%i >= %s', $alias, $column, $current ),
				"MIN( {$occurrence} )",
			),
			'past'     => array(
				$wpdb->prepare( ' AND %i.%i < %s', $alias, $column, $current ),
				"MAX( {$occurrence} )",
			),
			'all'      => array( '', "MIN( {$occurrence} )" ),
			'primary'  => array(
				'',
				$wpdb->prepare( 'COALESCE( MIN( CASE WHEN %i.%i >= %s THEN ', $alias, $column, $current )
					. "{$occurrence} END ), MAX( {$occurrence} ) )",
			),
		);

		list( $condition, $pick ) = $lists[ $type ];

		// Every event's occurrence, picked in one pass over the index. A subquery per event instead runs again for each
		// of the event's occurrences, which takes minutes on a site with long series.
		$picked = $wpdb->prepare( 'SELECT %i.post_id, ', $alias ) . $pick
			. $wpdb->prepare( ' AS picked_occurrence FROM %i AS %i WHERE 1 = 1', self::table(), $alias )
			. $condition . $within
			. $wpdb->prepare( ' GROUP BY %i.post_id', $alias );

		// An event without an occurrence in the list has no row to join, which a primary list keeps.
		$join = 'primary' === $type ? ' LEFT JOIN' : ' JOIN';

		// The picked occurrence's row, by the index's whole primary key.
		$pieces['join']  .= "{$join} ( {$picked} ) AS gatherpress_picked"
			. $wpdb->prepare( ' ON gatherpress_picked.post_id = %i.ID', $wpdb->posts )
			. $join
			. $wpdb->prepare(
				' %i AS %i ON %i.post_id = gatherpress_picked.post_id'
				. ' AND %i.recurrence_id = SUBSTR( gatherpress_picked.picked_occurrence, 20 )'
				. ' AND %i.datetime_start_gmt = SUBSTR( gatherpress_picked.picked_occurrence, 1, 19 )',
				self::table(),
				$shown,
				$shown,
				$shown,
				$shown
			);
		$pieces['fields'] = implode(
			', ',
			array_filter( array( $pieces['fields'], Current::select_columns( $shown ) ) )
		);

		/**
		 * Escaped events table name.
		 *
		 * @var string $events esc_sql() only returns an array when it is handed one.
		 */
		$events = esc_sql( Event::table() );

		if ( str_starts_with( $pieces['orderby'], $events . '.datetime_start_gmt' ) ) {
			$pieces['orderby'] = sprintf(
				'%1$s.datetime_start_gmt %2$s, %3$s.ID %2$s',
				$shown,
				in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC',
				$wpdb->posts
			);
		}

		return $pieces;
	}

	/**
	 * Join each event's primary occurrence to a list of every event that has none joined yet.
	 *
	 * With no month or window to pick a date from, the admin list of every
	 * event would otherwise describe a series' first occurrence. Each row
	 * shows the one the series shows by default instead, its next that hasn't
	 * ended, as the front end does, and sorting by date follows it.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $pieces   The query's SQL clauses.
	 * @param string                $type     The list: `upcoming`, `past` or `all`.
	 * @param bool                  $by_index Whether the list reads each event's occurrences from the index.
	 * @param mixed                 $order    The query's `order`, `ASC` or `DESC`.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_primary_occurrence( array $pieces, string $type, bool $by_index, mixed $order ): array {
		if ( 'all' !== $type || ! $by_index || str_contains( $pieces['join'], self::SHOWN_ALIAS ) ) {
			return $pieces;
		}

		return self::join_shown_occurrence(
			$pieces,
			'primary',
			'datetime_end_gmt',
			gmdate( Event::DATETIME_FORMAT, time() ),
			strtoupper( is_string( $order ) ? $order : '' )
		);
	}

	/**
	 * Whether the current site's index has been built, so queries can join it.
	 *
	 * A failed write flags the index stale, and only a build clears the flag,
	 * when it starts. So whichever of a build and a failed write lands last,
	 * the index isn't ready while the flag is set.
	 *
	 * @since TBD
	 *
	 * @return bool True once the index is built with the current schema and no write has failed since.
	 */
	public function is_ready(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) && false === get_option( self::STALE_OPTION );
	}

	/**
	 * Start building the current site's index if it hasn't been built yet.
	 *
	 * Runs on every request rather than only on an admin visit, and each site
	 * of a network builds its own. The request empties the index, copies
	 * every event in with one statement, and expands the first batch of
	 * events with rules, so a site with few is ready at once, even where
	 * WP-Cron doesn't fire. Cron expands any more a batch at a time.
	 *
	 * The index is ready only once every event is in it, so queries never use
	 * a partial one. A build that fails or stops keeps its lock, so the next
	 * attempt waits out `LOCK_TIMEOUT` rather than running on every request.
	 *
	 * Hooked to `wp_loaded`, so every plugin's filters on the occurrences are in place.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( $this->is_ready() ) {
			return;
		}

		if ( null !== $this->stored( self::BUILD_OPTION ) ) {
			$this->resume_build();

			return;
		}

		// Only one request builds, so the first visits after an update don't all repeat the work.
		if ( ! $this->lock() ) {
			return;
		}

		$this->building = true;

		try {
			// Unready for the whole build, so a build that stops leaves nothing to skip the retry.
			delete_option( self::SCHEMA_OPTION );
			delete_option( self::STALE_OPTION );
			// A daily run left mid-way would continue over the new index, which the build makes whole anyway.
			update_option( self::EXTEND_OPTION, array(), true );
			$this->create_table();

			// The index is a cache of the rules and occurrences, so a build starts empty.
			if ( $this->clear() && $this->copy_events() ) {
				update_option( self::BUILD_OPTION, '0', false );
				$this->unlock();

				// The first batch runs in this request, so a site with few series is ready at once.
				$this->build_batch();
			}
		} finally {
			$this->building = false;
		}
	}

	/**
	 * Expand the next batch of events with rules, and publish the index after the last.
	 *
	 * Hooked to `BUILD_ACTION`, and run in the request that starts a build.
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
	 * Run the next batch of a build whose batch was lost, or that WP-Cron hasn't run.
	 *
	 * A batch can be lost to a run that PHP stopped, and WP-Cron doesn't fire
	 * everywhere, as in WordPress Playground. Nothing runs while another
	 * request holds the lock, or while a scheduled batch isn't yet
	 * `BUILD_OVERDUE`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function resume_build(): void {
		$held = $this->stored( self::LOCK_OPTION );
		$busy = null !== $held && time() - (int) $held < self::LOCK_TIMEOUT;
		$due  = wp_next_scheduled( self::BUILD_ACTION );

		if ( $busy || ( false !== $due && time() - $due < self::BUILD_OVERDUE ) ) {
			return;
		}

		if ( false !== $due ) {
			wp_unschedule_event( $due, self::BUILD_ACTION );
		}

		$this->build_batch();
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
	 * The key is the event, the occurrence's key and its start, so an
	 * occurrence is stored once however often it is written.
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
	 * statement copies all of them, building each key from its local start
	 * with string functions that MySQL, MariaDB and SQLite share.
	 *
	 * @since TBD
	 *
	 * @return bool True once copied, including when there is nothing to copy; false if the query failed.
	 */
	protected function copy_events(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Building a plugin-owned cache table.
		$copied = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
					(post_id, recurrence_id, datetime_start, datetime_start_gmt,
					datetime_end, datetime_end_gmt, timezone)
				SELECT e.post_id,
					IF(
						COALESCE( m.all_day, 0 ),
						SUBSTR( REPLACE( e.datetime_start, %s, %s ), 1, 8 ),
						REPLACE( REPLACE( REPLACE( e.datetime_start, %s, %s ), %s, %s ), %s, %s )
					),
					e.datetime_start, e.datetime_start_gmt, e.datetime_end, e.datetime_end_gmt,
					COALESCE( e.timezone, %s )
				FROM %i e
				LEFT JOIN (
					SELECT post_id, MAX( meta_value NOT IN ( %s, %s ) ) AS all_day
					FROM %i WHERE meta_key = %s GROUP BY post_id
				) m ON m.post_id = e.post_id',
				self::table(),
				'-',
				'',
				'-',
				'',
				':',
				'',
				' ',
				'T',
				'',
				Event::table(),
				'',
				'0',
				$wpdb->postmeta,
				'gatherpress_is_all_day'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false !== $copied;
	}

	/**
	 * The next events with rules, by post ID.
	 *
	 * @since TBD
	 *
	 * @param int  $after          List events after this post ID.
	 * @param bool $published_only Whether to list only published and private events.
	 * @param int  $limit          How many to list.
	 *
	 * @return int[]|null Up to `$limit` post IDs, in order, or null if the query failed.
	 */
	protected function repeating( int $after, bool $published_only, int $limit = self::BATCH_SIZE ): ?array {
		global $wpdb;

		$statuses = '';

		if ( $published_only ) {
			$placeholders = implode( ', ', array_fill( 0, count( Rules::PUBLISHED_STATUSES ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per status.
			$statuses = $wpdb->prepare(
				" INNER JOIN %i p ON p.ID = e.post_id AND p.post_status IN ( {$placeholders} )",
				$wpdb->posts,
				...Rules::PUBLISHED_STATUSES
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
	 * Rebuild events. A failed rebuild doesn't stop the others.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The events' post IDs.
	 *
	 * @return bool True if every rebuild was written.
	 */
	protected function rebuild_all( array $post_ids ): bool {
		$written = true;

		foreach ( $post_ids as $post_id ) {
			$written = $this->rebuild_rows( $post_id ) && $written;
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
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @throws Throwable Whatever the rebuild threw, after marking the index unready.
	 *
	 * @return void
	 */
	public function rebuild( int $post_id ): void {
		try {
			$written = $this->rebuild_rows( $post_id );
		} catch ( Throwable $error ) {
			// The event's rows may already be deleted.
			$this->invalidate();

			throw $error;
		}

		if ( ! $written ) {
			$this->invalidate();
		}
	}

	/**
	 * Rebuild an event's rows, as `rebuild()` does, saying whether it worked.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True if written, or if there is no index to write yet; false if a write failed.
	 */
	protected function rebuild_rows( int $post_id ): bool {
		unset( $this->pending[ get_current_blog_id() ][ $post_id ] );

		if ( ! $this->is_writable() ) {
			return true;
		}

		$event = new Event( $post_id );
		$data  = $event->post ? $event->get_saved_datetime() : array();
		$first = empty( $data['datetime_start_gmt'] ) ? null : $this->utc( $data['datetime_start_gmt'] );
		$from  = $this->rebuild_from( $event );

		$written = $this->delete_rows( $post_id, $from );

		if ( $first ) {
			$written = $this->insert( $event, max( $first, $from ?? $first ), $this->rows_end( $data ) ) && $written;
		}

		return $written;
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
	 * Rebuild the events whose rule meta changed outside a rule write.
	 *
	 * Hooked to `shutdown`. A rule write rebuilds its event when it saves the
	 * occurrences, but rows written directly, such as by an import, need this.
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
	 * Move published repeating events' rows forward to the horizon, a batch at a time.
	 *
	 * Hooked to the daily cron, which starts at the first event, and to the
	 * runs each batch schedules for the next, which `EXTEND_OPTION` notes so
	 * a page view can run one WP-Cron doesn't. Only occurrences after an event's
	 * last row are added, so a run that stops leaves nothing to undo, and
	 * the next day's run adds what it missed. Drafts and trashed events
	 * aren't listed, and rebuild when they're saved.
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

		$batch   = $this->repeating( $after, true );
		$written = true;

		if ( null === $batch ) {
			return;
		}

		foreach ( $batch as $post_id ) {
			$written = $this->extend_rows( $post_id ) && $written;
		}

		if ( ! $written ) {
			$this->invalidate();

			return;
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
	 * Rows past the horizon, left by a longer one, are deleted. An event
	 * without rows is rebuilt.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True if written.
	 */
	protected function extend_rows( int $post_id ): bool {
		$last = $this->last_indexed( $post_id );

		if ( ! $last ) {
			return $this->rebuild_rows( $post_id );
		}

		$event = new Event( $post_id );
		$end   = $this->rows_end( $event->get_saved_datetime() );
		$next  = $last->modify( '+1 second' );

		// One read finds whether any occurrence follows, so a series that ended isn't read a month at a time every day.
		$ahead = $next < $end && array() !== $event->occurrences()->starting_in( $next, $end );

		return $this->delete_rows( $post_id, $end ) && ( ! $ahead || $this->insert( $event, $next, $end ) );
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
	 * Hooked to `deleted_post`. Posts of types without event dates are skipped.
	 *
	 * @since TBD
	 *
	 * @param int          $post_id The post ID.
	 * @param WP_Post|null $post    The deleted post, which `deleted_post` passes once its row is gone.
	 *
	 * @return void
	 */
	public function delete( int $post_id, ?WP_Post $post = null ): void {
		if ( ! post_type_supports( (string) get_post_type( $post ?? $post_id ), Event::SUPPORT ) ) {
			return;
		}

		if ( ! $this->delete_rows( $post_id ) ) {
			$this->invalidate();
		}
	}

	/**
	 * Mark the index unready after a failed write, so queries stop using it and it's built again.
	 *
	 * The index only caches what the rules and the events table say, so a
	 * row that may be wrong is fixed by building it again rather than by
	 * repairing it. Recording the failure also stops a build that is running
	 * in another request from publishing.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function invalidate(): void {
		delete_option( self::SCHEMA_OPTION );
		update_option( self::STALE_OPTION, (string) time(), false );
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
		return null !== $this->stored( self::STALE_OPTION );
	}

	/**
	 * Delete an event's rows, as `delete()` does, saying whether it worked.
	 *
	 * @since TBD
	 *
	 * @param int                    $post_id The event's post ID.
	 * @param DateTimeImmutable|null $from    Delete only rows starting at or after this, if given.
	 *
	 * @return bool True if deleted, including when there was nothing to delete.
	 */
	protected function delete_rows( int $post_id, ?DateTimeImmutable $from = null ): bool {
		global $wpdb;

		$where = $wpdb->prepare( 'post_id = %d', $post_id );

		if ( $from ) {
			$where .= $wpdb->prepare( ' AND datetime_start_gmt >= %s', $from->format( Event::DATETIME_FORMAT ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ', self::table() ) . $where );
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
		 * resolve by key for per-occurrence pages, show on calendars as projected occurrences, and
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

		$last = $this->last_indexed( $post_id );

		return $last ? min( $this->utc( 'today' ), $last ) : null;
	}

	/**
	 * The start of an event's last row.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return DateTimeImmutable|null The start, in UTC, or null if it has no rows.
	 */
	protected function last_indexed( int $post_id ): ?DateTimeImmutable {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading this cache table.
		$last = $wpdb->get_var(
			$wpdb->prepare( 'SELECT MAX( datetime_start_gmt ) FROM %i WHERE post_id = %d', self::table(), $post_id )
		);

		return $last ? $this->utc( $last ) : null;
	}

	/**
	 * Where an event's rows end: the horizon, or just after its saved start if that is later.
	 *
	 * The saved dates are the series' first occurrence, so it is indexed even
	 * past the horizon, and no later occurrence is.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The event's saved dates, from `Event::get_datetime()`.
	 *
	 * @return DateTimeImmutable The moment, in UTC.
	 */
	protected function rows_end( array $data ): DateTimeImmutable {
		$horizon = $this->horizon();

		if ( empty( $data['datetime_start_gmt'] ) ) {
			return $horizon;
		}

		return max( $horizon, $this->utc( $data['datetime_start_gmt'] )->modify( '+1 second' ) );
	}

	/**
	 * Insert the event's occurrences that start in a range, a month at a time.
	 *
	 * Reading by start rather than overlap keeps each read moving forward, and
	 * a rebuild only replaces rows from its start on. A read that reaches the
	 * occurrence cap continues from its last start; an occurrence two reads
	 * both reach is stored once.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $from  Start of the range.
	 * @param DateTimeImmutable $to    End of the range.
	 *
	 * @return bool True if every batch was written.
	 */
	protected function insert( Event $event, DateTimeImmutable $from, DateTimeImmutable $to ): bool {
		$occurrences = $event->occurrences();
		$cursor      = $from;
		$written     = true;

		while ( $cursor < $to ) {
			$end     = min( $to, $cursor->modify( '+1 month' ) );
			$batch   = $occurrences->starting_in( $cursor, $end );
			$written = $this->insert_rows( $batch ) && $written;
			$cursor  = $this->next_cursor( $batch, $cursor, $end );
		}

		return $written;
	}

	/**
	 * Where the next read starts after a batch.
	 *
	 * A batch at the cap may stop short of its range, so the next read starts
	 * at its last start. If that doesn't move forward, as when more occurrences than
	 * the cap start at one moment, the next read starts at the range's end.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]      $batch  The batch, in start order.
	 * @param DateTimeImmutable $cursor Where the batch's read started.
	 * @param DateTimeImmutable $end    Where the batch's read ended.
	 *
	 * @return DateTimeImmutable Where the next read starts.
	 */
	protected function next_cursor(
		array $batch,
		DateTimeImmutable $cursor,
		DateTimeImmutable $end
	): DateTimeImmutable {
		$last = count( $batch ) >= Occurrences::MAX_OCCURRENCES ? end( $batch ) : null;
		$next = $last ? $last->start->setTimezone( new DateTimeZone( 'UTC' ) ) : $end;

		return $next > $cursor ? $next : $end;
	}

	/**
	 * Insert occurrences, skipping any already stored.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences.
	 *
	 * @return bool True if written, including when there was nothing to write.
	 */
	protected function insert_rows( array $occurrences ): bool {
		global $wpdb;

		$values = array();
		$utc    = new DateTimeZone( 'UTC' );

		foreach ( $occurrences as $occurrence ) {
			$values[] = $wpdb->prepare(
				'(%d, %s, %s, %s, %s, %s, %s)',
				$occurrence->series_post_id,
				$occurrence->recurrence_id,
				$occurrence->start->format( Event::DATETIME_FORMAT ),
				$occurrence->start->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
				$occurrence->end->format( Event::DATETIME_FORMAT ),
				$occurrence->end->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
				$occurrence->start->getTimezone()->getName()
			);
		}

		if ( ! $values ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each row is prepared above.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
					(post_id, recurrence_id, datetime_start, datetime_start_gmt,
					datetime_end, datetime_end_gmt, timezone)
				VALUES ',
				self::table()
			) . implode( ', ', $values )
		);

		return false !== $inserted;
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
