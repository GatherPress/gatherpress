<?php
/**
 * Handles the setup and management of events in GatherPress.
 *
 * This class is responsible for integrating events into the WordPress environment, including the creation
 * of the custom post type for events, managing event metadata, and enhancing the admin dashboard for event management.
 *
 * @package GatherPress\Core\Event
 * @since 0.29.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use Exception;
use GatherPress\Core\Assets;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence\Comments as Occurrence_Comments;
use GatherPress\Core\Event\Occurrence\Comments_Admin as Occurrence_Comments_Admin;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Custom_Fields as Occurrence_Custom_Fields;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Embed as Occurrence_Embed;
use GatherPress\Core\Event\Occurrence\Import as Occurrence_Import;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Status as Occurrence_Index_Status;
use GatherPress\Core\Event\Occurrence\Move_Observer as Occurrence_Move_Observer;
use GatherPress\Core\Event\Occurrence\Move_Field as Occurrence_Move_Field;
use GatherPress\Core\Event\Occurrence\Nearby as Nearby_Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Row as Occurrence_Row;
use GatherPress\Core\Event\Occurrence\Settings as Occurrence_Settings;
use GatherPress\Core\Event\Occurrence\Titles as Occurrence_Titles;
use GatherPress\Core\Event\Repeat\Admin as Repeat_Admin;
use GatherPress\Core\Event\Repeat\Field as Repeat_Field;
use GatherPress\Core\Event\Repeat\Preview as Repeat_Preview;
use GatherPress\Core\Event\Repeat\Rule as Repeat_Rule;
use GatherPress\Core\Event\Repeat\Rules as Repeat_Rules;
use GatherPress\Core\Event\Repeat\Year_Limit as Repeat_Year_Limit;
use GatherPress\Core\Event\Repeat\Venues as Repeat_Venues;
use GatherPress\Core\Feed;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Starter_Pattern_Loader;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue;
use stdClass;
use WP_Block;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Class Setup.
 *
 * Manages event-related functionalities, including registration of event post types and metadata.
 *
 * @since 0.34.0
 */
final class Setup {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Title to use as the archive page title.
	 *
	 * @since 0.34.0
	 *
	 * @var string
	 */
	protected string $archive_title = '';

	/**
	 * Post IDs awaiting a datetime decision at shutdown.
	 *
	 * Keyed by post ID so a post saved more than once in a request is only
	 * resolved once. See `set_datetimes()` for why the decision is deferred.
	 *
	 * @since 0.35.0
	 *
	 * @var array<int, bool>
	 */
	protected array $pending_datetimes = array();

	/**
	 * Class constructor.
	 *
	 * Instantiates the sibling Event\* singletons before wiring hooks so
	 * `Setup::instantiate_classes()` can hand off the whole event
	 * subsystem with a single `Event\Setup::get_instance()` line — same
	 * shape as `Settings::instantiate_classes()`.
	 *
	 * @since 0.34.0
	 */
	public function __construct() {
		$this->instantiate_classes();
		$this->setup_hooks();
	}

	/**
	 * Instantiate each Event\* sibling singleton.
	 *
	 * Keeps the outer `Setup::instantiate_classes()` slim — adding a new
	 * Event\* class lands as a single line here rather than edits to
	 * Setup. Each subclass is a singleton, so repeat calls are safe.
	 *
	 * @since 0.34.0
	 * @since TBD    Starts the classes that edit and save each occurrence's own values.
	 *
	 * @return void
	 */
	protected function instantiate_classes(): void {
		Abilities::get_instance();
		Admin_List::get_instance();
		Change::get_instance();
		Occurrence_Comments::get_instance();
		Occurrence_Comments_Admin::get_instance();
		Current_Occurrence::get_instance();
		Occurrence_Aliases::get_instance();
		Occurrence_Custom_Fields::get_instance();
		Occurrence_Editor::get_instance();
		Occurrence_Embed::get_instance();
		Occurrence_Import::get_instance();
		Occurrence_Move_Observer::get_instance();
		Occurrence_Move_Field::get_instance();
		Occurrence_Overrides::get_instance();
		Occurrence_Pages::get_instance();
		Occurrence_Settings::get_instance();
		Occurrence_Titles::get_instance();
		Repeat_Admin::get_instance();
		Occurrence_Row::get_instance();
		Email::get_instance();
		Meta::get_instance();
		Occurrence_Index::get_instance();
		Occurrence_Index_Status::get_instance();
		Query::get_instance();
		Reminder::get_instance();
		Repeat_Field::get_instance();
		Repeat_Preview::get_instance();
		Repeat_Venues::get_instance();
		Rest_Api::get_instance();
		Schedule_Notifier::get_instance();
		Scheduler::get_instance();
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
		add_action( 'init', array( $this, 'register_post_type' ) );
		// Priority 11 so post types registered at default priority 10 are available for get_post_types_by_support().
		add_action( 'init', array( $this, 'register_status_taxonomy' ), 11 );
		// Priority 11 so post types registered at default priority 10 are available for get_post_types_by_support().
		add_action( 'init', array( $this, 'register_starter_pattern' ), 11 );
		add_action( 'template_redirect', array( $this, 'handle_event_archive_redirect' ) );
		add_action( 'delete_post', array( $this, 'delete_event' ) );
		add_action( 'wp_after_insert_post', array( $this, 'set_datetimes' ) );
		add_filter( 'get_the_date', array( $this, 'get_the_event_date' ), 10, 3 );
		add_filter( 'the_time', array( $this, 'get_the_event_date' ) );
		add_filter( 'render_block_core/post-date', array( $this, 'render_event_post_date_block' ), 10, 3 );
		add_filter( 'block_bindings_source_value', array( $this, 'get_event_modified_date' ), 10, 4 );
		add_filter( 'display_post_states', array( $this, 'set_event_archive_labels' ), 10, 2 );
		add_filter( 'block_editor_settings_all', array( $this, 'add_editor_settings' ) );
		add_filter( Assets::CONFIG_FILTER, array( $this, 'add_script_config' ) );
		add_filter( 'post_class', array( $this, 'add_status_post_class' ), 10, 3 );
		add_filter( 'get_term', array( $this, 'filter_event_status_term' ), 10, 2 );
	}

