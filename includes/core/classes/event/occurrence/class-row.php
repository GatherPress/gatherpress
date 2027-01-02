<?php
/**
 * The occurrence a repeating event's row shows in the admin event list.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Validate;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Row.
 *
 * A repeating event has one row in the admin event list, which describes one
 * of its occurrences. This prints that occurrence as a field the script turns into a
 * search of all the event's occurrences, past and to come, and renders the row again
 * for the one picked, so its title, RSVPs, venue and topics are that occurrence's.
 *
 * @since TBD
 *
 * @phpstan-import-type RouteDefinition from Rest_Api
 */
final class Row {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The most occurrences a search returns.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT = 20;

	/**
	 * The most occurrences a search labels, nearest the occurrence the row shows first.
	 *
	 * A search matches the label, which only PHP can build, so this bounds the work of one that finds little.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_LABELED = 2500;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hooks of the list and of Quick Edit.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'load-edit.php', array( $this, 'enqueue_assets' ) );
		add_filter( 'post_row_actions', array( $this, 'add_edit_action' ), 10, 2 );
		// The same, for a hierarchical event post type.
		add_filter( 'page_row_actions', array( $this, 'add_edit_action' ), 10, 2 );
		// First, since core's own callback at 1 saves the post, renders its row and ends the request.
		add_action( 'wp_ajax_inline-save', array( $this, 'prepare_quick_edit' ), PHP_INT_MIN );
	}

	/**
	 * Load the script that turns each repeating event's date into a search.
	 *
	 * Hooked to `load-edit.php`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		$screen = get_current_screen();

		if ( ! $screen || ! post_type_supports( $screen->post_type, Event::SUPPORT ) ) {
			return;
		}

		$asset = Assets::get_instance()->get_asset_data( 'event_list' );

		wp_enqueue_script(
			'gatherpress-event-list',
			GATHERPRESS_CORE_URL . 'build/event_list.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'gatherpress-event-list', 'gatherpress' );

		// Admin screens do not load the components stylesheet by default.
		wp_enqueue_style( 'wp-components' );
	}

	/**
	 * Add **Edit Occurrence** after a repeating event's Edit, to open the occurrence its row shows.
	 *
	 * Edit opens the whole event. Without it, as in the trash or for a user
	 * who can't edit the event, its occurrences can't be edited either.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $actions The row's actions.
	 * @param WP_Post               $post    The post.
	 *
	 * @return array<string, string> The actions.
	 */
	public function add_edit_action( array $actions, WP_Post $post ): array {
		$shown = isset( $actions['edit'] ) && self::has_occurrences( $post->ID )
			? Current::get_instance()->get( $post->ID )
			: null;

		if ( null === $shown ) {
			return $actions;
		}

		$link = sprintf(
			'<a href="%s" aria-label="%s">%s</a>',
			esc_url( Editor::link( $post->ID, $shown['recurrence_id'] ) ),
			esc_attr(
				sprintf(
					/* translators: 1: Event title, 2: the occurrence's start and end. */
					__( 'Edit an occurrence of &#8220;%1$s&#8221;: %2$s', 'gatherpress' ),
					$post->post_title,
					( new Event( $post->ID ) )->get_display_datetime()
				)
			),
			esc_html__( 'Edit Occurrence', 'gatherpress' )
		);
		$at = (int) array_search( 'edit', array_keys( $actions ), true ) + 1;

		return array_slice( $actions, 0, $at, true )
			+ array( 'gatherpress_edit_occurrence' => $link )
			+ array_slice( $actions, $at, null, true );
	}

