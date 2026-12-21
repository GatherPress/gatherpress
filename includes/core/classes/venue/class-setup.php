<?php
/**
 * Handles WordPress integration for the Venue post type.
 *
 * This singleton registers the venue post type and meta, wires the venue
 * shadow taxonomy onto event post types, and seeds the venue template on
 * first save. The per-post-type taxonomy registration and term lifecycle
 * are owned by {@see \GatherPress\Core\Shadow_Source} — venue post types
 * inherit that lifecycle by also declaring `gatherpress-shadow-source`
 * support. Per-venue data accessors live on the `Venue` instance class
 * instead.
 *
 * @package GatherPress\Core\Venue
 * @since 0.27.0
 */

namespace GatherPress\Core\Venue;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Settings;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Starter_Pattern_Loader;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Map\Setup as Map_Setup;
use stdClass;
use WP_Block;
use WP_Block_Patterns_Registry;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Terms_Controller;
use WP_Taxonomy;
use WP_Term;

/**
 * Class Setup.
 *
 * Registers the Venue post type + taxonomy and wires the WordPress hooks that
 * keep venue data consistent (term lifecycle, template content). Hands off
 * the map subsystem to `Map\Setup` so the outer `Setup::instantiate_classes()`
 * can hand off the whole venue subsystem
 * with a single `Venue\Setup::get_instance()` line — same shape as
 * `Settings::instantiate_classes()`.
 *
 * @since 0.34.0
 */
final class Setup {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Slug of the sentinel term used to mark an event as online.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	const ONLINE_EVENT_TERM_SLUG = 'online-event';

	/**
	 * The latest answer of {@see self::get_hidden_venue_term_ids()}, keyed by
	 * viewer, taxonomies and the posts and terms "last changed" stamps.
	 *
	 * @since TBD
	 *
	 * @var array<string, int[]>
	 */
	private array $hidden_venue_term_ids = array();

	/**
	 * Class constructor.
	 *
	 * Instantiates the sibling Venue\* singletons before wiring hooks so
	 * `Setup::instantiate_classes()` can hand off the whole venue
	 * subsystem with a single `Venue\Setup::get_instance()` line — same
	 * shape as `Settings::instantiate_classes()`.
	 *
	 * @since 0.34.0
	 */
	public function __construct() {
		$this->instantiate_classes();
		$this->setup_hooks();
	}

