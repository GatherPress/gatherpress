<?php
/**
 * The "Event Query" class manages the core-block-variation,
 * it mainly prepares the output of the block.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Fields as Occurrence_Rest_Fields;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Traits\Singleton;
use WP_Block;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class responsible for managing the "Event Query" block,
 * which is a block-variation of 'core/query'.
 *
 * @since 0.33.0
 */
final class Event_Query {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Constant representing the Block Name
	 *
	 * This is not namespaced by purpose.
	 * It's mainly used as a CSS class.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress-event-query';

	/**
	 * Resolved event-query type ('upcoming', 'past' or 'all') keyed by the
	 * `queryId` of each event-query block seen during the render pass.
	 *
	 * Populated in `pre_render_block`, where the block's `namespace` attribute
	 * confirms it is one of ours, and consumed in `query_loop_block_query_vars`,
	 * which only sees the descendant (post-template / pagination) block context
	 * and therefore cannot tell our blocks from a sibling plain Query Loop. The
	 * map lets the front-end filter scope strictly to the blocks we registered
	 * and fall back to the same 'upcoming' default the REST collection params
	 * apply, so a block whose saved query predates the `gatherpress_event_query`
	 * attribute still scopes to upcoming events on the front end instead of
	 * listing every event (#1806).
	 *
	 * @since 0.34.0
	 * @var array<int, string>
	 */
	protected array $event_query_types = array();

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.33.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds filters to handle rendering & REST requests for the block.
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter(
			'pre_render_block',
			array( $this, 'pre_render_block' ),
			10,
			2
		);
		add_action( 'registered_post_type', array( $this, 'maybe_register_event_date_rest_hooks' ) );
		// Sweep last so post types registered before our listener was
		// added still get their REST filters installed (#1608).
		add_action( 'init', array( $this, 'register_existing_event_date_post_types' ), PHP_INT_MAX );

