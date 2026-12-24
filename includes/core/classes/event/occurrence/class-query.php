<?php
/**
 * Joins the occurrence each row of an event list shows.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;

/**
 * Joins the occurrence index to lists that show each event once.
 *
 * Such a list still has to say which of a repeating event's occurrences a
 * row is about. These pick it from the index, as clauses for `posts_clauses`.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */
final class Query {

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
	 * A next or earliest occurrence prefers one that isn't canceled, as `Occurrences::primary()` does. When the
	 * index holds none, but one goes ahead past its horizon, an upcoming or primary list shows that one.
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

		$alias = Index::ALIAS;
		$shown = Index::SHOWN_ALIAS;

		// An occurrence's start, always 19 characters, then its key: sorts as the occurrences do, and names one row
		// even when imported rules in two timezones give two occurrences one key.
		$occurrence = $wpdb->prepare( 'CONCAT( %i.datetime_start_gmt, %i.recurrence_id )', $alias, $alias );

		// Each list's date condition, and the matching occurrence it shows: the next upcoming, the latest past, for
		// every event the earliest, which `$within` limits to its month or window, and for the primary one the
		// next that hasn't ended, or else the latest.
		// A past list shows the latest, canceled or not, so it needs no query for the canceled ones.
		$canceled = 'past' === $type ? array() : Status::canceled();
		$kept     = 'past' === $type ? array() : Status::kept();
		$active   = self::active_condition( $alias, $canceled, $kept );
		$first    = '' === $active
			? "MIN( {$occurrence} )"
			: "COALESCE( MIN( CASE WHEN 1 = 1{$active} THEN {$occurrence} END ), MIN( {$occurrence} ) )";
		$lists    = array(
			'upcoming' => array(
				$wpdb->prepare( ' AND %i.%i >= %s', $alias, $column, $current ),
				$first,
			),
			'past'     => array(
				$wpdb->prepare( ' AND %i.%i < %s', $alias, $column, $current ),
				"MAX( {$occurrence} )",
			),
			'all'      => array( '', $first ),
			'primary'  => array(
				'',
				'COALESCE( '
					. ( '' === $active ? '' : $wpdb->prepare( 'MIN( CASE WHEN %i.%i >= %s', $alias, $column, $current )
						. "{$active} THEN {$occurrence} END ), " )
					. $wpdb->prepare( 'MIN( CASE WHEN %i.%i >= %s THEN ', $alias, $column, $current )
					. "{$occurrence} END ), MAX( {$occurrence} ) )",
			),
		);

		list( $condition, $pick ) = $lists[ $type ];

		// Only an event with an occurrence canceled or kept can have none left in the index. Reading just those spares
		// each list a second pass over every event's occurrences. A canceled one's key starts with its event's ID.
		$candidates = array_unique( array_merge( array_map( 'intval', $canceled ), array_keys( $kept ) ) );

		// A month or window shows only occurrences within it.
		$past_horizon = $candidates && '' === $within && 'all' !== $type
			? self::past_horizon( $candidates, $active, $current, 'upcoming' === $type ? $column : '' )
			: array();

		if ( $past_horizon ) {
			$condition .= $wpdb->prepare( ' AND %i.post_id NOT IN ( ', $alias )
				. implode( ', ', array_keys( $past_horizon ) ) . ' )';
		}

		// Every event's occurrence, picked in one pass over the index. A subquery per event instead runs again for each
		// of the event's occurrences, which takes minutes on a site with long series.
		$picked = $wpdb->prepare( 'SELECT %i.post_id, ', $alias ) . $pick
			. $wpdb->prepare( ' AS picked_occurrence FROM %i AS %i WHERE 1 = 1', Index::table(), $alias )
			. $condition . $within
			. $wpdb->prepare( ' GROUP BY %i.post_id', $alias );

		// An event without an occurrence in the list has no row to join, which a primary list keeps.
		$join = 'primary' === $type ? ' LEFT JOIN' : ' JOIN';

		// The picked occurrence's row, by the index's whole primary key.
		$row = $wpdb->prepare(
			' %i AS %i ON %i.post_id = gatherpress_picked.post_id'
			. ' AND %i.recurrence_id = SUBSTR( gatherpress_picked.picked_occurrence, 20 )'
			. ' AND %i.datetime_start_gmt = SUBSTR( gatherpress_picked.picked_occurrence, 1, 19 )',
			Index::table(),
			$shown,
			$shown,
			$shown,
			$shown
		);

