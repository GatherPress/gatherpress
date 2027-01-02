<?php
/**
 * A calendar's dates of repeating events past the occurrence index's horizon.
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
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Venue_Filter;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Repeat\Rules;
use WP_Query;

/**
 * Class Projection.
 *
 * The occurrence index holds repeating events' occurrences up to its horizon, 12 months
 * ahead by default, and a calendar reads its occurrences from the index. For a
 * calendar that shows days past the horizon, this works those occurrences out from
 * each event's repeat rules instead, so the calendar can show that an event
 * is due there. Nothing is written: the index still ends at the horizon, and
 * the daily run moves it forward. A calendar shows an occurrence past the horizon
 * without links to the event.
 *
 * @since TBD
 */
final class Projection {

	/**
	 * How many months ahead a calendar shows repeating events' occurrences, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT_MONTHS = 60;

	/**
	 * How many days before the horizon occurrences are worked out from.
	 *
	 * The index reaches the horizon as it stood at the last daily run, so
	 * the newest occurrences before the horizon may not be in it yet. Occurrences worked
	 * out from here on fill that gap, and any the index has are left out. A
	 * month covers a site whose scheduled runs have been missed for weeks.
	 *
	 * @since TBD
	 * @var int
	 */
	const OVERLAP_DAYS = 31;

	/**
	 * How many repeating events are read at a time.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const BATCH = 100;

	/**
	 * The venues the calendar is filtered by, once its events are read.
	 *
	 * @since TBD
	 * @var Venue_Filter|null
	 */
	private ?Venue_Filter $venue_filter = null;

	/**
	 * Constructor.
	 *
	 * @since TBD
	 *
	 * @param Date_Range $date_range The date range of the calendar.
	 */
	public function __construct( private readonly Date_Range $date_range ) {}

	/**
	 * Add the occurrences of repeating events past the horizon to a calendar's entries.
	 *
	 * @since TBD
	 *
	 * @param list<array{post_id: int, occurrence: array<string, string>|null}> $entries    The entries read from
	 *                                                                                      the occurrence index.
	 * @param array<string, mixed>                                              $query_args The calendar's
	 *                                                                                      WP_Query arguments.
	 *
	 * @return list<array{post_id: int, occurrence: array<string, string>|null}> The entries, followed by one for
	 *                                                                          each occurrence worked out.
	 */
	public function add_entries( array $entries, array $query_args ): array {
		$range = $this->range();

		// Only events repeat, and before the index is ready the calendar's query reads occurrences another way.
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

		$occurrences = array();

		foreach ( $this->series( $query_args ) as $post_id ) {
			// Occurrences that overlap the range, as the index gives them: one that began earlier may still run.
			foreach ( ( new Event( $post_id ) )->occurrences()->in_range( $range[0], $range[1] ) as $occurrence ) {
				$key = $post_id . ':' . $occurrence->recurrence_id;

				if (
					isset( $known[ $key ] )
					|| ! $this->shows( $occurrence )
					|| false === $this->venue_filter?->allows( $occurrence )
				) {
					continue;
				}

				$known[ $key ] = true;
				$occurrences[] = array(
					'post_id'    => $post_id,
					'occurrence' => Current_Occurrence::from_occurrence( $occurrence ),
				);
			}
		}

		return self::within_limit( array_merge( $entries, $occurrences ) );
	}

	/**
	 * Whether an occurrence's own days, in its own timezone, reach the calendar's.
	 *
	 * The range occurrences are worked out for allows for every timezone, so it
	 * holds occurrences a day either side of the calendar.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return bool True if it starts on or before the calendar's last day and ends on or after its first.
	 */
	private function shows( Occurrence $occurrence ): bool {
		// An occurrence that ends at midnight doesn't reach the day that starts then.
		$last = $occurrence->end > $occurrence->start ? $occurrence->end->modify( '-1 second' ) : $occurrence->start;

		return $occurrence->start->format( 'Y-m-d' ) <= $this->date_range->end_date
			&& $last->format( 'Y-m-d' ) >= $this->date_range->start_date;
	}

	/**
	 * Keep the earliest entries when there are more than a calendar shows.
	 *
	 * @since TBD
	 *
	 * @param list<array{post_id: int, occurrence: array<string, string>|null}> $entries The entries read from the
	 *                                                                                   index, then those added.
	 *
	 * @return list<array{post_id: int, occurrence: array<string, string>|null}> The entries, unchanged within the
	 *                                                                          limit, or else the earliest.
	 */
	private static function within_limit( array $entries ): array {
		$limit = Query_Builder::get_posts_per_page();

		if ( count( $entries ) <= $limit ) {
			return $entries;
		}

		usort(
			$entries,
			static fn( array $one, array $other ): int => array(
				$one['occurrence']['datetime_start_gmt'] ?? '',
				$one['post_id'],
			) <=> array(
				$other['occurrence']['datetime_start_gmt'] ?? '',
				$other['post_id'],
			)
		);

		return array_slice( $entries, 0, $limit );
	}