	/**
	 * Instantiate each Venue\* sibling singleton.
	 *
	 * Keeps the outer `Setup::instantiate_classes()` slim — adding a new
	 * Venue\* class lands as a single line here rather than edits to
	 * Setup. Each subclass is a singleton, so repeat calls are safe.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function instantiate_classes(): void {
		Admin_List::get_instance();
		Map_Setup::get_instance();
		Meta::get_instance();
	}

	/**
	 * Set up hooks for post-type, taxonomy, and save-lifecycle integration.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action(
			sprintf( 'save_post_%s', Venue::POST_TYPE ),
			array( $this, 'maybe_apply_venue_template' ),
			10,
			3
		);
		add_action( 'init', array( $this, 'register_post_type' ) );
		// Priority 9 so the implicit `gatherpress-shadow-source` support is
		// declared before Shadow_Source's own priority-10 `registered_post_type`
		// callback wires its per-post-type lifecycle hooks for that post type.
		add_action( 'registered_post_type', array( $this, 'maybe_link_shadow_source_support' ), 9 );
		// Priority 11 so post types registered at default priority 10 are available for get_post_types_by_support().
		add_action( 'init', array( $this, 'register_taxonomy' ), 11 );
		// Priority 11 so post types registered at default priority 10 are available for get_post_types_by_support().
		add_action( 'init', array( $this, 'register_starter_pattern' ), 11 );
		add_filter( 'block_editor_settings_all', array( $this, 'add_editor_settings' ) );
		// Declare the venue-event wiring via the shared shadow filter so it's
		// discoverable in the hook reference rather than hidden behind a
		// venue-specific `register_taxonomy_for_object_type()` loop.
		add_filter(
			'gatherpress_shadow_taxonomy_object_types',
			array( $this, 'attach_venue_taxonomy_to_event_types' ),
			10,
			2
		);
		add_action( 'rest_api_init', array( $this, 'register_password_protected_venue_rest_hooks' ) );
		add_filter( 'post_class', array( $this, 'hide_password_protected_venue_class' ), 10, 3 );
		// Priority 11 so the venue clause Event\Query adds at the default 10 is already in place.
		add_action( 'pre_get_posts', array( $this, 'leave_password_protected_events_out' ), 11 );
		add_filter( 'render_block_core/post-terms', array( $this, 'hide_password_protected_venue_post_terms' ), 10, 3 );
		add_filter( 'get_terms_args', array( $this, 'leave_unviewable_venue_terms_out' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'hide_unviewable_venue_archive' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_unviewable_venue_term_route' ), 10, 3 );
		add_filter( 'rest_term_search_query', array( $this, 'hide_unviewable_venue_terms_from_rest' ) );
	}

	/**
	 * Implicitly declare `gatherpress-shadow-source` for every venue post type.
	 *
	 * Declaring `gatherpress-venue-information` is the canonical way to mark a post type
	 * as a venue. We treat that declaration as also declaring
	 * `gatherpress-shadow-source` so the shadow-taxonomy primitive is wired
	 * up automatically — companion plugins don't have to remember to declare
	 * both.
	 *
	 * Hooked on `registered_post_type` at priority 9 so the support is in
	 * place before Shadow_Source's own callback (priority 10) reads it.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function maybe_link_shadow_source_support( string $post_type ): void {
		if ( ! post_type_supports( $post_type, Venue::SUPPORT ) ) {
			return;
		}

		add_post_type_support( $post_type, Shadow_Source::SUPPORT );
	}

	/**
	 * Adds GatherPress venue configuration to the block editor settings.
	 *
	 * Exposes the venue post type map under settings['gatherpress']['config']['venuePostTypes']
	 * so that the block editor can resolve the correct venue post type for each
	 * event post type without relying on window globals.
	 *
	 * @since 0.34.0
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

		$settings['gatherpress']['config']['venuePostTypes'] = $this->get_venue_post_type_map();

		// Pre-resolve the online-event sentinel term ID per venue post type so
		// the editor JS can compare against a single int instead of running a
		// taxonomy REST lookup on every block render. Entries are omitted when
		// the term is not seeded yet on this site — JS callers fall back to
		// the existing "no term found" path in that case.
		$online_term_ids = array();

		foreach ( get_post_types_by_support( Venue::SUPPORT ) as $venue_post_type ) {
			$id = $this->get_online_event_term_id( $venue_post_type );

			if ( null !== $id ) {
				$online_term_ids[ $venue_post_type ] = $id;
			}
		}

		$settings['gatherpress']['config']['onlineEventTermIds'] = $online_term_ids;

		return $settings;
	}

	/**
	 * Registers the custom post type for Venues.
	 *
	 * Initializes the Venues post type with all its associated labels, settings,
	 * and supports features, making it accessible within the WordPress REST API,
	 * searchable, and manageable within the custom 'Venues' menu in the dashboard.
	 * It is designed to handle venue information for events, including titles,
	 * descriptions, images, and custom fields.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_post_type(): void {
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'venues_url' );
		register_post_type(
			Venue::POST_TYPE,
			array(
				'labels'       => array(
					'name'                     => _x(
						'Venues',
						'Admin menu and post type general name',
						'gatherpress'
					),
					'singular_name'            => _x(
						'Venue',
						'Admin menu and post type singular name',
						'gatherpress'
					),
					'add_new'                  => __( 'Add New', 'gatherpress' ),
					'add_new_item'             => __( 'Add New Venue', 'gatherpress' ),
					'edit_item'                => __( 'Edit Venue', 'gatherpress' ),
					'new_item'                 => __( 'New Venue', 'gatherpress' ),
					'view_item'                => __( 'View Venue', 'gatherpress' ),
					'view_items'               => __( 'View Venues', 'gatherpress' ),
					'search_items'             => __( 'Search Venues', 'gatherpress' ),
					'not_found'                => __( 'No Venues found.', 'gatherpress' ),
					'not_found_in_trash'       => __( 'No Venues found in Trash.', 'gatherpress' ),
					'parent_item_colon'        => __( 'Parent Venues:', 'gatherpress' ),
					'all_items'                => __( 'Venues', 'gatherpress' ),
					'archives'                 => __( 'Venue Archives', 'gatherpress' ),
					'attributes'               => __( 'Venue Attributes', 'gatherpress' ),
					'insert_into_item'         => __( 'Insert into Venue', 'gatherpress' ),
					'uploaded_to_this_item'    => __( 'Uploaded to this Venue', 'gatherpress' ),
					'menu_name'                => _x( 'Venues', 'Admin menu label', 'gatherpress' ),
					'filter_items_list'        => __( 'Filter Venue list', 'gatherpress' ),
					'filter_by_date'           => __( 'Filter by date', 'gatherpress' ),
					'items_list_navigation'    => __( 'Venues list navigation', 'gatherpress' ),
					'items_list'               => __( 'Venues list', 'gatherpress' ),
					'item_published'           => __( 'Venue published.', 'gatherpress' ),
					'item_published_privately' => __( 'Venue published privately.', 'gatherpress' ),
					'item_reverted_to_draft'   => __( 'Venue reverted to draft.', 'gatherpress' ),
					'item_trashed'             => __( 'Venue trashed.', 'gatherpress' ),
					'item_scheduled'           => __( 'Venue scheduled.', 'gatherpress' ),
					'item_updated'             => __( 'Venue updated.', 'gatherpress' ),
					'item_link'                => _x( 'Venue Link', 'Block editor link label', 'gatherpress' ),
					'item_link_description'    => _x(
						'A link to a venue.',
						'Block editor link description',
						'gatherpress'
					),
				),
				'show_in_rest' => true,
				'rest_base'    => 'gatherpress_venues',
				'public'       => true,
				'hierarchical' => false,
				'show_in_menu' => 'edit.php?post_type=gatherpress_event',
				'supports'     => array(
					'title',
					'author',
					'editor',
					'thumbnail',
					'revisions',
					'custom-fields',
					Venue::SUPPORT,
					'gatherpress-venue-map',
					Shadow_Source::SUPPORT,
				),
				'menu_icon'    => 'dashicons-location',
				'has_archive'  => true,
				// Keep venues out of WordPress's /random/ redirect.
				'randomable'   => false,
				'rewrite'      => array(
					'slug'       => $rewrite_slug,
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Ensure the venue shadow taxonomy is registered and wired to event post types.
	 *
	 * The per-venue-post-type taxonomy registration itself is owned by
	 * {@see Shadow_Source::register_taxonomies()} — venue post types inherit
	 * it because they declare `gatherpress-shadow-source` (either explicitly
	 * or via {@see self::maybe_link_shadow_source_support()}). This method
	 * delegates there and then performs the venue-specific event-side
	 * wiring: any post type with `gatherpress-venue` support gets its
	 * resolved venue's taxonomy registered for it via
	 * `register_taxonomy_for_object_type()`.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_taxonomy(): void {
		Shadow_Source::get_instance()->register_taxonomies();
	}

	/**
	 * Filter callback that wires the venue shadow taxonomy to event CPTs.
	 *
	 * Returns the event-supporting CPTs whose declared venue post type
	 * matches `$source_post_type`, resolved via the existing
	 * `gatherpress_venue_post_type` filter. Routes the venue's wiring through
	 * the shared `gatherpress_shadow_taxonomy_object_types` hook so the
	 * venue ↔ event relationship is discoverable alongside every other
	 * shadow-source CPT a site or extension registers.
	 *
	 * @since 0.34.0
	 *
	 * @param string[] $object_types     Existing event CPTs the taxonomy attaches to.
	 * @param string   $source_post_type Shadow-source CPT slug being wired.
	 *
	 * @return string[] The augmented list of event CPTs.
	 */
	public function attach_venue_taxonomy_to_event_types( array $object_types, string $source_post_type ): array {
		foreach ( get_post_types_by_support( Venue::ASSIGNMENT_SUPPORT ) as $event_post_type ) {
			if ( $this->get_venue_post_type( $event_post_type ) === $source_post_type ) {
				$object_types[] = $event_post_type;
			}
		}

		return $object_types;
	}

	/**
	 * Wires the REST filters that keep a hidden venue out of sight.
	 *
	 * A venue is hidden by a password on the event or the venue, or when it
	 * isn't published and the viewer can't open it. Runs on `rest_api_init`,
	 * once every event post type and its venue mapping is in place.
	 *
	 * @since 0.36.1
	 * @since TBD Also wires the filter that leaves venues the viewer can't see out of the terms endpoint.
	 *
	 * @return void
	 */
	public function register_password_protected_venue_rest_hooks(): void {
		foreach ( $this->get_venue_post_type_map() as $event_post_type => $venue_post_type ) {
			add_filter(
				sprintf( 'rest_prepare_%s', $event_post_type ),
				array( $this, 'hide_password_protected_venue' ),
				10,
				3
			);
			add_filter(
				sprintf( 'rest_%s_query', $this->get_taxonomy( $venue_post_type ) ),
				array( $this, 'hide_password_protected_venue_terms' ),
				10,
				2
			);
			add_filter(
				sprintf( 'rest_%s_query', $this->get_taxonomy( $venue_post_type ) ),
				array( $this, 'hide_unviewable_venue_terms_from_rest' )
			);
		}
	}

