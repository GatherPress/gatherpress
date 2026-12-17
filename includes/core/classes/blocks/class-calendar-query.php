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
use Exception;
use GatherPress\Core\Calendar\Date_Range;
use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Rest_Fields;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrences;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Block;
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
	 * Number of pages the Previous Page and Next Page blocks of a calendar query can link to.
	 *
	 * A calendar pages by date range, so the number of posts does not limit its pages.
	 *
	 * @since 0.37.0
	 * @var int
	 */
	const MAX_PAGINATION_PAGES = 200;

	/**
	 * The queryId of each Query block that contains a calendar, seen during this render pass.
	 *
	 * Recorded in `allow_core_pagination()`, where the parsed Query block shows whether it holds
	 * a calendar. The pagination blocks of a Query block nested in another block, such as a Group,
	 * get their context from attributes that WordPress read before `render_block_data` ran, so
	 * their `query` context has no calendar marker. Their `queryId` context still matches.
	 *
	 * Removed in `forget_calendar_query()` when the Query block has rendered, because a queryId is
	 * unique only inside one post. An archive that shows the content of several posts can repeat it.
	 *
	 * @since 0.37.0
	 * @var array<int, true>
	 */
	protected array $calendar_query_ids = array();

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.37.0
	 */
	protected function __construct() {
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
			add_filter( sprintf( 'rest_prepare_%s', $post_type ), array( $this, 'add_rest_dates' ), 10, 3 );
		}
	}

	/**
	 * Lists an event's dates in the calendar editor's range, so a repeating event shows on each of them.
	 *
	 * The range's days are read in UTC and padded by the furthest UTC offset, so it holds every event-local
	 * date on those days, whatever the event's timezone. The editor keeps the days it shows. Only editors
	 * get the dates, and only when `_fields` names them, so they stay out of the editor's stored event.
	 *
	 * A date with its own title, content, excerpt, featured image, terms or meta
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
	 * @return WP_REST_Response The response, with `gatherpress_dates` on a calendar request that asks for it.
	 */
	public function add_rest_dates(
		WP_REST_Response $response,
		WP_Post $post,
		WP_REST_Request $request
	): WP_REST_Response {
		$parameters = $request->get_params();
		$clause     = $this->build_rest_date_clause( $parameters, true );
		$asked      = in_array( 'gatherpress_dates', wp_parse_list( $parameters['_fields'] ?? '' ), true );

		if (
			! $asked
			|| empty( $parameters[ Query_Builder::CALENDAR_QUERY_PARAM ] )
			|| null === $clause
			|| ! current_user_can( 'edit_posts' )
		) {
			return $response;
		}

		$offset = Occurrences::MAX_UTC_OFFSET_HOURS * HOUR_IN_SECONDS;

		try {
			$first = new DateTimeImmutable( $clause['after'], new DateTimeZone( 'UTC' ) );
			$last  = new DateTimeImmutable( $clause['before'], new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return $response;
		}

		$from        = $first->modify( sprintf( '-%d seconds', $offset ) );
		$to          = $last->modify( sprintf( '+%d seconds', $offset + 1 ) );
		$occurrences = ( new Event( $post->ID ) )->occurrences()->in_range( $from, $to );
		$dates       = array();

		foreach ( $occurrences as $occurrence ) {
			$date = array(
				'recurrence_id' => $occurrence->recurrence_id,
				'start'         => $occurrence->start->format( 'Y-m-d H:i:s' ),
				'end'           => $occurrence->end->format( 'Y-m-d H:i:s' ),
				'is_all_day'    => $occurrence->is_all_day,
				'timezone'      => $occurrence->start->getTimezone()->getName(),
			);

			$override = Date_Rest_Fields::get_instance()->rest_fields( self::date_row( $post, $occurrence ), $request );

			if ( $override ) {
				$date['override'] = $override;
			}

			$dates[] = $date;
		}

		$data                      = (array) $response->get_data();
		$data['gatherpress_dates'] = $dates;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * A copy of the event that carries one of its dates, as a row of a list of each date does.
	 *
	 * @since TBD
	 *
	 * @param WP_Post    $post       The event.
	 * @param Occurrence $occurrence The date.
	 *
	 * @return WP_Post The copy.
	 */
	protected static function date_row( WP_Post $post, Occurrence $occurrence ): WP_Post {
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
	 *
	 * @param array<string, mixed> $parameters REST parameters.
	 * @param string               $primary    Primary parameter key (e.g. 'start_date').
	 * @param string               $fallback   Fallback parameter key (e.g. 'after').
	 *
	 * @return string Sanitized date string or empty string.
	 */
	private function resolve_rest_date_param( array $parameters, string $primary, string $fallback ): string {
		$value = $parameters[ $primary ] ?? $parameters[ $fallback ] ?? '';

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Builds the date query clause for calendar REST requests.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $parameters REST parameters.
	 * @param bool                 $is_event   Whether the queried post type supports events.
	 *
	 * @return array<string, mixed>|null Date query clause array or null if dates are missing.
	 */
	private function build_rest_date_clause( array $parameters, bool $is_event ): ?array {
		$start_date = $this->resolve_rest_date_param( $parameters, 'start_date', 'after' );
		$end_date   = $this->resolve_rest_date_param( $parameters, 'end_date', 'before' );

		if ( '' === $start_date || '' === $end_date ) {
			return null;
		}

		$clause = array(
			'after'     => $start_date . ' 00:00:00',
			'before'    => $end_date . ' 23:59:59',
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
	 * Checks whether a block context belongs to a Query block that contains a calendar.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $context Block context.
	 *
	 * @return bool True for a calendar query.
	 */
	private function is_calendar_query_context( array $context ): bool {
		$query = $context['query'] ?? null;

		if ( is_array( $query ) && ! empty( $query[ Query_Builder::CALENDAR_QUERY_PARAM ] ) ) {
			return true;
		}

		$query_id = $context['queryId'] ?? null;

		return is_numeric( $query_id ) && isset( $this->calendar_query_ids[ (int) $query_id ] );
	}

	/**
	 * Adds the date range of its calendar to a Query block that contains one.
	 *
	 * @since 0.37.0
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

		if ( is_numeric( $query_id ) ) {
			$this->calendar_query_ids[ (int) $query_id ] = true;
		}

		$page  = Query_Builder::get_requested_page( $query_id );
		$range = Date_Range::from_attributes(
			is_array( $calendar['attrs'] ?? null ) ? $calendar['attrs'] : array(),
			$page,
			$parent_block
		);

		$attrs['query'][ Query_Builder::CALENDAR_QUERY_PARAM ]      = true;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_VIEW_TYPE ]  = $range->view_type;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_START_DATE ] = $range->start_date;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_END_DATE ]   = $range->end_date;
		$attrs['query'][ Query_Builder::CALENDAR_QUERY_HEADING ]    = $range->heading;
		$parsed_block['attrs']                                      = $attrs;

		return $parsed_block;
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
			return $this->paginate_query_block( $parsed_block, $parent_block );
		}

		if ( 'gatherpress/calendar' === $block_name ) {
			return $this->paginate_calendar_block( $parsed_block, $parent_block );
		}

		// The Previous Page and Next Page blocks run a query to decide whether they have a link.
		// Since WordPress 6.8, Previous Page links only up to the last page of posts of that query.
		if (
			in_array( $block_name, array( 'core/query-pagination-previous', 'core/query-pagination-next' ), true ) &&
			$parent_block instanceof WP_Block &&
			$this->is_calendar_query_context( $parent_block->context )
		) {
			add_filter( 'the_posts', array( $this, 'force_pagination_max_pages' ), 10, 2 );
		}

		return $parsed_block;
	}

	/**
	 * Forgets the queryId of a calendar Query block when that block has rendered.
	 *
	 * The pagination blocks render inside the Query block, so they still find the queryId.
	 * A later Query block with the same queryId, for example in the content of another post,
	 * is not a calendar query.
	 *
	 * @since 0.37.0
	 *
	 * @param string               $block_content The rendered Query block.
	 * @param array<string, mixed> $parsed_block  The parsed Query block, with the calendar marker.
	 *
	 * @return string The rendered Query block, unchanged.
	 */
	public function forget_calendar_query( string $block_content, array $parsed_block ): string {
		$attrs    = is_array( $parsed_block['attrs'] ?? null ) ? $parsed_block['attrs'] : array();
		$query    = $attrs['query'] ?? null;
		$query_id = $attrs['queryId'] ?? null;

		if (
			is_array( $query ) &&
			! empty( $query[ Query_Builder::CALENDAR_QUERY_PARAM ] ) &&
			is_numeric( $query_id )
		) {
			unset( $this->calendar_query_ids[ (int) $query_id ] );
		}

		return $block_content;
	}

	/**
	 * Lets the Previous Page and Next Page blocks of a calendar query link to the date ranges
	 * before and after.
	 *
	 * Runs once, on the first query after a calendar's Previous Page or Next Page block
	 * registered it, which is the query of that block.
	 *
	 * @since 0.37.0
	 *
	 * @param array<WP_Post|int> $posts Array of post objects or IDs.
	 * @param WP_Query           $query The WP_Query instance.
	 *
	 * @return array<WP_Post|int> Array of post objects or IDs.
	 */
	public function force_pagination_max_pages( array $posts, WP_Query $query ): array {
		remove_filter( 'the_posts', array( $this, 'force_pagination_max_pages' ) );

		if ( ! empty( $query->query[ Query_Builder::CALENDAR_QUERY_PARAM ] ) ) {
			$query->max_num_pages = self::MAX_PAGINATION_PAGES;
		}

		return $posts;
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
}
