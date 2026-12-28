<?php
/**
 * Manages queries for RSVPs.
 *
 * This file contains the RSVP_Query class which handles the querying and manipulation
 * of RSVP comments within the GatherPress plugin.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.30.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Comment;
use WP_Comment_Query;
use WP_Tax_Query;

/**
 * Class Query.
 *
 * Handles querying and manipulation of RSVP comments within the GatherPress plugin.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.34.0
 */
final class Query {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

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
	 * @since 0.37.3 Leaves the comment route, REST author and edit capability hooks to `Comment_Access`.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'pre_get_comments', array( $this, 'exclude_rsvp_from_comment_query' ) );
		add_filter( 'comments_clauses', array( $this, 'taxonomy_query' ), 10, 2 );
		add_action( 'pre_get_comments', array( $this, 'vary_cache_key_by_tax_query' ) );
	}

	/**
	 * Modify comment query clauses to include taxonomy query.
	 *
	 * This method adds the necessary SQL join and where clauses to a comment query
	 * based on a taxonomy query if one is present in the query variables.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, string> $clauses       The clauses for the query.
	 * @param WP_Comment_Query      $comment_query Current instance of WP_Comment_Query (passed by reference).
	 *
	 * @return array<string, string> Modified query clauses.
	 */
	public function taxonomy_query( array $clauses, WP_Comment_Query $comment_query ): array {
		global $wpdb;

		if ( ! empty( $comment_query->query_vars['tax_query'] ) ) {
			$comment_tax_query = new WP_Tax_Query( $comment_query->query_vars['tax_query'] );
			$pieces            = $comment_tax_query->get_sql( $wpdb->comments, 'comment_ID' );
			$clauses['join']  .= $pieces['join'];
			$clauses['where'] .= $pieces['where'];
		}

		return $clauses;
	}

	/**
	 * Give each comment `tax_query` its own query cache key.
	 *
	 * Core builds the key from its own query vars only, so without this two
	 * queries that differ only by `tax_query` share a cached result. The terms
	 * salt drops the entry when a response changes without the comment.
	 *
	 * @since 0.37.0
	 *
	 * @param WP_Comment_Query $query Current instance of WP_Comment_Query (passed by reference).
	 *
	 * @return void
	 */
	public function vary_cache_key_by_tax_query( WP_Comment_Query $query ): void {
		if ( empty( $query->query_vars['tax_query'] ) ) {
			return;
		}

		$query->query_vars['cache_domain'] .= ':gatherpress_' . md5( // NOSONAR.
			wp_json_encode( $query->query_vars['tax_query'] ) . wp_cache_get_last_changed( 'terms' )
		);
	}

	/**
	 * Retrieve RSVP comments or count based on specified arguments.
	 *
	 * This method fetches RSVP comments by merging the provided arguments with default
	 * values specific to RSVPs. Can return either an array of comments or integer count
	 * based on the 'count' parameter.
	 *
	 * @since 0.34.0
	 * @since TBD    Loads the accounts together.
	 *
	 * @param array<string, mixed> $args Arguments for retrieving RSVPs.
	 *
	 * @return mixed Array of RSVP comments or integer count when count parameter is true.
	 */
	public function get_rsvps( array $args ): mixed {
		$args['type']         = Rsvp::COMMENT_TYPE;
		$args['type__in']     = array();
		$args['type__not_in'] = array();

		// Default to every RSVP-supporting post type; callers may narrow
		// this down, like the per-post-type RSVPs admin pages do (#1849).
		if ( empty( $args['post_type'] ) ) {
			$args['post_type'] = array_values( get_post_types_by_support( Rsvp::SUPPORT ) );
		}

		remove_action( 'pre_get_comments', array( $this, 'exclude_rsvp_from_comment_query' ) );

		// The query prepares each comment for the viewer, which reads its account. So the accounts are loaded before
		// that, from the IDs alone. WordPress keeps those for the query that follows, which doesn't look them up again.
		if ( empty( $args['count'] ) && 'ids' !== ( $args['fields'] ?? '' ) ) {
			$this->prime( (array) get_comments( array( 'fields' => 'ids' ) + $args ) );
		}

		$rsvps = get_comments( $args );

		add_action( 'pre_get_comments', array( $this, 'exclude_rsvp_from_comment_query' ) );

		if ( ! empty( $args['count'] ) ) {
			return (int) $rsvps;
		}

		return (array) $rsvps;
	}

	/**
	 * Load many RSVPs together, with their meta and accounts, before each is read on its own.
	 *
	 * So the number of queries doesn't grow with the number of RSVPs. What is loaded already isn't loaded again.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $comment_ids The RSVP comment IDs. Anything else, which a plugin can return for a
	 *                                              query, is skipped.
	 *
	 * @return void
	 */
	public function prime( array $comment_ids ): void {
		$comment_ids = array_map( 'intval', array_filter( $comment_ids, 'is_numeric' ) );

		// The meta is loaded together too, once any of it is read.
		_prime_comment_caches( $comment_ids );

		// As stored, since reading them for the viewer is what needs the accounts.
		$user_ids = array_map(
			static fn( int $comment_id ): int => (int) Comment_Access::get_stored_comment( $comment_id )?->user_id,
			$comment_ids
		);

		cache_users( array_unique( array_filter( $user_ids ) ) );
	}

	/**
	 * Count the approved and pending RSVPs of several events in one query.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The event post IDs.
	 *
	 * @return array<int, array<int|string, array{approved: int, pending: int}>> Each event's counts by the recurrence
	 *                                                                           ID its RSVPs are linked to, with `''`
	 *                                                                           for RSVPs without one. An event without
	 *                                                                           RSVPs has an empty array.
	 */
	public function count_by_event( array $post_ids ): array {
		global $wpdb;

		$counts = array_fill_keys( $post_ids, array() );

		if ( empty( $counts ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		$occurrence   = "''";
		$join         = '';

		if ( Occurrence_Link::get_instance()->is_ready() ) {
			$occurrence = "COALESCE( l.recurrence_id, '' )";
			$join       = $wpdb->prepare(
				' LEFT JOIN %i AS l ON l.comment_id = c.comment_ID AND l.series_post_id = c.comment_post_ID',
				Occurrence_Link::table()
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Counted together, so the number of queries doesn't grow with the number of events. Only fixed SQL and placeholders are interpolated.
		$rows = $wpdb->get_results(
			"SELECT c.comment_post_ID AS post_id, {$occurrence} AS id, c.comment_approved AS approved,
				COUNT(*) AS total"
			. $wpdb->prepare( ' FROM %i AS c', $wpdb->comments ) . $join . $wpdb->prepare(
				" WHERE c.comment_post_ID IN ( {$placeholders} ) AND c.comment_type = %s
				AND c.comment_approved IN ( '0', '1' )
				GROUP BY post_id, id, approved",
				...array( ...$post_ids, Rsvp::COMMENT_TYPE )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		foreach ( (array) $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$id      = (string) $row['id'];
			$status  = '1' === (string) $row['approved'] ? 'approved' : 'pending';

			$counts[ $post_id ][ $id ]          ??= array(
				'approved' => 0,
				'pending'  => 0,
			);
			$counts[ $post_id ][ $id ][ $status ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * Retrieve a single RSVP comment based on specified arguments.
	 *
	 * This method fetches a single RSVP comment by setting the number limit to 1
	 * and calling get_rsvps(). Returns the first RSVP found or null if none exist.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, mixed> $args Arguments for retrieving the RSVP.
	 *
	 * @return WP_Comment|null The RSVP comment or null if not found.
	 */
	public function get_rsvp( array $args ): ?WP_Comment {
		$args['number'] = 1;
		$args['count']  = false;

		$rsvp = $this->get_rsvps( $args );

		if ( empty( $rsvp ) ) {
			return null;
		}

		return $rsvp[0];
	}

	/**
	 * Exclude RSVP comments from a query.
	 *
	 * Adds the RSVP type to `type__not_in` and leaves `type` / `type__in` as the
	 * caller wrote them; core applies the `NOT IN` on top of any allow-list, so
	 * a mixed list keeps its other types and a list naming only the RSVP type
	 * returns nothing while the exclusion is active. Excluding, rather than
	 * rebuilding an allow-list from the comment types stored in the database,
	 * closes three gaps: the allow-list is empty when RSVPs are the only stored
	 * type, and core reads an empty `type` as no restriction at all; a caller
	 * asking for `all` was never narrowed; and a query that only set `type__in`
	 * was widened to every stored type, because core merges `type` and
	 * `type__in` into one `IN` list (#2282).
	 *
	 * Note: The comment_type column is not indexed in WordPress core, so the
	 * exclusion is evaluated per row after the post ID or approval index has
	 * narrowed the query. Once a `comment_type` index exists, whether core adds
	 * one (https://core.trac.wordpress.org/ticket/59488) or a large site adds
	 * its own, the `NOT IN` becomes a range scan on that index, the same as an
	 * allow-list would.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Comment_Query $query Current instance of WP_Comment_Query (passed by reference).
	 *
	 * @return void
	 */
	public function exclude_rsvp_from_comment_query( WP_Comment_Query $query ): void {
		/**
		 * Filters whether RSVP comments should be excluded from a comment query.
		 *
		 * RSVPs are stored as WordPress comments with the `gatherpress_rsvp`
		 * comment_type and excluded from generic comment queries by default so
		 * they don't leak into normal comment lists, feeds, or third-party UIs
		 * that aren't RSVP-aware. Integrations that want the RSVP type to flow
		 * through (federation plugins that filter comment types themselves,
		 * admin reports that intentionally include RSVPs, custom moderation
		 * dashboards) can return false here to skip the default exclusion for
		 * a given query. The filter receives the live `WP_Comment_Query` so
		 * the opt-out can be scoped — e.g. only when the caller's `type__in`
		 * names types the integration owns — rather than disabled globally.
		 *
		 * @since 0.30.0
		 *
		 * @param bool             $exclude True to apply the RSVP exclusion, false to skip it.
		 * @param WP_Comment_Query $query   The current comment query (passed by reference upstream).
		 */
		if ( ! apply_filters( 'gatherpress_rsvp_comment_query_exclusion', true, $query ) ) {
			return;
		}

		// Core accepts a string or an array here; drop the empty default so the
		// RSVP type never sits next to a blank entry.
		$type_not_in   = array_diff( (array) ( $query->query_vars['type__not_in'] ?? '' ), array( '' ) );
		$type_not_in[] = Rsvp::COMMENT_TYPE;

		$query->query_vars['type__not_in'] = array_values( array_unique( $type_not_in ) );
	}
}
