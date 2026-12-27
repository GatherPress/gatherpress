<?php
/**
 * Handles the admin list table for events in GatherPress.
 *
 * This class is responsible for managing the admin events list table, including custom columns,
 * sorting by event date, RSVP count, and venue, view filters for upcoming and past events,
 * and admin menu link modifications.
 *
 * @package GatherPress\Core\Event
 * @since 0.34.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Exception;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Row as Occurrence_Row;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Topic;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use stdClass;
use WP_Query;

/**
 * Manages the admin list table for events.
 *
 * This class handles all admin list table concerns for events, including custom columns,
 * sortable columns, sorting logic, view filters, and admin menu modifications.
 *
 * @package GatherPress\Core\Event
 * @since 0.34.0
 */
final class Admin_List {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The most events to count the RSVPs of in one query.
	 *
	 * More than the 999 rows Screen Options allows on a page, so a page takes one query.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const RSVP_COUNT_BATCH_SIZE = 1000;

	/**
	 * Cached event counts keyed by post type for the current request.
	 *
	 * @since 0.34.0
	 *
	 * @var array<string, array<string, int>>
	 */
	protected array $event_counts = array();

	/**
	 * The RSVP counts of the events listed, as `Rsvp\Query::count_by_event()` gives them.
	 *
	 * @since TBD
	 *
	 * @var array<int, array<int|string, array{approved: int, pending: int}>>
	 */
	protected array $rsvp_counts = array();

	/**
	 * When comments had last changed as `$rsvp_counts` was read, since a later change makes it out of date.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	protected string $rsvp_counts_changed = '';

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.34.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'handle_rsvp_sorting' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'disable_months_dropdown', array( $this, 'disable_months_dropdown' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'render_date_filters' ) );
		add_action( 'restrict_manage_posts', array( $this, 'render_taxonomy_filters' ) );
		add_action( 'registered_post_type', array( $this, 'maybe_register_post_type_hooks' ) );
	}

	/**
	 * Registers admin list table hooks when a post type that declares
	 * gatherpress-event-date support finishes registering.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function maybe_register_post_type_hooks( string $post_type ): void {
		if ( ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		add_filter(
			sprintf( 'manage_edit-%s_sortable_columns', $post_type ),
			array( $this, 'sortable_columns' )
		);
		add_filter(
			sprintf( 'views_edit-%s', $post_type ),
			array( $this, 'views_edit' )
		);
		add_action(
			sprintf( 'manage_%s_posts_custom_column', $post_type ),
			array( $this, 'custom_columns' ),
			10,
			2
		);
		add_filter(
			sprintf( 'manage_%s_posts_columns', $post_type ),
			array( $this, 'set_custom_columns' )
		);
		add_filter(
			sprintf( 'manage_%s_posts_columns', $post_type ),
			array( $this, 'remove_comments_column' )
		);
	}

	/**
	 * Make custom columns sortable for Event post type in the admin dashboard.
	 *
	 * This method allows the custom columns, including the 'Event date & time' and 'RSVPs' columns,
	 * to be sortable in the WordPress admin dashboard for Event post types. The
	 * RSVPs sort key is only added when the current screen's post type also
	 * declares `gatherpress-rsvp` support, since post types that only carry
	 * `gatherpress-event-date` have no RSVP column to sort by.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string|array<int, string|bool>> $columns An array of sortable columns.
	 *
	 * @return array<string, string|array<int, string|bool>> An updated array of sortable columns.
	 */
	public function sortable_columns( array $columns ): array {
		// Add 'datetime' as a sortable column.
		$columns['datetime'] = 'datetime';

		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = ( $screen && '' !== (string) $screen->post_type )
			? (string) $screen->post_type
			: Event::POST_TYPE;

		if ( post_type_supports( $post_type, Rsvp::SUPPORT ) ) {
			// Add 'rsvps' as a sortable column.
			$columns['rsvps'] = 'rsvps';
		}

		return $columns;
	}

