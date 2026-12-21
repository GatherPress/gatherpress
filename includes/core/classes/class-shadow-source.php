<?php
/**
 * Per-post-type shadow taxonomy lifecycle.
 *
 * Registers a hidden `_<post_type>` taxonomy for any post type that declares
 * the `gatherpress-shadow-source` support, and wires the save/update/delete
 * hooks that keep one term per post in lockstep with the post slug. The
 * `gatherpress_venue` post type uses this primitive to power the venue
 * taxonomy that tags events; companion plugins can declare the same support
 * on their own post types (e.g. productions, organizers) to get the same
 * shadow-taxonomy behavior without depending on any venue-specific code.
 *
 * Wiring the resulting taxonomy onto consumer post types (events, sessions,
 * etc.) is the developer's responsibility — pass it via `register_post_type`'s
 * `taxonomies` arg or call `register_taxonomy_for_object_type()`. The venue
 * subsystem performs that wiring for `gatherpress-venue` post types so
 * the venue ⇄ event relationship continues to work out of the box.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Query as Event_Query;
use GatherPress\Core\Traits\Singleton;
use WP_Block_Type;
use WP_Post;
use WP_Post_Type;
use WP_REST_Request;
use WP_Query;
use WP_Taxonomy;
use WP_Term;

/**
 * Class Shadow_Source.
 *
 * Generic shadow-taxonomy primitive shared by the venue subsystem and any
 * companion plugin that declares `gatherpress-shadow-source` on its own
 * post type. Owns the per-post-type taxonomy registration and the term
 * lifecycle (insert / rename / delete in lockstep with the source post).
 *
 * @since 0.34.0
 */
final class Shadow_Source {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Post type support that gives a post type a shadow taxonomy.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	const SUPPORT = 'gatherpress-shadow-source';

	/**
	 * Post statuses that skip core's unique-slug check, so a post in one can share another post's slug.
	 *
	 * @since 0.37.3
	 * @var string[]
	 */
	const SLUG_SHARING_STATUSES = array( 'draft', 'pending', 'auto-draft' );