	/**
	 * Have the row Quick Edit answers with show one of the event's occurrences, as the list does.
	 *
	 * Hooked to `wp_ajax_inline-save`. Core renders that row from the post
	 * alone, without the occurrence the list's query joins to it.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function prepare_quick_edit(): void {
		// Before Current notes the row's occurrence at 10.
		add_action( 'the_post', array( $this, 'add_primary_occurrence' ), 9 );
	}

	/**
	 * Give a repeating event's post its primary occurrence, unless it carries an occurrence already.
	 *
	 * Hooked to `the_post` while Quick Edit renders a row.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return void
	 */
	public function add_primary_occurrence( WP_Post $post ): void {
		$occurrence = self::has_occurrences( $post->ID ) && null === Current::from_post( $post )
			? ( new Event( $post->ID ) )->occurrences()->primary()
			: null;

		if ( null === $occurrence ) {
			return;
		}

		foreach ( Current::from_occurrence( $occurrence ) as $field => $value ) {
			$post->{Current::PROPERTY_PREFIX . $field} = $value;
		}
	}

	/**
	 * The occurrence a row shows, as the date column prints it.
	 *
	 * A repeating event's is wrapped for the script to turn into a search.
	 * Without script it reads as text.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string The markup, escaped.
	 */
	public function render( int $post_id ): string {
		$label = ( new Event( $post_id ) )->get_display_datetime();
		$shown = self::has_occurrences( $post_id ) ? Current::get_instance()->get( $post_id ) : null;

		if ( null === $shown ) {
			return esc_html( $label );
		}

		// A lone `<`, as in `I <3 WordPress`, is encoded first, or everything after it would be stripped as a tag.
		$title = wp_strip_all_tags( wp_pre_kses_less_than( get_post( $post_id )->post_title ?? '' ) );

		return sprintf(
			'<div class="gatherpress-row-occurrence" data-post-id="%d" data-recurrence-id="%s"'
				. ' data-title="%s">%s</div>',
			$post_id,
			esc_attr( $shown['recurrence_id'] ),
			esc_attr( $title ),
			esc_html( $label )
		);
	}

	/**
	 * Define the route that searches an event's occurrences.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	public function occurrences_route(): array {
		return array(
			'route' => 'row-occurrences',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'occurrences' ),
				'permission_callback' => array( self::class, 'can_list' ),
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'recurrence_id' => array(
						'required' => true,
						'type'     => 'string',
					),
					'search'        => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			),
		);
	}

	/**
	 * Define the route that renders an event's row for one of its occurrences.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	public function row_route(): array {
		return array(
			'route' => 'row',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'row' ),
				'permission_callback' => array( self::class, 'can_list' ),
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'recurrence_id' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			),
		);
	}

	/**
	 * Whether the current user can see an event in the admin list.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool True for a user who can open the list and read the event.
	 */
	public static function can_list( WP_REST_Request $request ): bool {
		$post_id   = (int) $request['post_id'];
		$post_type = get_post_type_object( (string) get_post_type( $post_id ) );

		return null !== $post_type
			&& current_user_can( $post_type->cap->edit_posts )
			&& current_user_can( 'read_post', $post_id );
	}

	/**
	 * An event's occurrences that match a search, past and to come, nearest the occurrence its row shows.
	 *
	 * An occurrence matches when its label contains the search, ignoring case,
	 * accents and the kind of dash, as the combobox matches its options.
	 * Without a search, every occurrence matches. A search looks at the `MAX_LABELED` nearest occurrences, so in a
	 * longer series it can miss one far from the occurrence shown.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request: `post_id`, the `recurrence_id` shown, and the `search`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `occurrences`, at most `LIMIT`, in order, each with a `value` and a `label`.
	 */
	public function occurrences( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request['post_id'];
		$search  = Search::normalize( (string) $request['search'] );
		$shown   = self::shown_or_first( $post_id, (string) $request['recurrence_id'] );
		$found   = array();

		if ( null !== $shown ) {
			// Without a search every occurrence matches, so no more than fill the list are needed.
			$limit = '' === $search ? self::LIMIT : self::MAX_LABELED;
			$found = self::nearest_matches(
				$post_id,
				self::indexed_occurrences( $post_id, $shown, true, $limit ),
				self::indexed_occurrences( $post_id, $shown, false, $limit ),
				$search
			);
		}

		return new WP_REST_Response( array( 'occurrences' => $found ) );
	}

