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
use GatherPress\Core\Event\Status as Event_Status;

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
	 * index holds none within its horizon, an upcoming or primary list shows the one stored past it, if any goes ahead.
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
	 * @param string                $at      A condition on the index for the venues the list is filtered by, from
	 *                                       `Venue_Filter::sql()`.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_shown_occurrence(
		array $pieces,
		string $type,
		string $column,
		string $current,
		string $order,
		string $within = '',
		string $at = ''
	): array {
		global $wpdb;

		$alias = Index::ALIAS;
		$shown = Index::SHOWN_ALIAS;

		// An occurrence's start, always 19 characters, then its recurrence ID: sorts as the occurrences do, and
		// names one row even when imported rules in two timezones give two occurrences one ID.
		$occurrence = $wpdb->prepare( 'CONCAT( %i.datetime_start_gmt, %i.recurrence_id )', $alias, $alias );

		// Each list's date condition, and the matching occurrence it shows: the next upcoming, the latest past, for
		// every event the earliest, which `$within` limits to its month or window, and for the primary one the
		// next that hasn't ended, or else the latest.
		$active = $wpdb->prepare( 'CASE WHEN %i.status <> %s', $alias, Event_Status::STATUS_CANCELED );
		$first  = "COALESCE( MIN( {$active} THEN {$occurrence} END ), MIN( {$occurrence} ) )";
		$lists  = array(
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
				"COALESCE( MIN( {$active}"
					. $wpdb->prepare( ' AND %i.%i >= %s', $alias, $column, $current )
					. " THEN {$occurrence} END ), "
					. $wpdb->prepare( 'MIN( CASE WHEN %i.%i >= %s THEN ', $alias, $column, $current )
					. "{$occurrence} END ), MAX( {$occurrence} ) )",
			),
		);

		list( $condition, $pick ) = $lists[ $type ];

		// A month or window shows only occurrences within it.
		if ( '' !== $within || ! in_array( $type, array( 'upcoming', 'primary' ), true ) ) {
			$condition .= $wpdb->prepare( ' AND %i.past_horizon = 0', $alias );
		}

		// Every event's occurrence, picked in one pass over the index. A subquery per event instead runs again for each
		// of the event's occurrences, which takes minutes on a site with long series.
		$picked = $wpdb->prepare( 'SELECT %i.post_id, ', $alias ) . $pick
			. $wpdb->prepare( ' AS picked_occurrence FROM %i AS %i WHERE 1 = 1', Index::table(), $alias )
			. $condition . $within . $at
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
				Index::table(),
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
	 * @param string                $at       A condition on the index for the venues the list is filtered by.
	 *
	 * @return array<string, string> The clauses.
	 */
	public static function join_primary_occurrence(
		array $pieces,
		string $type,
		bool $by_index,
		mixed $order,
		string $at = ''
	): array {
		if ( 'all' !== $type || ! $by_index || str_contains( $pieces['join'], Index::SHOWN_ALIAS ) ) {
			return $pieces;
		}

		return self::join_shown_occurrence(
			$pieces,
			'primary',
			'datetime_end_gmt',
			gmdate( Event::DATETIME_FORMAT, time() ),
			strtoupper( is_string( $order ) ? $order : '' ),
			'',
			$at
		);
	}
}
