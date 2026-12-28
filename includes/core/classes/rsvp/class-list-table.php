<?php
/**
 * File comment block for List_Table class.
 *
 * This file contains the definition of the List_Table class, which handles
 * the display and management of RSVP entries in the WordPress admin interface.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.33.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Utility;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Flag\Check_In_Registry;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use WP_List_Table;

/**
 * Class to handle displaying RSVPs in an admin table.
 *
 * Extends the WordPress WP_List_Table class to provide a customized table for
 * managing GatherPress RSVP entries. Handles column display, sorting, filtering,
 * and bulk actions for RSVP data.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.34.0
 */
final class List_Table extends WP_List_Table {

	/**
	 * What the screen lists without a status filter: approved and pending RSVPs, and those a schedule change moved or
	 * canceled.
	 *
	 * @since TBD
	 *
	 * @var string[]
	 */
	private const ALL_STATUSES = array( 'approve', 'hold', ...Schedule_Change::RECORDS );

	/**
	 * Default number of RSVPs to display per page in the admin list table.
	 *
	 * @var int
	 */
	const DEFAULT_PER_PAGE = 20;

	/**
	 * HTML template for status view links with count badge.
	 *
	 * @var string
	 */
	const STATUS_LINK_TEMPLATE = '<a href="%s"%s>%s <span class="count">(%s)</span></a>';

	/**
	 * Query args that carry the result of an action to the notice after its redirect.
	 *
	 * Each holds a count of RSVPs. The names follow edit-comments.php, and
	 * `Setup::prepare_rsvp_admin_page()` makes the ones core does not already
	 * remove from the address bar removable too.
	 *
	 * @since 0.37.0
	 *
	 * @var string[]
	 */
	const RESULT_ARGS = array(
		'approved',
		'unapproved',
		'spammed',
		'unspammed',
		'deleted',
		'check_in_updated',
		'skipped',
		'failed',
	);

	/**
	 * Post type whose RSVPs this table lists.
	 *
	 * Each RSVP-supporting post type gets its own RSVPs admin page, and
	 * the table only shows RSVPs belonging to that page's post type (#1849).
	 *
	 * @since 0.34.0
	 *
	 * @var string
	 */
	protected readonly string $post_type;

	/**
	 * Initializes the RSVP list table.
	 *
	 * Sets up the table with appropriate labels and configuration options.
	 * Extends the parent WP_List_Table constructor to inherit core functionality
	 * while customizing for RSVP management needs.
	 *
	 * @since 0.34.0
	 *
	 * @param array{screen?: string|null, post_type?: string} $args Optional. Additional arguments to configure
	 *                                                             the list table. Supports 'screen' to specify a
	 *                                                             particular screen context and 'post_type' to
	 *                                                             scope the table to one RSVP-supporting post
	 *                                                             type (defaults to the event post type).
	 */
	public function __construct( $args = array() ) {
		$this->post_type = ! empty( $args['post_type'] ) ? (string) $args['post_type'] : Event::POST_TYPE;

		// WP_List_Table runs these through sanitize_key() and uses them for the
		// table's CSS classes and the bulk-action nonce, so they stay untranslated
		// slugs: a translated label (for example "Réservations") would become
		// "rservations" and lose the `.wp-list-table.rsvps` admin styles.
		$table_args = array(
			'plural'   => 'rsvps',
			'singular' => 'rsvp',
			'ajax'     => false,
		);

		// WP_List_Table defaults 'screen' to null, so leaving the key out is the same
		// as the old explicit null and keeps the array to the shape the parent declares.
		if ( ! empty( $args['screen'] ) ) {
			$table_args['screen'] = (string) $args['screen'];
		}

		parent::__construct( $table_args );
	}

	/**
	 * Defines the columns displayed in the RSVP management table.
	 *
	 * Returns an associative array of column identifiers and their display labels.
	 * These columns represent different aspects of RSVP data including:
	 * - cb: Checkbox for bulk actions
	 * - attendee: The name/email of the person who RSVPed
	 * - response: Their RSVP status (Attending, Not Attending, etc.)
	 * - event: The associated event title
	 * - approved: Moderation status of the RSVP
	 * - date: When the RSVP was submitted
	 *
	 * @since 0.34.0
	 * @since TBD    Handles the occurrence of a repeating event.
	 *
	 * @return array<string, string> Array of column identifiers and their labels.
	 */
	public function get_columns(): array {
		return array(
			'cb'         => '<input type="checkbox" />',
			'attendee'   => __( 'Attendee', 'gatherpress' ),
			'response'   => __( 'Response', 'gatherpress' ),
			'type'       => __( 'Type', 'gatherpress' ),
			'event'      => Utility::post_type_label( 'singular_name', $this->post_type ),
			'occurrence' => __( 'Occurrence', 'gatherpress' ),
			'approved'   => __( 'Status', 'gatherpress' ),
			'checked_in' => __( 'Check-in', 'gatherpress' ),
			'date'       => __( 'Date', 'gatherpress' ),
		);
	}

	/**
	 * Filters the columns that can be hidden in Screen Options.
	 *
	 * Removes essential columns from the list of columns that users can hide
	 * via Screen Options. This ensures critical columns like 'attendee' always
	 * remain visible in the RSVP table.
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> Filtered list of columns that can be hidden.
	 */
	public function get_hideable_columns(): array {
		$essential_columns = array( 'attendee' );
		$columns           = $this->get_columns();

		foreach ( $essential_columns as $column_key ) {
			if ( isset( $columns[ $column_key ] ) ) {
				unset( $columns[ $column_key ] );
			}
		}

		return $columns;
	}

