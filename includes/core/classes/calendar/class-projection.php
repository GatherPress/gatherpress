<?php
/**
 * A calendar's dates of repeating events past the date index's horizon.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Occurrence_Index;
use GatherPress\Core\Event\Occurrences;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Rules;
use WP_Query;

/**
 * Class Projection.
 *
 * The date index holds repeating events' dates up to its horizon, 12 months
 * ahead by default, and a calendar reads its dates from the index. For a
 * calendar that shows days past the horizon, this works those dates out from
 * each event's repeat rules instead, so the calendar can show that an event
 * is due there. Nothing is written: the index still ends at the horizon, and
 * the daily run moves it forward. A calendar shows a date past the horizon
 * as a note, without links.
 *
 * @since TBD
 */
final class Projection {

	/**
	 * How many months ahead a calendar shows repeating events' dates, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT_MONTHS = 60;

	/**
	 * How many days before the horizon dates are worked out from.
	 *
	 * The index reaches the horizon as it stood at the last daily run, so
	 * the newest dates before the horizon may not be in it yet. Dates worked
	 * out from here on fill that gap, and any the index has are left out.
	 *
	 * @since TBD
	 * @var int
	 */
	const OVERLAP_DAYS = 7;

	/**
	 * Constructor.
	 *
	 * @since TBD
	 *
	 * @param Date_Range $date_range The date range of the calendar.
	 */
	public function __construct( private readonly Date_Range $date_range ) {}

	/**
	 * Add the dates of repeating events past the horizon to a calendar's entries.
	 *
	 * @since TBD
	 *
	 * @param list<array{post_id: int, occurrence: array<string, string>|null}> $entries    The entries read from
	 *                                                                                      the date index.
	 * @param array<string, mixed>                                              $query_args The calendar's
	 *                                                                                      WP_Query arguments.
	 *
	 * @return list<array{post_id: int, occurrence: array<string, string>|null}> The entries, followed by one for
	 *                                                                          each date worked out.
	 */
	public function add_entries( array $entries, array $query_args ): array {
		$range = $this->range();

		// Only events repeat, and before the index is ready the calendar's query reads dates another way.
		if (
			null === $range
			|| ! Query_Builder::is_event_post_type( $query_args['post_type'] ?? 'post' )
			|| ! Occurrence_Index::get_instance()->is_ready()
		) {
			return $entries;
		}

		$known = array();

		foreach ( $entries as $entry ) {
			$known[ $entry['post_id'] . ':' . ( $entry['occurrence']['recurrence_id'] ?? '' ) ] = true;
		}

		$limit = Query_Builder::get_posts_per_page();

		foreach ( $this->series( $query_args ) as $post_id ) {
			foreach ( ( new Event( $post_id ) )->occurrences()->starting_in( $range[0], $range[1] ) as $occurrence ) {
				$day = $occurrence->start->format( 'Y-m-d' );
				$key = $post_id . ':' . $occurrence->recurrence_id;

				// The range allows for every timezone, so a date is kept only if its own day is in the calendar.
				if (
					count( $entries ) >= $limit
					|| isset( $known[ $key ] )
					|| $day < $this->date_range->start_date
					|| $day > $this->date_range->end_date
				) {
					continue;
				}

				$known[ $key ] = true;
				$entries[]     = array(
					'post_id'    => $post_id,
					'occurrence' => Current_Occurrence::from_occurrence( $occurrence ),
				);
			}
		}

		return $entries;
	}