	/**
	 * Blanks an event's venue in a REST response while it is hidden.
	 *
	 * The venue taxonomy is public, so core lists its term like any other.
	 * It stays behind the event's password, as the event's date and place
	 * meta do, and behind the venue's own password or its unpublished status,
	 * as in the Venue block.
	 *
	 * @since 0.36.1
	 * @since TBD A venue that isn't published is blanked too, as {@see self::is_event_venue_hidden()} decides.
	 *
	 * @param WP_REST_Response $response The response for the event.
	 * @param WP_Post          $post     The event the response was prepared for.
	 * @param WP_REST_Request  $request  The request the response answers.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response, with the venue blank for a viewer who can't see it.
	 */
	public function hide_password_protected_venue(
		WP_REST_Response $response,
		WP_Post $post,
		WP_REST_Request $request
	): WP_REST_Response {
		$taxonomy = get_taxonomy( $this->taxonomy_for_event_post_type( $post->post_type ) );

		if ( $taxonomy instanceof WP_Taxonomy && $this->is_event_venue_hidden( $post, $request ) ) {
			$field = empty( $taxonomy->rest_base ) ? $taxonomy->name : (string) $taxonomy->rest_base;

			if ( is_array( $response->data ) && array_key_exists( $field, $response->data ) ) {
				$response->data[ $field ] = array();
			}
		}

		return $response;
	}

	/**
	 * Lists no venue in the venue terms endpoint while the event's venue is hidden.
	 *
	 * `/wp/v2/<venue taxonomy>?post=<id>` lists one post's terms, which would
	 * name the event's venue.
	 *
	 * @since 0.36.1
	 * @since TBD A venue that isn't published is left out too, as {@see self::is_event_venue_hidden()} decides.
	 *
	 * @param array<string, mixed> $prepared_args The term query arguments.
	 * @param WP_REST_Request      $request       The terms request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> The arguments, matching no term while the venue is hidden.
	 */
	public function hide_password_protected_venue_terms( array $prepared_args, WP_REST_Request $request ): array {
		$post_id = (int) $request->get_param( 'post' );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( $post instanceof WP_Post && $this->is_event_venue_hidden( $post, $request ) ) {
			// Core looks the terms up with wp_get_object_terms( $prepared_args['post'] ), and
			// no object has ID 0. An empty value would list every venue instead.
			$prepared_args['post'] = array( 0 );
		}

		return $prepared_args;
	}

	/**
	 * Drops the venue classes from an event's post classes while the venue is hidden.
	 *
	 * Core adds a `<taxonomy>-<term>` class for each public term, which would
	 * name the venue in the page markup and in the REST `class_list`.
	 *
	 * @since 0.36.1
	 * @since TBD A venue that isn't published is dropped too, as {@see self::is_event_venue_hidden()} decides.
	 *
	 * @param string[] $classes   The post classes.
	 * @param string[] $css_class Classes passed to get_post_class().
	 * @param int      $post_id   The post ID.
	 *
	 * @return string[] The classes, without the venue ones for a viewer who can't see it.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $css_class is required by the post_class filter signature.
	 */
	public function hide_password_protected_venue_class( array $classes, array $css_class, int $post_id ): array {
		$post = get_post( $post_id );

		if (
			! $post instanceof WP_Post
			|| ! post_type_supports( $post->post_type, Venue::ASSIGNMENT_SUPPORT )
			|| ! $this->is_event_venue_hidden( $post )
		) {
			return $classes;
		}

		$prefix = $this->taxonomy_for_event_post_type( $post->post_type ) . '-';

		return array_values(
			array_filter(
				$classes,
				static fn( string $css ): bool => ! str_starts_with( $css, $prefix )
			)
		);
	}

	/**
	 * Whether an event's venue stays hidden from the current viewer.
	 *
	 * The event's own password, the venue's password, or a venue that isn't
	 * published and that the viewer can't open keeps the venue out of sight,
	 * as the Venue block does. Whoever can edit the event still sees the venue
	 * it is saved with, so the editor doesn't drop it on the next save.
	 *
	 * @since 0.36.1
	 * @since TBD A venue that isn't published is hidden too.
	 *
	 * @param WP_Post              $event   The event post.
	 * @param WP_REST_Request|null $request Optional. The REST request, for the event's `password` argument.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return bool True when the venue stays hidden.
	 */
	public function is_event_venue_hidden( WP_Post $event, ?WP_REST_Request $request = null ): bool {
		if ( Event::is_hidden_by_password( $event, $request ) ) {
			return true;
		}

		if ( current_user_can( Event::edit_capability(), $event->ID ) ) {
			return false;
		}

		return $this->is_venue_hidden_from_viewer( $event );
	}

	/**
	 * Whether an event's venue is hidden from the current viewer by the venue itself.
	 *
	 * True when the venue has a password the viewer hasn't entered, or isn't
	 * public (a draft, pending, private, scheduled or trashed venue keeps its
	 * shadow term, so its events still point at it) and the viewer can't open
	 * it, as in the Venue block. Like {@see self::is_venue_hidden_by_password()},
	 * editing the event doesn't count: only someone who can see the venue
	 * itself sees its details. A venue term that matches no venue hides too, as
	 * in {@see self::is_venue_term_hidden_from_viewer()}. An event with only the
	 * online-event term has nothing to hide.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $event The event post.
	 *
	 * @return bool True when the venue is hidden from the current viewer.
	 */
	public function is_venue_hidden_from_viewer( WP_Post $event ): bool {
		$venue = $this->get_venue_post_from_event_post_id( $event->ID );

		if (
			$venue instanceof WP_Post
			&& ( Venue::is_hidden_by_password( $venue ) || $this->is_unviewable_venue( $venue ) )
		) {
			return true;
		}

		return $this->has_orphaned_venue_term( $event->ID )
			&& ! $this->can_edit_others_venues( $this->get_venue_post_type( $event->post_type ) );
	}