	/**
	 * Add 'Upcoming' & 'Past' to the available admin event list table views.
	 *
	 * This method adds links to filter the shown events in the admin list,
	 * the filtering allows to show 'upcoming' or 'past' events.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string> $view_links An array of available list table views.
	 *
	 * @return array<string, string> Updated list table views.
	 */
	public function views_edit( array $view_links ): array {
		$screen = get_current_screen();

		if ( ! $screen ) {
			return $view_links;
		}

		$post_type = $screen->post_type;

		$current_view = Utility::get_http_input( INPUT_GET, Query::EVENT_QUERY_PARAM );

		$counts    = $this->get_event_counts( $post_type );
		$placement = 1;
		$inserts   = array(
			'upcoming' => __( 'Upcoming', 'gatherpress' ),
			'past'     => __( 'Past', 'gatherpress' ),
		);
		$base_url  = admin_url( 'edit.php' );

		foreach ( $inserts as $key => $value ) {
			$count           = isset( $counts[ $key ] ) ? $counts[ $key ] : 0;
			$inserts[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				add_query_arg(
					array(
						Query::EVENT_QUERY_PARAM => $key,
						'post_type'              => $post_type,
						'order'                  => 'upcoming' === $key ? 'asc' : 'desc',
						'orderby'                => 'datetime',
					),
					$base_url
				),
				$key === $current_view ? ' class="current" aria-current="page"' : '',
				$value,
				number_format_i18n( $count )
			);
		}

		if ( isset( $view_links['all'] ) ) {
			if ( $current_view ) {
				// Remove the "current" class from "All" when an event query filter is active.
				$view_links['all'] = str_replace(
					array( ' class="current"', ' aria-current="page"' ),
					'',
					$view_links['all']
				);
			} elseif ( ! str_contains( $view_links['all'], 'class="current"' ) ) {
				// Add "current" to "All" only when no other view is current.
				// We must not stomp on a built-in status filter (Published /
				// Draft / Trash): when the user clicks one of those, that
				// link already has `class="current"` and "All" should stay
				// un-marked.
				$another_view_is_current = false;
				foreach ( $view_links as $other_key => $other_link ) {
					if ( 'all' === $other_key ) {
						continue;
					}
					if ( str_contains( (string) $other_link, 'class="current"' ) ) {
						$another_view_is_current = true;
						break;
					}
				}

				if ( ! $another_view_is_current ) {
					$view_links['all'] = str_replace(
						'<a ',
						'<a class="current" aria-current="page" ',
						$view_links['all']
					);
				}
			}
		}

		return array_slice( $view_links, 0, $placement, true )
			+ $inserts
			+ array_slice( $view_links, $placement, null, true );
	}

