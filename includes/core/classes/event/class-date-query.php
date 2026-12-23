<?php
/**
 * Resolves a WordPress date query into a window of event time.
 *
 * @package GatherPress\Core\Event
 * @since 0.36.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Turns a `date_query` into the window of time an event has to touch.
 *
 * WordPress resolves `date_query` against `post_date`, which for an event is
 * the day someone wrote the post, not the day the event happens. This reads
 * the same argument shapes and hands back a window that the events table can
 * be compared against instead.
 *
 * Boundaries are reckoned in the site's timezone, the way WordPress reckons
 * `post_date`, and returned as UTC. "Next month" therefore means the month
 * the site is in, not the month each event's own timezone is in, which is the
 * only reading that stays coherent across a schedule spanning many timezones.
 *
 * @package GatherPress\Core\Event
 * @since 0.36.0
 */
final class Date_Query {

	/**
	 * Format both stored event datetimes and resolved boundaries use.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	const DATETIME_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Column a date query resolves against unless it names another.
	 *
	 * The GMT pair is the only one comparable across events in different
	 * timezones, so it is the default. Naming `datetime_start` instead buckets
	 * by each event's own clock, which is what a list table wants when the
	 * column beside the filter renders in that clock.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	const DEFAULT_COLUMN = 'datetime_start_gmt';

	/**
	 * Columns a date query may name to be resolved against event dates.
	 *
	 * Any other column, `post_date` included, is left for WordPress to handle
	 * the way it always has.
	 *
	 * @since 0.36.0
	 * @var string[]
	 */
	const EVENT_COLUMNS = array( self::DEFAULT_COLUMN, 'datetime_start' );

	/**
	 * Arguments a clause may carry and still be resolved.
	 *
	 * A clause is read only when every argument in it is on this list. If it
	 * carries anything else, nothing is read and WordPress handles the whole
	 * date query as usual.
	 *
	 * It has to be all or nothing. Take `array( 'year' => 2026, 'week' => 1 )`.
	 * `year` is on this list and `week` is not. Reading `year` by itself would
	 * match all of 2026 instead of one week of it, and `Query` removes the date
	 * query from the request as soon as this class answers, so nothing
	 * downstream would ever apply the `week` part. The answer would be wrong,
	 * and wrong silently.
	 *
	 * @since 0.36.0
	 * @var string[]
	 */
	const SUPPORTED_ARGS = array(
		'after',
		'before',
		'column',
		'day',
		'inclusive',
		'month',
		'monthnum',
		'year',
	);

	/**
	 * Turn a date query into the stretch of time an event has to fall inside.
	 *
	 * Only reads arguments that describe one stretch of the calendar:
	 * `after`, `before`, `year`, `monthnum`, `month`, `day` and `inclusive`.
	 * Arguments like `week`, `dayofweek` and `hour` describe a slice that
	 * repeats, which has no single answer once events sit in different time
	 * zones, so they are left alone. See `SUPPORTED_ARGS`.
	 *
	 * Reads the whole query or none of it. It needs one clause, every
	 * argument on that list, and a column this class owns. A relation, a
	 * second clause, a column such as `post_date`, or one unsupported
	 * argument, and it returns null for WordPress to handle as usual.
	 *
	 * Arguments narrow each other, the same as they do in WordPress.
	 * `array( 'year' => 2026, 'after' => '2026-06-01' )` gives June to
	 * December 2026, not the whole year and not everything after June.
	 *
	 * The boundaries come back in the clock of the column they will be
	 * compared against: UTC for the GMT columns, the site's own time for the
	 * local ones.
	 *
	 * @since 0.36.0
	 *
	 * @param array<int|string, mixed> $date_query A WordPress date query.
	 *
	 * @return array{start: ?string, end: ?string, column: string}|null The window and
	 *         the start column it is for, either bound null when open ended, or null
	 *         when nothing could be read.
	 */
	public static function resolve( array $date_query ): ?array {
		$clause = self::single_clause( $date_query );

		if ( null === $clause ) {
			return null;
		}

		$column = (string) ( $clause['column'] ?? self::DEFAULT_COLUMN );

		if ( ! in_array( $column, self::EVENT_COLUMNS, true ) ) {
			return null;
		}

		$inclusive = ! empty( $clause['inclusive'] );
		$start     = null;
		$end       = null;

		$calendar = self::resolve_calendar_span( $clause );

		if ( null !== $calendar ) {
			list( $start, $end ) = $calendar;
		}

		if ( isset( $clause['after'] ) ) {
			$after = self::to_site_datetime( $clause['after'], false );

			if ( null !== $after ) {
				// WordPress treats `after` as exclusive unless told otherwise,
				// and the window is built to the second.
				$after = $inclusive ? $after : $after->modify( '+1 second' );
				$start = ( null === $start || $after > $start ) ? $after : $start;
			}
		}

		if ( isset( $clause['before'] ) ) {
			$before = self::to_site_datetime( $clause['before'], true );

			if ( null !== $before ) {
				$before = $inclusive ? $before : $before->modify( '-1 second' );
				$end    = ( null === $end || $before < $end ) ? $before : $end;
			}
		}

		if ( null === $start && null === $end ) {
			return null;
		}

		$in_utc = ( self::DEFAULT_COLUMN === $column );

		return array(
			'start'  => self::to_string( $start, $in_utc ),
			'end'    => self::to_string( $end, $in_utc ),
			'column' => $column,
		);
	}

