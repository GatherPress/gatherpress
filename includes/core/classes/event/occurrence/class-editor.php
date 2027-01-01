<?php
/**
 * Edits one occurrence of a repeating event in the block editor.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use stdClass;
use WP_Admin_Bar;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Editor.
 *
 * Opens an occurrence's override in the block editor. The editor starts from what
 * the occurrence shows: the override's own title, content, excerpt and featured
 * image where it sets them, and the event's everywhere else. Saving keeps
 * only what differs from the event, so a field left as the event has it
 * keeps following the event.
 *
 * Whoever can edit the event can edit, view and remove its occurrences'
 * overrides. An override is only created for an occurrence the event has, through
 * the **Edit Occurrence** link on the occurrence's page.
 *
 * @since TBD
 */
final class Editor {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The `admin-post.php` action, and nonce action, that opens an occurrence in the editor.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACTION = 'gatherpress_edit_occurrence';

	/**
	 * REST field on an override describing the occurrence and the event it belongs to.
	 *
	 * @since TBD
	 * @var string
	 */
	const REST_FIELD = 'gatherpress_series';

	/**
	 * The post fields an occurrence can set, as `wp_insert_post()` names them, keyed by the REST field showing them.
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
	 * Featured image ID an occurrence stores to show no image, where an empty one follows the event's.
	 *
	 * @since TBD
	 * @var int
	 */
	const NO_THUMBNAIL = -1;