	/**
	 * The part of the calendar's date range to work occurrences out for.
	 *
	 * From a little before the horizon, or the calendar's first day if that
	 * is later, to the calendar's last day or the limit. Each event's occurrences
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
	 * The repeating events a calendar's query finds, whatever their occurrences.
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

		unset( $query_args['date_query'], $query_args[ Query::PER_OCCURRENCE_PARAM ] );

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One key, and only past the horizon.
		$query_args['meta_query'] = empty( $query_args['meta_query'] )
			? array( $repeats )
			: array(
				'relation' => 'AND',
				$query_args['meta_query'],
				$repeats,
			);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query_args['fields']         = 'ids';
		$query_args['orderby']        = 'ID';
		$query_args['order']          = 'ASC';
		$query_args['no_found_rows']  = true;
		$query_args['posts_per_page'] = self::BATCH;
		$query_args['paged']          = 0;
		$series                       = array();

		// The calendar's limit counts occurrences, not events, so every repeating event is read, a batch at a time.
		do {
			++$query_args['paged'];

			$query  = new WP_Query( $query_args );
			$batch  = wp_parse_id_list( $query->posts );
			$series = array_merge( $series, $batch );

			// A query for IDs reads no meta, and each event's rules are meta: one read for the batch.
			update_postmeta_cache( $batch );
			$more = self::BATCH === count( $batch );
		} while ( $more );

		// Read from the query, since a venue can come as an argument the events query turns into terms.
		$this->venue_filter = new Venue_Filter( $query );

		return $series;
	}

	/**
	 * How far ahead a calendar shows repeating events' occurrences.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The moment, in UTC, never before the horizon.
	 */
	public static function limit(): DateTimeImmutable {
		/**
		 * Filters how many months ahead a calendar shows a repeating event's occurrences.
		 *
		 * Occurrences up to the occurrence index's horizon are stored. A calendar that
		 * shows days past the horizon works the occurrences out from each event's
		 * repeat rules when it is viewed, up to this far, and shows them as
		 * projected occurrences, without links. Raise it to let people look further ahead,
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
	 * Up to the limit, a repeating event may have an occurrence there. Past it,
	 * only an event stored whole can, one that doesn't repeat, so the
	 * calendar's own query is asked for one that starts later. A calendar of
	 * another post type always continues, as it did before.
	 *
	 * @since TBD
	 *
	 * @param Date_Range           $date_range The date range of the calendar.
	 * @param array<string, mixed> $query_args The calendar's WP_Query arguments, from `Query_Builder::get_args()`.
	 *
	 * @return bool False if the next range starts past the limit and the calendar has no event in or after it.
	 */
	public static function continues_after( Date_Range $date_range, array $query_args ): bool {
		$next   = $date_range->end->modify( '+1 day' )->setTime( 0, 0 );
		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );
		$clause = is_array( $query_args['date_query'][0] ?? null ) ? $query_args['date_query'][0] : array();

		if (
			! Query_Builder::is_event_post_type( $query_args['post_type'] ?? 'post' )
			|| $next->modify( $offset ) < self::limit()
		) {
			return true;
		}

		unset( $clause['before'] );

		// The calendar's own clause, so the occurrence is compared as the calendar compares it.
		$clause['after']              = $next->format( Event::DATETIME_FORMAT );
		$query_args['date_query']     = array( $clause );
		$query_args['posts_per_page'] = 1;
		$query_args['fields']         = 'ids';
		$query_args['no_found_rows']  = true;

		return array() !== ( new WP_Query( $query_args ) )->posts;
	}

	/**
	 * Whether an occurrence was worked out from repeat rules, so a calendar shows it without links to the event.
	 *
	 * An event that doesn't repeat is stored whole, however far ahead it is,
	 * so its occurrence is never one of these. Nor is a series' first occurrence, which
	 * the index holds even past the horizon.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id    The event post ID.
	 * @param mixed $occurrence One occurrence of the event, as the occurrence index gives it.
	 *
	 * @return bool True if the event repeats and the index doesn't hold the occurrence.
	 */
	public static function is_projected( int $post_id, mixed $occurrence ): bool {
		$start = is_array( $occurrence ) ? ( $occurrence['datetime_start_gmt'] ?? '' ) : '';

		if ( ! is_string( $start ) || '' === $start ) {
			return false;
		}

		$event = new Event( $post_id );
		$start = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );

		return ! $event->occurrences()->is_indexed( $start ) && array() !== $event->rules()->all();
	}
}