	/**
	 * Pull the one clause a date query can be resolved from.
	 *
	 * A date query may carry its arguments at the top level or wrap a single
	 * clause in a list. Both shapes are common in the wild, so both are read.
	 * Anything else, a relation, a second clause, or an argument outside
	 * `SUPPORTED_ARGS`, cannot be honored in full and so is not honored at all.
	 *
	 * @since 0.36.0
	 *
	 * @param array<int|string, mixed> $date_query A WordPress date query.
	 *
	 * @return array<string, mixed>|null The clause to read, or null when there is not exactly one to read.
	 */
	private static function single_clause( array $date_query ): ?array {
		$nested = array_filter( $date_query, 'is_int', ARRAY_FILTER_USE_KEY );

		// A wrapped clause is read only when it is the whole date query, which
		// rules out a relation or a sibling clause sitting beside it.
		if ( ! empty( $nested ) ) {
			$date_query = ( 1 === count( $nested ) && count( $nested ) === count( $date_query ) )
				? (array) reset( $nested )
				: array();
		}

		if ( empty( $date_query ) || ! empty( array_diff( array_keys( $date_query ), self::SUPPORTED_ARGS ) ) ) {
			return null;
		}

		/**
		 * The clause, now known to carry supported arguments only.
		 *
		 * @var array<string, mixed> $date_query
		 */
		return $date_query;
	}

	/**
	 * Resolve `year`, `monthnum`/`month` and `day` into a calendar span.
	 *
	 * A year alone spans the year, a year and month span the month, and all
	 * three span the day. A month or day without a year has no anchor to hang
	 * on, so it resolves to nothing rather than guessing at the current year.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $clause The clause being read.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null The span, or null when there is no year.
	 */
	private static function resolve_calendar_span( array $clause ): ?array {
		if ( ! isset( $clause['year'] ) || ! is_numeric( $clause['year'] ) ) {
			return null;
		}

		$year  = (int) $clause['year'];
		$month = $clause['monthnum'] ?? ( $clause['month'] ?? null );
		$day   = $clause['day'] ?? null;

		if ( ! is_numeric( $month ) ) {
			$opens = sprintf( '%04d-01-01 00:00:00', $year );
			$spans = '+1 year';
		} elseif ( ! is_numeric( $day ) ) {
			$opens = sprintf( '%04d-%02d-01 00:00:00', $year, (int) $month );
			$spans = '+1 month';
		} else {
			$opens = sprintf( '%04d-%02d-%02d 00:00:00', $year, (int) $month, (int) $day );
			$spans = '+1 day';
		}

		$start = self::site_datetime( $opens );

		// A month of 13 or a day of 32 builds a string no calendar has.
		if ( null === $start ) {
			return null;
		}

		return array( $start, $start->modify( $spans )->modify( '-1 second' ) );
	}