	/**
	 * How many occurrences the event editor's occurrence search offers at once.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT = 20;

	/**
	 * Most pages of occurrences an occurrence search reads, each of up to `Occurrences::MAX_OCCURRENCES`.
	 *
	 * Enough for a rule at its most, every day at `Rule::MAX_TIMES` times, to
	 * reach the end of the ten years a search covers. Only an event with
	 * several such rules can have more occurrences than that, and a search naming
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
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the link, the handler that opens an occurrence, and the editor's reads and saves.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$post_type = Overrides::POST_TYPE;

		add_action( 'admin_post_' . self::ACTION, array( $this, 'open' ) );
		add_action( 'load-edit.php', array( $this, 'leave_list' ) );
		// After core's Edit link at 80, so this one sits beside it.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 81 );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_rest_field' ) );
		add_filter( "rest_prepare_{$post_type}", array( $this, 'prefill' ), 10, 3 );
		add_filter( 'rest_prepare_autosave', array( $this, 'prefill' ), 10, 3 );
		add_filter( "rest_{$post_type}_trashable", '__return_false' );
		add_filter( 'is_post_type_viewable', array( $this, 'viewable' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'occurrence_link' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'keep_series_saved' ) );
		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'keep_changes' ) );
		// After keep_changes() at 10, which returns the error for a save it refuses.
		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'complete_autosave' ), 11, 2 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'keep_thumbnail_change' ), 10, 2 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'keep_term_changes' ) );
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'hide_add_new' ) );
	}

	/**
	 * The link that opens one occurrence of an event in the editor.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The URL, with a nonce, not yet escaped for output.
	 */
	public static function link( int $series_id, string $recurrence_id ): string {
		return add_query_arg(
			array(
				'action'     => self::ACTION,
				'post'       => $series_id,
				'occurrence' => $recurrence_id,
				'_wpnonce'   => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Open an occurrence in the editor, creating its override if it has none.
	 *
	 * Hooked to `admin_post_gatherpress_edit_occurrence`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function open(): void {
		$series_id     = (int) Utility::get_http_input( INPUT_GET, 'post' );
		$recurrence_id = Utility::get_http_input( INPUT_GET, 'occurrence' );

		if ( ! wp_verify_nonce( Utility::get_http_input( INPUT_GET, '_wpnonce' ), self::ACTION )
			|| ! current_user_can( 'edit_post', $series_id )
		) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this occurrence.', 'gatherpress' ), 403 );
		}

		// A new override starts as a draft, so the occurrence changes only once it's published.
		$override_id = Overrides::get_instance()->save( $series_id, $recurrence_id, Overrides::DRAFT );

		if ( is_wp_error( $override_id ) ) {
			wp_die( esc_html( $override_id->get_error_message() ), 404 );
		}

		wp_safe_redirect( (string) get_edit_post_link( $override_id, 'raw' ) );
		Utility::safe_exit();
	}

	/**
	 * Send the list of occurrences back to an event.
	 *
	 * Hooked to `load-edit.php`. An occurrence is edited from its event, and the
	 * list's Quick Edit and Bulk Edit would save one around `keep_changes()`,
	 * such as under a status the occurrence never shows, so the list isn't shown.
	 * The editor's back button goes to the occurrence's event, and anything else to
	 * the events.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function leave_list(): void {
		if ( Overrides::POST_TYPE !== Utility::get_http_input( INPUT_GET, 'post_type', 'sanitize_key' ) ) {
			return;
		}

		$args = array();
		wp_parse_str( (string) wp_parse_url( (string) wp_get_referer(), PHP_URL_QUERY ), $args );

		$series = self::series_of( get_post( (int) ( $args['post'] ?? 0 ) ) );
		$link   = $series ? (string) get_edit_post_link( $series->ID, 'raw' ) : '';

		wp_safe_redirect( '' !== $link ? $link : admin_url( 'edit.php?post_type=' . Event::POST_TYPE ) );
		Utility::safe_exit();
	}

	/**
	 * Add **Edit Occurrence** to the admin bar on an occurrence's page.
	 *
	 * Hooked to `admin_bar_menu`. Only on the page of one occurrence, not on the
	 * event's plain URL, which stands for the series.
	 *
	 * @since TBD
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 *
	 * @return void
	 */
	public function admin_bar( WP_Admin_Bar $admin_bar ): void {
		$post       = is_singular() && '' !== (string) get_query_var( Pages::QUERY_VAR ) ? get_queried_object() : null;
		$occurrence = $post instanceof WP_Post ? Current::from_post( $post ) : null;

		if ( ! $post instanceof WP_Post || null === $occurrence || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'id'    => 'gatherpress-edit-occurrence',
				'title' => __( 'Edit Occurrence', 'gatherpress' ),
				'href'  => self::link( $post->ID, $occurrence['recurrence_id'] ),
			)
		);
	}

	/**
	 * Let whoever can edit an event edit, view and remove its occurrences' overrides.
	 *
	 * Hooked to `map_meta_cap`. An override is part of editing its event, not a
	 * post of its own: viewers see an occurrence through the event's page, so
	 * every check on an override is a check on editing the event. Removing one
	 * only puts the occurrence back to following the event. Viewing one can't
	 * take only the right to read the event, which every logged-in user has for
	 * a published one: core's terms endpoints list a post's terms,
	 * `/wp/v2/<taxonomy>?post=<id>`, for whoever can read it, which would name
	 * the venue and topics of a draft override, or of an occurrence of a
	 * password-protected event.
	 *
	 * Some checks on the override post type name no override, such as the block
	 * editor loading the type. Those take the right to edit the posts of any
	 * event post type, and each override is still checked against its own event.
	 *
	 * @since TBD
	 *
	 * @param string[] $caps    The capabilities required.
	 * @param string   $cap     The capability checked.
	 * @param int      $user_id The user ID.
	 * @param mixed[]  $args    The arguments, the post ID first.
	 *
	 * @return string[] What editing the event takes, for an override, or the capabilities.
	 */
	public function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		$type_caps = array(
			'edit_gatherpress_overrides'        => 'edit_posts',
			'edit_others_gatherpress_overrides' => 'edit_others_posts',
		);

		if ( isset( $type_caps[ $cap ] ) ) {
			return self::event_type_caps( $type_caps[ $cap ], $user_id, $caps );
		}

		$post_caps = array_flip( array( 'edit_post', 'delete_post', 'read_post' ) );
		$series    = isset( $post_caps[ $cap ], $args[0] ) ? self::series_of( get_post( (int) $args[0] ) ) : null;

		return $series ? map_meta_cap( 'edit_post', $user_id, $series->ID ) : $caps;
	}