		if ( $past_horizon ) {
			// The rows the index has, and those it doesn't have yet, as one table.
			$pieces['join'] .= "{$join} ( SELECT {$shown}.post_id, {$shown}."
				. implode( ", {$shown}.", Current::FIELDS )
				. " FROM ( {$picked} ) AS gatherpress_picked JOIN{$row} UNION ALL "
				. implode( ' UNION ALL ', $past_horizon )
				. $wpdb->prepare( ' ) AS %i ON %i.post_id = %i.ID', $shown, $shown, $wpdb->posts );
		} else {
			$pieces['join'] .= "{$join} ( {$picked} ) AS gatherpress_picked"
				. $wpdb->prepare( ' ON gatherpress_picked.post_id = %i.ID', $wpdb->posts )
				. $join . $row;
		}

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
	 * The occurrences shown for events whose next one going ahead is past the index's horizon.
	 *
	 * Every upcoming occurrence the index holds for such an event is canceled, so
	 * its rules say which one is next, as they do for the event's own link.
	 *
	 * @since TBD
	 *
	 * @param int[]  $candidates The post IDs of the events with an occurrence canceled or kept, at least one.
	 * @param string $active     The condition that leaves out canceled occurrences.
	 * @param string $current    Now, in GMT.
	 * @param string $column     Optional. The date an upcoming list compares with now, or empty for a list without a
	 *                           date condition.
	 *
	 * @return array<int, string> By post ID, a `SELECT` of the occurrence, with the index's columns.
	 */
	private static function past_horizon(
		array $candidates,
		string $active,
		string $current,
		string $column = ''
	): array {
		global $wpdb;

		$alias = Index::ALIAS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read with a list query, which isn't cached either; $active is prepared by active_condition().
		$found = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT %i.post_id FROM %i AS %i WHERE %i.datetime_end_gmt >= %s',
				$alias,
				Index::table(),
				$alias,
				$alias,
				$current
			)
			. $wpdb->prepare( ' AND %i.post_id IN ( ', $alias )
			. implode( ', ', array_map( 'intval', $candidates ) )
			. $wpdb->prepare( ' ) GROUP BY %i.post_id', $alias )
			. " HAVING MAX( CASE WHEN 1 = 1{$active} THEN 1 ELSE 0 END ) = 0"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$post_ids = array_map( 'intval', $found );
		$selects  = array();

		// Load the events and their overrides together, rather than with queries for each event.
		_prime_post_caches( $post_ids );
		Overrides::get_instance()->prime( array_map( 'get_post', $post_ids ) );

		foreach ( $post_ids as $post_id ) {
			$primary = ( new Event( $post_id ) )->occurrences()->primary();
			$shown   = $primary && ! $primary->is_canceled() ? Current::from_occurrence( $primary ) : array();

			// With nothing going ahead that the list's own date condition lets in, such as when a plugin picks an
			// occurrence that has started, the list shows the canceled one the index holds.
			if ( ! $shown || ( '' !== $column && $shown[ $column ] < $current ) ) {
				continue;
			}

			$fields = array();

			foreach ( $shown as $field => $value ) {
				$fields[] = $wpdb->prepare( '%s AS %i', $value, $field );
			}

			$selects[ $post_id ] = $wpdb->prepare( 'SELECT %d AS post_id, ', $post_id ) . implode( ', ', $fields );
		}

		return $selects;
	}

	/**
	 * The condition that leaves out canceled occurrences.
	 *
	 * Those canceled on their own, and those of a canceled series that has one going
	 * ahead. The occurrences of any other canceled series are all alike.
	 *
	 * @since TBD
	 *
	 * @param string               $alias    The occurrence index's alias in the query.
	 * @param string[]             $canceled The canceled occurrences, from `Status::canceled()`.
	 * @param array<int, string[]> $kept     The occurrences of canceled series that go ahead, from `Status::kept()`.
	 *
	 * @return string The condition, starting with `AND`, or an empty string when no occurrence is canceled.
	 */
	private static function active_condition( string $alias, array $canceled, array $kept ): string {
		global $wpdb;

		$key       = $wpdb->prepare( "CONCAT( %i.post_id, ':', %i.recurrence_id )", $alias, $alias );
		$quote     = static fn( array $keys ): string => implode(
			', ',
			array_map( static fn( string $value ): string => $wpdb->prepare( '%s', $value ), $keys )
		);
		$condition = $canceled ? " AND {$key} NOT IN ( " . $quote( $canceled ) . ' )' : '';

		if ( $kept ) {
			$condition .= $wpdb->prepare( ' AND ( %i.post_id NOT IN ( ', $alias )
				. implode( ', ', array_map( 'intval', array_keys( $kept ) ) )
				. " ) OR {$key} IN ( " . $quote( array_merge( ...array_values( $kept ) ) ) . ' ) )';
		}

		return $condition;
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
		if ( 'all' !== $type || ! $by_index || str_contains( $pieces['join'], Index::SHOWN_ALIAS ) ) {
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
}