	/**
	 * Read an `after` or `before` value into a site-local datetime.
	 *
	 * WordPress accepts either a string it can parse or an array of date parts.
	 * A value that names a day without naming a time covers the whole day, so
	 * it opens at the first second and closes at the last.
	 *
	 * @since 0.36.0
	 *
	 * @param mixed $value    The value to read.
	 * @param bool  $end_of_day Whether a bare day should resolve to its last second.
	 *
	 * @return DateTimeImmutable|null The datetime, or null when the value could not be read.
	 */
	private static function to_site_datetime( $value, bool $end_of_day ): ?DateTimeImmutable {
		if ( is_array( $value ) ) {
			$value = sprintf(
				'%04d-%02d-%02d %02d:%02d:%02d',
				(int) ( $value['year'] ?? 0 ),
				(int) ( $value['month'] ?? ( $end_of_day ? 12 : 1 ) ),
				(int) ( $value['day'] ?? ( $end_of_day ? 31 : 1 ) ),
				(int) ( $value['hour'] ?? ( $end_of_day ? 23 : 0 ) ),
				(int) ( $value['minute'] ?? ( $end_of_day ? 59 : 0 ) ),
				(int) ( $value['second'] ?? ( $end_of_day ? 59 : 0 ) )
			);
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		$datetime = self::site_datetime( trim( $value ) );

		if ( null === $datetime ) {
			return null;
		}

		// A bare day covers the whole day, so a `before` lands on its last
		// second rather than on midnight, which would drop the day entirely.
		if ( $end_of_day && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $value ) ) ) {
			$datetime = $datetime->modify( '+1 day' )->modify( '-1 second' );
		}