	/**
	 * The occurrences whose label contains a search, nearest the occurrence shown.
	 *
	 * As many before the occurrence shown as from it on, or more of one where the other runs out. Occurrences are
	 * labeled outward from it, one from each side in turn, until each side has its half. Until then a side keeps the
	 * matches that would fill the list alone, in case the other side runs out or the cap stops it.
	 *
	 * @since TBD
	 *
	 * @param int                               $post_id The event post ID.
	 * @param array<int, array<string, string>> $before  The occurrences before the one shown, nearest first.
	 * @param array<int, array<string, string>> $after   The one shown and those after it, nearest first.
	 * @param string                            $search  The normalized search, or empty to match every occurrence.
	 *
	 * @return array<int, array{value: string, label: string}> The matches, at most `LIMIT`, in occurrence order.
	 */
	protected static function nearest_matches( int $post_id, array $before, array $after, string $search ): array {
		$half    = intdiv( self::LIMIT, 2 );
		$sides   = array( $after, $before );
		$found   = array( array(), array() );
		$next    = array( 0, 0 );
		$labeled = 0;

		do {
			$previous = $labeled;

			foreach ( $sides as $side => $occurrences ) {
				$other = 1 - $side;
				// The whole list, or once the other side runs out, what it leaves, which is never less than half.
				$room = isset( $sides[ $other ][ $next[ $other ] ] )
					? self::LIMIT
					: max( $half, self::LIMIT - count( $found[ $other ] ) );

				if ( ! isset( $occurrences[ $next[ $side ] ] )
					|| count( $found[ $side ] ) >= $room
					|| $labeled >= self::MAX_LABELED
				) {
					continue;
				}

				$occurrence = $occurrences[ $next[ $side ] ];
				$label      = self::label( $post_id, $occurrence );

				++$next[ $side ];
				++$labeled;

				if ( str_contains( Search::normalize( $label ), $search ) ) {
					$found[ $side ][] = array(
						'value' => $occurrence['recurrence_id'],
						'label' => $label,
					);
				}
			}

			$is_full = min( count( $found[0] ), count( $found[1] ) ) >= $half;
		} while ( ! $is_full && $labeled > $previous );

		$earlier = array_slice( $found[1], 0, max( $half, self::LIMIT - count( $found[0] ) ) );

		return array_merge(
			array_reverse( $earlier ),
			array_slice( $found[0], 0, self::LIMIT - count( $earlier ) )
		);
	}

	/**
	 * An event's row in the admin list, describing one of its occurrences.
	 *
	 * Rendered by the list table itself, as Quick Edit does, so every column
	 * is the one the list shows, including those other plugins add.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id` and the occurrence's `recurrence_id`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The `row`, or an error when the event has no such occurrence.
	 */
	public function row( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id    = (int) $request['post_id'];
		$post       = get_post( $post_id );
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( (string) $request['recurrence_id'] );

		if ( ! $post || null === $occurrence ) {
			return Overrides::no_such_occurrence( $post_id );
		}

		return new WP_REST_Response(
			array(
				'row' => Current::get_instance()->with(
					$post_id,
					$occurrence,
					static fn(): string => self::render_row( $post )
				),
			)
		);
	}