	/**
	 * Registers the taxonomy holding an event's operational status.
	 *
	 * Hidden the way the RSVP taxonomies are: there is no useful
	 * /event-status/canceled/ archive, the taxonomy exists so events can be
	 * filtered by status through tax_query the same way Event\Query already
	 * filters by Topic and Venue. Kept out of REST on purpose: the editor writes
	 * the status through the gatherpress_status REST field registered in
	 * Event\Rest_Api, so there is exactly one write path and no term-id round
	 * trip in the block editor.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function register_status_taxonomy(): void {
		$default_slug = Status::default_slug();

		register_taxonomy(
			Event::TAXONOMY_STATUS,
			get_post_types_by_support( Event::SUPPORT ),
			array(
				'labels'             => array(
					'name'          => _x( 'Event Statuses', 'taxonomy general name', 'gatherpress' ),
					'singular_name' => _x( 'Event Status', 'taxonomy singular name', 'gatherpress' ),
				),
				'hierarchical'       => false,
				// Not `show_ui`, because the vocabulary comes from Event\Status
				// rather than from people adding terms.
				'public'             => false,
				'show_ui'            => false,
				'show_admin_column'  => false,
				'query_var'          => false,
				'publicly_queryable' => false,
				'rewrite'            => false,
				'show_in_rest'       => false,
				// Every saved event carries a status term, so filtering for one is
				// an IN query rather than a NOT EXISTS.
				'default_term'       => array(
					'name' => Status::label( $default_slug ),
					'slug' => $default_slug,
				),
			)
		);
	}

	/**
	 * Adds the event status class to post classes.
	 *
	 * WordPress core automatically adds taxonomy terms to post classes for
	 * public taxonomies, but gatherpress_event_status is non-public. Injecting
	 * it here makes status classes available across query loops, archives,
	 * and singular views.
	 *
	 * @since 0.37.0
	 *
	 * @param string[] $classes     An array of post class names.
	 * @param string[] $css_classes An array of additional class names added to the post.
	 * @param int      $post_id     The post ID.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) - $css_classes is required by the post_class filter signature.
	 *
	 * @return string[] Filtered array of post class names.
	 */
	public function add_status_post_class( array $classes, array $css_classes, int $post_id ): array {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
			return $classes;
		}

		$status    = ( new Status( $post_id ) )->get();
		$classes[] = sprintf( 'gatherpress-event-status--is-%s', sanitize_html_class( $status ) );

		if ( Status::strikes_date( $status ) ) {
			$classes[] = 'gatherpress-event-status--is-struck';
		}