	/**
	 * Renders the filter controls beside the bulk actions.
	 *
	 * The controls are written here so the row is complete on the first paint;
	 * script attaches the searching and multiple selection to them afterwards.
	 *
	 * Top only, at every width. Core hides `.tablenav.top .actions` below
	 * 783px, which the stylesheet undoes for this group: a second copy in the
	 * bottom tablenav would show beside the first, and the bottom tablenav is
	 * not rendered at all for an empty list, which is precisely when a filter
	 * has to stay reachable to undo it.
	 *
	 * @since 0.36.0
	 * @since TBD    Handles the occurrence of a repeating event.
	 *
	 * @param string $which Which tablenav is being rendered, 'top' or 'bottom'.
	 *
	 * @return void
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$statuses  = array();
		$responses = $this->get_filtered_responses();
		$post_id   = $this->get_filtered_post_id();
		$check_in  = Check_In_Controls::get_filtered();

		foreach ( Status::filterable() as $status ) {
			$statuses[] = array(
				'value' => $status->value,
				'label' => $status->label(),
			);
		}

		printf(
			'<div class="alignleft actions gatherpress-rsvp-filters"' .
			' data-post-types="%1$s" data-post-id="%2$s" data-label="%3$s"' .
			' data-statuses="%4$s" data-selected="%5$s" data-check-in-states="%6$s"' .
			' data-check-in="%7$s" data-occurrences="%12$s" data-recurrence-id="%13$s">%8$s%9$s%10$s%11$s</div>',
			esc_attr( implode( ',', get_post_types_by_support( Event::SUPPORT ) ) ),
			absint( $post_id ),
			esc_attr__( 'Filter by event', 'gatherpress' ),
			esc_attr( (string) wp_json_encode( $statuses ) ),
			esc_attr( implode( ',', $responses ) ),
			esc_attr( (string) wp_json_encode( Check_In_Registry::get_instance()->get_options() ) ),
			esc_attr( $check_in ),
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the method.
			$this->render_event_field(),
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the method.
			$this->render_response_toggle( $responses ),
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the method.
			Check_In_Controls::render_filter( $check_in ),
			sprintf(
				'<button type="button" class="components-button is-secondary">%s</button>',
				esc_html__( 'Filter', 'gatherpress' )
			),
			esc_attr( (string) wp_json_encode( Occurrence_Link::get_instance()->occurrence_options( $post_id ) ) ),
			esc_attr( $this->get_filtered_recurrence_id() )
		);
	}

	/**
	 * The event field, before script makes it searchable.
	 *
	 * Left empty: `data-post-id` already carries the selection, and the
	 * script resolves its title along with everything else it lists.
	 *
	 * @since 0.36.0
	 *
	 * @return string The field markup.
	 */
	protected function render_event_field(): string {
		return sprintf(
			'<div class="gatherpress-rsvp-filters__event">' .
			'<label class="screen-reader-text" for="gatherpress-rsvp-event">%s</label>' .
			'<div class="components-combobox-control__suggestions-container">' .
			'<input type="text" id="gatherpress-rsvp-event" class="components-combobox-control__input"' .
			' autocomplete="off" />' .
			'</div></div>',
			esc_html__( 'Filter by event', 'gatherpress' )
		);
	}

	/**
	 * The response toggle, before script gives it a dropdown.
	 *
	 * @since 0.36.0
	 *
	 * @param string[] $responses The responses the request is filtered to.
	 *
	 * @return string The toggle markup.
	 */
	protected function render_response_toggle( array $responses ): string {
		return sprintf(
			'<div class="gatherpress-rsvp-response-filter">' .
			'<button type="button" class="components-button is-secondary has-icon%1$s" aria-label="%2$s">' .
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24"' .
			' aria-hidden="true" focusable="false">' .
			'<path d="M10 17.5H14V16H10V17.5ZM6 6V7.5H18V6H6ZM8 12.5H16V11H8V12.5Z"></path></svg>%3$s' .
			'</button></div>',
			$responses ? ' has-text' : '',
			esc_attr( $this->get_response_label( $responses ) ),
			$responses ? absint( count( $responses ) ) : ''
		);
	}

	/**
	 * The response toggle's accessible name.
	 *
	 * The control is an icon, so this is its announced name and its tooltip.
	 * Mirrors `getResponseLabel()` in the script that takes the toggle over.
	 *
	 * @since 0.36.0
	 *
	 * @param string[] $responses The responses the request is filtered to.
	 *
	 * @return string The label.
	 */
	protected function get_response_label( array $responses ): string {
		if ( empty( $responses ) ) {
			return __( 'Filter by response: all', 'gatherpress' );
		}

		if ( 1 === count( $responses ) ) {
			$status = Status::tryFrom( $responses[0] );

			return $status
				? sprintf(
					/* translators: %s: the selected response, e.g. Attending. */
					__( 'Filter by response: %s', 'gatherpress' ),
					$status->label()
				)
				: __( 'Filter by response', 'gatherpress' );
		}

		return sprintf(
			/* translators: %d: how many responses are selected. */
			__( 'Filter by response: %d selected', 'gatherpress' ),
			count( $responses )
		);
	}