		return $datetime;
	}

	/**
	 * Build a datetime in the site's timezone.
	 *
	 * @since 0.36.0
	 *
	 * @param string $value A value `DateTimeImmutable` can parse.
	 *
	 * @return DateTimeImmutable|null The datetime, or null when the value could not be parsed.
	 */
	private static function site_datetime( string $value ): ?DateTimeImmutable {
		try {
			return new DateTimeImmutable( $value, wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * A condition that an event, or any of its dates, overlaps a window.
	 *
	 * The joined events table holds an event's dates, or, in a list of each
	 * date, the date index under the events table's name. A list of each
	 * event once, such as the admin's, has only a series' first date there,
	 * so it asks the date index whether any of the event's dates overlaps.
	 *
	 * @since TBD
	 *
	 * @param string $start_column `datetime_start` or `datetime_start_gmt`.
	 * @param string $opens        Where the window opens, or '' for no bound.
	 * @param string $closes       Where the window closes, or '' for no bound.
	 * @param bool   $any_date     Whether to match an event by any of its dates in the index.
	 *
	 * @return string The condition, starting with ` AND`, or '' with no bound.
	 */
	public static function overlap_sql( string $start_column, string $opens, string $closes, bool $any_date ): string {
		global $wpdb;

		$table     = $any_date ? Occurrence_Index::ALIAS : Event::table();
		$condition = self::overlap_condition( $table, $start_column, $opens, $closes );

		if ( ! $any_date || '' === $condition ) {
			return $condition;
		}

		$dates = $wpdb->prepare(
			'SELECT 1 FROM %i AS %i WHERE %i.post_id = %i.ID',
			Occurrence_Index::table(),
			Occurrence_Index::ALIAS,
			Occurrence_Index::ALIAS,
			$wpdb->posts
		);

		return ' AND EXISTS ( ' . $dates . $condition . ' )';
	}

	/**
	 * The condition that a table's dates overlap a window, without the date index's `EXISTS`.
	 *
	 * @since TBD
	 *
	 * @param string $table        The table or alias holding the dates.
	 * @param string $start_column `datetime_start` or `datetime_start_gmt`.
	 * @param string $opens        Where the window opens, or '' for no bound.
	 * @param string $closes       Where the window closes, or '' for no bound.
	 *
	 * @return string The condition, starting with ` AND`, or '' with no bound.
	 */
	public static function overlap_condition(
		string $table,
		string $start_column,
		string $opens,
		string $closes
	): string {
		global $wpdb;

		$end_column = str_replace( 'datetime_start', 'datetime_end', $start_column );
		$condition  = '';

		if ( '' !== $closes ) {
			$condition .= $wpdb->prepare( ' AND %i.%i <= %s', $table, $start_column, $closes );
		}

		if ( '' !== $opens ) {
			$condition .= $wpdb->prepare( ' AND %i.%i >= %s', $table, $end_column, $opens );
		}

		return $condition;
	}

	/**
	 * Join the date each row of a one-row-per-event list shows, which also filters and orders the list.
	 *
	 * An event is upcoming while any of its dates is, and past once any of
	 * them is, so a running series is in both lists. Each row joins the date
	 * it shows, the event's next date in an upcoming list, its latest in a
	 * past one, and its earliest within the month or window of a list of every
	 * event, and the list orders by it, so the Event Date block shows that
	 * date rather than a series' first. Events that share a date are ordered
	 * by ID, so pages don't repeat or skip one.
	 *
	 * A `primary` list keeps every event, and joins the date the event shows
	 * by default: its next date that hasn't ended, or its latest once all
	 * have. An event without a date keeps its row, without one joined.
	 *
	 * A next date prefers one that isn't canceled, as `Occurrences::primary()` does.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $pieces  The query's SQL clauses.
	 * @param string                $type    `upcoming`, `past`, `all` or `primary`.
	 * @param string                $column  The index column to compare.
	 * @param string                $current Now, in GMT.
	 * @param string                $order   `ASC` or `DESC`.
	 * @param string                $within  A condition on the date index the shown date also meets, such as a
	 *                                       date window's.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_shown_date(
		array $pieces,
		string $type,
		string $column,
		string $current,
		string $order,
		string $within = ''
	): array {
		global $wpdb;

		$alias = Occurrence_Index::ALIAS;
		$shown = Occurrence_Index::SHOWN_ALIAS;

		// A date's start, always 19 characters, then its key: sorts as the dates do, and names one row even when
		// imported rules in two timezones give two dates one key.
		$date = $wpdb->prepare( 'CONCAT( %i.datetime_start_gmt, %i.recurrence_id )', $alias, $alias );

		// Each list's date condition, and the matching date it shows: the next upcoming, the latest past, for
		// every event the earliest, which `$within` limits to its month or window, and for the primary date the
		// next that hasn't ended, or else the latest.
		$active = self::active_condition( $alias );
		$lists  = array(
			'upcoming' => array(
				$wpdb->prepare( ' AND %i.%i >= %s', $alias, $column, $current ),
				'' === $active
					? "MIN( {$date} )"
					: "COALESCE( MIN( CASE WHEN 1 = 1{$active} THEN {$date} END ), MIN( {$date} ) )",
			),
			'past'     => array( $wpdb->prepare( ' AND %i.%i < %s', $alias, $column, $current ), "MAX( {$date} )" ),
			'all'      => array( '', "MIN( {$date} )" ),
			'primary'  => array(
				'',
				'COALESCE( '
					. ( '' === $active ? '' : $wpdb->prepare( 'MIN( CASE WHEN %i.%i >= %s', $alias, $column, $current )
						. "{$active} THEN {$date} END ), " )
					. $wpdb->prepare( 'MIN( CASE WHEN %i.%i >= %s THEN ', $alias, $column, $current )
					. "{$date} END ), MAX( {$date} ) )",
			),
		);

		list( $condition, $pick ) = $lists[ $type ];

		// Every event's date, picked in one pass over the index. A subquery per event instead runs again for each
		// of the event's dates, which takes minutes on a site with long series.
		$picked = $wpdb->prepare( 'SELECT %i.post_id, ', $alias ) . $pick
			. $wpdb->prepare( ' AS picked_date FROM %i AS %i WHERE 1 = 1', Occurrence_Index::table(), $alias )
			. $condition . $within
			. $wpdb->prepare( ' GROUP BY %i.post_id', $alias );

		// An event without a date in the list has no row to join, which a primary list keeps.
		$join = 'primary' === $type ? ' LEFT JOIN' : ' JOIN';

		// The picked date's row, by the index's whole primary key.
		$pieces['join']  .= "{$join} ( {$picked} ) AS gatherpress_picked"
			. $wpdb->prepare( ' ON gatherpress_picked.post_id = %i.ID', $wpdb->posts )
			. $join
			. $wpdb->prepare(
				' %i AS %i ON %i.post_id = gatherpress_picked.post_id'
				. ' AND %i.recurrence_id = SUBSTR( gatherpress_picked.picked_date, 20 )'
				. ' AND %i.datetime_start_gmt = SUBSTR( gatherpress_picked.picked_date, 1, 19 )',
				Occurrence_Index::table(),
				$shown,
				$shown,
				$shown,
				$shown
			);
		$pieces['fields'] = implode(
			', ',
			array_filter( array( $pieces['fields'], Current_Occurrence::select_columns( $shown ) ) )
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
	 * The condition that leaves out the dates canceled on their own.
	 *
	 * @since TBD
	 *
	 * @param string $alias The date index's alias in the query.
	 *
	 * @return string The condition, starting with `AND`, or an empty string when no date is canceled.
	 */
	private static function active_condition( string $alias ): string {
		global $wpdb;

		$canceled = Occurrence_Status::canceled();

		if ( ! $canceled ) {
			return '';
		}

		$dates = array_map( static fn( string $date ): string => $wpdb->prepare( '%s', $date ), $canceled );

		return $wpdb->prepare( " AND CONCAT( %i.post_id, ':', %i.recurrence_id ) NOT IN ( ", $alias, $alias )
			. implode( ', ', $dates ) . ' )';
	}

	/**
	 * Join each event's primary date to a list of every event that has no date joined yet.
	 *
	 * With no month or window to pick a date from, the admin list of every
	 * event would otherwise describe a series' first date. Each row shows
	 * the date the series shows by default instead, its next that hasn't
	 * ended, as the front end does, and sorting by date follows it.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $pieces   The query's SQL clauses.
	 * @param string                $type     The list: `upcoming`, `past` or `all`.
	 * @param bool                  $by_index Whether the list reads each event's dates from the date index.
	 * @param mixed                 $order    The query's `order`, `ASC` or `DESC`.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_primary_date( array $pieces, string $type, bool $by_index, mixed $order ): array {
		if ( 'all' !== $type || ! $by_index || str_contains( $pieces['join'], Occurrence_Index::SHOWN_ALIAS ) ) {
			return $pieces;
		}

		return self::join_shown_date(
			$pieces,
			'primary',
			'datetime_end_gmt',
			gmdate( Event::DATETIME_FORMAT, time() ),
			strtoupper( is_string( $order ) ? $order : '' )
		);
	}

	/**
	 * Where a `YYYYMM` month opens and closes, as local datetimes.
	 *
	 * @since TBD
	 *
	 * @param string $month The month, as `YYYYMM`.
	 *
	 * @return array{0: string, 1: string}|null The opening and closing datetimes, or null for another value.
	 */
	public static function month_bounds( string $month ): ?array {
		if ( 1 !== preg_match( '/^(\d{4})(0[1-9]|1[0-2])$/', $month, $matches ) ) {
			return null;
		}

		$year  = (int) $matches[1];
		$month = (int) $matches[2];

		// `t` resolves to the last day of the month, so the window closes on
		// the final second rather than opening the next month's first.
		return array(
			sprintf( '%04d-%02d-01 00:00:00', $year, $month ),
			gmdate( 'Y-m-t 23:59:59', (int) gmmktime( 0, 0, 0, $month, 1, $year ) ),
		);
	}

	/**
	 * The condition a query's date window puts on the date index, for the date a one-row list shows.
	 *
	 * @since TBD
	 *
	 * @param mixed $window The query's `gatherpress_event_date_window` value.
	 *
	 * @return string The condition, starting with ` AND`, or '' without a window.
	 */
	public static function window_condition( mixed $window ): string {
		return is_array( $window ) && ! empty( $window['column'] )
			? self::overlap_condition(
				Occurrence_Index::ALIAS,
				(string) $window['column'],
				(string) ( $window['start'] ?? '' ),
				(string) ( $window['end'] ?? '' )
			)
			: '';
	}

	/**
	 * Render a datetime as a string the events table can be compared against.
	 *
	 * The local columns hold each event's own wall clock with no zone attached,
	 * so a site-local boundary compares against them as it is. The GMT columns
	 * need the boundary shifted to UTC first.
	 *
	 * @since 0.36.0
	 *
	 * @param DateTimeImmutable|null $datetime The datetime to render.
	 * @param bool                   $in_utc   Whether to shift it to UTC first.
	 *
	 * @return string|null The datetime, or null when there was nothing to render.
	 */
	private static function to_string( ?DateTimeImmutable $datetime, bool $in_utc ): ?string {
		if ( null === $datetime ) {
			return null;
		}

		if ( $in_utc ) {
			$datetime = $datetime->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return $datetime->format( self::DATETIME_FORMAT );
	}
}