	/**
	 * Class constructor.
	 *
	 * @since 0.34.0
	 */
	public function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for taxonomy registration and term lifecycle.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'registered_post_type', array( $this, 'maybe_register_post_type_hooks' ) );
		// Priority 11 so post types registered at default priority 10 are
		// available for get_post_types_by_support().
		add_action( 'init', array( $this, 'register_taxonomies' ), 11 );
		// Priority 12 runs after our own register_taxonomies (priority 11) so
		// each shadow taxonomy exists before we ask which post types should
		// carry it.
		add_action( 'init', array( $this, 'attach_taxonomies_to_object_types' ), 12 );
		// post_updated has no per-type variant in WP core, and we need
		// $post_before for the old/new post_name diff, so this stays on the
		// global hook.
		add_action( 'post_updated', array( $this, 'maybe_update_term_slug' ), 10, 3 );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_unpublished_slug_unique' ), 10, 2 );
		add_filter( 'get_block_type_variations', array( $this, 'remove_post_terms_variations' ), 10, 2 );
	}

	/**
	 * Wire per-post-type lifecycle hooks when a shadow-source post type registers.
	 *
	 * Registration is gated on `gatherpress-shadow-source` support so any post
	 * type that declares it — including companion-plugin post types —
	 * automatically gets the term wired to its save and delete lifecycle,
	 * without needing to hook the site-wide `save_post`/`delete_post` actions.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function maybe_register_post_type_hooks( string $post_type ): void {
		if ( ! post_type_supports( $post_type, self::SUPPORT ) ) {
			return;
		}

		add_action(
			sprintf( 'save_post_%s', $post_type ),
			array( $this, 'add_term' ),
			10,
			3
		);
		add_action(
			sprintf( 'delete_post_%s', $post_type ),
			array( $this, 'delete_term' )
		);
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
	}

	/**
	 * Pass shadow-source activity parameters through REST queries.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, mixed> $args    Query arguments.
	 * @param WP_REST_Request      $request REST request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> Modified query arguments.
	 */
	public function rest_query( array $args, WP_REST_Request $request ): array {
		$custom_args = array();

		$has_events_filter = $request->get_param( 'gatherpress_has_events_filter' );
		if ( null !== $has_events_filter ) {
			$custom_args['gatherpress_has_events_filter'] = $has_events_filter;
		}

		$upcoming_events_only = $request->get_param( 'gatherpress_upcoming_events_only' );
		if ( null !== $upcoming_events_only ) {
			$custom_args['gatherpress_upcoming_events_only'] = $upcoming_events_only;
		}

		$context_post_id = $request->get_param( 'gatherpress_shadow_source_post_id' );
		if ( null !== $context_post_id ) {
			$custom_args['gatherpress_shadow_source_post_id'] = (int) $context_post_id;
		}

		$context_post_type = $request->get_param( 'gatherpress_shadow_source_post_type' );
		if ( null !== $context_post_type ) {
			$custom_args['gatherpress_shadow_source_post_type'] = (string) $context_post_type;
		}

		/** This filter is documented in includes/core/classes/blocks/class-event-query.php */
		$filtered_query_args = apply_filters(
			'gatherpress_query_loop_vars',
			$custom_args,
			$request->get_params(),
			false
		);

		return array_merge( $args, $filtered_query_args );
	}

	/**
	 * Add shadow-source activity parameters to a REST collection schema.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, array<string, mixed>> $query_params Collection parameters.
	 *
	 * @return array<string, array<string, mixed>> Extended collection parameters.
	 */
	public function rest_collection_params( array $query_params ): array {
		$query_params['gatherpress_has_events_filter'] = array(
			'description' => __( 'Whether to filter shadow-source posts by their event activity', 'gatherpress' ),
			'type'        => 'integer',
			'enum'        => array( 0, 1 ),
		);

		$query_params['gatherpress_upcoming_events_only'] = array(
			'description' => __( 'Whether to keep only source posts with upcoming events', 'gatherpress' ),
			'type'        => 'integer',
			'enum'        => array( 0, 1 ),
			'default'     => 1,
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

		return $query_params;
	}

	/**
	 * Register one hidden taxonomy per shadow-source post type.
	 *
	 * The taxonomy slug is `_<post_type>` and term slugs are derived from the
	 * post's `post_name` via {@see self::term_slug_from_post_name()}. The
	 * leading underscore keeps the slugs uneditable through the WordPress UI
	 * and signals that they're programmatically managed.
	 *
	 * Labels are inherited from the source post type so admin columns and
	 * Query Loop taxonomy controls read naturally for any consumer.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_taxonomies(): void {
		foreach ( get_post_types_by_support( self::SUPPORT ) as $post_type ) {
			register_taxonomy(
				$this->get_taxonomy( $post_type ),
				array(),
				$this->get_taxonomy_args( $post_type )
			);
		}
	}

	/**
	 * Leaves shadow taxonomies out of the Post Terms block's variations.
	 *
	 * Core adds a Post Terms variation for each publicly queryable taxonomy in
	 * the REST API, so a shadow taxonomy shows up in the inserter, as "Venues"
	 * does. Its terms only link a post to its source post and mean nothing
	 * shown on their own.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $variations The block type's variations.
	 * @param WP_Block_Type                    $block_type The block type.
	 *
	 * @return array<int, array<string, mixed>> The variations, without shadow taxonomies for Post Terms.
	 */
	public function remove_post_terms_variations( array $variations, WP_Block_Type $block_type ): array {
		if ( 'core/post-terms' !== $block_type->name ) {
			return $variations;
		}

		$shadow_taxonomies = array_map(
			array( $this, 'get_taxonomy' ),
			get_post_types_by_support( self::SUPPORT )
		);

		return array_values(
			array_filter(
				$variations,
				static function ( array $variation ) use ( $shadow_taxonomies ): bool {
					return ! in_array( $variation['attributes']['term'] ?? '', $shadow_taxonomies, true );
				}
			)
		);
	}

	/**
	 * Attach each shadow taxonomy to the event CPTs declared via filter.
	 *
	 * For every shadow-source CPT, asks
	 * `gatherpress_shadow_taxonomy_object_types` for the list of event post
	 * types that should be taggable with the shadow's terms, then runs
	 * `register_taxonomy_for_object_type()` against each. The default filter
	 * value is an empty array — extensions opt in by returning the event
	 * CPTs they want their source connected to, so the wiring is explicit
	 * and discoverable in the hook docs.
	 *
	 * GatherPress's own venue subsystem hooks into this filter to wire
	 * `_gatherpress_venue` onto every `gatherpress-venue`-supporting event
	 * CPT, preserving the existing zero-config venue ↔ event relationship.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function attach_taxonomies_to_object_types(): void {
		foreach ( get_post_types_by_support( self::SUPPORT ) as $source_post_type ) {
			$taxonomy = $this->get_taxonomy( $source_post_type );

			/**
			 * Filters which event post types the shadow taxonomy should be
			 * attached to.
			 *
			 * Default is an empty array — extensions opt in by returning the
			 * event CPTs they want their shadow source linked to (saves
			 * callers from poking `register_taxonomy_for_object_type()`
			 * directly, and surfaces the wiring as a discoverable hook).
			 *
			 * Example — companion plugin registers `production` as a
			 * shadow source and wants events tagged with productions:
			 *
			 *     add_filter(
			 *         'gatherpress_shadow_taxonomy_object_types',
			 *         function ( $object_types, $source_post_type ) {
			 *             if ( 'production' === $source_post_type ) {
			 *                 $object_types[] = 'gatherpress_event';
			 *             }
			 *             return $object_types;
			 *         },
			 *         10,
			 *         2
			 *     );
			 *
			 * @since 0.34.0
			 *
			 * @param string[] $object_types     Event post types the shadow taxonomy attaches to.
			 * @param string   $source_post_type Shadow-source CPT slug whose taxonomy is being wired.
			 */
			$object_types = (array) apply_filters(
				'gatherpress_shadow_taxonomy_object_types',
				array(),
				$source_post_type
			);

			foreach ( array_unique( array_filter( $object_types ) ) as $object_type ) {
				register_taxonomy_for_object_type( $taxonomy, $object_type );
			}
		}
	}

	/**
	 * Return the taxonomy registration args for a shadow-source post type.
	 *
	 * Inherits its labels from the post type itself so the taxonomy reads
	 * naturally in admin columns and the Query Loop block's taxonomy
	 * controls. Filterable so consumers can override registration without
	 * forking the primitive.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type that owns this shadow taxonomy.
	 *
	 * @return array<string, mixed>
	 */
	protected function get_taxonomy_args( string $post_type ): array {
		$post_type_object = get_post_type_object( $post_type );
		$labels           = array(
			'name'          => $post_type_object instanceof WP_Post_Type
				? $post_type_object->labels->name
				: $post_type,
			'singular_name' => $post_type_object instanceof WP_Post_Type
				? $post_type_object->labels->singular_name
				: $post_type,
		);

		// Without this, the admin column's screen reader text falls back to core's "No tags".
		if ( $post_type_object instanceof WP_Post_Type ) {
			$labels['no_terms'] = $post_type_object->labels->not_found;
		}

		$args = array(
			'labels'             => $labels,
			'hierarchical'       => false,
			'public'             => true,
			'show_ui'            => false,
			'show_admin_column'  => true,
			'query_var'          => true,
			'publicly_queryable' => true,
			'rewrite'            => false,
			'show_in_rest'       => true,
		);

		/**
		 * Filters the taxonomy registration args for a shadow-source post type.
		 *
		 * Gives consumers a hook to tweak labels or other registration args
		 * for the shadow taxonomy without reimplementing the primitive.
		 *
		 * @since 0.34.0
		 *
		 * @param array<string, mixed> $args      The taxonomy registration args.
		 * @param string               $post_type The shadow-source post type slug.
		 */
		return (array) apply_filters( 'gatherpress_shadow_taxonomy_args', $args, $post_type );
	}

	/**
	 * Insert the shadow term when a shadow-source post is first published.
	 *
	 * Idempotent: if a term with the derived slug already exists, the call
	 * returns early. Skips autosaves and updates so the term is only created
	 * once, on initial publish.
	 *
	 * @since 0.34.0
	 *
	 * @param int     $post_id Post ID of the saved post.
	 * @param WP_Post $post    The saved post object.
	 * @param bool    $update  Whether this is an existing post being updated.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $post_id is required by the save_post_{$post_type} signature.
	 */
	public function add_term( int $post_id, WP_Post $post, bool $update ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) { // @codeCoverageIgnore
			return; // @codeCoverageIgnore
		}

		// Skip non-shadow-source post types, updates (we only insert on the
		// initial publish), un-named or non-published posts in one guard so
		// the function reads top-down rather than as a return chain.
		if ( ! post_type_supports( $post->post_type, self::SUPPORT )
			|| $update
			|| empty( $post->post_name )
			|| 'publish' !== $post->post_status
		) {
			return;
		}

		$taxonomy  = $this->get_taxonomy( $post->post_type );
		$term_slug = $this->term_slug_from_post_name( $post->post_name );

		if ( term_exists( $term_slug, $taxonomy ) ) {
			return;
		}

		wp_insert_term(
			$this->get_term_name( $post ),
			$taxonomy,
			array( 'slug' => $term_slug )
		);
	}

	/**
	 * Gives an unpublished shadow-source post a slug no other post of its post type has.
	 *
	 * Core checks a slug is unique only outside the draft, pending and
	 * auto-draft statuses, so a draft could take the slug of another post,
	 * and with it the name of that post's term. Deleting, trashing or
	 * publishing the draft would then act on the other post's term. A new or
	 * changed slug is made unique here, as core does on publish. This also
	 * covers a post restored from the trash, which core makes a draft with
	 * the slug it had before.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $data    The slashed post data about to be saved.
	 * @param array<string, mixed> $postarr The post data passed to wp_insert_post().
	 *
	 * @return array<string, mixed> The post data, with a unique slug for an unpublished shadow-source post.
	 */
	public function keep_unpublished_slug_unique( array $data, array $postarr ): array {
		$post_id = (int) ( $postarr['ID'] ?? 0 );

		// A slug the post already has is left alone, so a venue moved back to
		// draft keeps the slug its term is named after, even if an older draft
		// shares it.
		if ( ! post_type_supports( (string) $data['post_type'], self::SUPPORT )
			|| ! in_array( $data['post_status'], self::SLUG_SHARING_STATUSES, true )
			|| '' === (string) $data['post_name']
			|| ( 0 !== $post_id && get_post_field( 'post_name', $post_id, 'raw' ) === $data['post_name'] )
		) {
			return $data;
		}

		// Core checks a slug only for a status such as `publish`.
		$data['post_name'] = wp_unique_post_slug(
			(string) $data['post_name'],
			$post_id,
			'publish',
			(string) $data['post_type'],
			(int) $data['post_parent']
		);

		return $data;
	}

	/**
	 * Update the shadow term slug/title when its source post is renamed.
	 *
	 * Triggered on the global `post_updated` action so we can compare the
	 * pre/post post_name and post_title without re-reading from the DB. If
	 * the term doesn't exist yet (e.g. the post was created in draft and is
	 * now being renamed on its first publish), one is created with the new
	 * slug.
	 *
	 * An unpublished post keeps the term it already has in step too, but never
	 * gains one: a venue moved back to draft keeps its term, and its events
	 * still point at it, so the term has to keep matching the post's slug
	 * through a slug edit or a trash and restore, or the venue no longer
	 * resolves and can't be hidden. An auto-draft, or a post without a slug,
	 * such as one moved to pending by someone who can't publish it, is left
	 * alone. So is a term that belongs to another post with the same slug.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 An unpublished post keeps its existing term in step, a trashed
	 *            post no longer gains a term, and another post's term is left alone.
	 *
	 * @param int     $post_id     Post ID of the updated post.
	 * @param WP_Post $post_after  Post object after the save operation.
	 * @param WP_Post $post_before Post object before the save operation.
	 *
	 * @return void
	 */
	public function maybe_update_term_slug( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
		$post_type = (string) get_post_type( $post_id );

		// Combined guard: only run on shadow-source post types with a slug,
		// never on an auto-draft, and only when slug or title actually
		// changed (saves are otherwise no-ops here).
		if ( ! post_type_supports( $post_type, self::SUPPORT )
			|| 'auto-draft' === $post_after->post_status
			|| '' === $post_after->post_name
			|| (
				$post_before->post_name === $post_after->post_name
				&& $post_before->post_title === $post_after->post_title
			)
		) {
			return;
		}

		// Derive both slugs from the hook-supplied post objects rather than
		// re-reading from the DB: the hook already gives us the trusted
		// pre/post state, and we avoid a race where a concurrent save would
		// leak into the slug calculation.
		$taxonomy      = $this->get_taxonomy( $post_type );
		$old_term_slug = $this->term_slug_from_post_name( $post_before->post_name );
		$new_term_slug = $this->term_slug_from_post_name( $post_after->post_name );
		$title         = $this->get_term_name( $post_after );

		$term = term_exists( $old_term_slug, $taxonomy );

		// Only a taxonomy-scoped hit comes back as the `term_id` array; anything else means the term is missing.
		if ( ! is_array( $term ) ) {
			// Only a published post gets the term it is missing. An unpublished one
			// that never had a term doesn't gain one, not even when it is trashed,
			// which gives a post without a slug the slug `__trashed`.
			if ( 'publish' === $post_after->post_status ) {
				wp_insert_term(
					$title,
					$taxonomy,
					array( 'slug' => $new_term_slug )
				);
			}

			return;
		}

		// A draft skips core's unique-slug check, so it can share the slug of
		// another post, whose term this is. A post that had any other status
		// before the save had a slug of its own, so the term is its own, even
		// when its old slug now resolves to a draft that shares it. The database
		// already holds this post's new slug, so for a draft the old one
		// resolves to another post only when that post owns the term.
		$owner = $this->get_post_from_term_slug( $old_term_slug, $post_type );

		if (
			$owner instanceof WP_Post
			&& $owner->ID !== $post_id
			&& in_array( $post_before->post_status, self::SLUG_SHARING_STATUSES, true )
		) {
			// Publishing gives the draft a slug of its own, and so a term of its own.
			if ( 'publish' === $post_after->post_status && ! term_exists( $new_term_slug, $taxonomy ) ) {
				wp_insert_term( $title, $taxonomy, array( 'slug' => $new_term_slug ) );
			}

			return;
		}

		wp_update_term(
			intval( $term['term_id'] ),
			$taxonomy,
			array(
				'name' => $title,
				'slug' => $new_term_slug,
			)
		);
	}

	/**
	 * Delete the shadow term when its source post is deleted.
	 *
	 * A draft or pending post skips core's unique-slug check, so it can share
	 * the slug of another post, whose term the slug then names. Such a post
	 * never had a term of its own, so deleting it leaves the term alone.
	 * keep_unpublished_slug_unique() stops new posts from sharing a slug;
	 * this covers posts saved before it.
	 *
	 * @since 0.34.0
	 * @since 0.37.3    Keeps the term when the post is a draft that shares its slug with another post.
	 *
	 * @param int $post_id Post ID of the post being deleted.
	 *
	 * @return void
	 */
	public function delete_term( int $post_id ): void {
		$post_type = (string) get_post_type( $post_id );

		if ( ! post_type_supports( $post_type, self::SUPPORT ) ) {
			return;
		}

		$post = get_post( $post_id );

		// Nothing to delete for a post without a slug, or for one that can't own the term its slug names.
		if (
			! $post instanceof WP_Post
			|| empty( $post->post_name )
			|| (
				in_array( $post->post_status, self::SLUG_SHARING_STATUSES, true )
				&& $this->shares_slug( $post )
			)
		) {
			return;
		}

		$taxonomy = $this->get_taxonomy( $post_type );
		$term     = get_term_by(
			'slug',
			$this->term_slug_from_post_name( $post->post_name ),
			$taxonomy
		);

		if ( $term instanceof WP_Term ) {
			wp_delete_term( $term->term_id, $taxonomy );
		}
	}

	/**
	 * Whether another post of the same post type has a post's slug.
	 *
	 * Read from the database directly, so every status counts, `trash`
	 * included, and no `pre_get_posts` callback, such as a multilingual
	 * plugin's, can hide the other post.
	 *
	 * @since 0.37.3
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return bool True when another post of its post type has the same slug.
	 */
	private function shares_slug( WP_Post $post ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup, read fresh at delete time.
		$other = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND ID <> %d LIMIT 1",
				$post->post_type,
				$post->post_name,
				$post->ID
			)
		);

		return null !== $other;
	}

	/**
	 * Gets the term name for a source post.
	 *
	 * The post's title as get_the_title() formats it, minus the "Protected: "
	 * or "Private: " prefix it adds outside the admin, which isn't part of the
	 * name.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Post $post The source post.
	 *
	 * @return string The term name.
	 */
	private function get_term_name( WP_Post $post ): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as get_the_title() applies it.
		return html_entity_decode( (string) apply_filters( 'the_title', $post->post_title, $post->ID ) );
	}

	/**
	 * Returns the taxonomy slug for a given shadow-source post type.
	 *
	 * The taxonomy slug is always derived by prepending an underscore to the
	 * post type slug — for example, `gatherpress_venue` → `_gatherpress_venue`.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The shadow-source post type slug.
	 *
	 * @return string The taxonomy slug for the given post type.
	 */
	public function get_taxonomy( string $post_type ): string {
		return '_' . $post_type;
	}

	/**
	 * Format a shadow taxonomy term slug from a post_name.
	 *
	 * Pure formatter — prepends an underscore to the given post_name. Used
	 * by callers that already have the name in hand (e.g. rename-diff
	 * callers comparing old vs. new post_name during a save-post transition).
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_name The post_name (e.g. `my-venue`).
	 *
	 * @return string The taxonomy term slug (e.g. `_my-venue`).
	 */
	public function term_slug_from_post_name( string $post_name ): string {
		return sprintf( '_%s', $post_name );
	}

	/**
	 * Returns true when `$slug` is a real shadow taxonomy term slug.
	 *
	 * Real shadow terms always carry a leading underscore — the auto-generated
	 * prefix added by {@see self::term_slug_from_post_name()}. Sentinels that
	 * may be added to the same taxonomy (such as the venue subsystem's
	 * `online-event` term) deliberately don't, so this predicate filters them
	 * out and keeps shadow-resolution logic from treating sentinels as real
	 * source posts.
	 *
	 * @since 0.34.0
	 *
	 * @param string $slug The term slug to test.
	 *
	 * @return bool
	 */
	public function is_shadow_term_slug( string $slug ): bool {
		return str_starts_with( $slug, '_' );
	}

	/**
	 * Retrieve the source post that corresponds to a shadow term slug.
	 *
	 * Strips the one leading underscore from the taxonomy slug and looks up the
	 * post via `get_page_by_path()` against the given post type. Returns null
	 * when no matching post exists.
	 *
	 * Core checks slugs are unique only outside the draft, pending and
	 * auto-draft statuses, so one of those can share another post's slug, for
	 * example a draft given the slug of a published venue.
	 * The term then belongs to the other post, which this returns. WordPress
	 * 7.2 and later already prefer it; earlier versions take whichever row the
	 * database returns first, usually the older draft.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 Strips only one leading underscore, so a post name can start with one, and prefers
	 *            a post that isn't a draft when several share the slug.
	 *
	 * @param string $slug      The shadow taxonomy term slug (e.g. `_my-venue`).
	 * @param string $post_type The shadow-source post type to search.
	 *
	 * @return WP_Post|null The matching post, or null.
	 */
	public function get_post_from_term_slug( string $slug, string $post_type ): ?WP_Post {
		// Strip only the one leading underscore, since a post name can start with one too.
		$post_name = str_starts_with( $slug, '_' ) ? substr( $slug, 1 ) : $slug;
		$post      = get_page_by_path( $post_name, OBJECT, $post_type );

		if ( ! $post instanceof WP_Post || ! in_array( $post->post_status, self::SLUG_SHARING_STATUSES, true ) ) {
			return $post;
		}

		$owner = get_posts(
			array(
				'name'                   => $post_name,
				'post_type'              => $post_type,
				'post_status'            => array_values( array_diff( get_post_stati(), self::SLUG_SHARING_STATUSES ) ),
				'posts_per_page'         => 1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return $owner[0] ?? $post;
	}

	/**
	 * Retrieve the shadow-source post linked to an event post via shadow taxonomy.
	 *
	 * Generic version of the venue-specific lookup in
	 * {@see Venue\Setup::get_venue_post_from_event_post_id()} — given an event
	 * post ID and a shadow-source post type (e.g. `gatherpress_venue`,
	 * `gatherpress_tour`, `gatherpress_production`), walks the event's terms in
	 * the matching shadow taxonomy and returns the first term that resolves
	 * to an actual source post of that type.
	 *
	 * Skips sentinel terms (slugs without a leading underscore) such as the
	 * venue subsystem's `online-event` — those are markers, not pointers to
	 * source posts.
	 *
	 * @since 0.34.0
	 *
	 * @param int    $event_post_id    Event post ID to look up sources for.
	 * @param string $source_post_type Shadow-source post type to resolve against.
	 *
	 * @return WP_Post|null The linked source post, or null if none.
	 */
	public function get_source_post_from_event_post_id( int $event_post_id, string $source_post_type ): ?WP_Post {
		$taxonomy = $this->get_taxonomy( $source_post_type );
		$terms    = get_the_terms( $event_post_id, $taxonomy );

		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return null;
		}

		foreach ( $terms as $term ) {
			if ( ! $this->is_shadow_term_slug( $term->slug ) ) {
				continue;
			}

			$source_post = $this->get_post_from_term_slug( $term->slug, $source_post_type );

			if ( $source_post instanceof WP_Post ) {
				return $source_post;
			}
		}

		return null;
	}

	/**
	 * Resolve the shadow-source post for the current query context.
	 *
	 * Three resolution paths, tried in order:
	 * 1. Frontend, queried object is itself a shadow source — `is_singular()` is true and the
	 *    queried object (e.g. a single venue or season) declares `gatherpress-shadow-source`.
	 * 2. Frontend, queried object is an event — `is_singular()` is true and the queried object is
	 *    an event (or other consumer post type). The block's baked context id points at the
	 *    template, not a post, so the source post of the requested type is resolved from the
	 *    event's own relationship via its shadow taxonomy. This is what makes a contextual Event
	 *    Query inside a Single Event template filter by the season/venue of the event being viewed
	 *    (#1753).
	 * 3. REST editor preview — the consumer (typically the `gatherpress/event-query` block)
	 *    writes the editor's current post id + post type into the `gatherpress_shadow_source_post_id`
	 *    and `gatherpress_shadow_source_post_type` query vars when the contextual toggle is on. We
	 *    use those as the source when `is_singular()` is false.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Query $query The WP_Query instance being prepared.
	 *
	 * @return WP_Post|null The source post if one can be resolved, otherwise null.
	 */
	public function resolve_post_from_query_context( WP_Query $query ): ?WP_Post {
		$context_post_type = (string) $query->get( 'gatherpress_shadow_source_post_type' );
		$resolved          = null;

		if ( is_singular() ) {
			$queried = get_queried_object();

			if ( $queried instanceof WP_Post ) {
				if ( post_type_supports( $queried->post_type, self::SUPPORT ) ) {
					// The page itself is a shadow source (e.g. a single venue or
					// season): scope the query to it directly.
					$resolved = $queried;
				} elseif (
					'' !== $context_post_type
					&& post_type_supports( $context_post_type, self::SUPPORT )
				) {
					// The page is an event (Single Event template). Resolve the
					// source post of the requested type from the event's own
					// relationship so "filter by season/venue" means "the same
					// season/venue as the event being viewed" (#1753).
					$resolved = $this->get_source_post_from_event_post_id( $queried->ID, $context_post_type );
				}
			}
		}

		if ( $resolved instanceof WP_Post ) {
			return $resolved;
		}

		$context_post_id = (int) $query->get( 'gatherpress_shadow_source_post_id' );

		if (
			$context_post_id <= 0
			|| '' === $context_post_type
			|| ! post_type_supports( $context_post_type, self::SUPPORT )
		) {
			return null;
		}

		$candidate = get_post( $context_post_id );

		if ( ! $candidate instanceof WP_Post || $candidate->post_type !== $context_post_type ) {
			return null;
		}

		return $candidate;
	}

	/**
	 * Build the tax_query clause that scopes a query to a shadow-source post.
	 *
	 * Returned shape:
	 *
	 * ```php
	 * array(
	 *     'taxonomy' => '_<source_post_type>',
	 *     'field'    => 'slug',
	 *     'terms'    => array( '_<source_post_name>' ),
	 * )
	 * ```
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Post $source_post The shadow-source post.
	 *
	 * @return array{taxonomy: string, field: string, terms: string[]} The tax_query clause.
	 */
	public function build_tax_query_clause( WP_Post $source_post ): array {
		return array(
			'taxonomy' => $this->get_taxonomy( $source_post->post_type ),
			'field'    => 'slug',
			'terms'    => array( $this->term_slug_from_post_name( $source_post->post_name ) ),
		);
	}

	/**
	 * Get the source post IDs whose shadow terms are on an upcoming or past event.
	 *
	 * Returns null when the source's shadow taxonomy is not on any event post
	 * type, so the filter does not apply. An empty array means it applied and
	 * matched nothing.
	 *
	 * @since 0.37.0
	 *
	 * @param string $source_post_type     Shadow-source post type slug to resolve source posts for.
	 * @param bool   $upcoming_events_only Whether to keep only source posts with upcoming events.
	 *                                     When false, keeps source posts that have at
	 *                                     least one past event.
	 *
	 * @return int[]|null Source post IDs matching the event activity, an empty
	 *                    array when nothing matched, or null when the filter
	 *                    does not apply to this source post type.
	 */
	public function get_source_post_ids_by_event_activity(
		string $source_post_type,
		bool $upcoming_events_only
	): ?array {
		$taxonomy_slug = $this->get_taxonomy( $source_post_type );
		$taxonomy      = get_taxonomy( $taxonomy_slug );

		$event_post_types = get_post_types_by_support( Event::SUPPORT );

		if (
			! $taxonomy instanceof WP_Taxonomy
			|| empty( array_intersect( $event_post_types, $taxonomy->object_type ) )
		) {
			return null;
		}

		$slugs = Event_Query::get_instance()->get_active_shadow_term_slugs(
			$taxonomy->name,
			$upcoming_events_only
		);

		if ( empty( $slugs ) ) {
			return array();
		}

		// Strip only the one leading underscore, since a post name can start with one too.
		$post_names = array_map(
			static function ( string $slug ): string {
				return str_starts_with( $slug, '_' ) ? substr( $slug, 1 ) : $slug;
			},
			$slugs
		);

		$source_ids = get_posts(
			array(
				'post_type'              => $source_post_type,
				'post_name__in'          => $post_names,
				'fields'                 => 'ids',
				'posts_per_page'         => count( $post_names ),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'intval', $source_ids );
	}
}