		return $classes;
	}

	/**
	 * Adds GatherPress event configuration to the block editor settings.
	 *
	 * Exposes the event post types so the editor can search events without
	 * hardcoding a post type slug.
	 *
	 * @since 0.36.0
	 * @since 0.37.4 Tells the editor whether the user moderates RSVPs.
	 *
	 * @param array<string, mixed> $settings The block editor settings array.
	 *
	 * @return array<string, mixed> The modified block editor settings array.
	 */
	public function add_editor_settings( array $settings ): array {
		if ( ! isset( $settings['gatherpress'] ) ) {
			$settings['gatherpress'] = array();
		}

		if ( ! isset( $settings['gatherpress']['config'] ) ) {
			$settings['gatherpress']['config'] = array();
		}

		$settings['gatherpress']['config']['eventPostTypes'] = array_values(
			get_post_types_by_support( Event::SUPPORT )
		);

		// The editor offers and labels the same statuses PHP publishes, so the
		// list is stated once and a site that registers its own gets it in
		// both places. One occurrence of a repeating event has its event's statuses.
		$settings['gatherpress']['config']['eventStatuses'] = Status::all(
			(string) get_post_type( Occurrence_Editor::series_of( get_post() ) )
		);

		// Lets the email modal hide the "All Members" option from users the
		// email route would refuse it to, and the RSVP manager stop offering
		// to add members for users the RSVP route would refuse.
		$settings['gatherpress']['config']['canEmailAllUsers'] = Rest_Api::can_email_all_users(
			(string) get_post_type()
		);

		// Lets the RSVP manager offer to keep a removed member from RSVPing again, which the RSVP route allows
		// only to someone who moderates RSVPs.
		$settings['gatherpress']['config']['canModerateRsvps'] = current_user_can( Rsvp::CAPABILITY );

		return $settings;
	}

	/**
	 * Send what the Repeat schedule panel and the Occurrence Selector block share with the server to JavaScript.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The values sent so far.
	 *
	 * @return array<string, mixed> The values, with these.
	 */
	public function add_script_config( array $data ): array {
		$data['occurrenceMaxCount']      = Nearby_Occurrences::MAX_COUNT;
		$data['repeatField']             = Repeat_Field::FIELD;
		$data['repeatMaxDuration']       = Repeat_Rule::MAX_DURATION;
		$data['repeatMaxInterval']       = Repeat_Rule::MAX_INTERVAL;
		$data['repeatMaxYear']           = Repeat_Year_Limit::MAX_YEAR;
		$data['repeatPublishedStatuses'] = Repeat_Rules::PUBLISHED_STATUSES;
		$data['repeatWeekdays']          = Repeat_Rules::WEEKDAYS;

		return $data;
	}

	/**
	 * Registers the custom post type for Events.
	 *
	 * This method sets up the custom post type 'Event' with all necessary labels and settings,
	 * enabling it to be used within the WordPress REST API, and configuring its appearance and capabilities
	 * within the WordPress admin area. It defines labels for various UI elements, enables Gutenberg support,
	 * sets the post type to be public, and configures other settings such as the menu position and icon.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_post_type(): void {
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );
		register_post_type(
			Event::POST_TYPE,
			array(
				'labels'        => array(
					'name'                     => _x(
						'Events',
						'Admin menu and post type general name',
						'gatherpress'
					),
					'singular_name'            => _x(
						'Event',
						'Admin menu and post type singular name',
						'gatherpress'
					),
					'add_new'                  => __( 'Add New', 'gatherpress' ),
					'add_new_item'             => __( 'Add New Event', 'gatherpress' ),
					'edit_item'                => __( 'Edit Event', 'gatherpress' ),
					'new_item'                 => __( 'New Event', 'gatherpress' ),
					'view_item'                => __( 'View Event', 'gatherpress' ),
					'view_items'               => __( 'View Events', 'gatherpress' ),
					'search_items'             => __( 'Search Events', 'gatherpress' ),
					'not_found'                => __( 'No Events found.', 'gatherpress' ),
					'not_found_in_trash'       => __( 'No Events found in Trash.', 'gatherpress' ),
					'parent_item_colon'        => __( 'Parent Events:', 'gatherpress' ),
					'all_items'                => __( 'All Events', 'gatherpress' ),
					'archives'                 => __( 'Event Archives', 'gatherpress' ),
					'attributes'               => __( 'Event Attributes', 'gatherpress' ),
					'insert_into_item'         => __( 'Insert into Event', 'gatherpress' ),
					'uploaded_to_this_item'    => __( 'Uploaded to this Event', 'gatherpress' ),
					'menu_name'                => _x( 'Events', 'Admin menu label', 'gatherpress' ),
					'filter_items_list'        => __( 'Filter Event list', 'gatherpress' ),
					'filter_by_date'           => __( 'Filter by date', 'gatherpress' ),
					'items_list_navigation'    => __( 'Events list navigation', 'gatherpress' ),
					'items_list'               => __( 'Events list', 'gatherpress' ),
					'item_published'           => __( 'Event published.', 'gatherpress' ),
					'item_published_privately' => __( 'Event published privately.', 'gatherpress' ),
					'item_reverted_to_draft'   => __( 'Event reverted to draft.', 'gatherpress' ),
					'item_trashed'             => __( 'Event trashed.', 'gatherpress' ),
					'item_scheduled'           => __( 'Event scheduled.', 'gatherpress' ),
					'item_updated'             => __( 'Event updated.', 'gatherpress' ),
					'item_link'                => _x( 'Event Link', 'Block editor link label', 'gatherpress' ),
					'item_link_description'    => _x(
						'A link to an event.',
						'Block editor link description',
						'gatherpress'
					),
				),
				'show_in_rest'  => true,
				'rest_base'     => 'gatherpress_events',
				'public'        => true,
				'hierarchical'  => false,
				'menu_position' => 4,
				'supports'      => array(
					'title',
					'author',
					'editor',
					'excerpt',
					'thumbnail',
					'comments',
					'revisions',
					'custom-fields',
					Event::SUPPORT,
					Rsvp::SUPPORT,
					Venue::ASSIGNMENT_SUPPORT,
					Venue::ONLINE_SUPPORT,
				),
				'menu_icon'     => 'dashicons-nametag',
				// Note: has_archive must be true for event feed URLs (/event/feed/) to work.
				// The archive page itself is handled by handle_event_archive_redirect() which
				// returns a 404 or redirects to a page with the same slug.
				'has_archive'   => true,
				// Keep events out of WordPress's /random/ redirect.
				'randomable'    => false,
				'rewrite'       => array(
					'slug'       => $rewrite_slug,
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Returns the post type slug localized for the site language and sanitized as URL part.
	 *
	 * Do not use this directly, use get( 'events_url' ) instead.
	 *
	 * This method switches to the sites default language and gets the translation of 'events' for the loaded locale.
	 * After that, the method sanitizes the string to be safely used within an URL,
	 * by removing accents, replacing special characters and replacing whitespace with dashes.
	 *
	 * @since 0.34.0
	 *
	 * @return string
	 */
	public static function get_localized_post_type_slug(): string {
		$switched_locale = switch_to_locale( get_locale() );

		// The post type (to get the singular name from) is typically not registered, when this method is called.
		// Using Utility::post_type_label() will not yet work.

		// Prepare a default at first.
		$default_labels                = new stdClass();
		$default_labels->singular_name = _x(
			'Event',
			'Admin menu and post type singular name',
			'gatherpress'
		);

		// To ensure, we use the proper labels, we get them from the WordPress core filter.
		$post_type_labels = apply_filters(
			sprintf( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
				'post_type_labels_%s',
				Event::POST_TYPE
			),
			$default_labels
		);

		$slug = sanitize_title( $post_type_labels->singular_name );

		if ( $switched_locale ) {
			restore_previous_locale();
		}
		return $slug;
	}

	/**
	 * Register the user-facing event starter patterns.
	 *
	 * Loads every pattern definition from `includes/core/templates/event/`
	 * (each file returns a `name/title/description/content` array), runs
	 * the list through the `gatherpress_event_starter_patterns` filter so
	 * third parties can append their own, and registers each entry scoped
	 * to `core/post-content` plus every post type declaring
	 * `gatherpress-event-date` support (or the entry's own `postTypes`
	 * list when provided). The block editor's starter pattern modal — the
	 * same UX Twenty Twenty-Five uses on new pages — then surfaces them
	 * when authors create a new event.
	 *
	 * Per-user dismissal is handled by the modal's own "Always show
	 * starter patterns for new pages" toggle, so no site-wide setting
	 * is needed here.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_starter_pattern(): void {
		$post_types = get_post_types_by_support( Event::SUPPORT );

		if ( empty( $post_types ) ) {
			return;
		}

		$patterns = Starter_Pattern_Loader::load(
			GATHERPRESS_CORE_PATH . '/includes/core/templates/event'
		);

		/**
		 * Filters the array of event starter pattern definitions.
		 *
		 * Each entry is an associative array with `name`, `title`,
		 * `description`, and `content` keys, plus an optional `postTypes`
		 * key (an array of post type slugs) narrowing that one pattern to
		 * specific post types. Entries without `postTypes` register
		 * against every post type declaring `gatherpress-event-date`
		 * support, so they appear in the new-event chooser modal for any
		 * post type acting as an event source.
		 *
		 * Prefer this filter over calling `register_block_pattern()`
		 * directly: definitions inherit the support-resolved post type
		 * list (a companion post type declaring the support is included
		 * automatically — no slugs to enumerate), the `core/post-content`
		 * scoping that surfaces patterns in the chooser modal is applied
		 * for you, and the bundled defaults arrive in the same array so
		 * they can be reordered, modified, or removed — not just
		 * appended to.
		 *
		 * The `$post_types` array lets consumers tailor the returned
		 * patterns to the post types about to receive them — useful for
		 * companion plugins that register their own event-acting post
		 * type and want to swap a pattern in only when their post type
		 * is in scope.
		 *
		 * @since 0.29.0
		 * @since 0.35.0 Definitions may include a `postTypes` key to
		 *               narrow a single pattern's registration.
		 *
		 * @param array $patterns   Pattern definitions loaded from the
		 *                          `includes/core/templates/event/` directory.
		 * @param array $post_types Post type slugs declaring `gatherpress-event-date`
		 *                          support that patterns without their own
		 *                          `postTypes` key will be registered against.
		 */
		$patterns = apply_filters( 'gatherpress_event_starter_patterns', $patterns, $post_types );

		Starter_Pattern_Loader::register( (array) $patterns, $post_types );
	}

	/**
	 * Handle event post type archive requests.
	 *
	 * When visiting the event archive URL (e.g., /event/), this method
	 * resolves what to render in the following order:
	 *
	 * 1. If a published page exists at the configured event slug, that
	 *    page wins. If the page is also assigned as the upcoming or past
	 *    archive page in settings, the archive query is rewritten with
	 *    the matching ordering; otherwise the page is served as a
	 *    regular page.
	 * 2. Otherwise, fall back to the **Event Archive** setting (see
	 *    {@see self::get_event_archive_mode()}):
	 *      - `upcoming` (default) — rewrite the main query as the
	 *        upcoming events archive (ASC, datetime ≥ now).
	 *      - `past` — rewrite as the past events archive (DESC,
	 *        datetime < now).
	 *      - `none` — trigger a 404.
	 *
	 * `has_archive => true` stays on the post type registration because
	 * it is required for the event feed URLs (e.g., /event/feed/) to
	 * work; the Feed class serves those. Setting `has_archive => false`
	 * would make feed URLs 404 in every mode.
	 *
	 * @since 0.34.0
	 *
	 * @see Feed::handle_events_feed_query()
	 * @see self::get_event_archive_mode()
	 *
	 * @return void
	 */
	public function handle_event_archive_redirect(): void {
		global $wp_query;

		// Bail on feeds (handled separately by Feed) or when something
		// else already claimed this page as an event archive.
		if ( is_feed() || $wp_query->get( Query::EVENT_QUERY_PARAM ) ) {
			return;
		}

		// `post_type` comes back as an array on multi-post-type archives
		// (e.g. a combined archive query across several event-supporting
		// post types); the is_string() guard below keeps that array out of
		// post_type_supports(), which otherwise emits a PHP "Array to
		// string conversion" warning when it casts its argument to string.
		$post_type = get_query_var( 'post_type' );

		// Bail when not on a post type archive at all, when the queried
		// post type isn't a single string, or when it doesn't declare
		// event-date support.
		if ( ! is_post_type_archive()
			|| ! is_string( $post_type )
			|| ! post_type_supports( $post_type, Event::SUPPORT )
		) {
			return;
		}

		// The page-as-archive flow below reads settings that exist only
		// for the standard event post type (`events_url`,
		// `upcoming_events`, `past_events`). Other event-supporting post
		// types skip straight to the mode resolver, which honors the
		// `gatherpress_event_archive_mode` filter the same way for every
		// post type that goes through it (#1611).
		if ( Event::POST_TYPE !== $post_type ) {
			$this->fall_back_to_archive_mode( $wp_query, $post_type );
			return;
		}

		// Get the configured rewrite slug for events.
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		// Check if a page exists with this slug.
		$page = get_page_by_path( $rewrite_slug );

		if ( ! ( $page instanceof WP_Post ) || 'publish' !== $page->post_status ) {
			// No page exists with this slug — fall back to the configured
			// archive mode (or 404 if no mode is configured).
			$this->fall_back_to_archive_mode( $wp_query, $post_type );
			return;
		}

		// Check if this page is designated as an upcoming or past events archive.
		$archive_pages = array(
			'upcoming' => json_decode( $settings->get( 'upcoming_events' ) ),
			'past'     => json_decode( $settings->get( 'past_events' ) ),
		);

		foreach ( $archive_pages as $key => $value ) {
			if ( ! empty( $value ) && is_array( $value ) && $value[0]->id === $page->ID ) {
				$page_title = get_the_title( $page->ID );

				// Re-query as an event archive with proper sorting.
				$paged = get_query_var( 'paged', 1 );

				$wp_query->query(
					array(
						'post_type'              => Event::POST_TYPE,
						Query::EVENT_QUERY_PARAM => $key,
						'paged'                  => $paged,
					)
				);

				$wp_query->is_page              = false;
				$wp_query->is_singular          = false;
				$wp_query->is_archive           = true;
				$wp_query->is_post_type_archive = true;

				// Preserve the page as queried object so admin bar "Edit Page" works.
				$wp_query->queried_object    = $page;
				$wp_query->queried_object_id = $page->ID;

				// Use the page title as the archive title.
				$this->archive_title = $page_title;
				add_filter( 'get_the_archive_title', array( $this, 'filter_archive_title' ) );

				return;
			}
		}

		// Page exists but is not an archive page — serve it as a regular page.
		$wp_query->init();
		$wp_query->query( array( 'page_id' => $page->ID ) );
		$wp_query->is_post_type_archive = false;
		$wp_query->is_archive           = false;
		$wp_query->is_page              = true;
		$wp_query->is_singular          = true;
		$wp_query->queried_object       = $page;
		$wp_query->queried_object_id    = $page->ID;
	}

	/**
	 * Mutate the global query to render the configured archive mode for an
	 * event-supporting post type.
	 *
	 * The mode comes from `get_event_archive_mode( $post_type )` —
	 * defaults to `upcoming`, with the Event Archive setting and the
	 * `gatherpress_event_archive_mode` filter as the override knobs.
	 * `upcoming` / `past` re-query with the matching temporal filter;
	 * `none` 404s, since the only way to land there is an explicit
	 * opt-out (#1611).
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Query $wp_query  The global query, mutated in place.
	 * @param string   $post_type The event-supporting post type being archived.
	 *
	 * @return void
	 */
	protected function fall_back_to_archive_mode( WP_Query $wp_query, string $post_type ): void {
		$mode = $this->get_event_archive_mode( $post_type );

		if ( 'none' === $mode ) {
			$wp_query->set_404();
			status_header( 404 );
			return;
		}

		$paged = get_query_var( 'paged', 1 );

		$wp_query->query(
			array(
				'post_type'              => $post_type,
				Query::EVENT_QUERY_PARAM => $mode,
				'paged'                  => $paged,
			)
		);

		$wp_query->is_page              = false;
		$wp_query->is_singular          = false;
		$wp_query->is_archive           = true;
		$wp_query->is_post_type_archive = true;
	}

	/**
	 * Filter the archive title to use the designated page title.
	 *
	 * @since 0.34.0
	 *
	 * @return string The archive page title.
	 */
	public function filter_archive_title(): string {
		return $this->archive_title;
	}

	/**
	 * Resolve the configured event archive mode for a given post type.
	 *
	 * Every event-supporting post type defaults to `upcoming`. For
	 * `gatherpress_event` the Event Archive setting overrides the
	 * default when it carries a valid value. The
	 * `gatherpress_event_archive_mode` filter then runs for every post
	 * type and gets the last word. Anything outside `upcoming` / `past`
	 * / `none` is coerced back to `upcoming` (#1611).
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type Post type to resolve the mode for. Defaults to the standard event post type.
	 *
	 * @return string One of `upcoming`, `past`, or `none`.
	 */
	public function get_event_archive_mode( string $post_type = Event::POST_TYPE ): string {
		$valid_modes = array( 'upcoming', 'past', 'none' );
		$mode        = 'upcoming';

		if ( Event::POST_TYPE === $post_type ) {
			$stored = (string) Settings::get_instance()->get( 'event_archive' );

			if ( in_array( $stored, $valid_modes, true ) ) {
				$mode = $stored;
			}
		}

		/**
		 * Filters the resolved event archive mode.
		 *
		 * Lets plugins pin a post type's archive to `upcoming`, `past`,
		 * or `none` programmatically — including overriding the Event
		 * Archive setting for `gatherpress_event`. Returned values
		 * outside the valid set are coerced to `upcoming`.
		 *
		 * @since 0.29.0
		 *
		 * @param string $mode      Current archive mode (`upcoming`, `past`, or `none`).
		 * @param string $post_type Post type being archived.
		 */
		$mode = (string) apply_filters( 'gatherpress_event_archive_mode', $mode, $post_type );

		return in_array( $mode, $valid_modes, true ) ? $mode : 'upcoming';
	}

	/**
	 * Delete event record from custom table when an event is deleted.
	 *
	 * This method is called when an event post is deleted, and it ensures that the corresponding
	 * record in the custom table associated with the event is also deleted.
	 *
	 * @since 0.34.0
	 *
	 * @param int $post_id An event post ID.
	 *
	 * @return void
	 */
	public function delete_event( int $post_id ): void {
		global $wpdb;

		if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
			return;
		}

		$table = Event::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array(
				'post_id' => $post_id,
			)
		);
	}

	/**
	 * Returns the event date instead of the publish date for events.
	 *
	 * This method retrieves the event date based on plugin settings, replacing the publish date
	 * for event posts when appropriate. When a specific date format is provided (e.g., 'c' for
	 * ISO 8601), the event start datetime is returned in that format. This ensures compatibility
	 * with the core/post-date block, which requests ISO 8601 format via block bindings.
	 *
	 * @since 0.34.0
	 *
	 * @param string       $the_date The formatted date.
	 * @param string       $format   PHP date format.
	 * @param WP_Post|null $post     The post object.
	 *
	 * @return string The event date as a formatted string.
	 *
	 * @throws Exception If initializing the Event object fails or event data cannot be retrieved.
	 */
	public function get_the_event_date( string $the_date, string $format = '', $post = null ): string {
		$settings       = Settings::get_instance();
		$use_event_date = $settings->get( 'use_event_date_for_publish' );

		// Determine the post type and ID from the post object or global context.
		$post_type = $post instanceof WP_Post ? $post->post_type : get_post_type();
		$post_id   = $post instanceof WP_Post ? $post->ID : get_the_ID();

		// get_the_ID() returns false when there is no post in the loop to date.
		if (
			false === $post_id
			|| ! post_type_supports( (string) $post_type, Event::SUPPORT )
			|| 1 !== intval( $use_event_date )
		) {
			return $the_date;
		}

		// Get the event date and return it in the requested format.
		$event = new Event( $post_id );

		// When a specific format is requested, return the event start datetime in that format.
		// This ensures compatibility with the core/post-date block (which uses ISO 8601 'c' format).
		if ( ! empty( $format ) ) {
			return $event->get_datetime_start( $format );
		}

		return $event->get_display_datetime();
	}

	/**
	 * Gives a Date block the date an event was last modified, if that is after it was published.
	 *
	 * WordPress makes the same comparison, but with `get_the_date()`, which gives the
	 * event's date here. It would hide the modified date of every upcoming event.
	 *
	 * @since TBD
	 *
	 * @param mixed                $value       The value of the block's attribute.
	 * @param string               $source_name The name of the value's source.
	 * @param array<string, mixed> $source_args The source's arguments, such as the `field`.
	 * @param WP_Block             $instance    The block instance.
	 *
	 * @return mixed The value, or '' for an event that has not changed since it was published.
	 */
	public function get_event_modified_date(
		mixed $value,
		string $source_name,
		array $source_args,
		WP_Block $instance
	): mixed {
		$post_id = (int) ( $instance->context['postId'] ?? 0 );

		// WordPress gives null for a post the viewer may not see, which stays hidden.
		if (
			null === $value
			|| 'core/post-data' !== $source_name
			|| 'modified' !== ( $source_args['field'] ?? '' )
			|| ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT )
			|| 1 !== intval( Settings::get_instance()->get( 'use_event_date_for_publish' ) )
		) {
			return $value;
		}

		return get_post_timestamp( $post_id, 'modified' ) > get_post_timestamp( $post_id )
			? esc_attr( (string) get_the_modified_date( 'c', $post_id ) )
			: '';
	}

	/**
	 * Filters the rendered core/post-date block to display the event datetime.
	 *
	 * When the "Display event date instead of publish date for events" setting is enabled,
	 * this method replaces the Post Date block output with the GatherPress-formatted event
	 * datetime (using the event format settings for date, time, and timezone).
	 *
	 * @since 0.34.0
	 * @since TBD    Leaves a block showing a modified date, or a date picked by hand, as it is.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WordPress's `render_block_{$name}` signature.
	 *
	 * @param string               $block_content The block content.
	 * @param array<string, mixed> $block         The full block, including name and attributes.
	 * @param WP_Block             $instance      The block instance.
	 *
	 * @return string The filtered block content with event datetime.
	 */
	public function render_event_post_date_block( string $block_content, array $block, WP_Block $instance ): string {
		$post_id        = $instance->context['postId'] ?? get_the_ID();
		$use_event_date = Settings::get_instance()->get( 'use_event_date_for_publish' );

		// Bail when there's no post, when the block shows a date other than the
		// publish date, when the post type doesn't carry event-date support, or
		// when the "use event date" setting isn't enabled.
		if ( ! $post_id
			|| ! $this->is_publish_date( $instance->attributes )
			|| ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT )
			|| 1 !== intval( $use_event_date )
		) {
			return $block_content;
		}

		$event        = new Event( $post_id );
		$display_date = $event->get_display_datetime();

		if ( empty( $display_date ) || Event::DATETIME_PLACEHOLDER === $display_date ) {
			return $block_content;
		}

		// Replace the datetime attribute and the displayed date text in the block output.
		$iso_date = $event->get_datetime_start_iso();

		// A literal pattern cannot fail to compile, so preg_replace() never returns null here.
		$block_content = (string) preg_replace(
			'/datetime="[^"]*"/',
			'datetime="' . esc_attr( $iso_date ) . '"',
			$block_content
		);

		// A callback keeps the date literal: in a replacement string, a date that starts
		// with a digit (e.g. "21/10/2026") turns `$1` into the nonexistent group `$12`.
		$replaced = preg_replace_callback(
			'|(<time[^>]*>).*?(</time>)|s',
			static fn( array $matches ): string => $matches[1] . esc_html( $display_date ) . $matches[2],
			$block_content
		);

		// A null return means PCRE gave up (e.g. the backtrack limit on very large
		// markup), so the unmodified block content is served instead.
		return $replaced ?? $block_content;
	}

	/**
	 * Whether a Date block shows its post's publish date, rather than its modified date or one picked by hand.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 *
	 * @return bool True for the publish date.
	 */
	private function is_publish_date( array $attributes ): bool {
		$binding = $attributes['metadata']['bindings']['datetime'] ?? array();

		if ( isset( $binding['source'], $binding['args'] ) ) {
			// The Gutenberg plugin first called the field `key`, which WordPress still reads.
			$field = $binding['args']['field'] ?? $binding['args']['key'] ?? '';

			return 'core/post-data' === $binding['source'] && 'date' === $field;
		}

		// A block saved before WordPress 6.9 has no date of its own.
		return ! isset( $attributes['datetime'] ) && 'modified' !== ( $attributes['displayType'] ?? '' );
	}

	/**
	 * Filters the term name for event status taxonomy to use the localized status label.
	 *
	 * Since term names in the database are shared site data, dynamically filtering
	 * the term name at retrieval and render time ensures each visitor and editor reads
	 * the label translated in their own locale without mutating database records.
	 *
	 * @since 0.37.0
	 *
	 * @param WP_Term|mixed $term     The term object.
	 * @param string        $taxonomy The taxonomy slug.
	 *
	 * @return WP_Term|mixed The term object with localized label.
	 */
	public function filter_event_status_term( $term, string $taxonomy ) {
		if ( Event::TAXONOMY_STATUS === $taxonomy && $term instanceof WP_Term ) {
			$label = Status::label( $term->slug );
			if ( '' !== $label ) {
				$term->name = $label;
			}
		}

		return $term;
	}

	/**
	 * Add Upcoming and Past Events display states to assigned pages.
	 *
	 * This method adds custom display states to assigned pages for "Upcoming Events" and "Past Events"
	 * based on the plugin settings. It checks if the current post object corresponds to any of the assigned
	 * pages and adds display states accordingly.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string> $post_states An array of post display states.
	 * @param WP_Post               $post        The current post object.
	 *
	 * @return array<string, string> An updated array of post display states with custom labels if applicable.
	 */
	public function set_event_archive_labels( array $post_states, WP_Post $post ): array {
		// Retrieve archive page settings.
		$settings      = Settings::get_instance();
		$archive_pages = array(
			'past_events'     => json_decode( $settings->get( 'past_events' ) ),
			'upcoming_events' => json_decode( $settings->get( 'upcoming_events' ) ),
		);

		// Check if the current post corresponds to any assigned archive page and add display states.
		foreach ( $archive_pages as $key => $value ) {
			if ( ! empty( $value ) && is_array( $value ) ) {
				$page = $value[0];

				if ( $page->id === $post->ID ) {
					$post_states[ Utility::prefix_key( $key ) ] = sprintf( 'GatherPress %s', $page->value );
				}
			}
		}

		return $post_states;
	}

	/**
	 * Set the date and time metadata for an event post.
	 *
	 * This method checks if the given post ID is for an event post, retrieves the
	 * associated 'gatherpress_datetime' metadata, and processes the date/time and
	 * timezone information. It then saves the event's date and time details.
	 *
	 * @since 0.34.0
	 * @since TBD    Keeps a started series' occurrences on its first occurrence.
	 *
	 * @param int $post_id The ID of the post being saved.
	 *
	 * @return void
	 */
	public function set_datetimes( int $post_id ): void {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
			return;
		}

		$rules = ( new Event( $post_id ) )->rules();

		// A started series' first occurrence is fixed, so a request can't move it.
		if ( $rules->has_started() ) {
			$rules->keep_saved_dates();

			return;
		}

		$data = get_post_meta( $post_id, 'gatherpress_datetime', true );

		if ( ! empty( $data ) ) {
			$this->write_datetimes( $post_id, $this->decode_datetime_payload( $data ) );

			return;
		}

		// Nothing stored yet, but that does not mean nothing is coming. This
		// hook fires from inside wp_insert_post(), and every caller writes the
		// meta afterwards: REST does, and so does anything that duplicates or
		// imports a post. Seeding a default here would win over values that
		// arrive moments later, because those callers use add_post_meta(),
		// which appends rather than replaces -- so the seeded row stays first
		// and a single-value read never sees the real date (#2116).
		//
		// Decide at shutdown instead, once the request's meta writes are done.
		$this->pending_datetimes[ $post_id ] = true;

		add_action( 'shutdown', array( $this, 'resolve_pending_datetimes' ) );
	}

	/**
	 * Write the events-table row and datetime meta for a post.
	 *
	 * @since 0.35.0
	 *
	 * @param int                                                                    $post_id The post to write.
	 * @param array{dateTimeStart?: string, dateTimeEnd?: string, timezone?: string} $data    Datetime payload keyed
	 *                                                                                        dateTimeStart /
	 *                                                                                        dateTimeEnd / timezone.
	 *
	 * @return void
	 */
	protected function write_datetimes( int $post_id, array $data ): void {
		$event = new Event( $post_id );

		$event->save_datetimes(
			array(
				'post_id'        => $post_id,
				'datetime_start' => $data['dateTimeStart'] ?? '',
				'datetime_end'   => $data['dateTimeEnd'] ?? '',
				'timezone'       => $data['timezone'] ?? '',
			)
		);
	}

	/**
	 * Read the saved `gatherpress_datetime` JSON as a datetime payload.
	 *
	 * Each part is kept only when it is text. Anything else, including JSON
	 * that is not an object, reads as empty, so the event falls back to its
	 * defaults rather than to the stored value.
	 *
	 * @since 0.37.2
	 *
	 * @param mixed $data The stored meta value.
	 *
	 * @return array{dateTimeStart: string, dateTimeEnd: string, timezone: string} Datetime payload.
	 */
	protected function decode_datetime_payload( mixed $data ): array {
		$decoded = is_string( $data ) ? json_decode( $data, true ) : null;
		$decoded = is_array( $decoded ) ? $decoded : array();
		$payload = array();

		foreach ( array( 'dateTimeStart', 'dateTimeEnd', 'timezone' ) as $key ) {
			$payload[ $key ] = is_string( $decoded[ $key ] ?? null ) ? $decoded[ $key ] : '';
		}

		/**
		 * The three keys, each a string.
		 *
		 * @var array{dateTimeStart: string, dateTimeEnd: string, timezone: string} $payload
		 */
		return $payload;
	}

	/**
	 * Resolve every post that finished its save without a stored datetime.
	 *
	 * Runs on shutdown, so the meta `resolve_datetime_payload()` reads is
	 * whatever the request actually ended up with rather than what existed
	 * mid-insert.
	 *
	 * @since 0.35.0
	 *
	 * @return void
	 */
	public function resolve_pending_datetimes(): void {
		$pending                 = $this->pending_datetimes;
		$this->pending_datetimes = array();

		foreach ( array_keys( $pending ) as $post_id ) {
			// The post can be gone by shutdown -- a duplicate that failed, or
			// an insert rolled back after this hook ran.
			if ( ! post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT ) ) {
				continue;
			}

			$this->write_datetimes( $post_id, $this->resolve_datetime_payload( $post_id ) );
		}
	}

	/**
	 * Decide which datetime a post that saved without one should end up with.
	 *
	 * Split out from `resolve_pending_datetimes()` so each outcome can be
	 * asserted directly rather than through a shutdown run.
	 *
	 * @since 0.35.0
	 *
	 * @param int $post_id The post to resolve.
	 *
	 * @return array{dateTimeStart: string, dateTimeEnd: string, timezone: string} Datetime payload.
	 */
	protected function resolve_datetime_payload( int $post_id ): array {
		$data = get_post_meta( $post_id, 'gatherpress_datetime', true );

		if ( ! empty( $data ) ) {
			return $this->decode_datetime_payload( $data );
		}

		// Only the individual keys arrived, which is what copying meta key by
		// key produces when the JSON blob is filtered out. Rebuild from those
		// rather than discarding a real date.
		$start = (string) get_post_meta( $post_id, 'gatherpress_datetime_start', true );

		if ( '' !== $start ) {
			return array(
				'dateTimeStart' => $start,
				'dateTimeEnd'   => (string) get_post_meta( $post_id, 'gatherpress_datetime_end', true ),
				'timezone'      => (string) get_post_meta( $post_id, 'gatherpress_timezone', true ),
			);
		}

		return $this->get_default_datetime();
	}

	/**
	 * Default date and time payload for an event that has none stored.
	 *
	 * Mirrors the editor's defaults in `src/helpers/datetime.js`: tomorrow at
	 * 18:00 in the site timezone, running for two hours.
	 *
	 * The editor's duration is filterable in JavaScript through
	 * `gatherpress.durationDefault`, which cannot be read from here. A site
	 * that filters it only sees a difference for an event saved without the
	 * date controls ever being touched, since any real edit writes the meta
	 * from the editor instead.
	 *
	 * @since 0.35.0
	 *
	 * @return array{dateTimeStart: string, dateTimeEnd: string, timezone: string} Default datetime payload.
	 */
	protected function get_default_datetime(): array {
		$timezone = wp_timezone();
		$start    = new DateTimeImmutable( 'tomorrow 18:00', $timezone );
		$end      = $start->modify( '+2 hours' );

		return array(
			'dateTimeStart' => $start->format( Event::DATETIME_FORMAT ),
			'dateTimeEnd'   => $end->format( Event::DATETIME_FORMAT ),
			'timezone'      => wp_timezone_string(),
		);
	}
}