		// Integrate with Advanced Query Loop plugin to pass event query params through.
		add_filter(
			'aql_query_vars',
			array( $this, 'aql_query_vars' ),
			10,
			2
		);
	}

	/**
	 * Register REST hooks for every event-date-supporting post type that's
	 * already in the registry by the time we run.
	 *
	 * Companion to the `registered_post_type` listener — that one catches
	 * post types registered AFTER `Event_Query` is instantiated, this one
	 * catches the ones registered BEFORE. Idempotent: `add_filter` is a
	 * no-op when the same callback is already registered.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_existing_event_date_post_types(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$this->maybe_register_event_date_rest_hooks( $post_type );
		}
	}

	/**
	 * Register REST hooks when a post type declares gatherpress-event-date support.
	 *
	 * Event post types get the event-specific collection params.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function maybe_register_event_date_rest_hooks( string $post_type ): void {
		if ( ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		add_filter(
			sprintf( 'rest_%s_query', $post_type ),
			array( $this, 'rest_query' ),
			10,
			2
		);
		add_filter(
			sprintf( 'rest_%s_collection_params', $post_type ),
			array( $this, 'rest_collection_params' )
		);
		add_filter( sprintf( 'rest_prepare_%s', $post_type ), array( $this, 'rest_prepare_occurrence' ), 10, 3 );
	}

	/**
	 * Adds the occurrence a row of a list of each occurrence stands for, so the editor's Event Query can show it.
	 *
	 * When the occurrence has its own title, content, excerpt, featured image, terms
	 * or meta, they come in `override`, which the editor's blocks show in place
	 * of the event's, and an edit response's own fields stay the event's. A
	 * request whose `_fields` leaves out `override` doesn't render them.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Response     $response The response.
	 * @param WP_Post              $post     The event, with its row's occurrence when the list has one per occurrence.
	 * @param WP_REST_Request|null $request  The request, for what a protected event hides.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return WP_REST_Response The response, with `gatherpress_occurrence` for a dated row.
	 */
	public function rest_prepare_occurrence(
		WP_REST_Response $response,
		WP_Post $post,
		?WP_REST_Request $request = null
	): WP_REST_Response {
		$occurrence = Current_Occurrence::from_post( $post );

		if ( null === $occurrence ) {
			return $response;
		}

		$data                           = (array) $response->get_data();
		$data['gatherpress_occurrence'] = array(
			'recurrence_id' => $occurrence['recurrence_id'],
			'start'         => $occurrence['datetime_start'],
			'end'           => $occurrence['datetime_end'],
			'is_all_day'    => Current_Occurrence::is_all_day_recurrence_id( $occurrence['recurrence_id'] ),
			'timezone'      => $occurrence['timezone'],
		);

		$overrides = Occurrence_Overrides::get_instance();
		$status    = Occurrence_Status::own( $overrides->current( $post ) );

		if ( '' !== $status ) {
			$data['gatherpress_occurrence']['status'] = $status;
		}

		$fields = $request ? wp_parse_list( $request['_fields'] ?? '' ) : array();
		// Rendering an occurrence's content runs its blocks, so only for a request that asks for its values.
		$override = ! $fields || rest_is_field_included( 'gatherpress_occurrence.override', $fields )
			? Occurrence_Rest_Fields::get_instance()->rest_fields( $post, $request )
			: array();

		if ( $override ) {
			$data['gatherpress_occurrence']['override'] = $override;
		}

		// The editor's record of the event is the event's own, so another occurrence's values don't show on this one.
		if (
			$request
			&& 'edit' === $request['context']
			&& ( $override || $overrides->current( $post ) || '' !== $overrides->own_title( $post ) )
		) {
			$data = array_merge( $data, Occurrence_Rest_Fields::get_instance()->own_rest_fields( $post, $request ) );
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Allows render_block() to be short-circuited, by returning a non-null value.
	 *
	 * Updates the query on the front end based on custom query attributes.
	 *
	 * @since 0.33.0
	 *
	 * @param string|null          $pre_render   The pre-rendered content. Default null.
	 * @param array<string, mixed> $parsed_block The block being rendered.
	 *
	 * @return string|null The pre-rendered content. Default null.
	 */
	public function pre_render_block( ?string $pre_render, array $parsed_block ): ?string {
		// Bail unless this is our event query block, verified via the namespace attribute.
		if (
			! isset( $parsed_block['attrs']['namespace'] ) ||
			self::BLOCK_NAME !== $parsed_block['attrs']['namespace']
		) {
			return $pre_render;
		}

		if (
			isset( $parsed_block['attrs']['query']['inherit'] ) &&
			true === $parsed_block['attrs']['query']['inherit']
		) {
			global $wp_query;

			$block_query = $parsed_block['attrs']['query'];
			$query_args  = $wp_query->query_vars;

			// Override only what the block sets. A block saved without these
			// keys (hand-written template markup, say) keeps the main query's
			// value instead of warning and resetting it to null.
			$block_query_vars = array(
				'perPage' => 'posts_per_page',
				'order'   => 'order',
				'orderBy' => 'orderby',
			);

			foreach ( $block_query_vars as $block_key => $query_var ) {
				if ( isset( $block_query[ $block_key ] ) ) {
					$query_args[ $query_var ] = $block_query[ $block_key ];
				}
			}

			/**
			 * Filters the WP_Query arguments GatherPress builds for a Query Loop.
			 *
			 * Use it to change what an event, shadow-source or calendar Query
			 * Loop lists, on the front end and in the editor preview.
			 *
			 * @since 0.33.0
			 * @since 0.37.0 Renamed from `gatherpress_query_vars`. Also runs for Query
			 *               Loops of shadow-source posts, such as venues, where
			 *               `$query_args` can carry `gatherpress_has_events_filter` and
			 *               `gatherpress_upcoming_events_only`.
			 *
			 * @param array<string, mixed> $query_args  Arguments to be passed to WP_Query.
			 * @param array<string, mixed> $block_query The block's query attribute, or the
			 *                                          REST request params in the editor.
			 * @param bool                 $inherited   Whether the Query Loop inherits the main query.
			 *
			 * @return array<string, mixed> Arguments to be passed to WP_Query.
			 */
			$filtered_query_args = apply_filters(
				'gatherpress_query_loop_vars',
				$query_args,
				$parsed_block['attrs']['query'],
				true,
			);
			// "Hijack the global query. It's a hack, but it works." Ryan Welcher.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_query = new WP_Query( $filtered_query_args );
		} else {
			// Record this query's event type, defaulting to 'upcoming' to
			// match the REST collection params when the block omits it (#1806).
			$query_id                             = $parsed_block['attrs']['queryId'] ?? 0;
			$this->event_query_types[ $query_id ] =
				$parsed_block['attrs']['query']['gatherpress_event_query'] ?? 'upcoming';

			add_filter(
				'query_loop_block_query_vars',
				array( $this, 'query_loop_block_query_vars' ),
				10,
				2
			);
		}

		return $pre_render;
	}

	/**
	 * Returns an array with Post IDs that should be excluded from the Query.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $attributes Event Query block attributes.
	 *
	 * @return int[] Array of post IDs to exclude.
	 */
	protected function get_exclude_ids( array $attributes ): array {
		$exclude_ids = array();

		// Exclude Current Post.
		if ( isset( $attributes['exclude_current'] ) && boolval( $attributes['exclude_current'] ) ) {
			$exclude_id = (int) $attributes['exclude_current'];

			$current_id = is_singular() ? get_queried_object_id() : 0;

			// The saved ID is only a fallback for "current". Copying the block, or
			// the event around it, keeps the ID of the event it came from, so an
			// event's own page always excludes that event. Inside a block template
			// the saved value is the template identifier (e.g.
			// "twentytwentyfive//single-gatherpress_event"), which casts to 0, so
			// any singular page resolves to its own post there (#1753).
			if (
				$current_id > 0
				&& (
					$exclude_id <= 0
					|| post_type_supports( (string) get_post_type( $current_id ), 'gatherpress-event-date' )
				)
			) {
				$exclude_id = $current_id;
			}

			if ( $exclude_id > 0 ) {
				array_push( $exclude_ids, $exclude_id );
			}
		}

		return $exclude_ids;
	}

	/**
	 * Builds a date query from the block's date range settings.
	 *
	 * Presets are worked out from the current date in the site timezone each
	 * time the query runs, so "Next month" always means the month after today
	 * rather than the month after the block was saved. They resolve to a year
	 * and month instead of relative strings like "first day of next month",
	 * which keep the current time of day.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed>   $params Block query attributes or REST request params.
	 * @param DateTimeImmutable|null $now    The current date in the site timezone. Defaults to now.
	 *
	 * @return array<string, int|string|bool> A `date_query` clause, or an empty array when no range is set.
	 */
	public function get_date_query( array $params, ?DateTimeImmutable $now = null ): array {
		$now  = $now ?? current_datetime();
		$next = $now->modify( 'first day of next month' );

		return match ( $params['gatherpress_date_range'] ?? '' ) {
			'this_month' => array(
				'year'     => (int) $now->format( 'Y' ),
				'monthnum' => (int) $now->format( 'n' ),
			),
			'next_month' => array(
				'year'     => (int) $next->format( 'Y' ),
				'monthnum' => (int) $next->format( 'n' ),
			),
			'this_year'  => array( 'year' => (int) $now->format( 'Y' ) ),
			'last_year'  => array( 'year' => (int) $now->format( 'Y' ) - 1 ),
			'custom'     => $this->get_custom_date_query( $params ),
			default      => array(),
		};
	}

	/**
	 * Builds a date query from the block's custom start and end dates.
	 *
	 * Both dates are optional and both are kept in the range. A value that is
	 * not a real `Y-m-d` date is ignored, so a broken end date leaves the
	 * range open ended rather than matching nothing, and dates given in the
	 * wrong order are swapped.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $params Block query attributes or REST request params.
	 *
	 * @return array<string, string|bool> A `date_query` clause, or an empty array when neither date is valid.
	 */
	protected function get_custom_date_query( array $params ): array {
		$date_query = array();
		$bounds     = array(
			'after'  => 'gatherpress_date_after',
			'before' => 'gatherpress_date_before',
		);

		foreach ( $bounds as $arg => $key ) {
			$value = $params[ $key ] ?? '';

			// Checking the shape first also keeps a null byte from reaching
			// createFromFormat(), which throws on one since PHP 8.0.21.
			$date = is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value )
				? DateTimeImmutable::createFromFormat( '!Y-m-d', $value )
				: false;

			// The round trip rejects overflowing dates such as 2026-02-31.
			if ( false !== $date && $date->format( 'Y-m-d' ) === $value ) {
				$date_query[ $arg ] = $value;
			}
		}

		// A start after the end would match nothing, so read it as the range the
		// editor meant. Y-m-d strings compare in date order.
		if ( isset( $date_query['after'], $date_query['before'] ) && $date_query['after'] > $date_query['before'] ) {
			list( $date_query['after'], $date_query['before'] ) = array( $date_query['before'], $date_query['after'] );
		}

		if ( ! empty( $date_query ) ) {
			$date_query['inclusive'] = true;
		}

		return $date_query;
	}

	/**
	 * Filters the arguments which will be passed to `WP_Query` for the Query Loop Block.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $query Array containing parameters for <code>WP_Query</code> as parsed by the
	 *                                    block context.
	 * @param WP_Block             $block Block instance.
	 *
	 * @return array<string, mixed> Array containing parameters for <code>WP_Query</code> as parsed by the block
	 *                              context.
	 */
	public function query_loop_block_query_vars( array $query, WP_Block $block ): array {
		// Retrieve the query from the passed block context.
		$block_query = $block->context['query'];

		if ( ! is_array( $block_query ) ) {
			return $query;
		}

		// Resolve the effective post type from the block context. Event-specific
		// vars below only flow when the loop is unambiguously an event loop
		// (supports event dates), and activity vars only when it lists
		// shadow-source posts, such as venues.
		$requested_post_type = ! empty( $block_query['postType'] )
			? (string) $block_query['postType']
			: '';

		$query_event_supports  = '' === $requested_post_type
			|| post_type_supports( $requested_post_type, Event::SUPPORT );
		$query_shadow_supports = '' !== $requested_post_type
			&& post_type_supports( $requested_post_type, Shadow_Source::SUPPORT );

		// Prefer the event type recorded in pre_render_block, then one set
		// directly on the block query. The 'upcoming' fallback matches the
		// REST collection params default (#1806) and is only read by the
		// event branch below.
		$query_id = $block->context['queryId'] ?? 0;

		$is_event_loop = array_key_exists( $query_id, $this->event_query_types )
			|| isset( $block_query['gatherpress_event_query'] );

		$event_query_type = $this->event_query_types[ $query_id ]
			?? $block_query['gatherpress_event_query']
			?? 'upcoming';

		// A sibling plain Query Loop, neither recorded as ours (no queryId in
		// the map, no gatherpress_event_query attribute) nor listing
		// shadow-source posts, stays untouched (#1806).
		if ( ! $is_event_loop && ! $query_shadow_supports ) {
			return $query;
		}

		// Generate a new custom query with all potential query vars.
		$query_args = array();

		if ( $query_event_supports ) {
			$query_args = array_merge(
				$query_args,
				$this->get_event_loop_query_args(
					$block_query,
					$requested_post_type,
					$event_query_type
				)
			);
		}

		if ( $query_shadow_supports ) {
			$query_args = array_merge(
				$query_args,
				$this->get_shadow_loop_query_args( $block_query )
			);
		}

		/** This filter is documented in includes/core/classes/blocks/class-event-query.php */
		$filtered_query_args = apply_filters(
			'gatherpress_query_loop_vars',
			$query_args,
			$block_query,
			false
		);

		// Return the merged query.
		return array_merge(
			$query,
			$filtered_query_args
		);
	}

	/**
	 * Build the event-specific query vars for an event-supporting Query Loop.
	 *
	 * Also carries the editor-preview shadow-source context, because an event
	 * loop can be scoped to the shadow-source post it was placed on.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $block_query         Query attribute from the block context.
	 * @param string               $requested_post_type Post type the block asked for, '' when unset.
	 * @param string               $event_query_type    One of 'upcoming', 'past', or 'all'.
	 *
	 * @return array<string, mixed> Event-specific query vars.
	 */
	protected function get_event_loop_query_args(
		array $block_query,
		string $requested_post_type,
		string $event_query_type
	): array {
		$query_args = array();

		// Honor the block's selected post type when present so a Query
		// Loop pinned to e.g. `production` doesn't leak `gatherpress_event`
		// posts (#1609). Fall back to all event-supporting post types
		// only when the block didn't pick one explicitly.
		$query_args['post_type'] = '' !== $requested_post_type
			? $requested_post_type
			: get_post_types_by_support( Event::SUPPORT );

		// Type of event list: 'upcoming', 'past', or 'all',
		// @see wp-content/plugins/gatherpress/includes/core/classes/class-event-query.php.
		$query_args['gatherpress_event_query'] = $event_query_type;

		// Exclude Posts.
		$exclude_ids = $this->get_exclude_ids( $block_query );
		if ( ! empty( $exclude_ids ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			$query_args['post__not_in'] = $exclude_ids;
		}

		if ( isset( $block_query['include_unfinished'] ) ) {
			$query_args['include_unfinished'] = $block_query['include_unfinished'];
		}

		// Each occurrence where the list shows them, unless the block shows each repeating event once.
		if ( isset( $block_query[ Query::PER_OCCURRENCE_PARAM ] ) ) {
			$query_args[ Query::PER_OCCURRENCE_PARAM ] = ! empty( $block_query[ Query::PER_OCCURRENCE_PARAM ] );
		}

		// The date range filters on the event date, which this method only
		// handles for event-supporting loops.
		$date_query = $this->get_date_query( $block_query );
		if ( ! empty( $date_query ) ) {
			$query_args['date_query'] = $date_query;
		}

		// Order By.
		if ( isset( $block_query['orderBy'] ) ) {
			$query_args['orderby'] = array( $block_query['orderBy'] );
		}

		// Order
		// can be NULL, when ASC.
		$query_args['order'] = strtoupper( $block_query['order'] ?? 'ASC' );

		// The shadow-source contextual filter only applies to event
		// queries; on a venue/production loop it would scope the loop
		// to the host page, which isn't what the block is for.
		if ( ! empty( $block_query['shadow_filter'] ) ) {
			$query_args['shadow_filter'] = $block_query['shadow_filter'];
		}

		// Editor-preview context also applies to event queries. The REST
		// path uses these values when the singular query context is absent.
		return array_merge( $query_args, $this->get_shadow_source_context_args( $block_query ) );
	}

	/**
	 * Build the event-activity query vars for a shadow-source Query Loop.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $block_query Query attribute from the block context.
	 *
	 * @return array<string, mixed> Shadow-source activity query vars.
	 */
	protected function get_shadow_loop_query_args( array $block_query ): array {
		$query_args = array();

		// Filter source posts by their event activity (upcoming or past).
		// Only meaningful on a query loop listing shadow-source post
		// types; the pre_get_posts handler in Event\Query gates on that
		// support.
		if ( ! empty( $block_query['gatherpress_has_events_filter'] ) ) {
			$query_args['gatherpress_has_events_filter'] = $block_query['gatherpress_has_events_filter'];
		}

		if ( isset( $block_query['gatherpress_upcoming_events_only'] ) ) {
			$query_args['gatherpress_upcoming_events_only'] = $block_query['gatherpress_upcoming_events_only'];
		}

		return array_merge( $query_args, $this->get_shadow_source_context_args( $block_query ) );
	}

	/**
	 * Build the editor-preview shadow-source context query vars.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $block_query Query attribute from the block context.
	 *
	 * @return array<string, mixed> Shadow-source context query vars, empty when unset.
	 */
	protected function get_shadow_source_context_args( array $block_query ): array {
		$query_args = array();

		if ( ! empty( $block_query['gatherpress_shadow_source_post_id'] ) ) {
			$query_args['gatherpress_shadow_source_post_id'] =
				(int) $block_query['gatherpress_shadow_source_post_id'];
		}

		if ( ! empty( $block_query['gatherpress_shadow_source_post_type'] ) ) {
			$query_args['gatherpress_shadow_source_post_type'] =
				(string) $block_query['gatherpress_shadow_source_post_type'];
		}

		return $query_args;
	}

	/**
	 * Callback to handle the custom query params. Updates the block editor.
	 *
	 * Filters WP_Query arguments when querying posts via the REST API.
	 *
	 * @since 0.33.0
	 * @since TBD    Passes `gatherpress_event_per_occurrence` through.
	 *
	 * @param array<string, mixed> $args    Array of arguments for WP_Query.
	 * @param WP_REST_Request      $request The REST API request object.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> Array of arguments for WP_Query.
	 */
	public function rest_query( array $args, WP_REST_Request $request ): array {
		// When a request explicitly asks for specific events by ID (`include`),
		// the upcoming/past date filter should not apply — ID-based lookups
		// are explicit and the date filter is meant for browsing. Without
		// this bypass, any block that resolves an event by ID via the
		// collection endpoint (e.g. the postIdOverride resolver) silently
		// gets an empty array for past events and the override looks broken.
		$include = $request->get_param( 'include' );
		if ( ! empty( $include ) ) {
			return $args;
		}

		// Generate a new custom query with event-specific query vars.
		$custom_args = array(
			'gatherpress_event_query' => $request->get_param( 'gatherpress_event_query' ),
		);

		$exclude_current = $request->get_param( 'exclude_current' );
		if ( $exclude_current ) {
			$attributes = array(
				'exclude_current' => $exclude_current,
			);
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			$custom_args['post__not_in'] = $this->get_exclude_ids( $attributes );
		}

		$include_unfinished = $request->get_param( 'include_unfinished' );
		if ( null !== $include_unfinished ) {
			$custom_args['include_unfinished'] = $include_unfinished;
		}

		// The editor preview lists each occurrence only when the block asks, as the front end does.
		$occurrences = $request->get_param( Query::PER_OCCURRENCE_PARAM );
		if ( null !== $occurrences ) {
			$custom_args[ Query::PER_OCCURRENCE_PARAM ] = (bool) $occurrences;
		}

		$custom_args['orderby'] = $request->get_param( 'orderby' );

		$shadow_filter = $request->get_param( 'shadow_filter' );
		if ( null !== $shadow_filter ) {
			$custom_args['shadow_filter'] = $shadow_filter;
		}

		// REST-side context lets the editor preview scope event queries to the
		// same shadow-source post the frontend resolves from the queried object.
		$context_post_id = $request->get_param( 'gatherpress_shadow_source_post_id' );
		if ( null !== $context_post_id ) {
			$custom_args['gatherpress_shadow_source_post_id'] = (int) $context_post_id;
		}
		$context_post_type = $request->get_param( 'gatherpress_shadow_source_post_type' );
		if ( null !== $context_post_type ) {
			$custom_args['gatherpress_shadow_source_post_type'] = (string) $context_post_type;
		}

		$request_params = $request->get_params();

		$date_query = $this->get_date_query( $request_params );
		if ( ! empty( $date_query ) ) {
			$custom_args['date_query'] = $date_query;
		}

		/** This filter is documented in includes/core/classes/blocks/class-event-query.php */
		$filtered_query_args = apply_filters(
			'gatherpress_query_loop_vars',
			$custom_args,
			$request_params,
			false,
		);

		// Merge all queries.
		// Use array_filter with callback to preserve 0 values while filtering out null/empty.
		return array_merge(
			$args,
			array_filter(
				$filtered_query_args,
				static function ( $value ): bool {
					return null !== $value && '' !== $value;
				}
			)
		);
	}

	/**
	 * Filters collection parameters for the posts controller.
	 *
	 * Override the allowed items.
	 *
	 * @since 0.33.0
	 * @since TBD    Adds `gatherpress_event_per_occurrence`.
	 *
	 * @see https://developer.wordpress.org/reference/classes/wp_rest_posts_controller/get_collection_params/
	 *
	 * @param array<string, array<string, mixed>> $query_params JSON Schema-formatted collection parameters.
	 *
	 * @return array<string, array<string, mixed>> JSON Schema-formatted collection parameters.
	 */
	public function rest_collection_params( array $query_params ): array {
		// Add GatherPress-specific orderby options.
		$query_params['orderby']['enum'][] = 'rand';
		$query_params['orderby']['enum'][] = 'datetime';

		// Add custom GatherPress query parameters.
		$query_params['gatherpress_event_query'] = array(
			'description' => __( 'Type of events to query: upcoming, past, or all', 'gatherpress' ),
			'type'        => 'string',
			'enum'        => array( 'upcoming', 'past', 'all' ),
			'default'     => 'upcoming',
		);

		$query_params['include_unfinished'] = array(
			'description' => __( 'Whether to include events that have started but not finished', 'gatherpress' ),
			'type'        => 'integer',
			'enum'        => array( 0, 1 ),
		);

		$query_params[ Query::PER_OCCURRENCE_PARAM ] = array(
			'description' => __( 'Whether to list a repeating event once per occurrence', 'gatherpress' ),
			'type'        => 'integer',
			'enum'        => array( 0, 1 ),
		);

		// exclude_current and gatherpress_shadow_source_post_id are post IDs,
		// but inside a block template the editor preview sends the template
		// identifier (e.g. "twentytwentyfive//single-gatherpress_event")
		// because there is no concrete post providing numeric context. A bare
		// `type => integer` rejects that with a 400, which leaves the Query
		// Loop spinning forever in the template editor (#1753). Accept any
		// value and coerce it to a non-negative int instead: a non-numeric
		// template id collapses to 0, which downstream treats as "no context"
		// and renders the query unfiltered rather than erroring.
		$query_params['exclude_current'] = array(
			'description'       => __( 'Post ID to exclude from results', 'gatherpress' ),
			'type'              => 'integer',
			'validate_callback' => '__return_true',
			'sanitize_callback' => 'absint',
		);

		$query_params['shadow_filter'] = array(
			'description' => __( 'Whether to filter events by the current venue context', 'gatherpress' ),
			'type'        => 'integer',
			'enum'        => array( 0, 1 ),
		);

		$query_params['gatherpress_shadow_source_post_id'] = array(
			'description'       => __(
				'Editor-side post ID used to scope the venue contextual filter in the REST preview.',
				'gatherpress'
			),
			'type'              => 'integer',
			'validate_callback' => '__return_true',
			'sanitize_callback' => 'absint',
		);

		$query_params['gatherpress_shadow_source_post_type'] = array(
			'description' => __(
				'Editor-side post type used to scope the venue contextual filter in the REST preview.',
				'gatherpress'
			),
			'type'        => 'string',
		);

		// Empty values are allowed so a cleared setting never fails the
		// editor preview request.
		$query_params['gatherpress_date_range'] = array(
			'description' => __( 'Date range of events to query.', 'gatherpress' ),
			'type'        => 'string',
			'enum'        => array( '', 'this_month', 'next_month', 'this_year', 'last_year', 'custom' ),
		);

		$query_params['gatherpress_date_after'] = array(
			'description' => __( 'First day of a custom date range, as Y-m-d.', 'gatherpress' ),
			'type'        => 'string',
			'pattern'     => '^(\\d{4}-\\d{2}-\\d{2})?$',
		);

		$query_params['gatherpress_date_before'] = array(
			'description' => __( 'Last day of a custom date range, as Y-m-d.', 'gatherpress' ),
			'type'        => 'string',
			'pattern'     => '^(\\d{4}-\\d{2}-\\d{2})?$',
		);

		return $query_params;
	}

	/**
	 * Filters Advanced Query Loop query vars to pass GatherPress event params through.
	 *
	 * When AQL is used with the gatherpress_event post type, this ensures that
	 * GatherPress-specific query parameters (event type, unfinished events, datetime ordering)
	 * are passed through to WP_Query, where the core Event\Query class picks them up
	 * via pre_get_posts for SQL modification.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, mixed> $query_args  The query arguments being built.
	 * @param array<string, mixed> $block_query The block's query attributes.
	 *
	 * @return array<string, mixed> Modified query arguments.
	 */
	public function aql_query_vars( array $query_args, array $block_query ): array {
		$post_type = $block_query['postType'] ?? '';

		if ( post_type_supports( $post_type, Event::SUPPORT ) ) {
			// Pass through event query type (upcoming/past).
			if ( ! empty( $block_query['gatherpress_event_query'] ) ) {
				$query_args['gatherpress_event_query'] = $block_query['gatherpress_event_query'];
			}

			// Pass through include_unfinished setting.
			if ( isset( $block_query['include_unfinished'] ) ) {
				$query_args['include_unfinished'] = $block_query['include_unfinished'];
			}

			// Each occurrence where the list shows them, unless the block shows each repeating event once.
			if ( isset( $block_query[ Query::PER_OCCURRENCE_PARAM ] ) ) {
				$query_args[ Query::PER_OCCURRENCE_PARAM ] = ! empty( $block_query[ Query::PER_OCCURRENCE_PARAM ] );
			}

			// Pass through GatherPress-specific ordering.
			if ( ! empty( $block_query['orderBy'] ) ) {
				$query_args['orderby'] = array( $block_query['orderBy'] );
			}

			// Pass through order direction.
			if ( ! empty( $block_query['order'] ) ) {
				$query_args['order'] = strtoupper( $block_query['order'] );
			}

			// Pass through venue filter setting.
			if ( ! empty( $block_query['shadow_filter'] ) ) {
				$query_args['shadow_filter'] = $block_query['shadow_filter'];
			}
		}

		if ( post_type_supports( $post_type, Shadow_Source::SUPPORT ) ) {
			// Pass through source-post event activity filtering.
			if ( ! empty( $block_query['gatherpress_has_events_filter'] ) ) {
				$query_args['gatherpress_has_events_filter'] = $block_query['gatherpress_has_events_filter'];
			}

			// Pass through the upcoming-only flag; only read when the activity
			// filter is on, and it defaults to upcoming.
			if ( isset( $block_query['gatherpress_upcoming_events_only'] ) ) {
				$query_args['gatherpress_upcoming_events_only'] = $block_query['gatherpress_upcoming_events_only'];
			}
		}

		return $query_args;
	}
}