	/**
	 * Render an event's row with the list table, then put back the screen, view mode and post.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event post.
	 *
	 * @return string The row.
	 */
	protected static function render_row( WP_Post $post ): string {
		// The list table and the screen, which a REST request doesn't load.
		require_once ABSPATH . 'wp-admin/includes/admin.php'; // NOSONAR.

		$previous = array_intersect_key( $GLOBALS, array_flip( array( 'current_screen', 'mode', 'post' ) ) );
		$screen   = 'edit-' . $post->post_type;

		set_current_screen( $screen );

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
		// The compact or extended view, which the list table reads as it prepares its items.
		$GLOBALS['mode'] = get_user_setting( 'posts_list_mode', 'list' );

		ob_start();

		try {
			_get_list_table( 'WP_Posts_List_Table', array( 'screen' => $screen ) )->display_rows( array( $post ) );
		} finally {
			$row = (string) ob_get_clean();

			$GLOBALS['current_screen'] = $previous['current_screen'] ?? null;
			$GLOBALS['mode']           = $previous['mode'] ?? null;
			$GLOBALS['post']           = $previous['post'] ?? null;
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		return trim( $row );
	}

	/**
	 * Whether an event has occurrences to pick from: it has repeat rules, and the index its occurrences are read from
	 * is built.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool True for a repeating event.
	 */
	protected static function has_occurrences( int $post_id ): bool {
		return post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT )
			&& Index::get_instance()->is_ready()
			&& array() !== ( new Event( $post_id ) )->rules()->all();
	}

	/**
	 * Where the occurrence a row shows is in the index, or the event's first when the index doesn't have it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The recurrence ID of the occurrence shown.
	 *
	 * @return array<string, string>|null The `datetime_start_gmt` and `recurrence_id`, or null without occurrences.
	 */
	protected static function shown_or_first( int $post_id, string $recurrence_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading a plugin-owned table.
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT datetime_start_gmt, recurrence_id FROM %i WHERE post_id = %d'
				. ' ORDER BY recurrence_id = %s DESC, datetime_start_gmt, recurrence_id LIMIT 1',
				Index::table(),
				$post_id,
				$recurrence_id
			),
			ARRAY_A
		);
	}

	/**
	 * The occurrences the index holds for an event on one side of an occurrence, nearest first.
	 *
	 * With the one past the horizon, if it has one, as that is the one its row shows.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $from    The occurrence's `datetime_start_gmt` and `recurrence_id`.
	 * @param bool                  $before  True for those before the occurrence, false for it and those after.
	 * @param int                   $limit   The most occurrences to read.
	 *
	 * @return array<int, array<string, string>> The occurrences, keyed by `Current::FIELDS`.
	 */
	protected static function indexed_occurrences( int $post_id, array $from, bool $before, int $limit ): array {
		global $wpdb;

		$start  = $from['datetime_start_gmt'];
		$id     = $from['recurrence_id'];
		$select = $wpdb->prepare(
			'SELECT recurrence_id, datetime_start, datetime_start_gmt, datetime_end, datetime_end_gmt, timezone'
			. ' FROM %i WHERE post_id = %d',
			Index::table(),
			$post_id
		);
		// Occurrences that start together are in the order of their recurrence IDs.
		$side = $before
			? $wpdb->prepare(
				' AND ( datetime_start_gmt < %s OR ( datetime_start_gmt = %s AND recurrence_id < %s ) )'
				. ' ORDER BY datetime_start_gmt DESC, recurrence_id DESC LIMIT %d',
				$start,
				$start,
				$id,
				$limit
			)
			: $wpdb->prepare(
				' AND ( datetime_start_gmt > %s OR ( datetime_start_gmt = %s AND recurrence_id >= %s ) )'
				. ' ORDER BY datetime_start_gmt, recurrence_id LIMIT %d',
				$start,
				$start,
				$id,
				$limit
			);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Reading a plugin-owned table, with both parts prepared above.
		return (array) $wpdb->get_results( $select . $side, ARRAY_A );
	}

	/**
	 * An occurrence as the date column shows it.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $occurrence    The occurrence, keyed by `Current::FIELDS`.
	 *
	 * @return string The occurrence's start and end.
	 */
	protected static function label( int $post_id, array $occurrence ): string {
		$current  = Current::get_instance();
		$previous = $current->replace( $post_id, $occurrence );

		try {
			return ( new Event( $post_id ) )->get_display_datetime();
		} finally {
			$current->replace( $post_id, $previous );
		}
	}
}
