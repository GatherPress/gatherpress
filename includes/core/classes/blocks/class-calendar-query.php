<?php
/**
 * Connects the Calendar blocks to the Query Loop block, its pagination and the REST API.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\Date_Range;
use GatherPress\Core\Calendar\Projection;
use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Rest_Fields as Occurrence_Rest_Fields;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Occurrence\Venue_Filter;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WeakMap;
use WP_Block;
use WP_Block_Supports;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Calendar_Query.
 *
 * Marks Query Loop blocks that contain a calendar, pages them by date range instead of by
 * posts, and lets the REST API return a full date range for the editor preview.
 *
 * @since 0.37.0
 */
final class Calendar_Query {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The queries of the Query blocks being rendered, by queryId, innermost last.
	 *
	 * Recorded in `allow_core_pagination()`, where the parsed Query block shows whether it holds
	 * a calendar. A Query block without a calendar records null. The pagination blocks of a Query
	 * block nested in another block, such as a Group, get their context from attributes that
	 * WordPress read before `render_block_data` ran, so their `query` context has no calendar
	 * marker. Their `queryId` context still finds the innermost Query block with that queryId.
	 *
	 * Removed in `forget_calendar_query()` when the Query block has rendered, because a queryId is
	 * unique only inside one post. An archive that shows the content of several posts can repeat it.
	 *
	 * @since 0.37.0
	 * @since 0.37.3 Holds the query, with its date range, of each Query block being rendered.
	 * @var array<int, array<int, array<string, mixed>|null>>
	 */
	protected array $calendar_queries = array();

