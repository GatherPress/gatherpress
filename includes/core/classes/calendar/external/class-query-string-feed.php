<?php
/**
 * Handles iCal feeds requested with a query string.
 *
 * This file defines the `Query_String_Feed` class, which lets the `?feed=ical`
 * links WordPress builds reach their calendar endpoint.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;

/**
 * Lets iCal feed links built with a query string reach their endpoint.
 *
 * @since TBD
 */
final class Query_String_Feed {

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
	 * query then looks for the post type `post` only.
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

		if ( Setup::get_instance()->is_tax_like_type_for_event_supporting_types( $post_type ) ) {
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
}
