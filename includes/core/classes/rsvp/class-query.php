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
use WP_REST_Comments_Controller;
use WP_REST_Request;
use WP_REST_Response;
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
	 * @since 0.37.2    Answers the comment route for an RSVP as for a missing comment.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'pre_get_comments', array( $this, 'exclude_rsvp_from_comment_query' ) );
		add_filter( 'comments_clauses', array( $this, 'taxonomy_query' ), 10, 2 );
		add_action( 'pre_get_comments', array( $this, 'vary_cache_key_by_tax_query' ) );
		add_filter( 'get_comment', array( $this, 'prepare_rsvp_comment' ) );
		add_filter( 'rest_prepare_comment', array( $this, 'mask_anonymous_rsvp_rest_author' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_rsvp_from_comment_route' ), 10, 3 );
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

	/**
	 * Prepare an RSVP comment for whoever is reading it.
	 *
	 * Every reader of a comment goes through `get_comment()`, including the
	 * REST comments route and the core avatar and comment-author blocks, and
	 * most of them read the columns straight off the object rather than through
	 * a display function. Both of the adjustments an RSVP needs therefore
	 * belong here: the responder's identity is withheld when they asked to stay
	 * anonymous, and their profile URL is resolved from their account, since
	 * responses saved through the store leave that column empty.
	 *
	 * @since 0.35.1
	 *
	 * @param WP_Comment|mixed $comment The comment being read.
	 *
	 * @return WP_Comment|mixed The comment, prepared for the current reader.
	 */
	public function prepare_rsvp_comment( $comment ) {
		// The get_comment filter passes the value straight through and can hand
		// over a non-comment, so narrow it before the helper reads the type.
		if ( ! $comment instanceof WP_Comment || ! Rsvp::is_comment_type( $comment ) ) {
			return $comment;
		}

		$manages_rsvps = current_user_can( Rsvp::CAPABILITY );
		$withhold      = get_comment_meta( (int) $comment->comment_ID, Rsvp::ANONYMOUS_META_KEY, true )
			&& ! $manages_rsvps;

		// Responses saved before the store stopped writing an address into the
		// display-name column still carry one, and every reader takes the name
		// from there. The equality marks that write, which filled both columns
		// with the same value; a name that only looks like an address belongs
		// to an account registered with one.
		$withhold_address = ! $withhold
			&& ! $manages_rsvps
			&& is_email( $comment->comment_author )
			&& $comment->comment_author === $comment->comment_author_email;

		// Only fill a URL the store never wrote, so a response identified by
		// its URL keeps the one it was saved with.
		$resolve = ! $withhold
			&& '' === $comment->comment_author_url
			&& intval( $comment->user_id );

		if ( ! $withhold && ! $resolve && ! $withhold_address ) {
			return $comment;
		}

		// Adjusted on a clone so the cached comment keeps its own values for
		// readers that are allowed to see them.
		$prepared = clone $comment;

		if ( $withhold ) {
			$prepared->comment_author       = __( 'Anonymous', 'gatherpress' );
			$prepared->comment_author_email = '';
			$prepared->comment_author_url   = '';
		} else {
			// Independent conditions, so a response that matches both gets
			// both. Branching them apart would drop the URL for any responder
			// whose stored name is an address.
			if ( $withhold_address ) {
				$prepared->comment_author = __( 'Attendee', 'gatherpress' );
			}

			if ( $resolve ) {
				$prepared->comment_author_url = (string) get_author_posts_url( (int) $comment->user_id );
			}
		}

		return $prepared;
	}

	/**
	 * Withhold the responder's user ID from the comments REST response.
	 *
	 * The masked comment keeps its real `user_id` because RSVP lookups depend
	 * on it, and those run for the responder themselves. It only needs to be
	 * withheld where it reaches the public, and the `author` field is the one
	 * place that publishes it — left intact it resolves back to the responder
	 * through the users endpoint.
	 *
	 * @since 0.35.1
	 *
	 * @param WP_REST_Response $response The response object.
	 * @param WP_Comment       $comment  The comment being returned.
	 *
	 * @return WP_REST_Response The response, with the author withheld when required.
	 */
	public function mask_anonymous_rsvp_rest_author( $response, $comment ) {
		$data = $response->get_data();

		// Re-read the responder's own state rather than the masked output, so
		// this does not depend on what the mask above happens to write.
		if (
			isset( $data['author'] )
			&& Rsvp::is_comment_type( $comment )
			&& ! current_user_can( Rsvp::CAPABILITY )
			&& get_comment_meta( (int) $comment->comment_ID, Rsvp::ANONYMOUS_META_KEY, true )
		) {
			$data['author'] = 0;
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Answer the core comment route for an RSVP as for a comment that does not exist.
	 *
	 * The comment lists already leave RSVPs out (see
	 * `exclude_rsvp_from_comment_query()`), but the single-comment route only
	 * checks that the event can be read. Whoever does not manage RSVPs, cannot
	 * edit the comment and did not write the RSVP gets the same 404 core gives
	 * for an unknown ID, on read, update and delete alike, so the route reads
	 * the same for an RSVP as for an ID with no comment.
	 *
	 * This runs before the controller's own checks rather than on
	 * `rest_prepare_comment`, so the answer is core's 404 and not a response
	 * built from the comment, and every way into the route goes through it:
	 * a direct request, an embedded link and a batch request.
	 *
	 * @since 0.37.2
	 *
	 * @param mixed                $response Result to send to the client; null unless an earlier step set it.
	 * @param array<string, mixed> $handler  Route handler used for the request.
	 * @param WP_REST_Request      $request  Request used to generate the response.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The result unchanged, or the error core returns for an unknown comment ID.
	 */
	public function hide_rsvp_from_comment_route( $response, array $handler, WP_REST_Request $request ) {
		$callback = $handler['callback'] ?? null;

		// Only the comment item handlers, and only when no earlier step has already answered.
		if (
			is_wp_error( $response )
			|| ! is_array( $callback )
			|| ! ( $callback[0] ?? null ) instanceof WP_REST_Comments_Controller
			|| ! in_array( $callback[1] ?? '', array( 'get_item', 'update_item', 'delete_item' ), true )
		) {
			return $response;
		}

		$comment = get_comment( (int) $request['id'] );
		$user_id = get_current_user_id();

		if (
			! $comment instanceof WP_Comment
			|| ! Rsvp::is_comment_type( $comment )
			|| current_user_can( Rsvp::CAPABILITY )
			|| current_user_can( 'edit_comment', (int) $comment->comment_ID )
			|| ( 0 !== $user_id && (int) $comment->user_id === $user_id )
		) {
			return $response;
		}

		return new WP_Error(
			'rest_comment_invalid_id',
			__( 'Invalid comment ID.', 'default' ),
			array( 'status' => 404 )
		);
	}
}