	/**
	 * The venues each of the editor's calendar requests is filtered by.
	 *
	 * @since TBD
	 * @var WeakMap<WP_REST_Request<array<string, mixed>>, Venue_Filter>
	 */
	protected WeakMap $venue_filters;

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
		$this->venue_filters = new WeakMap();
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
		add_action( 'registered_post_type', array( $this, 'maybe_register_rest_hooks' ) );
		// Sweep last so post types registered before this class loaded still get their REST filters.
		add_action( 'init', array( $this, 'register_existing_post_types' ), PHP_INT_MAX );
		add_filter( 'render_block_data', array( $this, 'allow_core_pagination' ), 10, 3 );
		add_filter( 'render_block_core/query', array( $this, 'forget_calendar_query' ), 10, 2 );
		add_filter(
			'render_block_core/query-pagination-numbers',
			array( $this, 'hide_query_pagination_numbers' ),
			10,
			3
		);
		// Priority 9, so the block supports on 10 can still hide the link or add their classes to it.
		add_filter( 'render_block', array( $this, 'render_pagination_link' ), 9, 3 );
		add_filter( 'query_loop_block_query_vars', array( $this, 'query_loop_block_query_vars' ), 10, 2 );
	}

	/**
	 * Retrieves all post types supported by the calendar.
	 *
	 * Supports the default 'post' post type alongside any post type
	 * registering 'gatherpress-event-date' support.
	 *
	 * @since 0.37.0
	 *
	 * @return string[] Array of post type slugs.
	 */
	private function get_calendar_post_types(): array {
		$event_types = get_post_types_by_support( Event::SUPPORT );

		return array_values( array_unique( array_merge( array( 'post' ), $event_types ) ) );
	}

	/**
	 * Registers the REST hooks for every calendar post type that is already registered.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function register_existing_post_types(): void {
		foreach ( $this->get_calendar_post_types() as $post_type ) {
			$this->maybe_register_rest_hooks( $post_type );
		}
	}

	/**
	 * Registers the REST query and collection hooks for a calendar post type.
	 *
	 * @since 0.37.0
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function maybe_register_rest_hooks( string $post_type ): void {
		if ( 'post' !== $post_type && ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		add_filter(
			sprintf( 'rest_%s_collection_params', $post_type ),
			array( $this, 'filter_rest_collection_params' )
		);
		// Runs after Event_Query::rest_query(), so the calendar can drop its upcoming/past filter.
		add_filter( sprintf( 'rest_%s_query', $post_type ), array( $this, 'rest_post_type_query' ), 11, 2 );

		if ( post_type_supports( $post_type, Event::SUPPORT ) ) {
			add_filter( sprintf( 'rest_prepare_%s', $post_type ), array( $this, 'add_rest_occurrences' ), 10, 3 );
		}
	}

	/**
	 * Lists an event's occurrences in the calendar editor's range, so a repeating event shows on each of them.
	 *
	 * The range's days are read in UTC and padded by the furthest UTC offset, so it holds every event-local
	 * occurrence on those days, whatever the event's timezone. The editor keeps the days it shows. Only editors
	 * get the occurrences, and only when `_fields` names them, so they stay out of the editor's stored event.
	 *
	 * An occurrence with its own title, content, excerpt, featured image, terms or meta
	 * carries them in `override`, as a row of the Event Query does, so the
	 * calendar's blocks show them in place of the event's.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Response $response The response.
	 * @param WP_Post          $post     The event.
	 * @param WP_REST_Request  $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response, with `gatherpress_occurrences` on a calendar request that asks for it.
	 */
	public function add_rest_occurrences(
		WP_REST_Response $response,
		WP_Post $post,
		WP_REST_Request $request
	): WP_REST_Response {
		$parameters = $request->get_params();
		$clause     = $this->build_rest_date_clause( $parameters, true );
		$asked      = in_array( 'gatherpress_occurrences', wp_parse_list( $parameters['_fields'] ?? '' ), true );

		if (
			! $asked
			|| empty( $parameters[ Query_Builder::CALENDAR_QUERY_PARAM ] )
			|| null === $clause
			|| ! current_user_can( 'edit_posts' )
		) {
			return $response;
		}

		$offset      = Occurrences::MAX_UTC_OFFSET_HOURS * HOUR_IN_SECONDS;
		$first       = new DateTimeImmutable( $clause['after'], new DateTimeZone( 'UTC' ) );
		$last        = new DateTimeImmutable( $clause['before'], new DateTimeZone( 'UTC' ) );
		$from        = $first->modify( sprintf( '-%d seconds', $offset ) );
		$to          = $last->modify( sprintf( '+%d seconds', $offset + 1 ) );
		$occurrences = ( new Event( $post->ID ) )->occurrences()->in_range( $from, $to );
		$statuses    = Occurrence_Status::shown_by_occurrences( $post->ID );
		$rows        = array();
		$filter      = $this->venue_filters[ $request ] ?? null;

		foreach ( $occurrences as $occurrence ) {
			// A list filtered by a venue has the event when any of its occurrences is there.
			if ( $filter && ! $filter->allows( $occurrence ) ) {
				continue;
			}

			$row = array(
				'recurrence_id' => $occurrence->recurrence_id,
				'start'         => $occurrence->start->format( 'Y-m-d H:i:s' ),
				'end'           => $occurrence->end->format( 'Y-m-d H:i:s' ),
				'is_all_day'    => $occurrence->is_all_day,
				'timezone'      => $occurrence->start->getTimezone()->getName(),
			) + array_filter( array( 'status' => $statuses[ strtolower( $occurrence->recurrence_id ) ] ?? null ) );

			$override = Occurrence_Rest_Fields::get_instance()->rest_fields(
				self::occurrence_row( $post, $occurrence ),
				$request
			);

			if ( $override ) {
				$row['override'] = $override;
			}

			$rows[] = $row;
		}

		$data                            = (array) $response->get_data();
		$data['gatherpress_occurrences'] = $rows;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * A copy of the event that carries one of its occurrences, as a row of a list of each occurrence does.
	 *
	 * @since TBD
	 *
	 * @param WP_Post    $post       The event.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return WP_Post The copy.
	 */
	protected static function occurrence_row( WP_Post $post, Occurrence $occurrence ): WP_Post {
		$row = clone $post;

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		return $row;
	}

	/**
	 * Raises the REST API per_page maximum to the calendar's query limit for calendar requests.
	 *
	 * Only the editor preview needs the higher limit, so only users who can edit posts get it.
	 * Other callers keep the core maximum of 100.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $query_params Endpoint collection parameters.
	 *
	 * @return array<string, mixed> Filtered collection parameters.
	 */
	public function filter_rest_collection_params( array $query_params ): array {
		$is_calendar = ! empty( Utility::get_http_input( INPUT_GET, Query_Builder::CALENDAR_QUERY_PARAM ) );

		if ( ! $is_calendar || ! current_user_can( 'edit_posts' ) ) {
			return $query_params;
		}

		if ( is_array( $query_params['per_page'] ?? null ) ) {
			$query_params['per_page']['maximum'] = max( 100, Query_Builder::get_posts_per_page() );
		}

		return $query_params;
	}

	/**
	 * Resolves a date string parameter from REST query parameters with a fallback key.
	 *
	 * @since 0.37.0
	 * @since TBD    Accepts only valid Y-m-d dates.
	 *
	 * @param array<string, mixed> $parameters REST parameters.
	 * @param string               $primary    Primary parameter key (e.g. 'start_date').
	 * @param string               $fallback   Fallback parameter key (e.g. 'after').
	 *
	 * @return string The date (Y-m-d), or an empty string when there is no valid one.
	 */
	private function resolve_rest_date_param( array $parameters, string $primary, string $fallback ): string {
		$value = $parameters[ $primary ] ?? $parameters[ $fallback ] ?? '';

		return Validate::date( $value ) ? $value : '';
	}

	/**
	 * Builds the date query clause for calendar REST requests.
	 *
	 * A range longer than the longest view of a calendar ends where that view would, so one
	 * request cannot list the occurrences of centuries.
	 *
	 * @since 0.37.0
	 * @since TBD    Ignores invalid dates and reversed ranges, and covers at most 12 months.
	 *
	 * @param array<string, mixed> $parameters REST parameters.
	 * @param bool                 $is_event   Whether the queried post type supports events.
	 *
	 * @return array<string, mixed>|null Date query clause array, or null if a date is missing or invalid, or the
	 *                                   range ends before it starts.
	 */
	private function build_rest_date_clause( array $parameters, bool $is_event ): ?array {
		$start_date = $this->resolve_rest_date_param( $parameters, 'start_date', 'after' );
		$end_date   = $this->resolve_rest_date_param( $parameters, 'end_date', 'before' );

		// Dates in the Y-m-d format sort as strings.
		if ( '' === $start_date || '' === $end_date || $end_date < $start_date ) {
			return null;
		}

		$utc     = new DateTimeZone( 'UTC' );
		$longest = ( new DateTimeImmutable( $start_date, $utc ) )
			->modify( sprintf( '+%d months -1 day', Date_Range::MAX_UNITS['month'] ) );
		$end     = min( new DateTimeImmutable( $end_date, $utc ), $longest );
		$clause  = array(
			'after'     => $start_date . ' 00:00:00',
			'before'    => $end->format( Date_Range::DATE_FORMAT ) . ' 23:59:59',
			'inclusive' => true,
		);

		if ( $is_event ) {
			$clause['column'] = 'datetime_start';
		}

		return $clause;
	}

	/**
	 * Filters REST queries of the calendar editor preview to its date range.
	 *
	 * Runs only for requests that carry the `gatherpress_calendar_query` marker, which the
	 * calendar editor adds. For event post types it drops the upcoming/past filter, so the
	 * calendar can show past and upcoming events of the same month.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $args    WP_Query arguments that will be used for the REST request.
	 * @param WP_REST_Request      $request Request object.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> Modified query arguments.
	 */
	public function rest_post_type_query( array $args, WP_REST_Request $request ): array {
		$parameters = $request->get_params();

		if ( empty( $parameters[ Query_Builder::CALENDAR_QUERY_PARAM ] ) ) {
			return $args;
		}

		$is_event = Query_Builder::is_event_post_type( $args['post_type'] ?? 'post' );

		if ( $is_event ) {
			unset( $args[ Query::EVENT_QUERY_PARAM ] );

			$this->venue_filters[ $request ] = $this->venue_filter( $args, $request );
		}

		$date_clause = $this->build_rest_date_clause( $parameters, $is_event );

		if ( null !== $date_clause ) {
			$date_query         = is_array( $args['date_query'] ?? null ) ? $args['date_query'] : array();
			$date_query[0]      = $date_clause;
			$args['date_query'] = $date_query;
		}

		return $args;
	}

	/**
	 * The venues an editor's calendar request is filtered by.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args    The request's WP_Query arguments.
	 * @param WP_REST_Request      $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return Venue_Filter The filter.
	 */
	protected function venue_filter( array $args, WP_REST_Request $request ): Venue_Filter {
		$query  = new WP_Query();
		$source = null;

		if ( $request->get_param( 'shadow_filter' ) ) {
			foreach ( array( 'gatherpress_shadow_source_post_id', 'gatherpress_shadow_source_post_type' ) as $key ) {
				$query->set( $key, $request->get_param( $key ) );
			}

			$source = Shadow_Source::get_instance()->resolve_post_from_query_context( $query );
		}

		// `Event\Query` adds this clause only as the query runs.
		if ( $source ) {
			$clauses   = (array) ( $args['tax_query'] ?? array() );
			$clauses[] = Shadow_Source::get_instance()->build_tax_query_clause( $source );

			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Only parsed here, not run.
			$args['tax_query'] = $clauses;
		}

		$vars = $query->fill_query_vars( $args );
		$query->parse_tax_query( $vars );

		return new Venue_Filter( $query );
	}

	/**
	 * Checks whether a block context belongs to a Query block that contains a calendar.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $context Block context.
	 *
	 * @return bool True for a calendar query.
	 */
	private function is_calendar_query_context( array $context ): bool {
		return null !== $this->get_calendar_query( $context );
	}

	/**
	 * Gets the query, with its date range, of the calendar's Query block that a block context belongs to.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $context Block context.
	 *
	 * @return array<string, mixed>|null The query, or null outside a calendar query.
	 */
	private function get_calendar_query( array $context ): ?array {
		$query = $context['query'] ?? null;

		if ( is_array( $query ) && ! empty( $query[ Query_Builder::CALENDAR_QUERY_PARAM ] ) ) {
			return $query;
		}

		$query_id = $context['queryId'] ?? null;

		$queries = is_numeric( $query_id ) ? ( $this->calendar_queries[ (int) $query_id ] ?? array() ) : array();
		$query   = end( $queries );

		return is_array( $query ) ? $query : null;
	}

	/**
	 * Adds the date range of its calendar to a Query block that contains one.
	 *
	 * The range starts from the date a Previous or Next link asked for, or else moves by the page.
	 *
	 * @since 0.37.0
	 * @since 0.37.3 Starts from the requested date, and adds the dates of the Previous and Next links. The Next link
	 *               stops where no later date range has anything to show.
	 *
	 * @param array<string, mixed> $parsed_block Parsed query block data.
	 * @param WP_Block|null        $parent_block Parent block instance.
	 *
	 * @return array<string, mixed> Updated block data.
	 */
	private function paginate_query_block( array $parsed_block, ?WP_Block $parent_block ): array {
		$inner_blocks = is_array( $parsed_block['innerBlocks'] ?? null ) ? $parsed_block['innerBlocks'] : array();
		$calendar     = Utility::find_block( $inner_blocks, Calendar::BLOCK_NAME, true );
		$attrs        = $parsed_block['attrs'] ?? null;

		if ( null === $calendar || ! is_array( $attrs ) || ! is_array( $attrs['query'] ?? null ) ) {
			return $parsed_block;
		}

		$query_id = $attrs['queryId'] ?? null;
		$range    = Date_Range::from_attributes(
			is_array( $calendar['attrs'] ?? null ) ? $calendar['attrs'] : array(),
			Query_Builder::get_requested_page( $query_id ),
			$parent_block,
			Query_Builder::get_requested_date( $query_id )
		);

		// Past the limit a calendar shows repeating events to, a Next link with nothing after it would lead nowhere.
		// The calendar's own query decides, so its post status and its other filters count.
		$block          = new WP_Block( $calendar );
		$block->context = array(
			'query'   => $attrs['query'],
			'queryId' => $query_id,
		);
		$continues      = Projection::continues_after( $range, ( new Query_Builder( $block, $range ) )->get_args() );
		$next           = $continues ? $range->get_adjacent_date( 1 ) : null;

		$attrs['query'][ Query_Builder::CALENDAR_QUERY_PARAM ]      = true;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_VIEW_TYPE ]  = $range->view_type;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_START_DATE ] = $range->start_date;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_END_DATE ]   = $range->end_date;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_HEADING ]    = $range->heading;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_PREVIOUS ]   = $range->get_adjacent_date( -1 );
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_NEXT ]       = $next;
		$parsed_block['attrs']                                      = $attrs;

		return $parsed_block;
	}

	/**
	 * Records the query of a Query block that starts to render, or null if it has no calendar.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $parsed_block Parsed query block data, with the calendar marker.
	 *
	 * @return void
	 */
	private function remember_query_block( array $parsed_block ): void {
		$attrs    = is_array( $parsed_block['attrs'] ?? null ) ? $parsed_block['attrs'] : array();
		$query    = $attrs['query'] ?? null;
		$query_id = $attrs['queryId'] ?? null;

		if ( ! is_numeric( $query_id ) ) {
			return;
		}

		$this->calendar_queries[ (int) $query_id ][] =
			is_array( $query ) && ! empty( $query[ Query_Builder::CALENDAR_QUERY_PARAM ] ) ? $query : null;
	}

	/**
	 * Gives a calendar block the date range of its parent Query block.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $parsed_block Parsed calendar block data.
	 * @param WP_Block|null        $parent_block Parent block instance.
	 *
	 * @return array<string, mixed> Updated block data.
	 */
	private function paginate_calendar_block( array $parsed_block, ?WP_Block $parent_block ): array {
		$query      = $parent_block instanceof WP_Block ? ( $parent_block->attributes['query'] ?? null ) : null;
		$start_date = is_array( $query ) ? ( $query[ Query_Builder::CALENDAR_QUERY_START_DATE ] ?? null ) : null;

		if ( ! is_array( $query ) || ! is_string( $start_date ) ) {
			return $parsed_block;
		}

		$attrs     = is_array( $parsed_block['attrs'] ?? null ) ? $parsed_block['attrs'] : array();
		$view_type = $query[ Query_Builder::CALENDAR_QUERY_VIEW_TYPE ] ?? $attrs['viewType'] ?? 'month';

		$attrs['selectedDate'] = $start_date;
		$attrs['viewType']     = is_string( $view_type ) ? $view_type : 'month';
		$parsed_block['attrs'] = $attrs;

		return $parsed_block;
	}

	/**
	 * Dynamically set date range and attributes based on core pagination query vars.
	 *
	 * @since 0.37.0
	 * @since 0.37.3 Leaves the Previous Page and Next Page blocks to `render_pagination_link()`.
	 *
	 * @param array<string, mixed> $parsed_block The parsed block data.
	 * @param array<string, mixed> $source_block The original block data.
	 * @param WP_Block|null        $parent_block The parent block instance (if any).
	 *
	 * @return array<string, mixed> The updated parsed block data.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $source_block is required by the render_block_data signature.
	 */
	public function allow_core_pagination(
		array $parsed_block,
		array $source_block,
		?WP_Block $parent_block = null
	): array {
		$block_name = $parsed_block['blockName'] ?? '';

		if ( 'core/query' === $block_name ) {
			$parsed_block = $this->paginate_query_block( $parsed_block, $parent_block );
			$this->remember_query_block( $parsed_block );

			return $parsed_block;
		}

		if ( 'gatherpress/calendar' === $block_name ) {
			return $this->paginate_calendar_block( $parsed_block, $parent_block );
		}

		return $parsed_block;
	}

	/**
	 * Forgets the query of a Query block when that block has rendered.
	 *
	 * The pagination blocks render inside the Query block, so they still find its query.
	 * A later Query block with the same queryId, for example in the content of another post,
	 * is not a calendar query.
	 *
	 * @since 0.37.0
	 * @since 0.37.3 Forgets the query of any Query block, so the Query block around it is found again.
	 *
	 * @param string               $block_content The rendered Query block.
	 * @param array<string, mixed> $parsed_block  The parsed Query block.
	 *
	 * @return string The rendered Query block, unchanged.
	 */
	public function forget_calendar_query( string $block_content, array $parsed_block ): string {
		$attrs    = is_array( $parsed_block['attrs'] ?? null ) ? $parsed_block['attrs'] : array();
		$query_id = $attrs['queryId'] ?? null;

		if ( ! is_numeric( $query_id ) || empty( $this->calendar_queries[ (int) $query_id ] ) ) {
			return $block_content;
		}

		array_pop( $this->calendar_queries[ (int) $query_id ] );

		if ( empty( $this->calendar_queries[ (int) $query_id ] ) ) {
			unset( $this->calendar_queries[ (int) $query_id ] );
		}

		return $block_content;
	}

	/**
	 * Hides the Page Numbers block of a calendar query.
	 *
	 * A calendar pages by date range, so page numbers of posts mean nothing there. The other
	 * pagination blocks do not change.
	 *
	 * @since 0.37.0
	 *
	 * @param string               $block_content The rendered Page Numbers block.
	 * @param array<string, mixed> $parsed_block  The parsed Page Numbers block.
	 * @param WP_Block             $instance      The Page Numbers block instance.
	 *
	 * @return string An empty string in a calendar query, otherwise the block unchanged.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $parsed_block is required by the filter signature.
	 */
	public function hide_query_pagination_numbers(
		string $block_content,
		array $parsed_block,
		WP_Block $instance
	): string {
		return $this->is_calendar_query_context( $instance->context ) ? '' : $block_content;
	}

	/**
	 * Links the Previous Page and Next Page blocks of a calendar query to the date ranges before and after.
	 *
	 * Core links them by page number, and shows no Previous Page link on the first page. A calendar
	 * moves by date range, so each link carries the date its range starts from, in both directions,
	 * and the page parameter is dropped.
	 *
	 * @since 0.37.3
	 *
	 * @param string               $block_content The rendered block.
	 * @param array<string, mixed> $parsed_block  The parsed block.
	 * @param WP_Block             $instance      The block instance.
	 *
	 * @return string The link to the date range before or after in a calendar query, or no link past
	 *                year 9999 or before year 1. Otherwise the block unchanged.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $parsed_block is required by the filter signature.
	 */
	public function render_pagination_link(
		string $block_content,
		array $parsed_block,
		WP_Block $instance
	): string {
		$is_next = 'core/query-pagination-next' === $instance->name;

		if ( ! $is_next && 'core/query-pagination-previous' !== $instance->name ) {
			return $block_content;
		}

		$query = $this->get_calendar_query( $instance->context );
		$key   = $is_next ? Query_Builder::CALENDAR_QUERY_NEXT : Query_Builder::CALENDAR_QUERY_PREVIOUS;

		if ( null === $query || ! array_key_exists( $key, $query ) ) {
			return $block_content;
		}

		$date = $query[ $key ];

		if ( ! is_string( $date ) ) {
			return '';
		}

		$query_id = $instance->context['queryId'] ?? null;
		$url      = add_query_arg(
			Query_Builder::get_url_key( $query_id, 'date' ),
			$date,
			remove_query_arg( Query_Builder::get_url_key( $query_id, 'page' ) )
		);

		list( $attributes, $label ) = self::pagination_label( $instance, $is_next );

		return self::enhance_pagination_link(
			sprintf( '<a href="%1$s" %2$s>%3$s</a>', esc_url( $url ), $attributes, $label ),
			$instance,
			$is_next
		);
	}

	/**
	 * Marks the queries of the blocks inside a calendar's Query block as calendar queries.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $query WP_Query arguments.
	 * @param WP_Block             $block Block instance.
	 *
	 * @return array<string, mixed>
	 */
	public function query_loop_block_query_vars( array $query, WP_Block $block ): array {
		if ( ! $this->is_calendar_query_context( $block->context ) ) {
			return $query;
		}

		$block_query = is_array( $block->context['query'] ?? null ) ? $block->context['query'] : array();
		$query_args  = array( Query_Builder::CALENDAR_QUERY_PARAM => true );

		/** This filter is documented in includes/core/classes/blocks/class-event-query.php */
		$filtered_query_args = apply_filters( 'gatherpress_query_loop_vars', $query_args, $block_query, false );

		return array_merge( $query, is_array( $filtered_query_args ) ? $filtered_query_args : $query_args );
	}

	/**
	 * Builds the wrapper attributes and the label of a Previous Page or Next Page link, as core does.
	 *
	 * @since 0.37.3
	 *
	 * @param WP_Block $block   The Previous Page or Next Page block.
	 * @param bool     $is_next Whether it is the Next Page block.
	 *
	 * @return array{0: string, 1: string} The wrapper attributes and the label.
	 */
	private static function pagination_label( WP_Block $block, bool $is_next ): array {
		$label = $block->attributes['label'] ?? '';
		$text  = is_string( $label ) && ! empty( $label )
			? esc_html( $label )
			: ( $is_next ? __( 'Next Page', 'default' ) : __( 'Previous Page', 'default' ) );
		$shown = (bool) ( $block->context['showLabel'] ?? true ) ? $text : '';
		$arrow = (string) get_query_pagination_arrow( $block, $is_next );

		// The block's supports read the block being rendered, which a render filter runs after.
		$rendering                          = WP_Block_Supports::$block_to_render;
		WP_Block_Supports::$block_to_render = $block->parsed_block;
		$attributes                         = get_block_wrapper_attributes();
		WP_Block_Supports::$block_to_render = $rendering;

		if ( '' === $shown ) {
			$attributes .= ' aria-label="' . esc_attr( $text ) . '"';
		}

		return array( $attributes, $is_next ? $shown . $arrow : $arrow . $shown );
	}

	/**
	 * Lets core's Query block load a Previous Page or Next Page link without a page reload.
	 *
	 * @since 0.37.3
	 *
	 * @param string   $link    The link.
	 * @param WP_Block $block   The Previous Page or Next Page block.
	 * @param bool     $is_next Whether it is the Next Page block.
	 *
	 * @return string The link, with the attributes of core's enhanced pagination when the Query block uses it.
	 */
	private static function enhance_pagination_link( string $link, WP_Block $block, bool $is_next ): string {
		if ( empty( $block->context['enhancedPagination'] ) ) {
			return $link;
		}

		$processor = new WP_HTML_Tag_Processor( $link );
		$processor->next_tag();
		$processor->set_attribute( 'data-wp-key', $is_next ? 'query-pagination-next' : 'query-pagination-previous' );
		$processor->set_attribute( 'data-wp-on--click', 'core/query::actions.navigate' );
		$processor->set_attribute( 'data-wp-on--mouseenter', 'core/query::actions.prefetch' );
		$processor->set_attribute( 'data-wp-watch', 'core/query::callbacks.prefetch' );

		return $processor->get_updated_html();
	}
}