	/**
	 * Adds the response filter to a comment query, when one is requested.
	 *
	 * `WP_Comment_Query` has no native `tax_query`; `Rsvp\Query` grafts one on
	 * via `comments_clauses`.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $args The comment query arguments.
	 *
	 * @return array<string, mixed> The arguments, filtered when a response was requested.
	 */
	protected function add_response_filter( array $args ): array {
		$responses = $this->get_filtered_responses();

		if ( empty( $responses ) ) {
			return $args;
		}

		$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy' => Status::TAXONOMY,
				'field'    => 'slug',
				'terms'    => $responses,
			),
		);

		return $args;
	}

	/**
	 * The response statuses the current request is filtered to.
	 *
	 * Unknown values are dropped so a hand-edited URL cannot query arbitrary
	 * terms.
	 *
	 * @since 0.36.0
	 *
	 * @return string[] Status slugs, empty when unfiltered.
	 */
	public function get_filtered_responses(): array {
		$response = Utility::get_request_input( 'response' );

		if ( empty( $response ) ) {
			return array();
		}

		$requested = explode( ',', $response );
		$allowed   = array_map(
			static fn( Status $status ): string => $status->value,
			Status::filterable()
		);

		return array_values( array_intersect( $requested, $allowed ) );
	}

	/**
	 * The event ID the current request is filtered to, if any.
	 *
	 * A non-scalar reads as unfiltered: `post_id[]=9` would otherwise cast to
	 * 1 and filter the screen to whichever post holds that ID.
	 *
	 * @since 0.36.0
	 *
	 * @return int The event post ID, or 0 when unfiltered.
	 */
	public function get_filtered_post_id(): int {
		// get_http_input() reads a non-scalar as '', which absint() turns into 0.
		return absint( Utility::get_request_input( 'post_id' ) );
	}

	/**
	 * The occurrence of a repeating event the current request is filtered to, if any.
	 *
	 * Only one of the filtered event's occurrences with RSVPs counts. A bookmarked
	 * occurrence a schedule change has since moved is followed to where it went.
	 *
	 * @since TBD
	 *
	 * @return string The recurrence ID, or an empty string when unfiltered.
	 */
	public function get_filtered_recurrence_id(): string {
		$recurrence_id = (string) Utility::get_request_input( 'recurrence_id' );
		$post_id       = $this->get_filtered_post_id();
		$link          = Occurrence_Link::get_instance();

		if ( ! $post_id || '' === $recurrence_id ) {
			return '';
		}

		$recurrence_id = $link->current_id( $post_id, $recurrence_id );

		return in_array( $recurrence_id, $link->occurrences_with_rsvps( $post_id ), true ) ? $recurrence_id : '';
	}

	/**
	 * The Occurrence column: the occurrence of a repeating event an RSVP is for.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $item The row, with the `recurrence_id` that `get_rsvps()` read for the whole page.
	 *
	 * @return string The occurrence, or a dash for an event not kept per occurrence.
	 */
	public function column_occurrence( array $item ): string {
		$link          = Occurrence_Link::get_instance();
		$recurrence_id = array_key_exists( 'recurrence_id', $item )
			? $item['recurrence_id']
			: $link->occurrence_of( (int) ( $item['comment_ID'] ?? 0 ) );

		return null === $recurrence_id ? '-' : esc_html(
			$link->occurrence_label( (int) ( $item['comment_post_ID'] ?? 0 ), $recurrence_id )
		);
	}

	/**
	 * Narrow an RSVP query on the filtered event to the filtered occurrence, if any.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args The query args, with `post_id`.
	 *
	 * @return array<string, mixed> The args.
	 */
	private function add_occurrence_filter( array $args ): array {
		$recurrence_id = $this->get_filtered_recurrence_id();

		if ( '' !== $recurrence_id ) {
			$args[ Occurrence_Link::QUERY_VAR ] = $recurrence_id;
		}

		return $args;
	}

	/**
	 * Registers column management functionality for the Screen Options panel.
	 *
	 * Sets up the necessary hooks to enable column visibility options in the Screen Options
	 * dropdown. Uses the get_hideable_columns() method to filter which columns can be
	 * hidden, ensuring essential columns remain visible. Must be called during screen
	 * initialization.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_column_options(): void {
		$screen = get_current_screen();

		if ( empty( $screen ) ) {
			return;
		}

		$screen->add_option( 'columns', array() );

		add_filter(
			sprintf( 'manage_%s_columns', sanitize_key( $screen->id ) ),
			array( $this, 'get_hideable_columns' )
		);
	}

	/**
	 * Retrieves the list of columns that are currently hidden via Screen Options.
	 *
	 * Gets the user's preferred column visibility settings for the current screen.
	 * These settings are stored in user meta and allow users to customize which
	 * columns they want to see in the RSVP table. The method handles cases where
	 * the screen object might not be available or user settings might not exist.
	 *
	 * @since 0.34.0
	 *
	 * @return string[] List of column identifiers that should be hidden from display.
	 */
	public function get_hidden_columns(): array {
		$screen = get_current_screen();

		if ( empty( $screen ) ) {
			return array();
		}

		$hidden = get_user_option(
			sprintf( 'manage%scolumnshidden', sanitize_key( $screen->id ) )
		);

		return ( is_array( $hidden ) ) ? $hidden : array();
	}

	/**
	 * Defines which columns in the RSVP table can be sorted.
	 *
	 * Returns an array of column identifiers with their sorting configuration.
	 * Each entry includes the column name and a boolean indicating whether it
	 * should be the default sort column (true) or not (false).
	 *
	 * Sortable columns include:
	 * - attendee: The RSVP attendee name
	 * - response: The RSVP response type (Attending, Not Attending, etc.)
	 * - event: The event title
	 * - approved: The approval status
	 * - date: The RSVP submission date (default sort column)
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, array{0: string, 1: bool}> Sortable column identifiers and their configurations.
	 */
	protected function get_sortable_columns(): array {
		return array(
			'attendee' => array( 'attendee', false ),
			'response' => array( 'response', false ),
			'event'    => array( 'event', false ),
			'approved' => array( 'approved', false ),
			'date'     => array( 'date', true ),
		);
	}

	/**
	 * Prepares items for display in the RSVP table.
	 *
	 * Sets up the table headers, determines pagination settings, and retrieves
	 * the appropriate RSVP items for the current page view. Actions are processed
	 * earlier, before the screen sends output (see `process_bulk_action()`). The method:
	 * - Configures columns (visible, hidden, and sortable)
	 * - Determines the appropriate per-page count (from user preferences or default)
	 * - Calculates pagination parameters based on total items and per-page count
	 * - Fetches the RSVP items for the current page
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$columns  = $this->get_columns();
		$hidden   = $this->get_hidden_columns();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		$user     = get_current_user_id();
		$option   = sprintf( '%s_per_page', Rsvp::COMMENT_TYPE );
		$per_page = get_user_meta( $user, $option, true );
		$per_page = is_numeric( $per_page ) ? (int) $per_page : 0;

		// A stored preference of zero or less would divide the total by a non-positive
		// number when the page count is calculated below.
		if ( 1 > $per_page ) {
			$per_page = self::DEFAULT_PER_PAGE;
		}

		$current_page = $this->get_pagenum();
		$total_items  = $this->get_rsvp_count();

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total_items / $per_page ),
			)
		);

		$this->items = $this->get_rsvps( $per_page, $current_page );
	}

	/**
	 * Retrieves RSVP comments for display in the admin table with pagination and filtering.
	 *
	 * Fetches RSVP comments with support for:
	 * - Pagination (per page count and page number)
	 * - Search filtering (by name, email, IP address, or event title)
	 * - Event/post filtering
	 * - Status filtering (approved, pending, spam)
	 * - Custom ordering and sorting
	 *
	 * The method transforms comment objects into arrays and adds additional data
	 * like event titles for display purposes.
	 *
	 * @since 0.34.0
	 * @since TBD    Handles the occurrence of a repeating event.
	 *
	 * @param ?int $per_page    Optional. Number of items per page. Default null (uses DEFAULT_PER_PAGE).
	 * @param int  $page_number Optional. Current page number. Default 1.
	 *
	 * @return array<int, array<string, mixed>> Array of RSVP comment data prepared for display.
	 */
	private function get_rsvps( ?int $per_page = null, int $page_number = 1 ): array {
		$rsvp_query = Query::get_instance();

		if ( null === $per_page ) {
			$per_page = self::DEFAULT_PER_PAGE;
		}

		$offset = ( $page_number - 1 ) * $per_page;

		$args = array(
			'number'    => $per_page,
			'offset'    => $offset,
			'status'    => self::ALL_STATUSES,
			'post_type' => $this->post_type,
		);

		$search = Utility::get_request_input( 's' );

		if ( ! empty( $search ) ) {
			if ( filter_var( $search, FILTER_VALIDATE_IP ) ) {
				$args['author_ip'] = $search;
			} else {
				add_filter(
					'comments_clauses',
					static function ( $clauses ) use ( $search ): array {
						global $wpdb;
						$search_term = '%' . $wpdb->esc_like( $search ) . '%';

						$clauses['where'] .= $wpdb->prepare(
							' AND (comment_author LIKE %s OR comment_author_email LIKE %s OR ' .
							"{$wpdb->posts}.post_title LIKE %s)",
							$search_term,
							$search_term,
							$search_term
						);

						return $clauses;
					}
				);
			}
		}

		$user_id = Utility::get_request_input( 'user_id' );

		if ( ! empty( $user_id ) ) {
			$args['user_id'] = intval( $user_id );
		}

		$post_id = $this->get_filtered_post_id();

		if ( $post_id ) {
			$args['post_id'] = $post_id;
			$args            = $this->add_occurrence_filter( $args );
		}

		$status = Utility::get_request_input( 'status' );

		if ( in_array( $status, array( 'approved', 'pending', 'spam' ), true ) ) {
			if ( 'approved' === $status ) {
				$args['status'] = 'approve';
			} elseif ( 'spam' === $status ) {
				$args['status'] = 'spam';
			} else {
				$args['status'] = 'hold';
			}
		}

		$orderby = Utility::get_request_input( 'orderby' );
		$order   = Utility::get_request_input( 'order' );

		$args['orderby'] = '' !== $orderby ? $orderby : 'comment_date';
		$args['order']   = '' !== $order ? $order : 'DESC';

		$items  = $rsvp_query->get_rsvps( Check_In_Controls::filter_query( $this->add_response_filter( $args ) ) );
		$states = Storage::hydrate_many( $items );

		// The events, before their titles, links and occurrences are read below.
		$this->load_events( $items );

		$occurrences = Occurrence_Link::get_instance()->occurrences_of( $items );

		return array_map(
			static function ( $item ) use ( $states, $occurrences ): array {
				$item_array                  = (array) $item;
				$item_array['event_title']   = get_the_title( (int) $item->comment_post_ID );
				$item_array['state']         = $states[ (int) $item->comment_ID ] ?? null;
				$item_array['recurrence_id'] = $occurrences[ (int) $item->comment_ID ];

				return $item_array;
			},
			$items
		);
	}

	/**
	 * Loads the events of a page of RSVPs, and the overrides of their occurrences, together.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $items The RSVP comments.
	 *
	 * @return void
	 */
	private function load_events( array $items ): void {
		$post_ids = array_unique( array_map( 'intval', array_column( $items, 'comment_post_ID' ) ) );

		// With their terms and meta, which the Occurrence column reads for each event's status, dates and repeat rules.
		_prime_post_caches( $post_ids );

		Overrides::get_instance()->prime( array_filter( array_map( 'get_post', $post_ids ) ) );
	}

	/**
	 * Retrieves the total count of RSVP comments based on filter criteria.
	 *
	 * Counts RSVP comments with optional filtering by search term, post/event ID,
	 * and approval status. Uses the get_rsvps() method with the count parameter
	 * to efficiently retrieve only the count value.
	 *
	 * @since 0.34.0
	 * @since TBD    Handles the occurrence of a repeating event.
	 *
	 * @return int The total number of RSVP comments matching the current filters.
	 */
	private function get_rsvp_count(): int {
		$rsvp_query = Query::get_instance();
		$args       = array(
			'count'     => true,
			'status'    => self::ALL_STATUSES,
			'post_type' => $this->post_type,
		);

		$user_id = Utility::get_request_input( 'user_id' );

		if ( ! empty( $user_id ) ) {
			$args['user_id'] = intval( $user_id );
		}

		$search_term = Utility::get_request_input( 's' );

		if ( ! empty( $search_term ) ) {
			$args['search'] = $search_term;
		}

		$post_id = $this->get_filtered_post_id();

		if ( $post_id ) {
			$args['post_id'] = $post_id;
			$args            = $this->add_occurrence_filter( $args );
		}

		$status = Utility::get_request_input( 'status' );

		if ( in_array( $status, array( 'approved', 'pending', 'spam' ), true ) ) {
			if ( 'approved' === $status ) {
				$args['status'] = 'approve';
			} elseif ( 'spam' === $status ) {
				$args['status'] = 'spam';
			} else {
				$args['status'] = 'hold';
			}
		}

		return $rsvp_query->get_rsvps( Check_In_Controls::filter_query( $this->add_response_filter( $args ) ) );
	}

	/**
	 * Renders default column content for RSVP table columns without specific renderers.
	 *
	 * Handles the rendering of various columns in the RSVP admin table by processing
	 * the comment data based on the column name. Specifically manages:
	 * - 'response': Shows the RSVP response status (Attending, Not Attending, etc.)
	 * - 'event': Displays a link to the associated event
	 * - 'approved': Shows the approval status (Approved, Pending, Spam)
	 * - 'date': Formats and displays the RSVP submission date
	 * - Any other column: Attempts to display the corresponding data from the item
	 *
	 * @since 0.34.0
	 *
	 * @param object|array<string, mixed> $item        RSVP comment data containing various properties like comment_ID.
	 * @param string                      $column_name The name of the column being rendered.
	 *
	 * @return string Formatted content for the specified column.
	 */
	public function column_default( $item, $column_name ): string {
		// Rows are comments cast to arrays by get_rsvps(); normalize anything else
		// the parent hands over, the same way column_cb() does.
		$item       = (array) $item;
		$comment_id = (int) ( $item['comment_ID'] ?? 0 );

		// Default fall-through (matches the original switch's `default` arm).
		$output = isset( $item[ $column_name ] ) && is_scalar( $item[ $column_name ] )
			? (string) $item[ $column_name ]
			: '-';

		switch ( $column_name ) {
			case 'response':
				// The status doesn't depend on whose RSVP it is, so one without a state still has it.
				$state  = $item['state'] ?? null;
				$status = $state instanceof State ? $state->data->status : Storage::get_status( $comment_id );
				// A schedule change takes the status of an RSVP it moves or cancels.
				$label  = Status::NO_STATUS !== $status ? $status->label() : Schedule_Change::label( $comment_id );
				$output = '' !== $label ? $label : '-';
				break;
			case 'event':
				$event_title = is_scalar( $item['event_title'] ?? null ) ? (string) $item['event_title'] : '';
				$event_link  = get_permalink( (int) ( $item['comment_post_ID'] ?? 0 ) );

				// An RSVP row outlives the post it points at, so a deleted event has
				// neither a permalink nor a title. Show whatever is left of it.
				if ( false === $event_link ) {
					$output = '' !== $event_title ? wp_kses_post( $event_title ) : '-';
					break;
				}

				$output = '<a href="' . esc_url( $event_link ) . '">' . wp_kses_post( $event_title ) . '</a>';
				break;
			case 'approved':
				$statuses = array(
					'1'    => __( 'Approved', 'gatherpress' ),
					'0'    => __( 'Pending', 'gatherpress' ),
					'spam' => __( 'Spam', 'gatherpress' ),
				);
				$approved = is_scalar( $item['comment_approved'] ?? null )
					? (string) $item['comment_approved']
					: '';

				// Core stores other values here too ('trash', 'post-trashed'), which
				// this table has no label for.
				$output = $statuses[ $approved ] ?? '-';
				break;
			case 'checked_in':
				$output = Check_In_Controls::render_cell( $item, $this->get_attendee_name( $item ) );
				break;
			case 'date':
				$output = sprintf(
					/* translators: 1: RSVP date, 2: RSVP time. */
					__( '%1$s at %2$s', 'gatherpress' ),
					/* translators: RSVP date format. See https://www.php.net/manual/datetime.format.php */
					get_comment_date( __( 'Y/m/d', 'gatherpress' ), $comment_id ),
					/* translators: RSVP time format. See https://www.php.net/manual/datetime.format.php */
					get_comment_date( __( 'g:i a', 'gatherpress' ), $comment_id )
				);
				break;
			case 'type':
				$state    = $item['state'] ?? null;
				$provider = $state instanceof State ? $state->provider : null;
				$comment  = $provider ? null : Comment_Access::get_stored_comment( $comment_id );

				// An RSVP without a state, such as one whose account was deleted, can still have a provider.
				if ( $comment ) {
					$provider = Provider_Registry::get_instance()->for_comment( $comment );
				}

				$output = $provider ? $provider::get_label() : '-';
				break;
			default:
				// Default assignment already covers this arm.
				break;
		}

		return $output;
	}

	/**
	 * Renders the checkbox column for bulk actions in the RSVP table.
	 *
	 * Generates a checkbox input element for each RSVP record that allows users
	 * to select multiple entries for performing bulk actions. The checkbox value
	 * is set to the comment ID. A visually hidden label names the checkbox after
	 * the attendee — mirroring core's post/comment list tables — so screen-reader
	 * users know which entry each checkbox selects.
	 *
	 * @since 0.34.0
	 * @since 0.35.0 Row checkboxes carry a visually hidden label naming the attendee.
	 *
	 * @param array<string, mixed>|object $item RSVP comment data containing the comment_ID.
	 *
	 * @return string HTML markup for the labeled checkbox input element.
	 */
	public function column_cb( $item ): string {
		$item       = (array) $item;
		$comment_id = intval( $item['comment_ID'] );

		return sprintf(
			'<label class="label-covers-full-cell" for="cb-select-%1$d">' .
			'<span class="screen-reader-text">%2$s</span></label>' .
			'<input id="cb-select-%1$d" type="checkbox" name="gatherpress_rsvp_id[]" value="%1$d" />',
			$comment_id,
			esc_html(
				sprintf(
					/* translators: %s: Attendee name. */
					__( 'Select %s', 'gatherpress' ),
					$this->get_attendee_name( $item )
				)
			)
		);
	}

	/**
	 * Resolves the display name for an RSVP entry.
	 *
	 * The RSVP's provider names it, such as by an account's display name. Without
	 * a name from the provider, as for open (account-less) RSVPs and those whose
	 * account was deleted, the submitted author name is used. Used by the
	 * Attendee column too, and always returns a non-empty name so the checkbox
	 * label never renders as a bare "Select ".
	 *
	 * @since 0.35.0
	 * @since TBD    Reads the name from the RSVP's provider.
	 *
	 * @param array<string, mixed> $item RSVP comment data.
	 *
	 * @return string The attendee's display name.
	 */
	protected function get_attendee_name( array $item ): string {
		$state = $item['state'] ?? null;
		$name  = '';

		// The provider knows how to name its own identities: an account's display
		// name for users, nothing for an address or URL.
		if ( $state instanceof State ) {
			$name = trim( $state->provider->get_display_name( $state->data->identity ) );
		}

		if ( '' === $name ) {
			$name = trim( (string) ( $item['comment_author'] ?? '' ) );
		}

		return '' !== $name ? $name : __( 'Unknown', 'gatherpress' );
	}

	/**
	 * Renders the 'Attendee' column for an RSVP entry in the admin table.
	 *
	 * Generates the HTML content for the attendee column in the RSVP management table,
	 * including attendee information and action links (approve, unapprove, spam, not spam, delete).
	 * The method creates different action links based on the current status of the RSVP comment
	 * and handles security by creating nonces for each action.
	 *
	 * The avatar comes from the RSVP's provider, so any provider, including external
	 * ones, shows what it knows about its identities. The name links to the account's
	 * edit screen for a viewer who can edit that account.
	 *
	 * @since 0.34.0
	 * @since TBD    Reads the name and avatar from the RSVP's provider, and links the name to the account.
	 *
	 * @param array<string, mixed> $item RSVP comment data for the RSVP entry.
	 *
	 * @return string HTML content for the attendee column, including attendee information and action links.
	 */
	public function column_attendee( array $item ): string {
		// Use current URL to preserve all filtering parameters.
		// INPUT_SERVER is unreliable under FastCGI.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$current_url = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		// The counts of the last action stay out of the links, so they cannot
		// report that action again after the next one.
		$current_url = remove_query_arg( self::RESULT_ARGS, $current_url );
		$nonce       = wp_create_nonce( Rsvp::COMMENT_TYPE );
		$actions     = array();
		$is_approved = ( '1' === $item['comment_approved'] );
		$is_spam     = ( 'spam' === $item['comment_approved'] );
		// One a schedule change moved or canceled is only a record, which nothing brings back.
		$is_record = in_array( $item['comment_approved'], Schedule_Change::RECORDS, true );

		$action_definitions = array(
			'approve'   => array(
				'condition' => ! $is_approved && ! $is_spam && ! $is_record,
				'label'     => __( 'Approve', 'gatherpress' ),
				'action'    => 'approve',
			),
			'unapprove' => array(
				'condition' => $is_approved,
				'label'     => __( 'Unapprove', 'gatherpress' ),
				'action'    => 'unapprove',
			),
			'spam'      => array(
				'condition' => ! $is_spam && ! $is_record,
				'label'     => __( 'Spam', 'gatherpress' ),
				'action'    => 'spam',
			),
			'not-spam'  => array(
				'condition' => $is_spam,
				'label'     => __( 'Not Spam', 'gatherpress' ),
				'action'    => 'unspam',
			),
			'delete'    => array(
				'condition'    => true,
				'label'        => __( 'Delete', 'gatherpress' ),
				'action'       => 'delete',
				'class'        => 'submitdelete',
				'custom_nonce' => 'gatherpress_rsvp_action',
			),
		);

		foreach ( $action_definitions as $key => $definition ) {
			if ( $definition['condition'] ) {
				$link_args = array(
					'action'              => $definition['action'],
					'gatherpress_rsvp_id' => $item['comment_ID'],
					'_wpnonce'            => isset( $definition['custom_nonce'] ) ?
						wp_create_nonce( $definition['custom_nonce'] ) :
						$nonce,
				);

				$class_attr = isset( $definition['class'] ) ? ' class="' . esc_attr( $definition['class'] ) . '"' : '';

				$actions[ $key ] = sprintf(
					'<a href="%s"%s>%s</a>',
					esc_url( add_query_arg( $link_args, $current_url ) ),
					$class_attr,
					$definition['label']
				);
			}
		}

		$state       = $item['state'] ?? null;
		$email       = (string) $item['comment_author_email'];
		$profile_url = $state instanceof State ? (string) $state->provider->get_url( $state->data->identity ) : '';
		$avatar_url  = $state instanceof State ? $state->provider->get_avatar_url( $state->data->identity ) : null;

		// Empty for anything but a web address, so the template doesn't print a link that goes nowhere.
		$profile_url = esc_url_raw( $profile_url, array( 'http', 'https' ) );

		// An account's address is the account's, not the one the RSVP was filled in with.
		// `Storage::hydrate_many()` loaded the user. A deleted account keeps the RSVP's own address.
		if ( ! empty( $item['user_id'] ) ) {
			$user = get_userdata( (int) $item['user_id'] );

			if ( $user ) {
				$email       = $user->user_email;
				$profile_url = get_edit_user_link( $user->ID ); // Empty when the viewer can't edit this user.
			}
		}

		$ip_search_url = add_query_arg(
			array(
				'post_type' => $this->post_type,
				'page'      => Rsvp::COMMENT_TYPE,
				's'         => $item['comment_author_IP'],
			),
			admin_url( 'edit.php' )
		);

		$template = Utility::render_template(
			sprintf( '%s/includes/templates/admin/rsvp/attendee.php', GATHERPRESS_CORE_PATH ),
			array(
				'comment'       => $item,
				'username'      => $this->get_attendee_name( $item ),
				'email'         => $email,
				'avatar_url'    => $avatar_url,
				'profile_url'   => $profile_url,
				'ip_search_url' => $ip_search_url,
			),
			false
		);

		return $template . $this->row_actions( $actions );
	}

	/**
	 * Retrieves the available bulk actions for the RSVP table.
	 *
	 * Returns an array of bulk actions that can be performed on multiple RSVP entries
	 * simultaneously. Actions include approve, unapprove, and delete. Access is restricted
	 * based on user capabilities.
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> An associative array of bulk action identifiers and their labels.
	 */
	public function get_bulk_actions(): array {
		if ( ! current_user_can( Rsvp::CAPABILITY ) ) {
			return array();
		}

		return array(
			'approve'   => __( 'Approve', 'gatherpress' ),
			'unapprove' => __( 'Unapprove', 'gatherpress' ),
			...Check_In_Controls::get_actions(),
			'spam'      => __( 'Mark as Spam', 'gatherpress' ),
			'unspam'    => __( 'Not Spam', 'gatherpress' ),
			'delete'    => __( 'Delete', 'gatherpress' ),
		);
	}

	/**
	 * Displays a single row in the RSVP list table.
	 *
	 * Renders an individual row in the RSVP table with appropriate CSS classes
	 * based on the approval status. Also handles capability checks to ensure
	 * only authorized users can view the row.
	 *
	 * @since 0.34.0
	 *
	 * @param object|array<string, mixed> $item RSVP comment data, either as an object or an associative array.
	 *                                          Contains properties/keys like 'comment_ID' and 'comment_approved'.
	 *
	 * @return void The method outputs HTML directly and doesn't return a value.
	 */
	public function single_row( $item ): void {
		if ( ! current_user_can( Rsvp::CAPABILITY ) ) {
			return;
		}

		// Rows are comments cast to arrays by get_rsvps(); normalize anything else
		// the parent hands over, the same way column_cb() does.
		$item = (array) $item;

		if ( '1' === $item['comment_approved'] ) {
			$status = 'approved';
		} elseif ( 'spam' === $item['comment_approved'] ) {
			$status = 'spam';
		} elseif ( in_array( $item['comment_approved'], Schedule_Change::RECORDS, true ) ) {
			$status = $item['comment_approved'];
		} else {
			$status = 'unapproved';
		}

		$odd_or_even = 'odd';

		echo '<tr id="' . esc_attr( 'gatherpress-rsvp-' . $item['comment_ID'] ) . '" class="' .
			esc_attr( 'gatherpress-rsvp ' . $odd_or_even . ' ' . $status ) . '">';

		$this->single_row_columns( $item );

		echo '</tr>';
	}

	/**
	 * Processes bulk actions for multiple RSVPs.
	 *
	 * Handles security verification and processes bulk operations such as approval,
	 * unapproval, marking as spam, or deletion of RSVPs. Requires appropriate nonce
	 * verification and capability checks before processing any actions.
	 *
	 * Runs from the screen's `load-` action, before any output, so the screen
	 * can redirect to `get_action_redirect_url()` with the result.
	 *
	 * @since 0.34.0
	 * @since 0.37.0 Returns the result, and no longer runs while the screen renders.
	 *
	 * @return array<string, int> How many RSVPs each result covers, keyed by one of `RESULT_ARGS`.
	 *                            Empty when no action was processed.
	 */
	public function process_bulk_action(): array {
		// Requests reach this method carrying different nonces under `_wpnonce`
		// depending on how they were made: core's `bulk-<plural>` nonce from the
		// bulk form, the comment-type nonce from the view links, and the
		// dedicated `gatherpress_rsvp_action` nonce from the row-action delete
		// link, which is why that one only counts for `delete`. Any single valid
		// pairing is enough; the capability check below is what authorizes the
		// action.
		$nonces = array();

		$nonce = Utility::get_request_input( '_wpnonce' );

		if ( '' !== $nonce ) {
			$nonces[] = $nonce;
		}

		$nonce_actions = array(
			sprintf( 'bulk-%s', $this->_args['plural'] ),
			Rsvp::COMMENT_TYPE,
		);

		if ( 'delete' === $this->current_action() ) {
			$nonce_actions[] = 'gatherpress_rsvp_action';
		}

		$valid_nonce = false;

		foreach ( $nonces as $nonce ) {
			foreach ( $nonce_actions as $nonce_action ) {
				if ( wp_verify_nonce( $nonce, $nonce_action ) ) {
					$valid_nonce = true;

					break 2;
				}
			}
		}

		if ( ! $valid_nonce || ! current_user_can( Rsvp::CAPABILITY ) ) {
			return array();
		}

		$rsvp_ids = array();

		// Direct read on purpose: the value can be an array, and
		// Utility::get_http_input() only returns strings.
		if ( isset( $_REQUEST['gatherpress_rsvp_id'] ) ) {
			// `map_deep` casts via intval on every leaf — handles both the
			// scalar (single-row delete link) and array (bulk-action checkbox)
			// shapes in one expression, sanitizing at the read site so PHPCS
			// doesn't see an unsanitized intermediate.
			$rsvp_ids = (array) map_deep( wp_unslash( $_REQUEST['gatherpress_rsvp_id'] ), 'intval' );
		}

		if ( empty( $rsvp_ids ) ) {
			return array();
		}

		$current_action    = $this->current_action();
		$action_status_map = array(
			'approve'   => 'approve',
			'unapprove' => 'hold',
			'spam'      => 'spam',
			'unspam'    => 'approve',
		);
		// The query arg that carries each status action's count to the notice.
		$action_result_map = array(
			'approve'   => 'approved',
			'unapprove' => 'unapproved',
			'spam'      => 'spammed',
			'unspam'    => 'unspammed',
		);
		// The status `wp_get_comment_status()` reports after each status action.
		$status_after_map = array(
			'approve' => 'approved',
			'hold'    => 'unapproved',
			'spam'    => 'spam',
		);
		$result           = array();

		// Counts each RSVP the action was applied to, as edit-comments.php does.
		// An RSVP the action could not change, for example one deleted in
		// another tab, counts under 'failed' instead.
		if ( 'delete' === $current_action ) {
			$result['deleted'] = 0;

			foreach ( $rsvp_ids as $rsvp_id ) {
				$outcome = wp_delete_comment( $rsvp_id, true ) ? 'deleted' : 'failed';

				$result[ $outcome ] = ( $result[ $outcome ] ?? 0 ) + 1;
			}
		} elseif ( is_string( $current_action ) && isset( Check_In_Controls::get_actions()[ $current_action ] ) ) {
			$result = array(
				'check_in_updated' => 0,
				'skipped'          => 0,
			);

			foreach ( $rsvp_ids as $rsvp_id ) {
				$applied = Check_In_Controls::apply_action( $rsvp_id, $current_action );
				$outcome = match ( $applied ) {
					true    => 'check_in_updated',
					false   => 'failed',
					default => 'skipped',
				};

				$result[ $outcome ] = ( $result[ $outcome ] ?? 0 ) + 1;
			}
		} elseif ( isset( $action_status_map[ $current_action ] ) ) {
			$status     = $action_status_map[ $current_action ];
			$result_arg = $action_result_map[ $current_action ];

			$result[ $result_arg ] = 0;

			foreach ( $rsvp_ids as $rsvp_id ) {
				// Core clones the comment before it checks that it exists, so
				// a missing RSVP would stop the request with a fatal error.
				// One a schedule change moved or canceled stays a record.
				if ( get_comment( $rsvp_id ) && '' === Schedule_Change::label( $rsvp_id ) ) {
					wp_set_comment_status( $rsvp_id, $status );
				}

				// wp_set_comment_status() also returns false when the RSVP
				// already has the status, so check the status it ends with.
				$outcome = wp_get_comment_status( $rsvp_id ) === $status_after_map[ $status ] ? $result_arg : 'failed';

				$result[ $outcome ] = ( $result[ $outcome ] ?? 0 ) + 1;
			}
		}

		return $result;
	}

	/**
	 * Builds the URL to redirect to after an action, with its result.
	 *
	 * Starts from the current screen, so the filters, search and page stay,
	 * and drops the action, its IDs and its nonce, so a reload cannot repeat
	 * it. The counts go on as query args for `get_action_notice()`.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, int> $result Counts from `process_bulk_action()`, keyed by result arg.
	 *
	 * @return string The URL to redirect to.
	 */
	public function get_action_redirect_url( array $result ): string {
		// INPUT_SERVER is unreliable under FastCGI.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$current_url = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$clean_url   = remove_query_arg(
			array_merge(
				array( 'action', 'action2', 'gatherpress_rsvp_id', '_wpnonce', '_wp_http_referer' ),
				self::RESULT_ARGS
			),
			$current_url
		);

		return add_query_arg( $result, $clean_url );
	}

	/**
	 * Gets the notice that reports the result of the last action.
	 *
	 * Reads the counts that `get_action_redirect_url()` put on the URL, and
	 * says what happened in one line per result, as edit-comments.php does.
	 *
	 * @since 0.37.0
	 *
	 * @return string The notice markup, or an empty string when there is no result to show.
	 */
	public function get_action_notice(): string {
		// A request that still carries an action was not redirected, for
		// example because its nonce expired, so the counts on its URL are
		// from an earlier action and do not describe this one.
		if ( $this->current_action() ) {
			return '';
		}

		$messages = array();
		$changed  = 0;
		$failed   = 0;

		foreach ( self::RESULT_ARGS as $result_arg ) {
			$count = (int) Utility::get_http_input( INPUT_GET, $result_arg, 'absint' );

			if ( 0 < $count ) {
				$messages[] = sprintf( $this->get_result_message( $result_arg, $count ), number_format_i18n( $count ) );

				if ( 'failed' === $result_arg ) {
					$failed += $count;
				} elseif ( 'skipped' !== $result_arg ) {
					$changed += $count;
				}
			}
		}

		if ( empty( $messages ) ) {
			return '';
		}

		return wp_get_admin_notice(
			implode( "<br />\n", array_map( 'esc_html', $messages ) ),
			array(
				'id'          => 'moderated',
				// Only skipped RSVPs means the action changed nothing, and a
				// failed one means it did not do all it was asked to.
				'type'        => 0 < $changed && 0 === $failed ? 'success' : 'warning',
				'dismissible' => true,
			)
		);
	}

	/**
	 * Gets the message format for one result of an action.
	 *
	 * @since 0.37.0
	 *
	 * @param string $result_arg One of `RESULT_ARGS`.
	 * @param int    $count      How many RSVPs the result covers.
	 *
	 * @return string The message, with `%s` for the count.
	 */
	private function get_result_message( string $result_arg, int $count ): string {
		return match ( $result_arg ) {
			/* translators: %s: Number of RSVPs. */
			'approved'         => _n( '%s RSVP approved.', '%s RSVPs approved.', $count, 'gatherpress' ),
			/* translators: %s: Number of RSVPs. */
			'unapproved'       => _n( '%s RSVP unapproved.', '%s RSVPs unapproved.', $count, 'gatherpress' ),
			/* translators: %s: Number of RSVPs. */
			'spammed'          => _n( '%s RSVP marked as spam.', '%s RSVPs marked as spam.', $count, 'gatherpress' ),
			/* translators: %s: Number of RSVPs. */
			'unspammed'        => _n(
				'%s RSVP marked as not spam.',
				'%s RSVPs marked as not spam.',
				$count,
				'gatherpress'
			),
			/* translators: %s: Number of RSVPs. */
			'deleted'          => _n(
				'%s RSVP permanently deleted.',
				'%s RSVPs permanently deleted.',
				$count,
				'gatherpress'
			),
			/* translators: %s: Number of RSVPs. */
			'check_in_updated' => _n(
				'Check-in updated for %s RSVP.',
				'Check-in updated for %s RSVPs.',
				$count,
				'gatherpress'
			),
			/* translators: %s: Number of RSVPs. */
			'skipped'          => _n(
				'%s RSVP skipped, because only an approved RSVP has a check-in.',
				'%s RSVPs skipped, because only an approved RSVP has a check-in.',
				$count,
				'gatherpress'
			),
			// The last of RESULT_ARGS, 'failed'.
			/* translators: %s: Number of RSVPs. */
			default            => _n(
				'%s RSVP could not be changed.',
				'%s RSVPs could not be changed.',
				$count,
				'gatherpress'
			),
		};
	}

	/**
	 * Gets the current-view attributes for status links.
	 *
	 * The active view carries the `current` CSS class plus
	 * `aria-current="page"` so assistive technology announces which status
	 * filter is selected — the visual `current` styling alone conveys
	 * nothing programmatically. Mirrors the Events list views
	 * (`Admin_List`).
	 *
	 * @since 0.34.0
	 * @since 0.35.0 Active link also carries `aria-current="page"`.
	 *
	 * @param string $status_key The status key to check.
	 * @param string $current    The currently active status.
	 *
	 * @return string The class and aria-current attributes, or empty string.
	 */
	private function get_current_class_attr( string $status_key, string $current ): string {
		return $status_key === $current ? ' class="current" aria-current="page"' : '';
	}

	/**
	 * Retrieves the list of views available on this table.
	 *
	 * Overrides parent method to add custom views for RSVP management.
	 * Note: This method processes request parameters for view state only,
	 * actual data operations are handled separately with nonce verification.
	 *
	 * @since 0.34.0
	 * @since TBD    Handles the occurrence of a repeating event.
	 *
	 * @global string $post_type
	 * @return array<string, string> An array of HTML links for different views, keyed by view slug.
	 */
	public function get_views(): array {
		$rsvp_query   = Query::get_instance();
		$status_links = array();
		$current      = 'all';

		$post_id = $this->get_filtered_post_id();

		// Check for current view status (doesn't require nonce).
		$user_id = Utility::get_request_input( 'user_id' );
		$status  = Utility::get_request_input( 'status', 'sanitize_key' );

		if ( '' !== $user_id ) {
			if ( get_current_user_id() === absint( $user_id ) ) {
				$current = 'mine';
			}
		} elseif ( '' !== $status ) {
			$current = $status;
		}

		$base_url_args = array(
			'post_type' => $this->post_type,
			'page'      => Rsvp::COMMENT_TYPE,
			'_wpnonce'  => wp_create_nonce( Rsvp::COMMENT_TYPE ),
		);

		// Preserve post_id filter in base URL, with its occurrence.
		if ( $post_id ) {
			$base_url_args['post_id']       = $post_id;
			$base_url_args['recurrence_id'] = $this->get_filtered_recurrence_id();
		}

		// Switching view keeps the response filter rather than widening the list.
		$responses = $this->get_filtered_responses();

		if ( ! empty( $responses ) ) {
			$base_url_args['response'] = implode( ',', $responses );
		}

		$check_in = Check_In_Controls::get_filtered();

		if ( '' !== $check_in ) {
			$base_url_args['check_in'] = $check_in;
		}

		$base_url = add_query_arg( $base_url_args, admin_url( 'edit.php' ) );

		// The response and check-in filters apply to the counts too, so the
		// views agree with the table below them.
		$count_base_args = Check_In_Controls::filter_query(
			$this->add_response_filter(
				array(
					'count'     => true,
					'post_type' => $this->post_type,
				)
			)
		);

		if ( $post_id ) {
			$count_base_args['post_id'] = $post_id;
			$count_base_args            = $this->add_occurrence_filter( $count_base_args );
		}

		// Get counts for each status.
		$all_count      = $rsvp_query->get_rsvps(
			array_merge(
				$count_base_args,
				array( 'status' => self::ALL_STATUSES )
			)
		);
		$approved_count = $rsvp_query->get_rsvps(
			array_merge(
				$count_base_args,
				array( 'status' => 'approve' )
			)
		);
		$pending_count  = $rsvp_query->get_rsvps(
			array_merge(
				$count_base_args,
				array( 'status' => 'hold' )
			)
		);
		$spam_count     = $rsvp_query->get_rsvps(
			array_merge(
				$count_base_args,
				array( 'status' => 'spam' )
			)
		);
		$mine_count     = $rsvp_query->get_rsvps(
			array_merge(
				$count_base_args,
				array(
					'status'  => self::ALL_STATUSES,
					'user_id' => get_current_user_id(),
				)
			)
		);

		// Build the links array with nonce included in base URL.
		$status_links['all'] = sprintf(
			self::STATUS_LINK_TEMPLATE,
			esc_url( $base_url ),
			$this->get_current_class_attr( 'all', $current ),
			__( 'All', 'gatherpress' ),
			number_format_i18n( $all_count )
		);

		if ( $mine_count > 0 ) {
			$status_links['mine'] = sprintf(
				self::STATUS_LINK_TEMPLATE,
				esc_url( add_query_arg( array( 'user_id' => get_current_user_id() ), $base_url ) ),
				$this->get_current_class_attr( 'mine', $current ),
				__( 'Mine', 'gatherpress' ),
				number_format_i18n( $mine_count )
			);
		}

		$status_links['approved'] = sprintf(
			self::STATUS_LINK_TEMPLATE,
			esc_url( add_query_arg( array( 'status' => 'approved' ), $base_url ) ),
			$this->get_current_class_attr( 'approved', $current ),
			__( 'Approved', 'gatherpress' ),
			number_format_i18n( $approved_count )
		);

		$status_links['pending'] = sprintf(
			self::STATUS_LINK_TEMPLATE,
			esc_url( add_query_arg( array( 'status' => 'pending' ), $base_url ) ),
			$this->get_current_class_attr( 'pending', $current ),
			__( 'Pending', 'gatherpress' ),
			number_format_i18n( $pending_count )
		);

		$status_links['spam'] = sprintf(
			self::STATUS_LINK_TEMPLATE,
			esc_url( add_query_arg( array( 'status' => 'spam' ), $base_url ) ),
			$this->get_current_class_attr( 'spam', $current ),
			__( 'Spam', 'gatherpress' ),
			number_format_i18n( $spam_count )
		);

		return $status_links;
	}
}
