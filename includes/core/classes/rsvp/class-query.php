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
use WP_Error;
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
	 * Comment query var that finds the RSVP with an external ID: the provider's slug and the ID, as in `slug/42`.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	public const EXTERNAL_KEY_VAR = 'gatherpress_external_key';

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
		add_filter( 'comments_clauses', array( $this, 'external_key_clauses' ), 10, 2 );
		add_action( 'pre_get_comments', array( $this, 'vary_cache_key_by_external_key' ) );
		add_filter( 'wp_update_comment_data', array( $this, 'keep_external_key' ), 10, 2 );
	}

	/**
	 * Keep what an RSVP with an external ID is looked up by when its comment is updated.
	 *
	 * Core filters the user agent on each update, so a site that redacts user
	 * agents would empty the column, and the person's next RSVP would be added
	 * beside this one.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed>|WP_Error $data    The new comment data, or an error that stops the update.
	 * @param array<string, mixed>          $comment The comment data before the update.
	 *
	 * @return array<string, mixed>|WP_Error The comment data, with the key it had.
	 */
	public function keep_external_key( array|WP_Error $data, array $comment ): array|WP_Error {
		if (
			is_array( $data )
			&& Rsvp::COMMENT_TYPE === $comment['comment_type']
			&& '' !== $comment['comment_agent']
			&& '' !== get_comment_meta( (int) $comment['comment_ID'], Storage::COMMENT_META_EXTERNAL_ID, true )
		) {
			$data['comment_agent'] = $comment['comment_agent'];
		}

		return $data;
	}

	/**
	 * Narrow a comment query to the RSVP with an external ID.
	 *
	 * `WP_Comment_Query` can't match `comment_agent`, where `Storage` keeps the
	 * key. A meta query could find the ID, but joins the meta of every RSVP to
	 * the event, and it runs on each save, while the event's RSVPs are locked.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $clauses The clauses for the query.
	 * @param WP_Comment_Query      $query   Current instance of WP_Comment_Query (passed by reference).
	 *
	 * @return array<string, string> The clauses, narrowed to the key.
	 */
	public function external_key_clauses( array $clauses, WP_Comment_Query $query ): array {
		global $wpdb;

		$key = $query->query_vars[ self::EXTERNAL_KEY_VAR ] ?? '';

		if ( '' !== $key ) {
			$clauses['where'] .= $wpdb->prepare( ' AND %i.comment_agent = %s', $wpdb->comments, $key );
		}

		return $clauses;
	}

	/**
	 * Give each external ID its own query cache key.
	 *
	 * Core builds the key from its own query vars only, so without this the
	 * lookups of two external IDs on one event share a cached result.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment_Query $query Current instance of WP_Comment_Query (passed by reference).
	 *
	 * @return void
	 */
	public function vary_cache_key_by_external_key( WP_Comment_Query $query ): void {
		$key = $query->query_vars[ self::EXTERNAL_KEY_VAR ] ?? '';

		if ( '' !== $key ) {
			$query->query_vars['cache_domain'] .= ':gatherpress_external_' . $key;
		}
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

		$rsvps = get_comments( $args );

		add_action( 'pre_get_comments', array( $this, 'exclude_rsvp_from_comment_query' ) );

		if ( ! empty( $args['count'] ) ) {
			return (int) $rsvps;
		}

		return (array) $rsvps;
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
