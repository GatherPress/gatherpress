<?php
/**
 * Edits one date of a repeating event in the block editor.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use stdClass;
use WP_Admin_Bar;
use WP_Post;
use WP_Post_Type;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Date_Editor.
 *
 * Opens a date's override in the block editor. The editor starts from what
 * the date shows: the override's own title, content, excerpt and featured
 * image where it sets them, and the event's everywhere else. Saving keeps
 * only what differs from the event, so a field left as the event has it
 * keeps following the event.
 *
 * Whoever can edit the event can edit, view and remove its dates'
 * overrides. An override is only created for a date the event has, through
 * the **Edit this date** link on the date's page.
 *
 * @since TBD
 */
final class Date_Editor {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The `admin-post.php` action, and nonce action, that opens a date in the editor.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACTION = 'gatherpress_edit_date';

	/**
	 * The scheduled action that fills a date's freed spots from its waiting list, when a save couldn't.
	 *
	 * @since TBD
	 * @var string
	 */
	const FILL_ACTION = 'gatherpress_fill_date_waiting_list';

	/**
	 * REST field on an override describing the date and the event it belongs to.
	 *
	 * @since TBD
	 * @var string
	 */
	const REST_FIELD = 'gatherpress_series';

	/**
	 * The post fields a date can set, as `wp_insert_post()` names them, keyed by the REST field showing them.
	 *
	 * @since TBD
	 * @var array<string, string>
	 */
	const FIELDS = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
	);

	/**
	 * Meta key of a post's featured image.
	 *
	 * @since TBD
	 * @var string
	 */
	const THUMBNAIL_KEY = '_thumbnail_id';

	/**
	 * How many dates the event editor's date search offers at once.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT = 20;

	/**
	 * Most pages of dates a date search reads, each of up to `Occurrences::MAX_OCCURRENCES`.
	 *
	 * Enough for a rule at its most, every day at `Rule::MAX_TIMES` times, to
	 * reach the end of the ten years a search covers. Only an event with
	 * several such rules can have more dates than that, and a search naming
	 * a day still reaches it, since it reads from that day.
	 *
	 * @since TBD
	 * @var int
	 */
	const SEARCH_PAGES = 90;

	/**
	 * What each override shows in this request's preview, by post ID: the previewer's version, or null.
	 *
	 * @since TBD
	 * @var array<int, WP_Post|null>
	 */
	protected array $shown = array();

	/**
	 * Whether a date's setting is being written under the RSVP lock, so the write isn't wrapped again.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $writing_meta = false;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the link, the handler that opens a date, and the editor's reads and saves.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$post_type = Date_Overrides::POST_TYPE;

		add_action( 'admin_post_' . self::ACTION, array( $this, 'open' ) );
		add_action( 'load-post.php', array( $this, 'name_after_event' ) );
		// After core's Edit link at 80, so this one sits beside it.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 81 );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_rest_field' ) );
		add_filter( "rest_prepare_{$post_type}", array( $this, 'prefill' ), 10, 3 );
		add_filter( "rest_{$post_type}_trashable", '__return_false' );
		add_filter( 'is_post_type_viewable', array( $this, 'viewable' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'date_link' ), 10, 2 );
		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'keep_changes' ) );
		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'keep_meta_changes' ), 10, 2 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'keep_thumbnail_change' ) );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'keep_term_changes' ) );
		add_action( "rest_delete_{$post_type}", array( $this, 'fill_after_reset' ) );
		add_action( self::FILL_ACTION, array( $this, 'fill_freed_spots' ), 10, 2 );
		add_filter( 'add_post_metadata', array( $this, 'lock_meta_write' ), 10, 4 );
		add_filter( 'update_post_metadata', array( $this, 'lock_meta_write' ), 10, 4 );
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'hide_add_new' ) );
	}

	/**
	 * The link that opens one date of an event in the editor.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return string The URL, with a nonce, not yet escaped for output.
	 */
	public static function link( int $series_id, string $recurrence_id ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'post'     => $series_id,
				'date'     => $recurrence_id,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Open a date in the editor, creating its override if it has none.
	 *
	 * Hooked to `admin_post_gatherpress_edit_date`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function open(): void {
		$series_id     = (int) Utility::get_http_input( INPUT_GET, 'post' );
		$recurrence_id = Utility::get_http_input( INPUT_GET, 'date' );

		if ( ! wp_verify_nonce( Utility::get_http_input( INPUT_GET, '_wpnonce' ), self::ACTION )
			|| ! current_user_can( 'edit_post', $series_id )
		) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this date.', 'gatherpress' ), 403 );
		}

		// A new override starts as a draft, so the date changes only once it's published.
		$override_id = Date_Overrides::get_instance()->save( $series_id, $recurrence_id, Date_Overrides::DRAFT );

		if ( is_wp_error( $override_id ) ) {
			wp_die( esc_html( $override_id->get_error_message() ), 404 );
		}

		wp_safe_redirect( (string) get_edit_post_link( $override_id, 'raw' ) );
		Utility::safe_exit();
	}

	/**
	 * Name the date being edited after its event's post type, such as "Production Date".
	 *
	 * Hooked to `load-post.php`, before the editor's title and preloaded post
	 * type read the labels.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function name_after_event(): void {
		$override = get_post( (int) Utility::get_http_input( INPUT_GET, 'post' ) );
		$type     = get_post_type_object( Date_Overrides::POST_TYPE );
		$event    = $override && Date_Overrides::POST_TYPE === $override->post_type
			? get_post_type_object( (string) get_post_type( $override->post_parent ) )
			: null;

		if ( ! $type || ! $event ) {
			return;
		}

		/**
		 * The labels, as registering the post type builds them.
		 *
		 * @var stdClass $labels
		 */
		$labels = get_post_type_labels(
			(object) array(
				'name'         => Date_Overrides::POST_TYPE,
				'labels'       => Date_Overrides::labels( (string) $event->labels->singular_name ),
				'hierarchical' => $type->hierarchical,
			)
		);

		$type->labels = $labels;
		$type->label  = (string) $labels->name;
	}

	/**
	 * Add **Edit this date** to the admin bar on a date's page.
	 *
	 * Hooked to `admin_bar_menu`. Only on the page of one date, not on the
	 * event's plain URL, which shows whichever date is next.
	 *
	 * @since TBD
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 *
	 * @return void
	 */
	public function admin_bar( WP_Admin_Bar $admin_bar ): void {
		$post = is_singular() && '' !== (string) get_query_var( Date_Pages::QUERY_VAR ) ? get_queried_object() : null;
		$date = $post instanceof WP_Post ? Current_Occurrence::from_post( $post ) : null;

		if ( ! $post instanceof WP_Post || null === $date || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'id'    => 'gatherpress-edit-date',
				'title' => __( 'Edit this date', 'gatherpress' ),
				'href'  => self::link( $post->ID, $date['recurrence_id'] ),
			)
		);
	}

	/**
	 * Let whoever can edit an event edit, view and remove its dates' overrides.
	 *
	 * Hooked to `map_meta_cap`. Removing an override only puts the date back
	 * to following the event, so it takes the right to edit the event, not to
	 * delete it.
	 *
	 * @since TBD
	 *
	 * @param string[] $caps    The capabilities required.
	 * @param string   $cap     The capability checked.
	 * @param int      $user_id The user ID.
	 * @param mixed[]  $args    The arguments, the post ID first.
	 *
	 * @return string[] The event's capabilities for an override, or the capabilities.
	 */
	public function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		$mapped = array(
			'edit_post'   => 'edit_post',
			'delete_post' => 'edit_post',
			'read_post'   => 'read_post',
		);
		$series = isset( $mapped[ $cap ], $args[0] ) ? self::series_of( get_post( (int) $args[0] ) ) : null;

		return $series ? map_meta_cap( $mapped[ $cap ], $user_id, $series->ID ) : $caps;
	}

	/**
	 * What a date shows of its override.
	 *
	 * A published override, and nothing for a draft, except in a preview of
	 * the date by someone who can edit it. A preview shows the override
	 * whatever its status, with the previewer's unsaved title, content and
	 * excerpt when the editor autosaved them. Other dates on the page, such
	 * as a list's rows, show their published overrides.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return WP_Post|null The override to show, or null to show the series.
	 */
	public function shown( WP_Post $override ): ?WP_Post {
		$published = Date_Overrides::STATUS === $override->post_status ? $override : null;

		// Outside a preview of this date, nothing more to check, so the many reads on a page stay cheap.
		if ( ! is_preview() || ! self::previewing( $override ) ) {
			return $published;
		}

		if ( ! array_key_exists( $override->ID, $this->shown ) ) {
			$this->shown[ $override->ID ] = current_user_can( 'edit_post', $override->ID )
				? self::with_autosave( $override )
				: $published;
		}

		return $this->shown[ $override->ID ];
	}

	/**
	 * Whether the page being previewed is an override's date.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return bool True when the page is the override's date of its event.
	 */
	protected static function previewing( WP_Post $override ): bool {
		return get_queried_object_id() === (int) $override->post_parent
			&& strtolower( (string) get_query_var( Date_Pages::QUERY_VAR ) ) === $override->post_name;
	}

	/**
	 * Show the editor's Preview button for overrides.
	 *
	 * Hooked to `is_post_type_viewable`. An override has no page of its own,
	 * but it links to its date's page, where a preview shows it.
	 *
	 * @since TBD
	 *
	 * @param bool         $is_viewable Whether the post type is viewable.
	 * @param WP_Post_Type $post_type   The post type.
	 *
	 * @return bool True for the override post type.
	 */
	public function viewable( bool $is_viewable, WP_Post_Type $post_type ): bool {
		return Date_Overrides::POST_TYPE === $post_type->name || $is_viewable;
	}

	/**
	 * Link an override to its date's page.
	 *
	 * Hooked to `post_type_link`. The editor's View and Preview links read it.
	 *
	 * @since TBD
	 *
	 * @param string  $link The link.
	 * @param WP_Post $post The post.
	 *
	 * @return string The date's page for an override, or the link.
	 */
	public function date_link( string $link, WP_Post $post ): string {
		$series = self::series_of( $post );

		if ( ! $series ) {
			return $link;
		}

		// The slug is the recurrence ID in lowercase.
		return Date_Pages::url( (string) get_permalink( $series ), strtoupper( $post->post_name ) );
	}

	/**
	 * Hide the Add New button the editor shows after publishing a date.
	 *
	 * Hooked to `enqueue_block_editor_assets`. A date is opened from its event
	 * or its page, never made from nothing, so the button only leads to a
	 * refusal. The editor has no setting to leave it out.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function hide_add_new(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || Date_Overrides::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_add_inline_style(
			'wp-edit-post',
			'.post-publish-panel__postpublish-buttons a[href*="post-new.php"]{display:none}'
		);
	}

	/**
	 * Let a date set its own RSVP settings and online link, as the editor's panels save them.
	 *
	 * Registered without their defaults, so a date that doesn't set one has
	 * nothing stored and reads the event's.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_meta(): void {
		foreach ( Meta::get_instance()->get_event_only_meta() as $meta_key => $args ) {
			unset( $args['default'] );
			register_post_meta( Date_Overrides::POST_TYPE, $meta_key, $args );
		}
	}

	/**
	 * Register the REST field describing an override's date and event.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rest_field(): void {
		register_rest_field(
			Date_Overrides::POST_TYPE,
			self::REST_FIELD,
			array(
				'get_callback' => array( $this, 'describe' ),
				'schema'       => array(
					'description' => __( 'The date this override is for, and its event.', 'gatherpress' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'edit' ),
					'readonly'    => true,
				),
			)
		);
	}

	/**
	 * The date an override is for, and its event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The override's REST data.
	 *
	 * @return array<string, mixed>|null The event's ID, title, post type name and edit link, and the date's
	 *                                   recurrence ID, label and URL, or null when the event no longer has the date.
	 */
	public function describe( array $data ): ?array {
		$override = get_post( (int) ( $data['id'] ?? 0 ) );
		$series   = self::series_of( $override );

		if ( ! $override || ! $series ) {
			return null;
		}

		// The slug is the recurrence ID in lowercase.
		$date = ( new Event( $series->ID ) )->occurrences()->find( strtoupper( $override->post_name ) );

		if ( ! $date ) {
			return null;
		}

		$occurrence = Current_Occurrence::from_occurrence( $date );

		return array(
			'id'            => $series->ID,
			'post_type'     => $series->post_type,
			// As saved, without the title filters' entities or "Protected:", since the panel shows it as text.
			'title'         => $series->post_title,
			'singular_name' => Utility::post_type_label( 'singular_name', $series->post_type ),
			'edit_link'     => (string) get_edit_post_link( $series->ID, 'raw' ),
			'recurrence_id' => $date->recurrence_id,
			'date'          => self::label( $date ),
			'url'           => Date_Pages::url( (string) get_permalink( $series ), $date->recurrence_id ),
			// The date as event blocks read it from a list row, so they show this date.
			'occurrence'    => array(
				'recurrence_id' => $date->recurrence_id,
				'start'         => $occurrence['datetime_start'],
				'end'           => $occurrence['datetime_end'],
				'is_all_day'    => Current_Occurrence::is_all_day_key( $date->recurrence_id ),
				'timezone'      => $occurrence['timezone'],
			),
		);
	}

	/**
	 * A repeating event's dates to come that match a search, each with the link that edits it.
	 *
	 * The callback of the `/event/dates` route, which `Rest_Api::get_event_routes()` registers.
	 *
	 * A date matches when its label contains the search, ignoring case,
	 * accents and the kind of dash, as the editor's combobox matches its
	 * options. Without a search, the next dates. Dates that have ended are
	 * left out, and so is everything for an event that doesn't repeat, which
	 * has no page per date.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id` and the `search`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `dates`, at most `LIMIT`, in date order, each with its `override`
	 *                          status: `publish`, `draft`, or null.
	 */
	public function dates( WP_REST_Request $request ): WP_REST_Response {
		$series_id = (int) $request['post_id'];
		$search    = self::normalize( (string) $request['search'] );
		$event     = new Event( $series_id );
		$matches   = self::upcoming_matches( $event, $search, self::searched_day( (string) $request['search'] ) );
		$permalink = (string) get_permalink( $series_id );
		$overrides = Date_Overrides::get_instance();
		$dates     = array();

		foreach ( array_slice( $matches, 0, self::LIMIT ) as $date ) {
			$dates[] = array(
				'recurrence_id' => $date->recurrence_id,
				'date'          => self::label( $date ),
				'url'           => Date_Pages::url( $permalink, $date->recurrence_id ),
				'edit_link'     => self::link( $series_id, $date->recurrence_id ),
				'override'      => self::status_of( $overrides->find( $series_id, $date->recurrence_id ) ),
			);
		}

		return new WP_REST_Response( array( 'dates' => $dates ) );
	}

	/**
	 * Start the editor from what the date shows.
	 *
	 * Hooked to `rest_prepare_gatherpress_date`. In the edit context, a
	 * title, content, excerpt or featured image the override doesn't set is
	 * the event's, and so are the RSVP and online-link meta and the terms of
	 * a taxonomy it has none in. A published override, stored as `inherit`,
	 * reads as `publish`, so the editor offers to update it or switch it to a draft.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Response $response The response.
	 * @param WP_Post          $post     The override.
	 * @param WP_REST_Request  $request  The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response, with the event's values filled in.
	 */
	public function prefill( WP_REST_Response $response, WP_Post $post, WP_REST_Request $request ): WP_REST_Response {
		$series = self::series_of( $post );

		if ( 'edit' !== $request['context'] || ! $series ) {
			return $response;
		}

		$data           = $response->get_data();
		$data['status'] = self::status_of( $post );

		foreach ( self::FIELDS as $field => $column ) {
			if ( isset( $data[ $field ]['raw'] ) && '' === $data[ $field ]['raw'] ) {
				$data[ $field ]['raw'] = $series->{$column};
			}
		}

		if ( isset( $data['featured_media'] ) && ! $data['featured_media'] ) {
			$data['featured_media'] = (int) get_post_meta( $series->ID, self::THUMBNAIL_KEY, true );
		}

		$has_meta = isset( $data['meta'] ) && is_array( $data['meta'] );

		foreach ( array_keys( Meta::get_instance()->get_event_only_meta() ) as $meta_key ) {
			if ( $has_meta && ! metadata_exists( 'post', $post->ID, $meta_key ) ) {
				$data['meta'][ $meta_key ] = self::series_meta( $series, $meta_key );
			}
		}

		foreach ( self::taxonomies_of( $series ) as $taxonomy => $field ) {
			if ( isset( $data[ $field ] ) && array() === $data[ $field ] ) {
				$data[ $field ] = self::term_ids( $series->ID, $taxonomy );
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Save only what a date changes from its event, and keep it with its date.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_date`, so it applies to edits in
	 * the editor, not to code such as `Date_Overrides::carry()` that moves an
	 * override with its date. A title, content or excerpt the same as the
	 * event's is saved empty, so the date keeps following the event. Publishing
	 * stores the `inherit` status, and any other status sent, such as pending
	 * review, stores a draft. The parent and slug sent are dropped, so the
	 * override stays with its date.
	 *
	 * @since TBD
	 *
	 * @param stdClass $prepared_post The override as the request would save it.
	 *
	 * @return stdClass The override to save.
	 */
	public function keep_changes( stdClass $prepared_post ): stdClass {
		unset( $prepared_post->post_parent, $prepared_post->post_name );

		if ( isset( $prepared_post->post_status ) ) {
			$prepared_post->post_status = 'publish' === $prepared_post->post_status
				? Date_Overrides::STATUS
				: Date_Overrides::DRAFT;
		}

		$series = self::series_of( get_post( (int) ( $prepared_post->ID ?? 0 ) ) );

		if ( ! $series ) {
			return $prepared_post;
		}

		foreach ( self::FIELDS as $column ) {
			if ( isset( $prepared_post->{$column} ) && $prepared_post->{$column} === $series->{$column} ) {
				$prepared_post->{$column} = '';
			}
		}

		return $prepared_post;
	}

	/**
	 * Keep a featured image only when it differs from the event's.
	 *
	 * Hooked to `rest_after_insert_gatherpress_date`, after the REST API sets
	 * the image the editor sent, which is the event's when the organizer left it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The override.
	 *
	 * @return void
	 */
	public function keep_thumbnail_change( WP_Post $post ): void {
		$own = (int) get_post_meta( $post->ID, self::THUMBNAIL_KEY, true );

		if ( $own && (int) get_post_meta( $post->post_parent, self::THUMBNAIL_KEY, true ) === $own ) {
			delete_post_meta( $post->ID, self::THUMBNAIL_KEY );
		}
	}

	/**
	 * Save only the RSVP settings and online link a date sets differently from its event.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_date`, before the REST API saves
	 * the meta sent. The editor sends only the values the organizer changed.
	 * One set to the event's own value is dropped from the request, and the
	 * date's stored value is deleted. The date then follows the event for it.
	 * The delete runs under the event's RSVP lock, which the date's setting
	 * writes take too, so a value another save stores meanwhile is kept, an
	 * empty one included. While the lock is busy, the value is left in the
	 * request, so it is saved, or fails to save, as any other.
	 *
	 * @since TBD
	 *
	 * @param stdClass        $prepared_post The override as the request would save it.
	 * @param WP_REST_Request $request       The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass The override to save, unchanged.
	 */
	public function keep_meta_changes( stdClass $prepared_post, WP_REST_Request $request ): stdClass {
		$post_id = (int) ( $prepared_post->ID ?? 0 );
		$series  = self::series_of( get_post( $post_id ) );
		$meta    = $request['meta'];

		if ( ! $series || ! is_array( $meta ) ) {
			return $prepared_post;
		}

		foreach ( array_keys( Meta::get_instance()->get_event_only_meta() ) as $meta_key ) {
			$sent            = $meta[ $meta_key ] ?? null;
			$is_series_value = is_scalar( $sent )
				&& (string) self::series_meta( $series, $meta_key ) === (string) self::typed( $meta_key, $sent );

			if ( ! $is_series_value ) {
				continue;
			}

			$reset = static function () use ( $post_id, $meta_key ): bool {
				wp_cache_delete( $post_id, 'post_meta' );

				foreach ( get_post_meta( $post_id, $meta_key, false ) as $own ) {
					delete_post_meta( $post_id, $meta_key, $own );
				}

				return true;
			};

			// While the lock is busy, the value is saved as sent, which takes the lock too.
			if ( ( new Lock( $series->ID ) )->run( $reset, static fn(): bool => false ) ) {
				unset( $meta[ $meta_key ] );
			}
		}

		$request->set_param( 'meta', $meta );

		return $prepared_post;
	}

	/**
	 * Keep only the terms that differ from the event's, then fill the date's freed spots.
	 *
	 * Hooked to `rest_after_insert_gatherpress_date`. The editor starts a date
	 * from the event's terms and saves them back, so terms the organizer set
	 * to the event's are removed, and the date keeps following the event for
	 * them. Its waiting list then fills any spots a larger capacity freed.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The override.
	 *
	 * @return void
	 */
	public function keep_term_changes( WP_Post $post ): void {
		$series = self::series_of( $post );

		if ( ! $series ) {
			return;
		}

		foreach ( array_keys( self::taxonomies_of( $series ) ) as $taxonomy ) {
			$own = self::term_ids( $post->ID, $taxonomy );

			if ( $own && self::term_ids( $series->ID, $taxonomy ) === $own ) {
				wp_set_object_terms( $post->ID, array(), $taxonomy );
			}
		}

		// A larger capacity for the date frees spots its waiting list can fill.
		$this->fill_freed_spots( $series->ID, strtoupper( $post->post_name ) );
	}

	/**
	 * Write a date's RSVP settings and online link while holding its event's RSVP lock.
	 *
	 * Hooked to `add_post_metadata` and `update_post_metadata`. Filling the
	 * waiting list reads the capacity under the same lock, so a capacity
	 * saved meanwhile can't change the free spots while they are filled, and
	 * `keep_meta_changes()` deletes a date's value under it, so the delete
	 * can't remove a value written meanwhile. When another request holds the
	 * lock past its timeout, the write fails, as an RSVP does, and the REST
	 * API reports the error, so the organizer can save again.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check     Null to let the write go ahead, or its result.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 * @param mixed  $value     The value.
	 *
	 * @return mixed The write's result for a date's setting, or `$check`.
	 */
	public function lock_meta_write( mixed $check, int $object_id, string $meta_key, mixed $value ): mixed {
		$is_setting = isset( Meta::get_instance()->get_event_only_meta()[ $meta_key ] );

		if ( null !== $check || ! $is_setting || $this->writing_meta ) {
			return $check;
		}

		$series = self::series_of( get_post( $object_id ) );

		if ( ! $series ) {
			return $check;
		}

		$write = function () use ( $object_id, $meta_key, $value ): bool {
			$this->writing_meta = true;

			try {
				return (bool) update_post_meta( $object_id, $meta_key, $value );
			} finally {
				$this->writing_meta = false;
			}
		};

		return ( new Lock( $series->ID ) )->run( $write, static fn(): bool => false );
	}

	/**
	 * Fill the spots a date's reset freed, since it may have had a lower capacity than its event.
	 *
	 * Hooked to `rest_delete_gatherpress_date`, as the editor's reset deletes the override.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The deleted override.
	 *
	 * @return void
	 */
	public function fill_after_reset( WP_Post $post ): void {
		$series = self::series_of( $post );

		if ( $series ) {
			$this->fill_freed_spots( $series->ID, strtoupper( $post->post_name ) );
		}
	}

	/**
	 * Fill a date's free spots from its waiting list, as an event's save does for its dates.
	 *
	 * A date that has ended, or that the schedule no longer has, keeps its
	 * waiting list. When another request holds the event's RSVP lock, the
	 * fill is scheduled to run again a minute later, through `FILL_ACTION`.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event's post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return void
	 */
	public function fill_freed_spots( int $series_id, string $recurrence_id ): void {
		if ( ! post_type_supports( (string) get_post_type( $series_id ), Rsvp::SUPPORT ) ) {
			return;
		}

		$date = ( new Event( $series_id ) )->occurrences()->find( $recurrence_id );

		if ( ! $date || $date->end <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) {
			return;
		}

		( new Rsvp( $series_id, $recurrence_id ) )->check_waiting_list(
			static fn(): bool => (bool) wp_schedule_single_event(
				time() + MINUTE_IN_SECONDS,
				self::FILL_ACTION,
				array( $series_id, $recurrence_id )
			)
		);
	}

	/**
	 * A repeating event's dates to come that match a search, at most `LIMIT`.
	 *
	 * Dates that overlap from now on, those to come and one under way, over
	 * ten years from the next, so a series that starts years ahead still
	 * lists its dates. A range returns a page of at most
	 * `Occurrences::MAX_OCCURRENCES`, so a search reads the pages after it
	 * until it has enough, up to `SEARCH_PAGES`. A search naming a day reads
	 * from that day, since no earlier date shows it.
	 *
	 * @since TBD
	 *
	 * @param Event                  $event  The event.
	 * @param string                 $search The normalized search, or empty for the next dates.
	 * @param DateTimeImmutable|null $day    The day the search names, at midnight UTC, if it names one.
	 *
	 * @return Occurrence[] The dates, in date order.
	 */
	protected static function upcoming_matches( Event $event, string $search, ?DateTimeImmutable $day = null ): array {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		// The first date not yet ended, or the last date once all have.
		$next = $event->rules()->all() ? $event->occurrences()->primary() : null;

		if ( ! $next || $next->end <= $now ) {
			return array();
		}

		$horizon = $next->start->modify( '+10 years' );
		// A date shows the day it starts in its own timezone, at most this far ahead of UTC.
		$from    = $day ? max( $now, $day->modify( sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS ) ) ) : $now;
		$page    = $event->occurrences()->in_range( $from, $horizon );
		$matches = array();

		for ( $read = 1; ; ++$read ) {
			foreach ( $page as $date ) {
				if ( '' === $search || str_contains( self::normalize( self::label( $date ) ), $search ) ) {
					$matches[] = $date;
				}
			}

			$last = end( $page );

			// A page short of full is the last one.
			if (
				self::LIMIT <= count( $matches )
				|| Occurrences::MAX_OCCURRENCES > count( $page )
				|| self::SEARCH_PAGES <= $read
				|| ! $last instanceof Occurrence
			) {
				return array_slice( $matches, 0, self::LIMIT );
			}

			$page = $event->occurrences()->starting_in( $last->start->modify( '+1 second' ), $horizon );
		}
	}

	/**
	 * The day a search names, written in the site's date format as the dates show it.
	 *
	 * @since TBD
	 *
	 * @param string $search The search, as typed.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null when the search doesn't start with one.
	 */
	protected static function searched_day( string $search ): ?DateTimeImmutable {
		// Anything after the date, such as a time, is allowed.
		$day      = DateTimeImmutable::createFromFormat(
			'!' . get_option( 'date_format' ) . '+',
			self::in_english( self::ascii_dashes( trim( $search ) ) ),
			new DateTimeZone( 'UTC' )
		);
		$problems = DateTimeImmutable::getLastErrors();
		$warnings = $problems ? array_diff( $problems['warnings'], array( 'Trailing data' ) ) : array();

		return $day && ! $warnings && ! ( $problems['error_count'] ?? 0 ) ? $day : null;
	}

	/**
	 * Text with the site language's month and weekday names in English, which PHP's date parser reads.
	 *
	 * The dates show them in the site's language, so a search does too.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, in lowercase, with each name in English.
	 */
	protected static function in_english( string $text ): string {
		global $wp_locale;

		$names = array();

		// January 7, 2001 was a Sunday, the first of the locale's weekdays. Months come after, so a month wins
		// a short name it shares with a weekday.
		for ( $weekday = 0; $weekday <= 6; $weekday++ ) {
			$time  = (int) gmmktime( 0, 0, 0, 1, 7 + $weekday, 2001 );
			$local = $wp_locale->get_weekday( $weekday );

			$names[ $local ]                                   = gmdate( 'l', $time );
			$names[ $wp_locale->get_weekday_abbrev( $local ) ] = gmdate( 'D', $time );
		}

		for ( $month = 1; $month <= 12; $month++ ) {
			$time  = (int) gmmktime( 0, 0, 0, $month, 1, 2001 );
			$local = $wp_locale->get_month( $month );

			$names[ $local ] = gmdate( 'F', $time );
			$names[ $wp_locale->month_genitive[ zeroise( $month, 2 ) ] ?? '' ] = gmdate( 'F', $time );
			$names[ $wp_locale->get_month_abbrev( $local ) ]                   = gmdate( 'M', $time );
		}

		$pairs = array();

		// Also without accents, as a search may be typed.
		foreach ( $names as $local => $english ) {
			$local = mb_strtolower( (string) $local );

			if ( '' !== $local ) {
				$pairs[ $local ]                   = $english;
				$pairs[ remove_accents( $local ) ] = $english;
			}
		}

		// The longest name matches first, so a month's name wins over a shorter one it starts with.
		return strtr( mb_strtolower( $text ), $pairs );
	}

	/**
	 * The event an override belongs to.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $post The post, if any.
	 *
	 * @return WP_Post|null The event, or null when the post isn't an override or has no event.
	 */
	protected static function series_of( ?WP_Post $post ): ?WP_Post {
		// A parent of 0 would make get_post() return the global post.
		$is_override = $post && Date_Overrides::POST_TYPE === $post->post_type && $post->post_parent;

		return $is_override ? get_post( $post->post_parent ) : null;
	}

	/**
	 * A date as the editor shows it, in the event's timezone and the site's formats.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $date The date.
	 *
	 * @return string The date, with its time unless it lasts all day.
	 */
	protected static function label( Occurrence $date ): string {
		$format = $date->is_all_day
			? get_option( 'date_format' )
			: sprintf(
				/* translators: 1: Date format, 2: time format. */
				_x( '%1$s %2$s', 'date and time format', 'gatherpress' ),
				get_option( 'date_format' ),
				get_option( 'time_format' )
			);

		return (string) wp_date( $format, $date->start->getTimestamp(), $date->start->getTimezone() );
	}

	/**
	 * Text as the editor's combobox compares it: without accents, in lowercase, with every dash a hyphen.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, normalized.
	 */
	protected static function normalize( string $text ): string {
		return mb_strtolower( remove_accents( self::ascii_dashes( trim( $text ) ) ) );
	}

	/**
	 * Text with every kind of dash as a hyphen, as the editor's combobox matches them.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, with hyphens for its dashes.
	 */
	protected static function ascii_dashes( string $text ): string {
		return (string) preg_replace( '/[\x{007e}\x{00ad}\x{2053}\x{207b}\x{208b}\x{2212}\p{Pd}]/u', '-', $text );
	}

	/**
	 * An override with the current user's autosaved title, content and excerpt, if saved since the override was.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return WP_Post The override, or a copy of it with the autosaved fields.
	 */
	protected static function with_autosave( WP_Post $override ): WP_Post {
		$autosave = wp_get_post_autosave( $override->ID, get_current_user_id() );

		// As the edit screen does, an autosave from before the last save is out of date.
		if ( ! $autosave || $autosave->post_modified_gmt <= $override->post_modified_gmt ) {
			return $override;
		}

		$fields = $override->to_array();

		foreach ( self::FIELDS as $column ) {
			$fields[ $column ] = $autosave->{$column};
		}

		return new WP_Post( (object) $fields );
	}

	/**
	 * An override's status as the editor names it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return string|null `publish`, `draft`, or null without an override.
	 */
	protected static function status_of( ?WP_Post $override ): ?string {
		if ( ! $override ) {
			return null;
		}

		return Date_Overrides::STATUS === $override->post_status ? 'publish' : $override->post_status;
	}

	/**
	 * An event's value for one of the meta keys a date can set, as the REST API sends it.
	 *
	 * Typed as `Meta::get_event_only_meta()` defines the key, so it compares
	 * with what the editor sends back.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $series   The event.
	 * @param string  $meta_key The meta key.
	 *
	 * @return mixed The event's value, or what it means when the event doesn't set it.
	 */
	protected static function series_meta( WP_Post $series, string $meta_key ): mixed {
		// Unset, RSVP follows the RSVP mode, as Rsvp::is_enabled() reads it, not the key's registered default.
		if ( 'gatherpress_enable_rsvp' === $meta_key && ! metadata_exists( 'post', $series->ID, $meta_key ) ) {
			return 'per_event_disabled' === Settings::get_instance()->get( 'rsvp_mode' ) ? 0 : 1;
		}

		return self::typed( $meta_key, get_post_meta( $series->ID, $meta_key, true ) );
	}

	/**
	 * A meta value as its registered type, so a stored and a sent value compare alike.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 * @param mixed  $value    The value.
	 *
	 * @return mixed The value, as an integer, boolean or string.
	 */
	protected static function typed( string $meta_key, mixed $value ): mixed {
		$type = Meta::get_instance()->get_event_only_meta()[ $meta_key ]['type'] ?? 'string';

		return match ( $type ) {
			'integer' => (int) $value,
			'boolean' => (bool) $value,
			default   => is_scalar( $value ) ? (string) $value : '',
		};
	}

	/**
	 * An event's taxonomies, with the REST field each one is sent in.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $series The event.
	 *
	 * @return array<string, string> REST field names, keyed by taxonomy.
	 */
	protected static function taxonomies_of( WP_Post $series ): array {
		$fields = array();

		foreach ( get_object_taxonomies( $series->post_type, 'objects' ) as $taxonomy ) {
			if ( $taxonomy->show_in_rest ) {
				$fields[ $taxonomy->name ] = is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base
					? $taxonomy->rest_base
					: $taxonomy->name;
			}
		}

		return $fields;
	}

	/**
	 * A post's term IDs in a taxonomy, sorted, read from the term relationships as stored.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The post ID.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return int[] The term IDs.
	 */
	protected static function term_ids( int $post_id, string $taxonomy ): array {
		$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		sort( $ids );

		return $ids;
	}
}
