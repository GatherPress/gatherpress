<?php
/**
 * Hides venues the current viewer can't see.
 *
 * A venue keeps its shadow term when it is unpublished, so its events still
 * point at it, and the term carries its name. This class keeps such a venue,
 * and a venue term that matches no venue, out of term lists, REST term
 * queries and term archives for anyone who can't open the venue, and says
 * whether an event's venue is hidden from the viewer.
 *
 * Sibling singleton to `Venue\Setup`, which instantiates it.
 *
 * @package GatherPress\Core\Venue
 * @since 0.37.3
 */

namespace GatherPress\Core\Venue;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_REST_Request;
use WP_REST_Terms_Controller;
use WP_Term;

/**
 * Class Visibility.
 *
 * @since 0.37.3
 */
final class Visibility {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The latest answer of {@see self::get_hidden_venue_term_ids()}, keyed by
	 * viewer, taxonomies and the posts and terms "last changed" stamps.
	 *
	 * @since 0.37.3
	 *
	 * @var array<string, int[]>
	 */
	private array $hidden_venue_term_ids = array();

	/**
	 * Class constructor.
	 *
	 * Wires hooks only. `Venue\Setup` instantiates this class from its own
	 * constructor, so nothing here may ask for the Setup instance.
	 *
	 * @since 0.37.3
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks that leave hidden venue terms out.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'get_terms_args', array( $this, 'leave_unviewable_venue_terms_out' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'hide_unviewable_venue_archive' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_unviewable_venue_term_route' ), 10, 3 );
		add_filter( 'rest_term_search_query', array( $this, 'hide_unviewable_venue_terms_from_rest' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ) );
	}

	/**
	 * Leaves hidden venue terms out of each venue taxonomy's REST term query.
	 *
	 * Registered on `rest_api_init`, once every venue post type is registered.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function register_rest_hooks(): void {
		foreach ( $this->get_venue_taxonomies() as $taxonomy ) {
			add_filter(
				sprintf( 'rest_%s_query', $taxonomy ),
				array( $this, 'hide_unviewable_venue_terms_from_rest' )
			);
		}
	}

	/**
	 * Whether an event's venue information is blanked for every viewer.
	 *
	 * True when the venue isn't published, when a password on it hides it
	 * and it has one, or when one of the event's venue terms matches no
	 * venue. Feeds and calendar files, which anyone can fetch, show the
	 * event's venue information only when none of these holds.
	 *
	 * @since 0.37.3
	 *
	 * @param int  $event_post_id  The event post ID.
	 * @param bool $password_hides Whether a password on the venue hides it.
	 *
	 * @return bool True when the venue information is blanked.
	 */
	public function hides_venue_information( int $event_post_id, bool $password_hides ): bool {
		$venue     = $this->setup()->get_venue_post_from_event_post_id( $event_post_id );
		$is_hidden = $venue instanceof WP_Post
			&& ( 'publish' !== $venue->post_status || ( $password_hides && '' !== $venue->post_password ) );

		return $is_hidden || $this->has_orphaned_venue_term( $event_post_id );
	}

	/**
	 * Whether an event's venue is hidden from the current viewer by the venue itself.
	 *
	 * True when the venue has a password the viewer hasn't entered, or isn't
	 * public (a draft, pending, private, scheduled or trashed venue keeps its
	 * shadow term, so its events still point at it) and the viewer can't open
	 * it, as in the Venue block. Like {@see Setup::is_venue_hidden_by_password()},
	 * editing the event doesn't count: only someone who can see the venue
	 * itself sees its details. A venue term that matches no venue hides too, as
	 * in {@see self::is_venue_term_hidden_from_viewer()}. An event with only the
	 * online-event term has nothing to hide.
	 *
	 * @since 0.37.3
	 *
	 * @param WP_Post $event The event post.
	 *
	 * @return bool True when the venue is hidden from the current viewer.
	 */
	public function is_venue_hidden_from_viewer( WP_Post $event ): bool {
		$venue = $this->setup()->get_venue_post_from_event_post_id( $event->ID );

		if (
			$venue instanceof WP_Post
			&& ( Venue::is_hidden_by_password( $venue ) || $this->is_unviewable_venue( $venue ) )
		) {
			return true;
		}

		return $this->has_orphaned_venue_term( $event->ID )
			&& ! $this->can_edit_others_venues( $this->setup()->get_venue_post_type( $event->post_type ) );
	}

