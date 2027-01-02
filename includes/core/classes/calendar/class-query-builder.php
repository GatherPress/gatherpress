<?php
/**
 * The query of a calendar.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Core\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WP_Block;
use WP_Post;
use WP_Query;

/**
 * Class Query_Builder.
 *
 * Builds the WP_Query arguments of a calendar from the Query Loop context and the date range
 * of the calendar, and queries its posts.
 *
 * @since 0.37.0
 */
final class Query_Builder {

	/**
	 * Query parameter that marks a query as a calendar query.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CALENDAR_QUERY_PARAM = 'gatherpress_calendar_query';

	/**
	 * Query parameter for the view type of a calendar query.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CALENDAR_QUERY_VIEW_TYPE = 'gatherpress_calendar_view_type';

	/**
	 * Query parameter for the first day of a calendar query.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CALENDAR_QUERY_START_DATE = 'gatherpress_calendar_start_date';

	/**
	 * Query parameter for the last day of a calendar query.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CALENDAR_QUERY_END_DATE = 'gatherpress_calendar_end_date';

	/**
	 * Query parameter for the heading of a calendar query.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const CALENDAR_QUERY_HEADING = 'gatherpress_calendar_heading';

	/**
	 * Query parameter for the date the Previous link of a calendar query goes to.
	 *
	 * @since 0.37.3
	 * @var string
	 */
	const CALENDAR_QUERY_PREVIOUS = 'gatherpress_calendar_previous';

	/**
	 * Query parameter for the date the Next link of a calendar query goes to.
	 *
	 * @since 0.37.3
	 * @var string
	 */
	const CALENDAR_QUERY_NEXT = 'gatherpress_calendar_next';

	/**
	 * Highest page number a calendar accepts from the URL.
	 *
	 * Date_Range multiplies the page by the unit count. A very large page
	 * overflows that integer and causes a fatal TypeError.
	 *
	 * @since 0.37.0
	 * @var int
	 */
	const MAX_PAGE = 10000;

	/**
	 * Constructor.
	 *
	 * @since 0.37.0
	 *
	 * @param WP_Block   $block      The calendar block, with the Query Loop context.
	 * @param Date_Range $date_range The date range of the calendar.
	 */
	public function __construct(
		private readonly WP_Block $block,
		private readonly Date_Range $date_range
	) {}

	/**
	 * Retrieves the maximum number of entries to query for calendar display.
	 *
	 * This filter allows sites to adapt the number of entries fetched
	 * for calendar rendering to match their specific performance and event volume needs.
	 *
	 * @since 0.37.0
	 * @since TBD    Counts each occurrence of a repeating event.
	 *
	 * @return int Number of entries to query.
	 */
	public static function get_posts_per_page(): int {
		/**
		 * Filters how many entries one calendar view can show, to fit a site with more in one view.
		 *
		 * Defaults to 500. An entry is a post, or one occurrence of a repeating event, so a series that
		 * repeats daily takes about 30 entries in a month view. A calendar queries all entries of
		 * its date range in one query, so entries past this number do not show: an event calendar
		 * that reads the occurrence index lists them earliest first and loses its last occurrences, and any
		 * other calendar, including an event calendar before the index is built, keeps its Query
		 * block's order. Raise it for a busy calendar, such as a cinema's. Each entry is
		 * only an ID and a date, and each post loads once. Values below 1 become 1.
		 *
		 * @since 0.37.0
		 * @since TBD    Counts each occurrence of a repeating event.
		 *
		 * @param int $posts_per_page Number of entries to query.
		 *
		 * @return int Number of entries to query.
		 */
		$posts_per_page = (int) apply_filters( 'gatherpress_calendar_posts_per_page', 500 );

		return max( 1, $posts_per_page );
	}

	/**
	 * Get the requested page number of a core/query block.
	 *
	 * Reads the same URL parameter, and casts it the same way, as core's Query
	 * Pagination blocks: `query-{$query_id}-page` when the Query block has a
	 * queryId (0 included), and `query-page` when it has none.
	 *
	 * @since 0.37.0
	 *
	 * @param mixed $query_id The Query block's queryId, or null when it has none.
	 *
	 * @return int Page number, from 1 to MAX_PAGE.
	 */
	public static function get_requested_page( $query_id ): int {
		$page = (int) Utility::get_http_input( INPUT_GET, self::get_url_key( $query_id, 'page' ) );

		return min( self::MAX_PAGE, max( 1, $page ) );
	}

