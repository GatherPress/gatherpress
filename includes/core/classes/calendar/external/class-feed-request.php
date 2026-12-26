<?php
/**
 * Works out what an iCal feed request is for.
 *
 * This file defines the `Feed_Request` class, which lets the `?feed=ical`
 * links WordPress builds reach their calendar endpoint, and tells whether an
 * endpoint serves the current request.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;
use WP_Post;
use WP_Taxonomy;
use WP_Term;

/**
 * Matches iCal feed requests to the endpoints that serve them.
 *
 * Links built with a query string reach their endpoint through this class, and
 * code that runs before the endpoints answer can ask it if one will.
 *
 * @since TBD
 */
final class Feed_Request {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'request', array( $this, 'set_venue_feed_post_type' ) );
		add_filter( 'post_comments_feed_link', array( $this, 'fix_query_string_feed_link' ) );
	}

	/**
	 * Lets a venue's `?feed=ical&p=ID` link find the venue.
	 *
	 * With plain permalinks, core links a post's comment feed that way, and the
	 * query then looks for the post type `post` only. A post type that isn't
	 * viewable is left out, as core leaves it out of a request that names it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query_vars The parsed request's query variables.
	 *
	 * @return array<string, mixed> The query variables, with the post type of a venue feed's post.
	 */
	public function set_venue_feed_post_type( array $query_vars ): array {
		if (
			Setup::ICAL_SLUG !== ( $query_vars['feed'] ?? '' )
			|| empty( $query_vars['p'] )
			|| ! empty( $query_vars['post_type'] )
		) {
			return $query_vars;
		}

		$post_type = (string) get_post_type( (int) $query_vars['p'] );

		if (
			is_post_type_viewable( $post_type )
			&& Setup::get_instance()->is_tax_like_type_for_event_supporting_types( $post_type )
		) {
			$query_vars['post_type'] = $post_type;
		}

		return $query_vars;
	}

	/**
	 * Turns a comment feed link that WordPress built as a path in a query string into a query string feed link.
	 *
	 * A post type with rewrites disabled has a query string permalink, so core
	 * appends `/feed/ical/` to it, such as `/?my_venue=slug/feed/ical/`, which
	 * is no feed. The feed query arg is what WordPress understands there.
	 *
	 * @since TBD
	 *
	 * @param string $url The comment feed link.
	 *
	 * @return string The link with `feed=ical` as a query arg, or the link as it is.
	 */
	public function fix_query_string_feed_link( string $url ): string {
		$suffix  = '/feed/' . Setup::ICAL_SLUG;
		$trimmed = untrailingslashit( $url );

		if ( ! str_contains( $url, '?' ) || ! str_ends_with( $trimmed, $suffix ) ) {
			return $url;
		}

		return add_query_arg( 'feed', Setup::ICAL_SLUG, substr( $trimmed, 0, -strlen( $suffix ) ) );
	}

	/**
	 * Checks if an iCal feed endpoint serves what the current query is for.
	 *
	 * Mirrors the endpoints `Setup::register_endpoints()` registers, for code
	 * that runs before they answer on `template_redirect`.
	 *
	 * @since TBD
	 *
	 * @return bool True for a venue, an event archive, a term of an event taxonomy, or the whole site.
	 */
	public function is_served_scope(): bool {
		$queried = get_queried_object();

		if ( is_singular() ) {
			return $queried instanceof WP_Post
				&& Setup::get_instance()->is_tax_like_type_for_event_supporting_types( $queried->post_type );
		}

		if ( is_tax() || is_category() || is_tag() || is_post_type_archive() ) {
			return is_post_type_archive( get_post_types_by_support( Event::SUPPORT ) )
				|| ( $queried instanceof WP_Term && $this->has_term_feed( $queried->taxonomy ) );
		}

		// A link to a post the viewer can't see, such as a draft venue, is a 404 and not the whole site.
		return ! is_404() && ! is_archive() && ! is_search();
	}

	/**
	 * Checks if the terms of a taxonomy have a feed endpoint.
	 *
	 * `Setup` registers one for a public, viewable taxonomy with rewrites on an
	 * event post type.
	 *
	 * @since TBD
	 *
	 * @param string $taxonomy The taxonomy's name.
	 *
	 * @return bool True if the taxonomy's terms have a feed.
	 */
	private function has_term_feed( string $taxonomy ): bool {
		$taxonomy_object = get_taxonomy( $taxonomy );

		return $taxonomy_object instanceof WP_Taxonomy
			&& $taxonomy_object->public
			&& is_taxonomy_viewable( $taxonomy_object )
			&& false !== $taxonomy_object->rewrite
			&& Setup::get_instance()->has_post_type_for_taxonomy( $taxonomy );
	}
}