	/**
	 * Whether an event has a venue term that matches no venue.
	 *
	 * Such a term still carries the name of the venue it was made for, and
	 * nothing says whether that venue is public. It is left behind when a
	 * venue's slug changes without its term, as when a venue was restored from
	 * the trash after another took its slug.
	 *
	 * @since 0.37.3
	 *
	 * @param int $event_post_id The event post ID.
	 *
	 * @return bool True when one of the event's venue terms matches no venue.
	 */
	public function has_orphaned_venue_term( int $event_post_id ): bool {
		$event_post_type = (string) get_post_type( $event_post_id );
		$taxonomy        = $this->setup()->taxonomy_for_event_post_type( $event_post_type );
		$terms           = get_the_terms( $event_post_id, $taxonomy );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if (
				$this->setup()->is_venue_term_slug( $term->slug )
				&& ! $this->setup()->get_venue_post_from_term_slug( $term->slug, $event_post_type ) instanceof WP_Post
			) {
				return true;
			}
		}

		return false;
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
	 * @since 0.37.3
	 *
	 * @param WP_Term $term A term of a venue taxonomy.
	 *
	 * @return bool True when the term is hidden from the current viewer.
	 */
	public function is_venue_term_hidden_from_viewer( WP_Term $term ): bool {
		if ( ! $this->setup()->is_venue_term_slug( $term->slug ) ) {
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
	 * Leaves the terms of venues the viewer can't see out of term lists.
	 *
	 * Covers the lists get_terms() builds for a venue taxonomy, such as the
	 * Terms Query, Categories and Tag Cloud blocks and the taxonomy sitemap; a
	 * call that names no taxonomy is left alone. Lookups of
	 * given terms (by post, ID, slug or name) are left alone, so saving an
	 * event, checking that a term exists and resolving a venue keep working;
	 * an event's own venue follows {@see Setup::is_event_venue_hidden()}.
	 *
	 * @since 0.37.3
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
	 * {@see Setup::hide_password_protected_venue_terms()}, which keeps the venue
	 * for whoever edits the event.
	 *
	 * @since 0.37.3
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
	 * @since 0.37.3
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
	 * @since 0.37.3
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
	 * @since 0.37.3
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
	 * Gets the venue taxonomies of every event post type.
	 *
	 * @since 0.37.3
	 *
	 * @return string[] Venue taxonomy slugs.
	 */
	private function get_venue_taxonomies(): array {
		$taxonomies = array_map( array( $this->setup(), 'get_taxonomy' ), $this->setup()->get_venue_post_type_map() );

		return array_values( array_unique( $taxonomies ) );
	}

	/**
	 * Gets the IDs of the venue terms hidden from the current viewer.
	 *
	 * Starts from the venues that aren't public, and keeps the terms
	 * {@see self::is_venue_term_hidden_from_viewer()} hides. The terms that
	 * match no venue are added to them.
	 *
	 * @since 0.37.3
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
	 * @since 0.37.3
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
	 * Whether the current viewer can edit every venue, whoever wrote it.
	 *
	 * Stands in for the check on the venue itself where a term matches none:
	 * someone who can edit others' venues could have opened it.
	 *
	 * @since 0.37.3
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
	 * @since 0.37.3
	 *
	 * @param WP_Post $venue The venue post.
	 *
	 * @return bool True when the venue isn't public and the viewer can't open it.
	 */
	private function is_unviewable_venue( WP_Post $venue ): bool {
		return ! is_post_publicly_viewable( $venue ) && ! current_user_can( Venue::read_capability(), $venue->ID );
	}

	/**
	 * Gets the venue subsystem's Setup instance.
	 *
	 * @since 0.37.3
	 *
	 * @return Setup The Setup instance.
	 */
	private function setup(): Setup {
		return Setup::get_instance();
	}
}