	/**
	 * Get the date a calendar's Previous or Next link asked for.
	 *
	 * Reads `query-{$query_id}-date` when the Query block has a queryId, and
	 * `query-date` when it has none.
	 *
	 * @since 0.37.3
	 * @since TBD    Checks the date with `Validate::date()`.
	 *
	 * @param mixed $query_id The Query block's queryId, or null when it has none.
	 *
	 * @return string The date (Y-m or Y-m-d), or an empty string when there is no valid one.
	 */
	public static function get_requested_date( $query_id ): string {
		$date = Utility::get_http_input( INPUT_GET, self::get_url_key( $query_id, 'date' ) );

		// A month is valid when its first day is.
		return Validate::date( $date ) || Validate::date( $date . '-01' ) ? $date : '';
	}

	/**
	 * Get the URL parameter of a Query block, as core's Query Pagination blocks name it.
	 *
	 * @since 0.37.3
	 *
	 * @param mixed  $query_id The Query block's queryId, or null when it has none.
	 * @param string $name     What the parameter holds, like 'page' or 'date'.
	 *
	 * @return string The parameter, like `query-3-page`, or `query-page` without a queryId.
	 */
	public static function get_url_key( $query_id, string $name ): string {
		return is_numeric( $query_id ) ? sprintf( 'query-%d-%s', (int) $query_id, $name ) : 'query-' . $name;
	}