	/**
	 * What one of the override post type's capabilities takes, with no override named.
	 *
	 * @since TBD
	 *
	 * @param string   $type_cap The post type capability to check, such as `edit_posts`.
	 * @param int      $user_id  The user ID.
	 * @param string[] $caps     The capabilities required, used when no post type holds events.
	 *
	 * @return string[] The capability of an event post type the user has it for, or of the last one checked.
	 */
	protected static function event_type_caps( string $type_cap, int $user_id, array $caps ): array {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$type = get_post_type_object( $post_type );

			// Support can be declared for a post type that isn't registered.
			if ( ! $type ) {
				continue;
			}

			$caps = array( $type->cap->$type_cap );

			if ( user_can( $user_id, $caps[0] ) ) {
				break;
			}
		}

		return $caps;
	}

	/**
	 * What an occurrence shows of its override.
	 *
	 * A published override, and nothing for a draft, except in a preview of
	 * the occurrence by someone who can edit it. A preview shows the override
	 * whatever its status, with the previewer's unsaved title, content and
	 * excerpt when the editor autosaved them. Other occurrences on the page, such
	 * as a list's rows, show their published overrides.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return WP_Post|null The override to show, or null to show the series.
	 */
	public function shown( WP_Post $override ): ?WP_Post {
		$published = Overrides::STATUS === $override->post_status ? $override : null;

		// Outside a preview of this occurrence, nothing more to check, so the many reads on a page stay cheap.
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
	 * Whether the page being previewed is an override's occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return bool True when the page is the override's occurrence of its event.
	 */
	protected static function previewing( WP_Post $override ): bool {
		$series_id = (int) $override->post_parent;
		$key       = (string) get_query_var( Pages::QUERY_VAR );

		return get_queried_object_id() === $series_id
			&& strtolower( ( new Permalink( new Event( $series_id ) ) )->id( $key ) ) === $override->post_name;
	}

	/**
	 * Keep an occurrence's preview from showing its event's autosave.
	 *
	 * Hooked to `pre_get_posts`. An occurrence's preview link carries the override's
	 * `preview_id`, so core's `_set_preview()` would apply the event's own
	 * autosave to the event the page queries. The occurrence's autosave shows
	 * through `shown()` instead.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query.
	 *
	 * @return void
	 */
	public function keep_series_saved( WP_Query $query ): void {
		// Core checked the preview nonce in _show_post_preview().
		$preview_id = absint( Utility::get_http_input( INPUT_GET, 'preview_id' ) );

		if ( $query->is_main_query() && $query->is_preview() && self::series_of( get_post( $preview_id ) ) ) {
			remove_filter( 'the_preview', '_set_preview' );
		}
	}

	/**
	 * Show the editor's Preview button for overrides.
	 *
	 * Hooked to `is_post_type_viewable`. An override has no page of its own,
	 * but it links to its occurrence's page, where a preview shows it.
	 *
	 * @since TBD
	 *
	 * @param bool         $is_viewable Whether the post type is viewable.
	 * @param WP_Post_Type $post_type   The post type.
	 *
	 * @return bool True for the override post type.
	 */
	public function viewable( bool $is_viewable, WP_Post_Type $post_type ): bool {
		return Overrides::POST_TYPE === $post_type->name || $is_viewable;
	}

	/**
	 * Link an override to its occurrence's page.
	 *
	 * Hooked to `post_type_link`. The editor's View and Preview links read it.
	 *
	 * @since TBD
	 *
	 * @param string  $link The link.
	 * @param WP_Post $post The post.
	 *
	 * @return string The occurrence's page for an override, or the link.
	 */
	public function occurrence_link( string $link, WP_Post $post ): string {
		$series = self::series_of( $post );

		if ( ! $series ) {
			return $link;
		}

		// The slug is the recurrence ID in lowercase.
		$key = ( new Permalink( new Event( $series->ID ) ) )->key( strtoupper( $post->post_name ) );

		return Pages::url( (string) get_permalink( $series ), $key );
	}

	/**
	 * Hide the Add New button the editor shows after publishing an occurrence.
	 *
	 * Hooked to `enqueue_block_editor_assets`. An occurrence is opened from its event
	 * or its page, never made from nothing, so the button only leads to a
	 * refusal. The editor has no setting to leave it out.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function hide_add_new(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || Overrides::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_add_inline_style(
			'wp-edit-post',
			'.post-publish-panel__postpublish-buttons a[href*="post-new.php"]{display:none}'
		);
	}

	/**
	 * Let an occurrence set its own RSVP settings and online link, as the editor's panels save them.
	 *
	 * Registered without their defaults, so an occurrence that doesn't set one has
	 * nothing stored and reads the event's.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_meta(): void {
		foreach ( Meta::get_instance()->get_occurrence_meta() as $meta_key => $args ) {
			unset( $args['default'] );
			register_post_meta( Overrides::POST_TYPE, $meta_key, $args );
		}
	}

	/**
	 * Register the REST field describing an override's occurrence and event.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rest_field(): void {
		register_rest_field(
			Overrides::POST_TYPE,
			self::REST_FIELD,
			array(
				'get_callback' => array( $this, 'describe' ),
				'schema'       => array(
					'description' => __( 'The occurrence this override is for, and its event.', 'gatherpress' ),
					'type'        => 'object',
					'context'     => array( 'edit' ),
					'readonly'    => true,
				),
			)
		);

		register_rest_field(
			Overrides::POST_TYPE,
			'gatherpress_status',
			array(
				'get_callback'    => array( $this, 'get_status' ),
				'update_callback' => array( $this, 'update_status' ),
				'schema'          => array(
					'description' => __(
						'The operational status of the occurrence, or an empty string to follow the event.',
						'gatherpress'
					),
					// No `enum`: which statuses there are depends on the event's post type, so saving checks it.
					'type'        => 'string',
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/**
	 * The status an override sets for its occurrence, for the editor.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The override's REST data.
	 *
	 * @return string The status slug, or an empty string when the occurrence follows its event.
	 */
	public function get_status( array $data ): string {
		return Status::own( get_post( (int) $data['id'] ) );
	}

	/**
	 * Save the status the editor sends for an occurrence.
	 *
	 * The REST API has already checked that the user can edit the override.
	 *
	 * @since TBD
	 *
	 * @param mixed   $value    The status slug, or an empty string to follow the event.
	 * @param WP_Post $override The override.
	 *
	 * @return bool|WP_Error True, or why the status wasn't saved.
	 */
	public function update_status( mixed $value, WP_Post $override ): bool|WP_Error {
		return Status::set( $override, sanitize_key( (string) $value ) )
			? true
			: new WP_Error(
				'gatherpress_status_not_saved',
				__( 'The status of this occurrence could not be saved.', 'gatherpress' ),
				array( 'status' => 400 )
			);
	}

	/**
	 * The occurrence an override is for, and its event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The override's REST data.
	 *
	 * @return array<string, mixed>|null The event's ID, title, post type name, status, featured image ID and edit link,
	 *                                   whether attendees are emailed when the occurrence moves, and the occurrence's
	 *                                   recurrence ID, label, URL, dates and scheduled dates, or null when the event no
	 *                                   longer has the occurrence.
	 */
	public function describe( array $data ): ?array {
		$override = get_post( (int) ( $data['id'] ?? 0 ) );
		$series   = self::series_of( $override );

		if ( ! $override || ! $series ) {
			return null;
		}

		$occurrence = Occurrences::of_override( $override );

		if ( ! $occurrence ) {
			return null;
		}

		$fields    = Current::from_occurrence( $occurrence );
		$permalink = new Permalink( new Event( $series->ID ) );
		$scheduled = ( new Move( $override ) )->scheduled() ?? $occurrence;

		return array(
			'id'             => $series->ID,
			'post_type'      => $series->post_type,
			// As saved, without the title filters' entities or "Protected:", since the panel shows it as text.
			'title'          => $series->post_title,
			'singular_name'  => Utility::post_type_label( 'singular_name', $series->post_type ),
			'status'         => Status::of_series( $series->ID ),
			'featured_media' => (int) get_post_meta( $series->ID, self::THUMBNAIL_KEY, true ),
			'edit_link'      => (string) get_edit_post_link( $series->ID, 'raw' ),
			'recurrence_id'  => $occurrence->recurrence_id,
			'date'           => self::label( $occurrence ),
			'url'            => $permalink->url( (string) get_permalink( $series ), $occurrence ),
			// The occurrence as event blocks read it from a list row, so they show this occurrence.
			'occurrence'     => array(
				'recurrence_id' => $occurrence->recurrence_id,
				'start'         => $fields['datetime_start'],
				'end'           => $fields['datetime_end'],
				'is_all_day'    => Current::is_all_day_recurrence_id( $occurrence->recurrence_id ),
				'timezone'      => $fields['timezone'],
			),
			// Where the event's schedule has it, which it goes back to without dates of its own.
			'scheduled'      => array(
				'start'   => $scheduled->start->format( Event::DATETIME_FORMAT ),
				'end'     => $scheduled->end->format( Event::DATETIME_FORMAT ),
				'date'    => self::label( $scheduled ),
				// How long it lasts, for dates whose local end isn't after their local start.
				'seconds' => $scheduled->end->getTimestamp() - $scheduled->start->getTimestamp(),
			),
			'notifies'       => Schedule_Notifier::get_instance()->notifies_of_move( $occurrence ),
		);
	}

	/**
	 * A repeating event's occurrences to come that match a search, each with the link that edits it.
	 *
	 * The callback of the `/event/occurrences` route, which `Rest_Api::get_event_routes()` registers.
	 *
	 * An occurrence matches when its label contains the search, ignoring case,
	 * accents and the kind of dash, as the editor's combobox matches its
	 * options. Without a search, the next occurrences. Occurrences that have ended are
	 * left out, and so is everything for an event that doesn't repeat, which
	 * has no page per occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id` and the `search`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `occurrences`, at most `LIMIT`, in occurrence order, each with its `override`
	 *                          status: `publish`, `draft`, or null, and the `status_label` of an event
	 *                          status it sets for itself, such as Postponed, or null.
	 */
	public function occurrences( WP_REST_Request $request ): WP_REST_Response {
		$series_id   = (int) $request['post_id'];
		$search      = self::normalize( (string) $request['search'] );
		$event       = new Event( $series_id );
		$matches     = self::upcoming_matches( $event, $search, self::searched_day( (string) $request['search'] ) );
		$link        = (string) get_permalink( $series_id );
		$permalink   = new Permalink( $event );
		$overrides   = Overrides::get_instance();
		$statuses    = Status::of_occurrences( $series_id );
		$occurrences = array();

		foreach ( array_slice( $matches, 0, self::LIMIT ) as $occurrence ) {
			$own = $statuses[ strtolower( $occurrence->recurrence_id ) ] ?? null;

			$occurrences[] = array(
				'recurrence_id' => $occurrence->recurrence_id,
				'date'          => self::label( $occurrence ),
				'url'           => $permalink->url( $link, $occurrence ),
				'edit_link'     => self::link( $series_id, $occurrence->recurrence_id ),
				'override'      => self::status_of( $overrides->find( $series_id, $occurrence->recurrence_id ) ),
				'status_label'  => null === $own ? null : Event_Status::label( $own ),
			);
		}

		return new WP_REST_Response( array( 'occurrences' => $occurrences ) );
	}

	/**
	 * Start the editor from what the occurrence shows.
	 *
	 * Hooked to `rest_prepare_gatherpress_override`, and to `rest_prepare_autosave`,
	 * since a draft's autosave saves the override itself and the editor then
	 * shows what that response holds. In the edit context, a
	 * title, content, excerpt or featured image the override doesn't set is
	 * the event's, and so are the RSVP and online-link meta and the terms of
	 * a taxonomy it has none in. A published override, stored as `inherit`,
	 * reads as `publish`, so the editor offers to update it or switch it to a draft.
	 * A removed featured image reads as 0 in every context, since `NO_THUMBNAIL`
	 * is only how it is stored, and core would save it back as attachment 1.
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
		$series  = Titles::series_of( $post );
		$data    = $response->get_data();
		$removed = self::NO_THUMBNAIL === ( $data['featured_media'] ?? null );

		if ( $removed ) {
			$data['featured_media'] = 0;
			$response->set_data( $data );
		}

		if ( 'edit' !== $request['context'] || ! $series ) {
			return $response;
		}

		$data['status'] = self::status_of( $post );

		foreach ( self::FIELDS as $field => $column ) {
			if ( isset( $data[ $field ]['raw'] ) && '' === $data[ $field ]['raw'] ) {
				$data[ $field ]['raw'] = $series->{$column};
			}
		}

		if ( ! $removed && isset( $data['featured_media'] ) && ! $data['featured_media'] ) {
			$data['featured_media'] = (int) get_post_meta( $series->ID, self::THUMBNAIL_KEY, true );
		}

		$has_meta = isset( $data['meta'] ) && is_array( $data['meta'] );

		foreach ( array_keys( Meta::get_instance()->get_occurrence_meta() ) as $meta_key ) {
			if ( $has_meta && ! metadata_exists( 'post', $post->ID, $meta_key ) ) {
				$data['meta'][ $meta_key ] = Settings::series_meta( $series, $meta_key );
			}
		}

		foreach ( self::taxonomies_of( $series ) as $taxonomy => $field ) {
			if ( isset( $data[ $field ] ) && array() === $data[ $field ] ) {
				$data[ $field ] = Venues::get_instance()->term_ids_of( $series->ID, $post->post_name, $taxonomy );
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Save only what an occurrence changes from its event, and keep it with its occurrence.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_override`, so it applies to edits in
	 * the editor, not to code such as `Overrides::carry()` that moves an
	 * override with its occurrence. A title, content or excerpt the same as the
	 * event's is saved empty, so the occurrence keeps following the event. For a
	 * past occurrence, that's the title the event had then. Publishing
	 * stores the `inherit` status, a schedule, private visibility or a password
	 * is refused, and any other status sent, such as pending review, stores a
	 * draft. The parent and slug sent are dropped, so the override stays with
	 * its occurrence.
	 *
	 * @since TBD
	 *
	 * @param stdClass|WP_Error $prepared_post The override as the request would save it, or an earlier filter's error.
	 *
	 * @return stdClass|WP_Error The override to save, or why it can't be saved.
	 */
	public function keep_changes( stdClass|WP_Error $prepared_post ): stdClass|WP_Error {
		$refused = is_wp_error( $prepared_post )
			? $prepared_post
			: self::refused_status( $prepared_post ) ?? self::refused_password( $prepared_post );

		if ( $refused ) {
			return $refused;
		}

		unset( $prepared_post->post_parent, $prepared_post->post_name );

		if ( isset( $prepared_post->post_status ) ) {
			$prepared_post->post_status = 'publish' === $prepared_post->post_status
				? Overrides::STATUS
				: Overrides::DRAFT;
		}

		$series = Titles::series_of( get_post( (int) ( $prepared_post->ID ?? 0 ) ) );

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
	 * Autosave the fields the editor left out as the override stores them.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_override`. The editor autosaves only
	 * what the organizer changed. A published override's autosave is a revision,
	 * which a preview reads whole, so without this a field left out would keep
	 * its value from an earlier autosave.
	 *
	 * @since TBD
	 *
	 * @param stdClass|WP_Error $prepared_post The override as the request would save it, or an earlier filter's error.
	 * @param WP_REST_Request   $request       The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The override to save, with every field for an autosave, or the error.
	 */
	public function complete_autosave(
		stdClass|WP_Error $prepared_post,
		WP_REST_Request $request
	): stdClass|WP_Error {
		$override = is_wp_error( $prepared_post ) || ! str_ends_with( $request->get_route(), '/autosaves' )
			? null
			: get_post( (int) ( $prepared_post->ID ?? 0 ) );

		if ( ! $override || is_wp_error( $prepared_post ) || ! self::series_of( $override ) ) {
			return $prepared_post;
		}

		foreach ( self::FIELDS as $column ) {
			$prepared_post->{$column} ??= $override->{$column};
		}

		return $prepared_post;
	}

	/**
	 * Why an occurrence's changes can't be saved under the status sent, if they can't.
	 *
	 * An occurrence shows its published changes at once and its draft to no one, so
	 * a schedule would leave a draft that never goes live, and private
	 * visibility one that no one sees.
	 *
	 * @since TBD
	 *
	 * @param stdClass $prepared_post The override as the request would save it.
	 *
	 * @return WP_Error|null The error, or null for a status the occurrence can have.
	 */
	protected static function refused_status( stdClass $prepared_post ): ?WP_Error {
		if ( ! in_array( $prepared_post->post_status ?? null, array( 'future', 'private' ), true ) ) {
			return null;
		}

		return new WP_Error(
			'gatherpress_occurrence_status',
			__(
				"An occurrence's changes can't be scheduled or made private. Publish them now, or save a draft.",
				'gatherpress'
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Why an occurrence's changes can't be saved with the password sent, if one is.
	 *
	 * An occurrence's page shows its event's password form when the event has a
	 * password, and doesn't read a password of the occurrence's own, so one would
	 * protect nothing. `Overrides::drop_password()` keeps one from being
	 * stored by any save; this tells the organizer why. An empty password,
	 * which the editor sends when the occurrence is set back to public, saves.
	 *
	 * @since TBD
	 *
	 * @param stdClass $prepared_post The override as the request would save it.
	 *
	 * @return WP_Error|null The error, or null when no password is sent.
	 */
	protected static function refused_password( stdClass $prepared_post ): ?WP_Error {
		if ( '' === (string) ( $prepared_post->post_password ?? '' ) ) {
			return null;
		}

		return new WP_Error(
			'gatherpress_occurrence_password',
			__(
				"An occurrence can't have its own password. Set one on the event instead, which protects them all.",
				'gatherpress'
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Keep a featured image only when it differs from the event's.
	 *
	 * Hooked to `rest_after_insert_gatherpress_override`, after the REST API sets
	 * the image the editor sent, which is the event's when the organizer left it.
	 * A removed image is stored as `NO_THUMBNAIL`, since an empty one would show
	 * the event's again.
	 *
	 * @since TBD
	 *
	 * @param WP_Post         $post    The override.
	 * @param WP_REST_Request $request The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return void
	 */
	public function keep_thumbnail_change( WP_Post $post, WP_REST_Request $request ): void {
		$own    = (int) get_post_meta( $post->ID, self::THUMBNAIL_KEY, true );
		$series = (int) get_post_meta( $post->post_parent, self::THUMBNAIL_KEY, true );

		// The editor sends the image only when the organizer changes it, and 0 when they remove it.
		if ( $series && isset( $request['featured_media'] ) && ! (int) $request['featured_media'] ) {
			update_post_meta( $post->ID, self::THUMBNAIL_KEY, self::NO_THUMBNAIL );
		} elseif ( $own && $series === $own ) {
			delete_post_meta( $post->ID, self::THUMBNAIL_KEY );
		}
	}

	/**
	 * Keep only the terms that differ from the event's.
	 *
	 * Hooked to `rest_after_insert_gatherpress_override`. The editor starts an occurrence
	 * from the event's terms and saves them back, so terms the organizer set
	 * to the event's are removed, and the occurrence keeps following the event for
	 * them.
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
			$own      = self::term_ids( $post->ID, $taxonomy );
			$followed = Venues::get_instance()->term_ids_of( $series->ID, $post->post_name, $taxonomy );

			if ( $own && $followed === $own ) {
				wp_set_object_terms( $post->ID, array(), $taxonomy );
			}
		}
	}

	/**
	 * A repeating event's occurrences to come that match a search, at most `LIMIT`.
	 *
	 * Occurrences that overlap from now on, those to come and one under way, over
	 * ten years from the next, so a series that starts years ahead still
	 * lists its occurrences. A range returns a page of at most
	 * `Occurrences::MAX_OCCURRENCES`, so a search reads the pages after it
	 * until it has enough, up to `SEARCH_PAGES`. A search naming a day reads
	 * from that day, since no earlier occurrence shows it.
	 *
	 * @since TBD
	 *
	 * @param Event                  $event  The event.
	 * @param string                 $search The normalized search, or empty for the next occurrences.
	 * @param DateTimeImmutable|null $day    The day the search names, at midnight UTC, if it names one.
	 *
	 * @return Occurrence[] The occurrences, in occurrence order.
	 */
	protected static function upcoming_matches( Event $event, string $search, ?DateTimeImmutable $day = null ): array {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		// The first occurrence not yet ended, or the last occurrence once all have.
		$next = $event->rules()->all() ? $event->occurrences()->primary() : null;

		if ( ! $next || $next->end <= $now ) {
			return array();
		}

		$horizon = $next->start->modify( '+10 years' );
		// An occurrence shows the day it starts in its own timezone, at most this far ahead of UTC.
		$from    = $day ? max( $now, $day->modify( sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS ) ) ) : $now;
		$page    = $event->occurrences()->in_range( $from, $horizon );
		$matches = array();
		$read    = array();

		for ( $pages = 1; ; ++$pages ) {
			foreach ( $page as $occurrence ) {
				$is_new                             = ! isset( $read[ $occurrence->recurrence_id ] );
				$read[ $occurrence->recurrence_id ] = true;

				$is_match = '' === $search || str_contains( self::normalize( self::label( $occurrence ) ), $search );

				if ( $is_new && $is_match ) {
					$matches[] = $occurrence;
				}
			}

			$last = end( $page );

			// A page short of full is the last one.
			if (
				self::LIMIT <= count( $matches )
				|| Occurrences::MAX_OCCURRENCES > count( $page )
				|| self::SEARCH_PAGES <= $pages
				|| ! $last instanceof Occurrence
			) {
				return array_slice( $matches, 0, self::LIMIT );
			}

			// From the last start again, as an occurrence sharing it may not have fit on the page.
			$page = $event->occurrences()->starting_in( $last->start, $horizon );
		}
	}

	/**
	 * The day a search names, written in the site's date format as the occurrences show it.
	 *
	 * @since TBD
	 *
	 * @param string $search The search, as typed.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null when the search doesn't start with one.
	 */
	protected static function searched_day( string $search ): ?DateTimeImmutable {
		// Anything after the occurrence, such as a time, is allowed.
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
	 * Text with the site language's month and weekday names in English, which PHP's occurrence parser reads.
	 *
	 * The occurrences show them in the site's language, so a search does too.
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
	public static function series_of( ?WP_Post $post ): ?WP_Post {
		// A parent of 0 would make get_post() return the global post.
		$is_override = $post && Overrides::POST_TYPE === $post->post_type && $post->post_parent;

		return $is_override ? get_post( $post->post_parent ) : null;
	}

	/**
	 * An occurrence as the editor shows it, in the event's timezone and the site's formats.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The occurrence, with its time unless it lasts all day.
	 */
	public static function label( Occurrence $occurrence ): string {
		$format = $occurrence->is_all_day
			? get_option( 'date_format' )
			: sprintf(
				/* translators: 1: Date format, 2: time format. */
				_x( '%1$s %2$s', 'date and time format', 'gatherpress' ),
				get_option( 'date_format' ),
				get_option( 'time_format' )
			);

		return (string) wp_date( $format, $occurrence->start->getTimestamp(), $occurrence->start->getTimezone() );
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
	public static function normalize( string $text ): string {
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

		return Overrides::STATUS === $override->post_status ? 'publish' : $override->post_status;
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