	/**
	 * The part of the calendar's date range to work dates out for.
	 *
	 * From a little before the horizon, or the calendar's first day if that
	 * is later, to the calendar's last day or the limit. Each event's dates
	 * are compared in its own timezone, so both ends allow for the widest
	 * offset.
	 *
	 * @since TBD
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null The start and the end, exclusive, in UTC, or
	 *                                                                null if the calendar shows no day past the
	 *                                                                horizon.
	 */
	private function range(): ?array {
		$utc     = new DateTimeZone( 'UTC' );
		$offset  = sprintf( '%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );
		$first   = new DateTimeImmutable( $this->date_range->start_date . ' 00:00:00', $utc );
		$last    = new DateTimeImmutable( $this->date_range->end_date . ' 00:00:00', $utc );
		$horizon = Occurrence_Index::get_instance()->horizon();
		$overlap = $horizon->modify( sprintf( '-%d days', self::OVERLAP_DAYS ) );
		$from    = max( $first->modify( '-' . $offset ), $overlap );
		$to      = min( $last->modify( '+1 day +' . $offset ), self::limit() );

		return ( $to > $horizon && $from < $to ) ? array( $from, $to ) : null;
	}

	/**
	 * The repeating events a calendar's query finds, whatever their dates.
	 *
	 * The calendar's own query, without its date range, so its other
	 * filters, such as a venue or a topic, and its post statuses still apply.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query_args The calendar's WP_Query arguments.
	 *
	 * @return int[] Post IDs.
	 */
	private function series( array $query_args ): array {
		$repeats = array(
			'key'     => Rules::META_KEY,
			'compare' => 'EXISTS',
		);

		unset( $query_args['date_query'], $query_args[ Query::OCCURRENCES_PARAM ] );

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One key, and only past the horizon.
		$query_args['meta_query'] = empty( $query_args['meta_query'] )
			? array( $repeats )
			: array(
				'relation' => 'AND',
				$query_args['meta_query'],
				$repeats,
			);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query_args['fields']        = 'ids';
		$query_args['orderby']       = 'ID';
		$query_args['order']         = 'ASC';
		$query_args['no_found_rows'] = true;

		return wp_parse_id_list( ( new WP_Query( $query_args ) )->posts );
	}

	/**
	 * How far ahead a calendar shows repeating events' dates.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The moment, in UTC, never before the horizon.
	 */
	public static function limit(): DateTimeImmutable {
		/**
		 * Filters how many months ahead a calendar shows a repeating event's dates.
		 *
		 * Dates up to the date index's horizon are stored. A calendar that
		 * shows days past the horizon works the dates out from each event's
		 * repeat rules when it is viewed, up to this far, and shows them as
		 * notes without links. Raise it to let people look further ahead,
		 * or lower it so a crawler following a calendar's next link stops
		 * sooner. A limit shorter than the horizon has no effect.
		 *
		 * @since TBD
		 *
		 * @param int $months The number of months. Defaults to 60.
		 *
		 * @return int The number of months.
		 */
		$months = (int) apply_filters( 'gatherpress_calendar_projection_months', self::LIMIT_MONTHS );
		$limit  = new DateTimeImmutable( sprintf( 'today +%d months', max( 1, $months ) ), new DateTimeZone( 'UTC' ) );

		return max( Occurrence_Index::get_instance()->horizon(), $limit );
	}

	/**
	 * Whether the date range after a calendar's can show anything, so its Next link has somewhere to lead.
	 *
	 * Up to the limit, a repeating event may have a date there. Past it,
	 * only an event stored whole can, one that doesn't repeat, so the events
	 * table is asked for one. A calendar of another post type always
	 * continues, as it did before.
	 *
	 * @since TBD
	 *
	 * @param Date_Range $date_range The date range of the calendar.
	 * @param mixed      $post_type  The post type, or post types, of the calendar's query.
	 *
	 * @return bool False if the next range starts past the limit and no event starts in or after it.
	 */
	public static function continues_after( Date_Range $date_range, mixed $post_type ): bool {
		$next   = $date_range->end->modify( '+1 day' )->setTime( 0, 0 );
		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		if ( ! Query_Builder::is_event_post_type( $post_type ) || $next->modify( $offset ) < self::limit() ) {
			return true;
		}

		$query = new WP_Query(
			array(
				'post_type'              => $post_type,
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				Query::EVENT_QUERY_PARAM => 'all',
				'date_query'             => array(
					array(
						'after'     => $next->format( Event::DATETIME_FORMAT ),
						'inclusive' => true,
					),
				),
			)
		);

		return array() !== $query->posts;
	}

	/**
	 * Whether a date was worked out from repeat rules, so a calendar shows it as a note without links.
	 *
	 * An event that doesn't repeat is stored whole, however far ahead it is,
	 * so its date is never one of these.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id    The event post ID.
	 * @param mixed $occurrence One date of the event, as the date index gives it.
	 *
	 * @return bool True if the event repeats and the date starts at or after the horizon.
	 */
	public static function is_projected( int $post_id, mixed $occurrence ): bool {
		$start = is_array( $occurrence ) ? ( $occurrence['datetime_start_gmt'] ?? '' ) : '';

		return is_string( $start )
			&& '' !== $start
			&& $start >= Occurrence_Index::get_instance()->horizon()->format( Event::DATETIME_FORMAT )
			&& array() !== ( new Event( $post_id ) )->rules()->all();
	}
}