	/**
	 * Checks whether a given post type (or list of post types) supports event dates.
	 *
	 * When an array is provided, returns true only if all post types support 'gatherpress-event-date'.
	 *
	 * @since 0.37.0
	 *
	 * @param mixed $post_type Post type slug or array of slugs.
	 *
	 * @return bool True if all post types support 'gatherpress-event-date'.
	 */
	public static function is_event_post_type( $post_type ): bool {
		$post_types = is_string( $post_type ) ? array( $post_type ) : $post_type;

		if ( ! is_array( $post_types ) || empty( $post_types ) ) {
			return false;
		}

		foreach ( $post_types as $type ) {
			if ( ! is_string( $type ) || ! post_type_supports( $type, Event::SUPPORT ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Builds the WP_Query arguments of the calendar.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, mixed> WP_Query arguments.
	 */
	public function get_args(): array {
		$page       = self::get_requested_page( $this->block->context['queryId'] ?? null );
		$query_args = build_query_vars_from_query_block( $this->block, $page );

		// Set calendar query markers and range parameters.
		$query_args[ Query::EVENT_QUERY_PARAM ]        = 'all';
		$query_args[ self::CALENDAR_QUERY_PARAM ]      = true;
		$query_args[ self::CALENDAR_QUERY_VIEW_TYPE ]  = $this->date_range->view_type;
		$query_args[ self::CALENDAR_QUERY_START_DATE ] = $this->date_range->start_date;
		$query_args[ self::CALENDAR_QUERY_END_DATE ]   = $this->date_range->end_date;
		$query_args['posts_per_page']                  = self::get_posts_per_page();

		if ( true === ( $this->block->attributes['showScheduled'] ?? false ) ) {
			$query_args = $this->include_scheduled_posts( $query_args );
		}

		// Inclusive date range prevents boundary clipping across weeks and multi-month periods.
		$date_clause = array(
			'after'     => $this->date_range->start_date . ' 00:00:00',
			'before'    => $this->date_range->end_date . ' 23:59:59',
			'inclusive' => true,
		);

		if ( self::is_event_post_type( $query_args['post_type'] ?? 'post' ) ) {
			$date_clause['column'] = 'datetime_start';
		}

		$query_args['date_query'] = array( $date_clause );

		// A calendar pages by date range, not by posts, so the Query block's offset does not apply.
		unset( $query_args['offset'], $query_args['include_unfinished'] );

		return $query_args;
	}

	/**
	 * Queries the IDs of the posts of the calendar.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads them from the entries, so a repeating event's ID appears once.
	 *
	 * @return list<int> Post IDs.
	 */
	public function get_post_ids(): array {
		return array_values( array_unique( array_column( $this->get_entries(), 'post_id' ) ) );
	}

	/**
	 * Queries the entries of the calendar: each post, and each occurrence of a repeating event.
	 *
	 * The query joins the occurrence index, so a repeating event comes back once
	 * per occurrence in range, each row with its occurrence. The index ends at
	 * its horizon, so `Projection` adds the occurrences past it.
	 *
	 * @since TBD
	 *
	 * @return list<array{post_id: int, occurrence: array<string, string>|null}> The entries, with the occurrence of
	 *                                                                          each event row.
	 */
	public function get_entries(): array {
		$query_args = $this->get_args();

		// The calendar pages by date range, so it needs no post count.
		$query_args['no_found_rows']               = true;
		$query_args[ Query::PER_OCCURRENCE_PARAM ] = true;

		// The query cache keeps only each row's ID, which would drop its date.
		$query_args['cache_results'] = false;

		// After the occurrence index is joined at 11, so its columns are there to order by.
		add_filter( 'posts_clauses', array( $this, 'select_entries' ), 12, 2 );
		$query = new WP_Query( $query_args );
		remove_filter( 'posts_clauses', array( $this, 'select_entries' ), 12 );

		$entries = array();

		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$entries[] = array(
					'post_id'    => $post->ID,
					'occurrence' => Current_Occurrence::from_post( $post ),
				);
			}
		}

		// Past the occurrence index's horizon, a repeating event's occurrences are worked out from its rules.
		$entries = ( new Projection( $this->date_range ) )->add_entries( $entries, $query_args );

		// Each post loads once, however many dates it has.
		_prime_post_caches( array_unique( array_column( $entries, 'post_id' ) ) );

		return $entries;
	}

	/**
	 * Select only an ID and a date for each calendar entry, earliest first.
	 *
	 * Hooked to `posts_clauses` after the occurrence index is joined, while the
	 * calendar queries its entries. A repeating event's post comes back once
	 * per occurrence, so selecting the whole row would load its content each time.
	 * Ordering by date means an entry limit cuts the view's last occurrences,
	 * rather than every occurrence of the series published first.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $pieces The query's SQL clauses.
	 * @param WP_Query              $query  The query.
	 *
	 * @return array<string, string> The clauses.
	 */
	public function select_entries( array $pieces, WP_Query $query ): array {
		global $wpdb;

		// A query run while the calendar's is built, such as by a filter, is left alone.
		if ( true !== $query->get( self::CALENDAR_QUERY_PARAM ) ) {
			return $pieces;
		}

		$fields           = (string) ( $pieces['fields'] ?? '' );
		$pieces['fields'] = str_replace( $wpdb->posts . '.*', $wpdb->posts . '.ID', $fields );

		if ( str_contains( (string) ( $pieces['join'] ?? '' ), Occurrence_Index::table() ) ) {
			$pieces['orderby'] = sprintf(
				'%1$s.datetime_start_gmt ASC, %1$s.post_id ASC, %1$s.recurrence_id ASC',
				Event::table()
			);
		}

		return $pieces;
	}

	/**
	 * Add scheduled posts to the query arguments.
	 *
	 * Core sets no post_status here, so WP_Query shows published posts, plus
	 * private ones to users who may read them. Listing statuses by hand drops
	 * that private check, so 'perm' => 'readable' puts it back. The check is
	 * done per post type here because, with more than one post type, WP_Query
	 * tests a 'read_private_multiple_post_types' capability that no role has.
	 * A user who can read private posts of only some of the types sees just
	 * their own private posts, which errs on the side of showing less.
	 *
	 * 'private' is added only for logged-in users, as core does. With
	 * 'perm' => 'readable', WP_Query matches private posts that have
	 * post_author 0 (for example from an importer or WP-CLI) to the
	 * logged-out user ID 0, which would show them to every viewer.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $query_args WP_Query arguments.
	 *
	 * @return array<string, mixed> WP_Query arguments with scheduled posts included.
	 */
	private function include_scheduled_posts( array $query_args ): array {
		$query_args['post_status'] = is_user_logged_in()
			? array( 'publish', 'future', 'private' )
			: array( 'publish', 'future' );

		foreach ( (array) ( $query_args['post_type'] ?? 'post' ) as $type ) {
			$type_object  = is_string( $type ) ? get_post_type_object( $type ) : null;
			$read_private = $type_object ? $type_object->cap->read_private_posts : null;

			if ( ! is_string( $read_private ) || ! current_user_can( $read_private ) ) {
				$query_args['perm'] = 'readable';
				break;
			}
		}

		return $query_args;
	}
}