	/**
	 * Whether an event has a venue term that matches no venue.
	 *
	 * Such a term still carries the name of the venue it was made for, and
	 * nothing says whether that venue is public. It is left behind when a
	 * venue's slug changes without its term, as when a venue was restored from
	 * the trash after another took its slug.
	 *
	 * @since TBD
	 *
	 * @param int $event_post_id The event post ID.
	 *
	 * @return bool True when one of the event's venue terms matches no venue.
	 */
	public function has_orphaned_venue_term( int $event_post_id ): bool {
		$event_post_type = (string) get_post_type( $event_post_id );
		$terms           = get_the_terms( $event_post_id, $this->taxonomy_for_event_post_type( $event_post_type ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if (
				$this->is_venue_term_slug( $term->slug )
				&& ! $this->get_venue_post_from_term_slug( $term->slug, $event_post_type ) instanceof WP_Post
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current viewer can edit every venue, whoever wrote it.
	 *
	 * Stands in for the check on the venue itself where a term matches none:
	 * someone who can edit others' venues could have opened it.
	 *
	 * @since TBD
	 *
	 * @param string $venue_post_type The venue post type.
	 *
	 * @return bool True when the viewer can edit others' venues.
	 */
	private function can_edit_others_venues( string $venue_post_type ): bool {
		$post_type = get_post_type_object( $venue_post_type );

		return $post_type instanceof WP_Post_Type && current_user_can( $post_type->cap->edit_others_posts );
	}

	/**
	 * Whether a venue is out of public view and the current viewer can't open it.
	 *
	 * The test the Venue block makes, without the password: a draft, pending,
	 * private, scheduled or trashed venue is out of view for anyone who can't
	 * read it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $venue The venue post.
	 *
	 * @return bool True when the venue isn't public and the viewer can't open it.
	 */
	private function is_unviewable_venue( WP_Post $venue ): bool {
		return ! is_post_publicly_viewable( $venue ) && ! current_user_can( Venue::read_capability(), $venue->ID );
	}

	/**
	 * Whether a venue term is hidden from the current viewer.
	 *
	 * A venue keeps its shadow term when it is unpublished, and the term
	 * carries its name. The term is hidden while its venue isn't public and
	 * the viewer can't open the venue. A password doesn't hide it: a password
	 * keeps a post's content private, not its title. A venue term that matches
	 * no venue shows only to someone who can edit others' venues, since nothing
	 * says its venue is public. The online-event term has nothing to hide.
	 *
	 * @since TBD
	 *
	 * @param WP_Term $term A term of a venue taxonomy.
	 *
	 * @return bool True when the term is hidden from the current viewer.
	 */
	public function is_venue_term_hidden_from_viewer( WP_Term $term ): bool {
		if ( ! $this->is_venue_term_slug( $term->slug ) ) {
			return false;
		}

		// A shadow taxonomy is named after its source post type with a leading underscore.
		$venue_post_type = substr( $term->taxonomy, 1 );
		$venue           = Shadow_Source::get_instance()->get_post_from_term_slug( $term->slug, $venue_post_type );

		return $venue instanceof WP_Post
			? $this->is_unviewable_venue( $venue )
			: ! $this->can_edit_others_venues( $venue_post_type );
	}

	/**
	 * Gets the venue taxonomies of every event post type.
	 *
	 * @since TBD
	 *
	 * @return string[] Venue taxonomy slugs.
	 */
	private function get_venue_taxonomies(): array {
		$taxonomies = array_map( array( $this, 'get_taxonomy' ), $this->get_venue_post_type_map() );

		return array_values( array_unique( $taxonomies ) );
	}

	/**
	 * Gets the IDs of the venue terms hidden from the current viewer.
	 *
	 * Starts from the venues that aren't public, and keeps the terms
	 * {@see self::is_venue_term_hidden_from_viewer()} hides. The terms that
	 * match no venue are added to them.
	 *
	 * @since TBD
	 *
	 * @param string[] $taxonomies Venue taxonomy slugs.
	 *
	 * @return int[] The hidden term IDs.
	 */
	private function get_hidden_venue_term_ids( array $taxonomies ): array {
		// Nothing to look up, and the remembered answer stays for the next call.
		if ( array() === $taxonomies ) {
			return array();
		}

		// A post or term change moves its "last changed" stamp, so a stale answer is never reused.
		$key = implode(
			'|',
			array(
				get_current_user_id(),
				implode( ',', $taxonomies ),
				wp_cache_get_last_changed( 'posts' ),
				wp_cache_get_last_changed( 'terms' ),
			)
		);

		if ( isset( $this->hidden_venue_term_ids[ $key ] ) ) {
			return $this->hidden_venue_term_ids[ $key ];
		}

		$statuses = array_values(
			array_filter( get_post_stati(), static fn( string $status ): bool => ! is_post_status_viewable( $status ) )
		);
		$ids      = array();

		foreach ( $taxonomies as $taxonomy ) {
			$venues = get_posts(
				array(
					'post_type'              => substr( $taxonomy, 1 ),
					'post_status'            => $statuses,
					'posts_per_page'         => -1,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			// A venue without a slug has no term to match.
			$post_names = array_filter( wp_list_pluck( $venues, 'post_name' ) );
			$slugs      = array_map( array( Shadow_Source::get_instance(), 'term_slug_from_post_name' ), $post_names );
			$terms      = array() === $slugs ? array() : get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'slug'       => array_values( $slugs ),
					'hide_empty' => false,
				)
			);

			// Each term is checked through the venue it resolves to, not the venue
			// that gave its slug: an unpublished post can share a published venue's slug.
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $this->is_venue_term_hidden_from_viewer( $term ) ) {
					$ids[] = $term->term_id;
				}
			}

			if ( ! $this->can_edit_others_venues( substr( $taxonomy, 1 ) ) ) {
				$ids = array_merge( $ids, $this->get_orphaned_venue_term_ids( $taxonomy ) );
			}
		}

		// Only the latest answer is kept, so a long-running process doesn't pile them up.
		$this->hidden_venue_term_ids = array( $key => $ids );

		return $ids;
	}

	/**
	 * Gets the IDs of a venue taxonomy's terms that match no venue.
	 *
	 * @since TBD
	 *
	 * @param string $taxonomy The venue taxonomy slug.
	 *
	 * @return int[] The term IDs.
	 */
	private function get_orphaned_venue_term_ids( string $taxonomy ): array {
		global $wpdb;

		// Comparing every term with every venue in PHP would load them all.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API joins terms to posts by slug; the caller remembers the answer.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				LEFT JOIN {$wpdb->posts} p ON p.post_name = SUBSTRING( t.slug, 2 ) AND p.post_type = %s
				WHERE tt.taxonomy = %s AND t.slug LIKE %s AND p.ID IS NULL",
				substr( $taxonomy, 1 ),
				$taxonomy,
				$wpdb->esc_like( '_' ) . '%'
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Leaves the terms of venues the viewer can't see out of term lists.
	 *
	 * Covers the lists get_terms() builds for a venue taxonomy, such as the
	 * Terms Query, Categories and Tag Cloud blocks and the taxonomy sitemap; a
	 * call that names no taxonomy is left alone. Lookups of
	 * given terms (by post, ID, slug or name) are left alone, so saving an
	 * event, checking that a term exists and resolving a venue keep working;
	 * an event's own venue follows {@see self::is_event_venue_hidden()}.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args       The get_terms() arguments.
	 * @param string[]|null        $taxonomies The taxonomies queried, or null for none.
	 *
	 * @return array<string, mixed> The arguments, excluding the hidden venue terms.
	 */
	public function leave_unviewable_venue_terms_out( array $args, ?array $taxonomies ): array {
		// A lookup is the cheaper test, and get_terms() runs for every taxonomy.
		foreach ( array( 'object_ids', 'include', 'slug', 'name', 'term_taxonomy_id' ) as $lookup ) {
			if ( ! empty( $args[ $lookup ] ) ) {
				return $args;
			}
		}

		$hidden = $this->get_hidden_venue_term_ids(
			array_values( array_intersect( (array) $taxonomies, $this->get_venue_taxonomies() ) )
		);

		if ( array() === $hidden ) {
			return $args;
		}

		$args['exclude'] = array_merge( wp_parse_id_list( $args['exclude'] ?? array() ), $hidden );

		return $args;
	}

	/**
	 * Leaves the terms of venues the viewer can't see out of the REST term queries.
	 *
	 * Runs on the venue terms endpoint and on the term search
	 * (`/wp/v2/search?type=term`). Their lists already leave the terms out
	 * through {@see self::leave_unviewable_venue_terms_out()}; this also keeps
	 * the `include` and `slug` parameters from asking for them. A request for
	 * one event's terms (`post`) is left to
	 * {@see self::hide_password_protected_venue_terms()}, which keeps the venue
	 * for whoever edits the event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $prepared_args The term query arguments.
	 *
	 * @return array<string, mixed> The arguments, matching no hidden venue term.
	 */
	public function hide_unviewable_venue_terms_from_rest( array $prepared_args ): array {
		// Read `post` from the query arguments, not the request: the terms
		// controller passes it on only where it is a registered parameter, and
		// the search takes none, whatever the request carries.
		if ( ! empty( $prepared_args['post'] ) ) {
			return $prepared_args;
		}

		$queried = (array) ( $prepared_args['taxonomy'] ?? array() );
		$hidden  = $this->get_hidden_venue_term_ids( array_intersect( $queried, $this->get_venue_taxonomies() ) );

		if ( array() === $hidden ) {
			return $prepared_args;
		}

		if ( ! empty( $prepared_args['include'] ) ) {
			$include = array_values( array_diff( wp_parse_id_list( $prepared_args['include'] ), $hidden ) );

			// No term has ID 0, where an empty list would list every term.
			$prepared_args['include'] = array() === $include ? array( 0 ) : $include;
		}

		$prepared_args['exclude'] = array_merge( wp_parse_id_list( $prepared_args['exclude'] ?? array() ), $hidden );

		return $prepared_args;
	}

	/**
	 * Answers a request for one hidden venue term as if the term didn't exist.
	 *
	 * Core reads `/wp/v2/<venue taxonomy>/<id>` with get_term(), which no
	 * terms filter reaches. Core matches routes without regard to case, so
	 * the matched handler (a terms controller) and its `id` say which term is
	 * asked for, not the path. Covers reading, editing and deleting the term.
	 *
	 * @since TBD
	 *
	 * @param mixed           $response The response so far, null when nothing answered yet.
	 * @param array           $handler  The matched route handler.
	 * @param WP_REST_Request $request  The request.
	 * @phpstan-param array<string, mixed> $handler
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The response, or a 404 error for a hidden venue term.
	 */
	public function hide_unviewable_venue_term_route(
		mixed $response,
		array $handler,
		WP_REST_Request $request
	): mixed {
		$callback = $handler['callback'] ?? null;
		$term_id  = $request->get_url_params()['id'] ?? null;

		if (
			null !== $response
			|| ! is_array( $callback )
			|| ! ( $callback[0] ?? null ) instanceof WP_REST_Terms_Controller
			|| ! is_numeric( $term_id )
		) {
			return $response;
		}

		$term = get_term( (int) $term_id );

		if (
			$term instanceof WP_Term
			&& in_array( $term->taxonomy, $this->get_venue_taxonomies(), true )
			&& $this->is_venue_term_hidden_from_viewer( $term )
		) {
			return new WP_Error(
				'rest_term_invalid',
				__( 'Term does not exist.', 'gatherpress' ),
				array( 'status' => 404 )
			);
		}

		return $response;
	}

	/**
	 * Answers the archive of a hidden venue term with a 404.
	 *
	 * The venue taxonomy is queryable through its query var (it has no
	 * rewrite rules), and its archive would name the venue and list its
	 * events. Runs before core decides the status, on the main query, so the
	 * page, its title and its feed links follow the 404. Every venue term in
	 * every clause the query filters by counts, not only the one it names.
	 *
	 * @since TBD
	 *
	 * @param mixed    $preempt Whether an earlier callback already handled the status.
	 * @param WP_Query $query   The main query.
	 *
	 * @return mixed True when the archive was answered with a 404, otherwise `$preempt`.
	 */
	public function hide_unviewable_venue_archive( mixed $preempt, WP_Query $query ): mixed {
		if (
			false !== $preempt
			|| ! $query->is_tax()
			|| ! $this->has_hidden_venue_term( (array) $query->tax_query?->queries )
		) {
			return $preempt;
		}

		$query->set_404();
		// No event is listed, in the page or in a feed of it. The queried object
		// goes too: it may already hold the hidden term, and a feed endpoint that
		// still answers the request would narrow its list to it.
		$query->posts             = array();
		$query->post_count        = 0;
		$query->found_posts       = 0;
		$query->max_num_pages     = 0;
		$query->post              = null;
		$query->queried_object    = null;
		$query->queried_object_id = 0;
		status_header( 404 );
		nocache_headers();

		return true;
	}

	/**
	 * Whether a tax query names a venue term hidden from the current viewer.
	 *
	 * Walks every clause, nested ones included, since the query's
	 * `queried_terms` keeps only the first clause of each taxonomy.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $queries The tax query clauses.
	 *
	 * @return bool True when a clause names a hidden venue term.
	 */
	private function has_hidden_venue_term( array $queries ): bool {
		foreach ( $queries as $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}

			if ( ! isset( $clause['taxonomy'] ) ) {
				if ( $this->has_hidden_venue_term( $clause ) ) {
					return true;
				}

				continue;
			}

			if ( ! in_array( $clause['taxonomy'], $this->get_venue_taxonomies(), true ) ) {
				continue;
			}

			foreach ( (array) ( $clause['terms'] ?? array() ) as $value ) {
				$term = get_term_by( (string) ( $clause['field'] ?? 'term_id' ), $value, $clause['taxonomy'] );

				if ( $term instanceof WP_Term && $this->is_venue_term_hidden_from_viewer( $term ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether an event's venue is hidden from the current viewer by the venue's own password.
	 *
	 * Unlike {@see self::is_event_venue_hidden()}, editing the event doesn't
	 * count: only someone who can see the venue itself sees its details, such
	 * as the location an event copied from it.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Post $event The event post.
	 *
	 * @return bool True when the venue's password hides it.
	 */
	public function is_venue_hidden_by_password( WP_Post $event ): bool {
		$venue = $this->get_venue_post_from_event_post_id( $event->ID );

		return $venue instanceof WP_Post && Venue::is_hidden_by_password( $venue );
	}

	/**
	 * Empties a Post Terms block for the venue taxonomy while the event's venue is hidden.
	 *
	 * Core adds a Post Terms variation for each public taxonomy, and the block
	 * prints the terms with get_the_term_list(), which the REST and class
	 * filters don't reach.
	 *
	 * @since 0.36.1
	 * @since TBD Also empties it for a venue that isn't published, as {@see self::is_event_venue_hidden()} does.
	 *
	 * @param string               $block_content The block's rendered content.
	 * @param array<string, mixed> $block         The parsed block.
	 * @param WP_Block             $instance      The block instance, for its post context.
	 *
	 * @return string The content, or '' while the venue is hidden.
	 */
	public function hide_password_protected_venue_post_terms(
		string $block_content,
		array $block,
		WP_Block $instance
	): string {
		$post_id = (int) ( $instance->context['postId'] ?? 0 );
		$post    = $post_id ? get_post( $post_id ) : null;

		if (
			$post instanceof WP_Post
			&& post_type_supports( $post->post_type, Venue::ASSIGNMENT_SUPPORT )
			&& $this->taxonomy_for_event_post_type( $post->post_type ) === ( $block['attrs']['term'] ?? '' )
			&& $this->is_event_venue_hidden( $post )
		) {
			return '';
		}

		return $block_content;
	}

	/**
	 * Leaves password-protected events out of lists filtered by a venue.
	 *
	 * A protected event listed under its venue (on the venue's page, through
	 * the venue query var or the REST venue filter) would give its place
	 * away, so those lists skip it for anyone who can't edit others' events.
	 * Admin screens are left alone.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Query $query The query about to run.
	 *
	 * @return void
	 */
	public function leave_password_protected_events_out( WP_Query $query ): void {
		$event_type = get_post_type_object( Event::POST_TYPE );

		if (
			is_admin()
			|| ( null !== $event_type && current_user_can( $event_type->cap->edit_others_posts ) )
		) {
			return;
		}

		$taxonomies = array_unique( array_map( array( $this, 'get_taxonomy' ), $this->get_venue_post_type_map() ) );

		if ( $this->query_filters_by_taxonomy( $query, $taxonomies ) ) {
			$query->set( 'has_password', false );
		}
	}

	/**
	 * Whether a query filters by any of the given taxonomies.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Query $query      The query.
	 * @param string[] $taxonomies Taxonomy slugs.
	 *
	 * @return bool True when the query var, `taxonomy` or `tax_query` names one of them.
	 */
	private function query_filters_by_taxonomy( WP_Query $query, array $taxonomies ): bool {
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! empty( $query->get( $taxonomy ) ) || $taxonomy === $query->get( 'taxonomy' ) ) {
				return true;
			}
		}

		$tax_query = $query->get( 'tax_query' );

		return is_array( $tax_query ) && $this->tax_query_names_taxonomy( $tax_query, $taxonomies );
	}

	/**
	 * Whether a tax_query, at any nesting depth, names one of the given taxonomies.
	 *
	 * @since 0.36.1
	 *
	 * @param array<mixed> $tax_query  The tax_query, or one nested group of it.
	 * @param string[]     $taxonomies Taxonomy slugs.
	 *
	 * @return bool True when a clause names one of them.
	 */
	private function tax_query_names_taxonomy( array $tax_query, array $taxonomies ): bool {
		foreach ( $tax_query as $clause ) {
			if (
				is_array( $clause )
				&& (
					in_array( $clause['taxonomy'] ?? '', $taxonomies, true )
					|| $this->tax_query_names_taxonomy( $clause, $taxonomies )
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register the user-facing venue starter patterns.
	 *
	 * Loads every pattern definition from `includes/core/templates/venue/`
	 * (each file returns a `name/title/description/content` array), runs
	 * the list through the `gatherpress_venue_starter_patterns` filter so
	 * third parties can append their own, and registers each entry scoped
	 * to `core/post-content` plus every post type declaring
	 * `gatherpress-venue-information` support (or the entry's own
	 * `postTypes` list when provided). The block editor's starter pattern
	 * modal — the same UX Twenty Twenty-Five uses on new pages — then
	 * surfaces them when authors create a new venue.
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
		$post_types = get_post_types_by_support( Venue::SUPPORT );

		if ( empty( $post_types ) ) {
			return;
		}

		$patterns = Starter_Pattern_Loader::load(
			GATHERPRESS_CORE_PATH . '/includes/core/templates/venue'
		);

		/**
		 * Filters the array of venue starter pattern definitions.
		 *
		 * Each entry is an associative array with `name`, `title`,
		 * `description`, and `content` keys, plus an optional `postTypes`
		 * key (an array of post type slugs) narrowing that one pattern to
		 * specific post types. Entries without `postTypes` register
		 * against every post type declaring `gatherpress-venue-information`
		 * support, so they appear in the new-venue chooser modal for any
		 * post type acting as a venue source.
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
		 * companion plugins that register their own venue-acting post
		 * type and want to swap a pattern in only when their post type
		 * is in scope.
		 *
		 * @since 0.27.0
		 * @since 0.35.0 Definitions may include a `postTypes` key to
		 *               narrow a single pattern's registration.
		 *
		 * @param array $patterns   Pattern definitions loaded from the
		 *                          `includes/core/templates/venue/` directory.
		 * @param array $post_types Post type slugs declaring `gatherpress-venue-information`
		 *                          support that patterns without their own
		 *                          `postTypes` key will be registered against.
		 */
		$patterns = apply_filters( 'gatherpress_venue_starter_patterns', $patterns, $post_types );

		Starter_Pattern_Loader::register( (array) $patterns, $post_types );
	}

	/**
	 * Apply the venue template content when a venue is first created with empty content.
	 *
	 * When a venue is created via the REST API (e.g., the "Add New Venue" button
	 * in the Event editor), no content is sent. This method populates the post
	 * content from the registered venue template pattern, including any hooked blocks.
	 *
	 * Only runs on insert (`$update` false) so a user who intentionally clears
	 * the content of an existing venue and saves is not silently re-seeded.
	 *
	 * @since 0.34.0
	 *
	 * @param int     $post_id Post ID of the venue post.
	 * @param WP_Post $post    The venue post object.
	 * @param bool    $update  True when updating an existing post, false on initial insert.
	 *
	 * @return void
	 */
	public function maybe_apply_venue_template( int $post_id, WP_Post $post, bool $update ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) { // @codeCoverageIgnore
			return; // @codeCoverageIgnore
		}

		// Respect intentional edits (no re-seed on updates) and only apply
		// template to published venues with empty content.
		if ( $update
			|| 'publish' !== $post->post_status
			|| ! empty( $post->post_content )
		) {
			return;
		}

		$registry = WP_Block_Patterns_Registry::get_instance();
		$pattern  = $registry->get_registered( 'gatherpress/venue-template' );

		if ( ! $pattern || empty( $pattern['content'] ) ) {
			return;
		}

		// Prevent infinite recursion when updating the post. If
		// wp_update_post() throws (strict-typed hook listeners on PHP 8+,
		// a misbehaving filter, etc.), the try/finally guarantees the
		// hook is put back for subsequent saves in the same request.
		$hook = sprintf( 'save_post_%s', Venue::POST_TYPE );

		remove_action( $hook, array( $this, 'maybe_apply_venue_template' ) );

		try {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => $pattern['content'],
				)
			);
		} finally {
			add_action(
				$hook,
				array( $this, 'maybe_apply_venue_template' ),
				10,
				3
			);
		}
	}

	/**
	 * Retrieve venue information from meta data.
	 *
	 * This method retrieves and assembles venue-related information from meta data
	 * associated with a given post. The returned array includes details such as the
	 * venue's name, whether it's an online event term, an online event link, and any
	 * additional venue information stored as JSON in post meta.
	 *
	 * @since 0.34.0
	 * @since TBD An event's venue that the viewer can't open is left out, even for whoever edits the event.
	 *
	 * @param int    $post_id   The post ID for which to retrieve venue information.
	 * @param string $post_type The post type of the provided post ID.
	 *
	 * @return array{
	 *     isOnlineEventTerm: bool,
	 *     onlineEventLink: string,
	 *     name?: string,
	 *     address?: string,
	 *     city?: string,
	 *     country?: string,
	 *     country_code?: string,
	 *     county?: string,
	 *     house_number?: string,
	 *     latitude?: string,
	 *     longitude?: string,
	 *     phone?: string,
	 *     postcode?: string,
	 *     state?: string,
	 *     street?: string,
	 *     website?: string
	 * } Venue-related information; the venue fields are present only when a venue resolves.
	 */
	public function get_venue_meta( int $post_id, string $post_type ): array {
		$venue_meta = array(
			'isOnlineEventTerm' => false,
			'onlineEventLink'   => '',
		);

		$venue = null;
		$post  = get_post( $post_id );

		if ( post_type_supports( $post_type, Venue::ASSIGNMENT_SUPPORT ) ) {
			$event = new Event( $post_id );

			// Derive the online state from the event object so the sentinel
			// is detected across every assigned term, not just the first.
			$is_online = $event->is_online();

			$venue_meta['isOnlineEventTerm'] = $is_online;
			$venue_meta['onlineEventLink']   = $event->maybe_get_online_event_link();

			// A password on the event, or a venue the viewer can't see, hides the venue,
			// as in the Venue block. Editing the event doesn't give the venue's address.
			$venue_post = $post instanceof WP_Post
				&& ! Event::is_hidden_by_password( $post )
				&& ! $this->is_venue_hidden_from_viewer( $post )
				? $this->get_venue_post_from_event_post_id( $post_id )
				: null;

			if ( $venue_post instanceof WP_Post ) {
				$venue = new Venue( $venue_post->ID );
			}
		} elseif (
			post_type_supports( $post_type, Venue::SUPPORT )
			&& $post instanceof WP_Post
			&& ! Venue::is_hidden_by_password( $post )
		) {
			$venue = new Venue( $post_id );
		}

		if ( $venue instanceof Venue && $venue->get_post_id() > 0 ) {
			$venue_meta['name'] = get_the_title( $venue->get_post_id() );
			$venue_meta         = array_merge( $venue_meta, $venue->get_information() );
		}

		return $venue_meta;
	}

	/**
	 * Retrieve a venue post by its taxonomy term slug.
	 *
	 * Resolves the venue post type for the given event post type context (so
	 * custom event post types pointing at a non-default venue post type via
	 * the `gatherpress_venue_post_type` filter look up the right post type)
	 * and then delegates to {@see Shadow_Source::get_post_from_term_slug()}.
	 *
	 * @since 0.34.0
	 *
	 * @param string $slug            The venue taxonomy term slug (e.g. `_my-venue`).
	 * @param string $event_post_type Optional event post-type context.
	 *
	 * @return WP_Post|null The matching venue post, or null.
	 */
	public function get_venue_post_from_term_slug( string $slug, string $event_post_type = '' ): ?WP_Post {
		return Shadow_Source::get_instance()->get_post_from_term_slug(
			$slug,
			$this->get_venue_post_type( $event_post_type )
		);
	}

	/**
	 * Retrieve the venue post associated with a given event post.
	 *
	 * Events may carry both a physical-venue term and a sentinel term (e.g.
	 * `online-event`) at the same time. Real venue terms always carry a leading
	 * underscore — the sentinels do not — so we filter on that invariant and
	 * return the first term that resolves to an actual venue post.
	 *
	 * @since 0.34.0
	 *
	 * @param int $event_post_id The event post ID.
	 *
	 * @return WP_Post|null The linked venue post, or null.
	 */
	public function get_venue_post_from_event_post_id( int $event_post_id ): ?WP_Post {
		$event_post_type = (string) get_post_type( $event_post_id );
		$taxonomy        = $this->taxonomy_for_event_post_type( $event_post_type );
		$venue_terms     = get_the_terms( $event_post_id, $taxonomy );

		if ( ! is_array( $venue_terms ) || empty( $venue_terms ) ) {
			return null;
		}

		foreach ( $venue_terms as $term ) {
			if ( ! $this->is_venue_term_slug( $term->slug ) ) {
				continue;
			}

			$venue_post = $this->get_venue_post_from_term_slug( $term->slug, $event_post_type );

			if ( $venue_post instanceof WP_Post ) {
				return $venue_post;
			}
		}

		return null;
	}

	/**
	 * Returns true when `$slug` is a real venue taxonomy term slug.
	 *
	 * Thin wrapper around {@see Shadow_Source::is_shadow_term_slug()} —
	 * real venue terms always carry a leading underscore (the auto-generated
	 * prefix added by {@see self::term_slug_from_post_name()}). Sentinels
	 * like `online-event` deliberately don't, so this predicate filters
	 * them out and keeps venue-resolution logic from treating sentinels as
	 * venues.
	 *
	 * @since 0.34.0
	 *
	 * @param string $slug The term slug to test.
	 *
	 * @return bool
	 */
	public function is_venue_term_slug( string $slug ): bool {
		return Shadow_Source::get_instance()->is_shadow_term_slug( $slug );
	}

	/**
	 * Returns true when `$slug` is the online-event sentinel term slug.
	 *
	 * Symmetric with {@see self::is_venue_term_slug()}: that predicate matches
	 * shadow-source venue term slugs (which start with an underscore), this one
	 * matches the lone sentinel that lives in the same taxonomy but is not a
	 * shadow. Centralizing the slug lets the editor and any third-party code
	 * test for the sentinel without restating the string.
	 *
	 * @since 0.36.0
	 *
	 * @param string $slug The term slug to test.
	 *
	 * @return bool
	 */
	public function is_online_event_term_slug( string $slug ): bool {
		return self::ONLINE_EVENT_TERM_SLUG === $slug;
	}

	/**
	 * Whether an event has the online-event term in its venue taxonomy.
	 *
	 * Read through `get_the_terms`, so a date of a repeating event with its
	 * own venue is online or in person on its own.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|int $post The event, or its post ID.
	 *
	 * @return bool False for a post type that doesn't support online events.
	 */
	public function has_online_event_term( WP_Post|int $post ): bool {
		$post_type = (string) get_post_type( $post );

		if ( ! post_type_supports( $post_type, Venue::ONLINE_SUPPORT ) ) {
			return false;
		}

		$terms = get_the_terms( $post, $this->taxonomy_for_event_post_type( $post_type ) );

		return is_array( $terms ) && (bool) array_filter(
			$terms,
			fn( WP_Term $term ): bool => $this->is_online_event_term_slug( $term->slug )
		);
	}

	/**
	 * Resolve the term ID of the online-event sentinel in a venue taxonomy.
	 *
	 * Returns null when the term has not been seeded. Callers that need
	 * to assign it (e.g. {@see Event::set_online()}) handle the null branch by
	 * running {@see \GatherPress\Core\Setup::add_online_event_term()} first.
	 *
	 * @since 0.36.0
	 *
	 * @param string $venue_post_type The venue post type whose taxonomy should be
	 *                                queried. Defaults to {@see Venue::POST_TYPE}
	 *                                when empty so callers that already know
	 *                                the default need not pass it explicitly.
	 *
	 * @return int|null Term ID, or null if the term isn't seeded yet.
	 */
	public function get_online_event_term_id( string $venue_post_type = '' ): ?int {
		if ( ! $venue_post_type ) {
			$venue_post_type = Venue::POST_TYPE;
		}

		// `term_exists()` returns `array{term_id, term_taxonomy_id}` when the term
		// is registered, `null` otherwise. Use it instead of `get_term_by()` so
		// we don't depend on `get_term_by()`'s taxonomy-registered cache state.
		$existing = term_exists( self::ONLINE_EVENT_TERM_SLUG, $this->get_taxonomy( $venue_post_type ) );

		return is_array( $existing ) ? (int) $existing['term_id'] : null;
	}

	/**
	 * Returns the venue taxonomy slug that corresponds to an event post type.
	 *
	 * Convenience wrapper that collapses
	 * `$setup->get_taxonomy( $setup->get_venue_post_type( $pt ) )` — the most
	 * common lookup at call sites that need to tag/query events by venue.
	 *
	 * @since 0.34.0
	 *
	 * @param string $event_post_type The event post type.
	 *
	 * @return string The venue taxonomy slug.
	 */
	public function taxonomy_for_event_post_type( string $event_post_type = '' ): string {
		return $this->get_taxonomy( $this->get_venue_post_type( $event_post_type ) );
	}

	/**
	 * Format a venue taxonomy term slug from a post_name.
	 *
	 * Thin wrapper around {@see Shadow_Source::term_slug_from_post_name()}.
	 * Used by callers that already have the name in hand (e.g. rename-diff
	 * callers comparing old vs. new post_name during a save-post transition).
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_name The venue post's post_name (e.g. `my-venue`).
	 *
	 * @return string The taxonomy term slug (e.g. `_my-venue`).
	 */
	public function term_slug_from_post_name( string $post_name ): string {
		return Shadow_Source::get_instance()->term_slug_from_post_name( $post_name );
	}

	/**
	 * Returns the taxonomy slug for a given venue post type.
	 *
	 * Thin wrapper around {@see Shadow_Source::get_taxonomy()} that defaults
	 * the post type to the built-in `gatherpress_venue` so venue-side callers
	 * can omit the argument.
	 *
	 * @since 0.34.0
	 *
	 * @param string $venue_post_type The venue post type slug. Defaults to the built-in venue post type.
	 *
	 * @return string The taxonomy slug for the given venue post type.
	 */
	public function get_taxonomy( string $venue_post_type = '' ): string {
		if ( ! $venue_post_type ) {
			$venue_post_type = Venue::POST_TYPE;
		}

		return Shadow_Source::get_instance()->get_taxonomy( $venue_post_type );
	}

	/**
	 * Get the venue post type slug for a given event post type.
	 *
	 * Applies the 'gatherpress_venue_post_type' filter so developers can map
	 * custom event post types to their own venue post types.
	 *
	 * Results are cached in a static array for the lifetime of the request to
	 * avoid repeated filter invocations. If a plugin adds or removes the
	 * 'gatherpress_venue_post_type' filter after this method has already been
	 * called for a given event post type, the cached value will be returned
	 * rather than the updated filter result. This is an unlikely edge case in
	 * normal WordPress request flow, where filters are registered before any
	 * post-type lookups occur.
	 *
	 * @since 0.34.0
	 *
	 * @param string $event_post_type The event post type requesting a venue post type.
	 *
	 * @return string The venue post type slug.
	 */
	public function get_venue_post_type( string $event_post_type = '' ): string {
		static $cache = array();

		if ( isset( $cache[ $event_post_type ] ) ) {
			return $cache[ $event_post_type ];
		}

		/**
		 * Filters the post type used as the venue.
		 *
		 * @since 0.27.0
		 *
		 * @param string $post_type       The venue post type slug. Default 'gatherpress_venue'.
		 * @param string $event_post_type The event post type requesting a venue post type.
		 */
		$cache[ $event_post_type ] = (string) apply_filters(
			'gatherpress_venue_post_type',
			Venue::POST_TYPE,
			$event_post_type
		);

		return $cache[ $event_post_type ];
	}

	/**
	 * Returns a map of event post types to their corresponding venue post types.
	 *
	 * Iterates over all post types that support 'gatherpress-venue' and resolves
	 * the venue post type for each via get_venue_post_type(). This map is used
	 * to expose the per-event-type venue post type to the block editor.
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> Map of event post type slug to venue post type slug.
	 */
	public function get_venue_post_type_map(): array {
		$map = array();

		foreach ( get_post_types_by_support( Venue::ASSIGNMENT_SUPPORT ) as $event_post_type ) {
			$map[ $event_post_type ] = $this->get_venue_post_type( $event_post_type );
		}

		return $map;
	}

	/**
	 * Returns the post type slug localized for the site language and sanitized as URL part.
	 *
	 * Do not use this directly, use get( 'venues_url' ) instead.
	 *
	 * This method switches to the sites default language and gets the translation of 'venues' for the loaded locale.
	 * After that, the method sanitizes the string to be safely used within an URL,
	 * by removing accents, replacing special characters and replacing whitespace with dashes.
	 *
	 * @since 0.34.0
	 *
	 * @return string
	 */
	public function get_localized_post_type_slug(): string {
		$switched_locale = switch_to_locale( get_locale() );

		// The post type (to get the singular name from) is typically not registered, when this method is called.
		// Using Utility::post_type_label() will not yet work.

		// Prepare a default at first.
		$default_labels                = new stdClass();
		$default_labels->singular_name = _x(
			'Venue',
			'Admin menu and post type singular name',
			'gatherpress'
		);

		// To ensure, we use the proper labels, we get them from the WordPress core filter.
		$post_type_labels = apply_filters(
			sprintf( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
				'post_type_labels_%s',
				Venue::POST_TYPE
			),
			$default_labels
		);

		$slug = sanitize_title( $post_type_labels->singular_name );

		if ( $switched_locale ) {
			restore_previous_locale();
		}

		return $slug;
	}
}