	/**
	 * Get counts of upcoming and past events for a given post type.
	 *
	 * Mirrors `Query::adjust_admin_event_sorting()` so the view-link counts
	 * match the actual list. Both buckets pivot on `datetime_end_gmt`:
	 * upcoming = end time is still in the future (running + future);
	 * past = end time has already passed. Mutually exclusive — running
	 * events appear only in upcoming, never in both. Events with no row
	 * in the events table (no date set yet) are excluded from both
	 * buckets — they only appear under the All view.
	 *
	 * Once the occurrence index is built, an event counts as upcoming while any
	 * of its occurrences is, and as past once any of them is, so a running
	 * repeating event counts in both, as it lists in both.
	 *
	 * @since 0.34.0
	 * @since TBD    Counts a repeating event by all of its occurrences.
	 *
	 * @param string $post_type The event post type to count.
	 *
	 * @return array<string, int> Associative array with 'upcoming' and 'past' counts.
	 */
	public function get_event_counts( string $post_type = Event::POST_TYPE ): array {
		if ( isset( $this->event_counts[ $post_type ] ) ) {
			return $this->event_counts[ $post_type ];
		}

		global $wpdb;

		$table   = Occurrence_Index::get_instance()->is_ready() ? Occurrence_Index::table() : Event::table();
		$current = gmdate( Event::DATETIME_FORMAT, time() );

		// Upcoming: events whose end time is still in the future (includes
		// currently running). Events with no row in the events table are
		// not counted — they only show under the All view.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$upcoming = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT %i.ID) FROM %i INNER JOIN %i ON %i.ID = %i.post_id'
				. ' WHERE %i.post_type = %s AND %i.post_status NOT IN'
				. " ('trash', 'auto-draft') AND %i.datetime_end_gmt >= %s",
				$wpdb->posts,
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$post_type,
				$wpdb->posts,
				$table,
				$current
			)
		);

		// Past: events whose end time has already passed. Events with no
		// row in the events table are excluded — they only show under the
		// All view.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$past = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT %i.ID) FROM %i INNER JOIN %i ON %i.ID = %i.post_id'
				. ' WHERE %i.post_type = %s AND %i.post_status NOT IN'
				. " ('trash', 'auto-draft') AND %i.datetime_end_gmt < %s",
				$wpdb->posts,
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$post_type,
				$wpdb->posts,
				$table,
				$current
			)
		);

		$this->event_counts[ $post_type ] = array(
			'upcoming' => $upcoming,
			'past'     => $past,
		);

		return $this->event_counts[ $post_type ];
	}

	/**
	 * Allowlist for additional query parameters.
	 *
	 * Adds 'gatherpress_event_query' to the list of allowed query variables,
	 * to be able to request 'upcoming' or 'past' events in the admin list view,
	 * and 'gatherpress_event_date' to narrow that list to a single month of
	 * event dates.
	 *
	 * @since 0.34.0
	 *
	 * @param  string[] $query_vars List of allowed query variables.
	 *
	 * @return string[] Updated list of allowed query variables.
	 */
	public function query_vars( array $query_vars ): array {
		$query_vars[] = Query::EVENT_QUERY_PARAM;
		$query_vars[] = Query::EVENT_DATE_QUERY_PARAM;
		return $query_vars;
	}

	/**
	 * Take over the months dropdown on list tables for event post types.
	 *
	 * Core renders a single dropdown reading "All dates" that silently filters
	 * on publish date. On a screen whose marquee column is the event date, that
	 * is read as filtering by event date instead. `render_date_filters()` puts
	 * both dropdowns back, each saying which date it filters.
	 *
	 * @since 0.36.0
	 *
	 * @param bool   $disable   Whether to remove core's months dropdown.
	 * @param string $post_type The post type the list table is rendering.
	 *
	 * @return bool True for post types that render our own date filters.
	 */
	public function disable_months_dropdown( bool $disable, string $post_type ): bool {
		if ( post_type_supports( $post_type, Event::SUPPORT ) ) {
			return true;
		}

		return $disable;
	}

	/**
	 * Render the event date and post date filters above the list table.
	 *
	 * Replaces the dropdown removed in `disable_months_dropdown()` with a
	 * labeled pair: one filtering the event date column, one filtering the
	 * publish date through the same `m` parameter core uses, so existing links
	 * into a filtered list keep working.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type the list table is rendering.
	 *
	 * @return void
	 */
	public function render_date_filters( string $post_type ): void {
		if ( ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		$singular = Utility::post_type_label( 'singular_name', $post_type );

		$this->render_months_dropdown(
			Query::EVENT_DATE_QUERY_PARAM,
			'gatherpress-filter-by-event-date',
			sprintf(
				/* translators: %s: Singular post type label, e.g. "Event". */
				__( 'Filter by %s date', 'gatherpress' ),
				$singular
			),
			sprintf(
				/* translators: %s: Singular post type label, e.g. "Event". */
				__( 'All %s dates', 'gatherpress' ),
				$singular
			),
			$this->get_event_date_months( $post_type )
		);

		$this->render_months_dropdown(
			'm',
			'filter-by-date',
			__( 'Filter by post date', 'gatherpress' ),
			__( 'All post dates', 'gatherpress' ),
			$this->get_post_date_months( $post_type )
		);

		// The Upcoming and Past views travel in a query parameter core's filter
		// form knows nothing about, so filtering by date from one of those views
		// would otherwise drop the user back to All.
		$current_view = Utility::get_http_input( INPUT_GET, Query::EVENT_QUERY_PARAM );

		if ( '' !== $current_view ) {
			printf(
				'<input type="hidden" name="%s" value="%s" />',
				esc_attr( Query::EVENT_QUERY_PARAM ),
				esc_attr( $current_view )
			);
		}
	}

	/**
	 * Render the taxonomy filters above the list table.
	 *
	 * Core builds a filter dropdown for the built-in category taxonomy only, so
	 * topics reach the events list with an admin column but no way to filter by
	 * them. This adds the one core would have if topics were categories.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type the list table is rendering.
	 *
	 * @return void
	 */
	public function render_taxonomy_filters( string $post_type ): void {
		if ( ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		$this->render_taxonomy_filter( $post_type, Topic::TAXONOMY );
	}

	/**
	 * Render one taxonomy filter for the list table's filter form.
	 *
	 * Mirrors core's `WP_Posts_List_Table::categories_dropdown()`, down to
	 * reading its two strings off the taxonomy's own labels so an extender's
	 * taxonomy names itself. Terms submit by slug because that is what a
	 * taxonomy's query var resolves against; the "all" choice submits a `0`,
	 * which `WP_Query` reads as empty and skips.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type the list table is rendering.
	 * @param string $taxonomy  The taxonomy to offer as a filter.
	 *
	 * @return void
	 */
	protected function render_taxonomy_filter( string $post_type, string $taxonomy ): void {
		$taxonomy_object = get_taxonomy( $taxonomy );

		if ( ! $taxonomy_object || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
			return;
		}

		// A taxonomy with no terms has nothing to offer, and an empty dropdown
		// would still draw the Filter button the whole form shares.
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return;
		}

		// `filter_by_item` is only filled in by default for hierarchical
		// taxonomies, so fall back to the plural name for the rest.
		$filter_label = ! empty( $taxonomy_object->labels->filter_by_item )
			? (string) $taxonomy_object->labels->filter_by_item
			: (string) $taxonomy_object->labels->name;

		$selected = Utility::get_http_input( INPUT_GET, $taxonomy, 'sanitize_title' );

		printf(
			'<label class="screen-reader-text" for="%s">%s</label>',
			esc_attr( $taxonomy ),
			esc_html( $filter_label )
		);

		wp_dropdown_categories(
			array(
				'show_option_all' => $taxonomy_object->labels->all_items,
				'taxonomy'        => $taxonomy,
				'name'            => $taxonomy,
				'id'              => $taxonomy,
				'value_field'     => 'slug',
				'selected'        => $selected,
				'hierarchical'    => true,
				'hide_empty'      => false,
				'show_count'      => false,
				'orderby'         => 'name',
			)
		);
	}

	/**
	 * Render one months dropdown for the list table's filter form.
	 *
	 * Mirrors the markup of core's `WP_List_Table::months_dropdown()`: rows
	 * carrying no year are skipped, and a bucket with no months renders nothing
	 * at all rather than a dropdown whose only choice is "all".
	 *
	 * @since 0.36.0
	 *
	 * @param string               $name      Query parameter the dropdown submits.
	 * @param string               $id        HTML id tying the select to its label.
	 * @param string               $label     Visually hidden label for the select.
	 * @param string               $all_label Text of the unfiltered option.
	 * @param array<int, stdClass> $months Month rows carrying `year` and `month` properties.
	 *
	 * @return void
	 */
	protected function render_months_dropdown(
		string $name,
		string $id,
		string $label,
		string $all_label,
		array $months
	): void {
		global $wp_locale;

		$months = array_filter(
			$months,
			static function ( stdClass $month ): bool {
				return 0 !== (int) $month->year;
			}
		);

		if ( empty( $months ) ) {
			return;
		}

		$selected = (int) Utility::get_http_input( INPUT_GET, $name );

		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label>'
			. '<select name="%3$s" id="%1$s"><option value="0"%4$s>%5$s</option>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $name ),
			selected( $selected, 0, false ),
			esc_html( $all_label )
		);

		foreach ( $months as $month ) {
			$month_number = zeroise( $month->month, 2 );
			$value        = $month->year . $month_number;

			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $selected, (int) $value, false ),
				esc_html(
					sprintf(
						/* translators: 1: Month name, 2: 4-digit year. */
						__( '%1$s %2$d', 'gatherpress' ),
						$wp_locale->get_month( $month_number ),
						$month->year
					)
				)
			);
		}

		echo '</select>';
	}

	/**
	 * Get the months that have events, newest first.
	 *
	 * Reads `datetime_start` rather than `datetime_start_gmt` so a month holds
	 * the events the list table displays under it, since the event date column
	 * renders in each event's own timezone. Events with no row in the events
	 * table have no event date and appear under no month.
	 *
	 * @since 0.36.0
	 * @since TBD    Reads every occurrence of a repeating event from the occurrence index once it's built.
	 *
	 * @param string $post_type The event post type to collect months for.
	 *
	 * @return array<int, stdClass> Month rows carrying `year` and `month` properties.
	 */
	protected function get_event_date_months( string $post_type ): array {
		global $wpdb;

		// Once built, the occurrence index has every occurrence of a series, so a later month of a series is offered
		// too.
		$by_index = Occurrence_Index::get_instance()->is_ready();
		$table    = $by_index ? Occurrence_Index::table() : Event::table();
		$within   = $by_index ? ' AND past_horizon = 0' : '';

		// The appended clauses are fixed strings, but the sniff cannot see
		// through what picks them.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$months = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT YEAR(%i.%i) AS year, MONTH(%i.%i) AS month'
				. ' FROM %i INNER JOIN %i ON %i.ID = %i.post_id'
				. ' WHERE %i.post_type = %s' . $this->get_months_status_clause() . $within
				. ' ORDER BY year DESC, month DESC',
				$table,
				'datetime_start',
				$table,
				'datetime_start',
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$table,
				$wpdb->posts,
				$post_type
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return (array) $months;
	}

	/**
	 * Get the months that have posts, newest first.
	 *
	 * Repeats the query core's months dropdown runs, along with the two filters
	 * that shape it, so replacing that dropdown leaves anything hooked to them
	 * working as before.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type to collect months for.
	 *
	 * @return array<int, stdClass> Month rows carrying `year` and `month` properties.
	 */
	protected function get_post_date_months( string $post_type ): array {
		global $wpdb;

		/** This filter is documented in wp-admin/includes/class-wp-list-table.php */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$months = apply_filters( 'pre_months_dropdown_query', false, $post_type );

		if ( ! is_array( $months ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
			$months = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT DISTINCT YEAR(post_date) AS year, MONTH(post_date) AS month'
					. ' FROM %i WHERE post_type = %s' . $this->get_months_status_clause()
					. ' ORDER BY post_date DESC',
					$wpdb->posts,
					$post_type
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		}

		/** This filter is documented in wp-admin/includes/class-wp-list-table.php */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return (array) apply_filters( 'months_dropdown_results', $months, $post_type );
	}

	/**
	 * Build the post status condition shared by both months queries.
	 *
	 * Follows core: the Trash view lists the months of trashed posts, every
	 * other view hides them along with auto-drafts. Both arms are fixed SQL, so
	 * nothing user-supplied reaches the clause.
	 *
	 * @since 0.36.0
	 *
	 * @return string SQL fragment to append to a months query's WHERE clause.
	 */
	private function get_months_status_clause(): string {
		$post_status = Utility::get_http_input( INPUT_GET, 'post_status', 'sanitize_key' );

		if ( 'trash' === $post_status ) {
			return " AND post_status = 'trash'";
		}

		return " AND post_status NOT IN ( 'auto-draft', 'trash' )";
	}

	/**
	 * Handle RSVP column sorting in the events list.
	 *
	 * Bails before delegating to `handle_column_sorting()` when the queried
	 * post type lacks `gatherpress-rsvp` support — there's no RSVP column on
	 * that screen, so a `?orderby=rsvps` request would otherwise issue a
	 * pointless comments-table join.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Query $query The WP_Query instance.
	 *
	 * @return void
	 */
	public function handle_rsvp_sorting( $query ): void {
		$post_type = $query->get( 'post_type' );

		// Skip when the queried post type lacks `gatherpress-rsvp` support — there's
		// no RSVP column on that screen, so a `?orderby=rsvps` request would
		// otherwise issue a pointless comments-table join. Multi-post-type queries
		// (array `post_type`) fall through to `handle_column_sorting()`'s own
		// array guard so its early-return arm stays exercised.
		if ( is_string( $post_type ) && ! post_type_supports( $post_type, Rsvp::SUPPORT ) ) {
			return;
		}

		$this->handle_column_sorting(
			$query,
			'rsvps',
			array(
				'posts_join_paged' => array( $this, 'rsvp_sorting_join_paged' ),
				'posts_groupby'    => array( $this, 'sorting_groupby_post_id' ),
				'posts_orderby'    => array( $this, 'rsvp_sorting_orderby' ),
				'posts_clauses'    => array( $this, 'scope_rsvp_sorting' ),
			),
			'rsvp_sort_order'
		);
	}

	/**
	 * Handle column sorting for the admin events list table.
	 *
	 * Shared logic for sorting by custom columns (RSVP count, venue name, etc.).
	 * Validates the query context, normalizes the sort order, registers the
	 * provided SQL filter callbacks, and stores the order on the query object.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Query               $query     The WP_Query instance.
	 * @param string                 $column    The column name to match against the orderby query var.
	 * @param array<string,callable> $filters   Map of WordPress filter hook => callback to register.
	 * @param string                 $order_key The query var key used to store the validated sort order.
	 *
	 * @return void
	 */
	private function handle_column_sorting( WP_Query $query, string $column, array $filters, string $order_key ): void {
		$post_type = $query->get( 'post_type' );

		// Bail if post_type is an array (multiple post types queried) — not a single event screen.
		if ( is_array( $post_type ) ) {
			return;
		}

		// Only proceed if we're in admin, on the main query, and dealing with an event post type.
		if ( ! is_admin() || ! $query->is_main_query()
			|| ! post_type_supports( $post_type, Event::SUPPORT ) ) {
			return;
		}

		if ( $column !== $query->get( 'orderby' ) ) {
			return;
		}

		$order = strtoupper( $query->get( 'order', 'ASC' ) );
		if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			$order = 'ASC';
		}

		foreach ( $filters as $hook => $callback ) {
			add_filter( $hook, $callback );
		}

		$query->set( $order_key, $order );
	}

	/**
	 * Join comments table for RSVP sorting (WordPress style).
	 *
	 * @since 0.34.0
	 *
	 * @param string $join The JOIN clause of the query.
	 *
	 * @return string Modified JOIN clause.
	 */
	public function rsvp_sorting_join_paged( string $join ): string {
		global $wpdb;

		$join .= $wpdb->prepare(
			' LEFT JOIN %i AS rsvp_sort_comments'
			. ' ON %i.%i = rsvp_sort_comments.comment_post_ID'
			. ' AND rsvp_sort_comments.comment_type = %s'
			. " AND rsvp_sort_comments.comment_approved = '1'",
			$wpdb->comments,
			$wpdb->posts,
			'ID',
			Rsvp::COMMENT_TYPE
		);

		return $join;
	}

	/**
	 * Group by post ID for column sorting to prevent duplicate results.
	 *
	 * Shared callback used by both RSVP and venue sorting.
	 *
	 * @since 0.34.0
	 *
	 * @param string $groupby The GROUP BY clause of the query.
	 *
	 * @return string Modified GROUP BY clause.
	 */
	public function sorting_groupby_post_id( string $groupby ): string {
		global $wpdb;

		if ( empty( $groupby ) ) {
			$groupby = $wpdb->prepare( '%i.%i', $wpdb->posts, 'ID' );
		}

		return $groupby;
	}

	/**
	 * Order by RSVP count for RSVP sorting (WordPress style).
	 *
	 * @since 0.34.0
	 *
	 * @return string Modified ORDER BY clause.
	 */
	public function rsvp_sorting_orderby(): string {
		global $wp_query;

		$order = $wp_query->get( 'rsvp_sort_order', 'ASC' );

		// Remove the filters to prevent them from affecting other queries.
		remove_filter( 'posts_join_paged', array( $this, 'rsvp_sorting_join_paged' ) );
		remove_filter( 'posts_groupby', array( $this, 'sorting_groupby_post_id' ) );
		remove_filter( 'posts_orderby', array( $this, 'rsvp_sorting_orderby' ) );

		return "COUNT(rsvp_sort_comments.comment_ID) {$order}";
	}

	/**
	 * Count only the RSVPs of the occurrence each row shows when sorting by RSVPs.
	 *
	 * Hooked to `posts_clauses`, which runs after the occurrence each row shows is
	 * joined. An RSVP without a recorded occurrence is for the event's first occurrence,
	 * so it counts when the row shows that occurrence. A row without an occurrence joined,
	 * or a site without RSVP occurrences recorded, counts every RSVP as before.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $clauses The query's SQL clauses.
	 *
	 * @return array<string, string> The clauses.
	 */
	public function scope_rsvp_sorting( array $clauses ): array {
		global $wpdb;

		remove_filter( 'posts_clauses', array( $this, 'scope_rsvp_sorting' ) );

		$shown = Occurrence_Index::SHOWN_ALIAS;
		$join  = $clauses['join'];

		// Needs the RSVPs joined for the sort, the shown occurrence joined to each row, and the RSVP occurrences
		// recorded.
		if (
			! str_contains( $join, 'rsvp_sort_comments' )
			|| ! str_contains( $join, $shown )
			|| ! Occurrence_Link::get_instance()->is_ready()
		) {
			return $clauses;
		}

		$clauses['join'] = $join . $wpdb->prepare(
			' LEFT JOIN %i AS rsvp_sort_links ON rsvp_sort_links.comment_id = rsvp_sort_comments.comment_ID',
			Occurrence_Link::table()
		);

		$on_occurrence = $wpdb->prepare( 'rsvp_sort_links.recurrence_id = %i.recurrence_id', $shown );
		$no_occurrence = $wpdb->prepare( '%i.recurrence_id IS NULL', $shown );
		$is_first      = $wpdb->prepare( '%i.datetime_start_gmt = %i.datetime_start_gmt', $shown, Event::table() );

		$clauses['orderby'] = str_replace(
			'COUNT(rsvp_sort_comments.comment_ID)',
			"COUNT(CASE WHEN {$on_occurrence}"
			. " OR ( rsvp_sort_links.comment_id IS NULL AND ( {$no_occurrence} OR {$is_first} ) )"
			. ' THEN rsvp_sort_comments.comment_ID END)',
			$clauses['orderby']
		);

		return $clauses;
	}

	/**
	 * Populate custom columns for Event post type in the admin dashboard.
	 *
	 * Displays additional information, like event datetime and RSVP count, for Event post types.
	 *
	 * @since 0.34.0
	 * @since TBD    Counts a repeating event's RSVPs for the occurrence its row shows.
	 *
	 * @param string $column  The name of the column to display.
	 * @param int    $post_id The current post ID.
	 *
	 * @return void
	 *
	 * @throws Exception If initializing Event or Rsvp object fails, due to invalid post ID or database issues.
	 */
	public function custom_columns( string $column, int $post_id ): void {
		if ( 'datetime' === $column ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it's built.
			echo Occurrence_Row::get_instance()->render( $post_id );
		}

		if ( 'rsvps' === $column ) {
			$recurrence_id = $this->shown_rsvp_occurrence( $post_id );

			// A repeating event's RSVPs are the shown occurrence's, in the counts and in the RSVPs screen they link to.
			$link_date = null === $recurrence_id ? array() : array( 'recurrence_id' => $recurrence_id );
			$counts    = $this->count_rsvps( $post_id, $recurrence_id );

			$approved_rsvps   = $counts['approved'];
			$unapproved_rsvps = $counts['pending'];

			// If no RSVPs at all, show dash.
			if ( 0 === $approved_rsvps && 0 === $unapproved_rsvps ) {
				echo '—';
				return;
			}

			$retrieved_post_type = get_post_type( $post_id );
			$event_post_type     = $retrieved_post_type ? $retrieved_post_type : Event::POST_TYPE;

			// Create link to filtered RSVPs page for approved RSVPs.
			$approved_rsvp_url = add_query_arg(
				array(
					'post_type' => $event_post_type,
					'page'      => Rsvp::COMMENT_TYPE,
					'post_id'   => $post_id,
					'status'    => 'approved',
				) + $link_date,
				admin_url( 'edit.php' )
			);

			// Display approved RSVP count with rounded box. The visually
			// hidden suffix turns the bare number into an accessible link
			// name ("3 approved RSVPs") — a link named only "3" is
			// meaningless in a screen-reader link list.
			echo '<span class="gatherpress-rsvp-container">';
			printf(
				'<a href="%s" class="gatherpress-rsvp-approved"><span class="gatherpress-rsvp-icon">%d</span>' .
				'<span class="screen-reader-text"> %s</span></a>',
				esc_url( $approved_rsvp_url ),
				(int) $approved_rsvps,
				esc_html( _n( 'approved RSVP', 'approved RSVPs', (int) $approved_rsvps, 'gatherpress' ) )
			);

			// Show unapproved RSVPs indicator if there are any unapproved.
			if ( $unapproved_rsvps > 0 ) {
				$unapproved_rsvp_url = add_query_arg(
					array(
						'post_type' => $event_post_type,
						'page'      => Rsvp::COMMENT_TYPE,
						'post_id'   => $post_id,
						'status'    => 'pending',
					) + $link_date,
					admin_url( 'edit.php' )
				);

				// Visually hidden text rather than only the title attribute:
				// assistive technology exposes title inconsistently, and once
				// the link has text content the name comes from the content.
				printf(
					'<a href="%s" class="gatherpress-rsvp-pending" title="%s">%d' .
					'<span class="screen-reader-text"> %s</span></a>',
					esc_url( $unapproved_rsvp_url ),
					esc_attr( __( 'Unapproved RSVPs', 'gatherpress' ) ),
					(int) $unapproved_rsvps,
					esc_html( _n( 'unapproved RSVP', 'unapproved RSVPs', (int) $unapproved_rsvps, 'gatherpress' ) )
				);
			}

			echo '</span>';
		}
	}

	/**
	 * An event's approved and pending RSVPs, for one occurrence if given.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The occurrence, or null for an event whose RSVPs aren't kept per occurrence.
	 *
	 * @return array{approved: int, pending: int} The counts.
	 */
	protected function count_rsvps( int $post_id, ?string $recurrence_id ): array {
		$counts = $this->load_rsvp_counts( $post_id );

		// An event without a saved date has no first occurrence, so its count is of every RSVP too.
		if ( null !== $recurrence_id && '' !== $recurrence_id ) {
			$shown = array( $recurrence_id => true );

			// RSVPs without an occurrence are for the event's first.
			if ( Occurrence_Link::get_instance()->first_occurrence( $post_id ) === $recurrence_id ) {
				$shown[''] = true;
			}

			$counts = array_intersect_key( $counts, $shown );
		}

		return array(
			'approved' => array_sum( array_column( $counts, 'approved' ) ),
			'pending'  => array_sum( array_column( $counts, 'pending' ) ),
		);
	}

	/**
	 * An event's RSVP counts by occurrence, read together with those of the other events listed.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int|string, array{approved: int, pending: int}> The counts by recurrence ID, with `''` for RSVPs
	 *                                                               without one.
	 */
	protected function load_rsvp_counts( int $post_id ): array {
		global $wp_query;

		$changed = wp_cache_get_last_changed( 'comment' );

		if ( $changed !== $this->rsvp_counts_changed ) {
			$this->rsvp_counts         = array();
			$this->rsvp_counts_changed = $changed;
		}

		if ( ! isset( $this->rsvp_counts[ $post_id ] ) ) {
			$listed = array_map( 'intval', array_column( (array) ( $wp_query->posts ?? array() ), 'ID' ) );

			$at = array_search( $post_id, $listed, true );

			// A row rendered on its own, such as after Quick Edit, isn't in the main query. A hierarchical post type's
			// query holds every event rather than a page of them, so only the batch around the row is read.
			$post_ids = false === $at ? array( $post_id ) : array_slice(
				$listed,
				$at - $at % self::RSVP_COUNT_BATCH_SIZE,
				self::RSVP_COUNT_BATCH_SIZE
			);

			$this->rsvp_counts = Rsvp_Query::get_instance()->count_by_event( $post_ids ) + $this->rsvp_counts;
		}

		return $this->rsvp_counts[ $post_id ];
	}

	/**
	 * The occurrence of a repeating event whose RSVPs its row shows.
	 *
	 * The occurrence the row shows, or the event's first occurrence when the row has
	 * none joined.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string|null The recurrence ID, or null for an event whose RSVPs aren't kept per occurrence.
	 */
	protected function shown_rsvp_occurrence( int $post_id ): ?string {
		$link = Occurrence_Link::get_instance();

		return $link->applies_to( $post_id ) ? $link->resolve( $post_id ) : null;
	}

	/**
	 * Set custom columns for Event post type in the admin dashboard.
	 *
	 * This method is used to define custom columns for Event post types in the WordPress admin dashboard.
	 * It adds additional columns for displaying event date and time, and RSVP count.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string> $columns An associative array of column headings.
	 *
	 * @return array<string, string> An updated array of column headings, including the custom columns.
	 */
	public function set_custom_columns( array $columns ): array {
		// Remove the author column.
		unset( $columns['author'] );

		// Pull the auto-injected taxonomy columns out of their default
		// trailing position so we can re-insert them alongside our custom
		// columns. Venue taxonomy goes first (it's the more useful filter
		// link in this context); other taxonomies (Topics, etc.) follow.
		$venue_taxonomy_columns = array();
		$other_taxonomy_columns = array();
		$screen                 = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type              = ( $screen && '' !== (string) $screen->post_type )
			? (string) $screen->post_type
			: Event::POST_TYPE;
		$venue_taxonomy_key     = 'taxonomy-' . Venue_Setup::get_instance()->taxonomy_for_event_post_type( $post_type );

		foreach ( $columns as $key => $label ) {
			if ( ! str_starts_with( $key, 'taxonomy-' ) ) {
				continue;
			}

			if ( $key === $venue_taxonomy_key ) {
				$venue_taxonomy_columns[ $key ] = $label;
			} else {
				$other_taxonomy_columns[ $key ] = $label;
			}

			unset( $columns[ $key ] );
		}

		$placement = 2;
		$insert    = array(
			/**
			 * Filters the label used for the event-date admin list column.
			 *
			 * Lets post types that declare `gatherpress-event-date` support relabel the
			 * column without having to drop and re-add it via WordPress core's
			 * `manage_{$post_type}_posts_columns` filter. A `production` post type can
			 * surface the column as "Premiere date", a `release` post type as "Release
			 * date", etc., while keeping the underlying `datetime` column key (and its
			 * sortable behavior) unchanged.
			 *
			 * @since 0.34.0
			 *
			 * @param string $label     Default column label.
			 * @param string $post_type Post type the admin list is currently rendering.
			 */
			'datetime' => apply_filters(
				'gatherpress_event_datetime_label',
				sprintf(
					/* translators: %s: Singular post type label, e.g. "Event". */
					__( '%s date &amp; time', 'gatherpress' ),
					Utility::post_type_label( 'singular_name', $post_type )
				),
				$post_type
			),
		);

		// Only show the RSVPs column for post types that declare gatherpress-rsvp support.
		// Event-date-only post types (e.g. theater productions tagged with a premiere date)
		// have no RSVP storage and should not advertise an empty RSVP column.
		if ( post_type_supports( $post_type, Rsvp::SUPPORT ) ) {
			$insert['rsvps'] = __( 'RSVPs', 'gatherpress' );
		}

		$insert = $insert + $venue_taxonomy_columns + $other_taxonomy_columns;

		return array_slice( $columns, 0, $placement, true ) + $insert + array_slice( $columns, $placement, null, true );
	}

	/**
	 * Remove the comments column from the events list table.
	 *
	 * This method removes the comments column from the events list table in the WordPress admin
	 * to avoid confusion between regular comments and RSVP submissions. The comment count
	 * bubble can be misleading as it combines unapproved comments and RSVPs without
	 * distinguishing their types. Only stripped for post types that declare
	 * `gatherpress-rsvp` support — event-date-only post types still rely on the
	 * standard comments column for regular comments.
	 *
	 * @todo Address limitations in WordPress core get_pending_comments_num function that is too
	 *       generic and does not take custom comment types into account. It just looks for
	 *       unapproved comments of any type.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string> $columns An array of column names.
	 *
	 * @return array<string, string> The modified array of column names without the comments column.
	 */
	public function remove_comments_column( array $columns ): array {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = ( $screen && '' !== (string) $screen->post_type )
			? (string) $screen->post_type
			: Event::POST_TYPE;

		if ( ! post_type_supports( $post_type, Rsvp::SUPPORT ) ) {
			return $columns;
		}

		unset( $columns['comments'] );

		return $columns;
	}
}
