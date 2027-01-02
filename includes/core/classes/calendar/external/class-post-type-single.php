<?php
/**
 * Single Post Type Endpoint.
 *
 * This file defines the `Post_Type_Single` class, which extends the base `Endpoint`
 * class and provides specific behavior for single post type endpoints. This class is used
 * to create custom rewrite rules for singular post types, allowing for additional
 * functionality (e.g., event-based URLs like `event/my-sample-event/custom-endpoint`).
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rewrite_Rules;
use WP_Post_Type;

/**
 * Endpoint for Singular Post Types in GatherPress.
 *
 * The `Post_Type_Single` class extends the base `Endpoint` class to specifically
 * handle custom endpoints for singular post types. This is useful for adding additional
 * behavior to specific post types like events, venues, or any custom post type that
 * needs custom URLs for singular items.
 *
 * On an event post type, each occurrence page of a repeating event gets the same
 * endpoints, such as `event/my-sample-event/20261218T190000/ical`, since the
 * calendar links on an occurrence page are built from that page's URL.
 *
 * @since 0.34.0
 * @since TBD    Routes the endpoints of a repeating event's occurrence pages.
 */
final class Post_Type_Single extends Endpoint {

	/**
	 * Class constructor.
	 *
	 * Initializes the `Post_Type_Single` object for handling custom feeds for the
	 * specified post type. It sets up a regular expression to match custom feed
	 * URLs (e.g., `event/my-sample-event/custom-endpoint`) and hooks into WordPress to load
	 * the appropriate feed template.
	 *
	 * @since 0.34.0
	 *
	 * @param Endpoint_Type[] $types      List of endpoint types (templates/redirects) for the feed.
	 * @param string          $query_var  The query variable used to identify the feed endpoint in the URL.
	 * @param string          $post_type  (Optional) The post type for which the feed endpoint is being created.
	 *                                    Default is `gatherpress_event`.
	 */
	public function __construct(
		array $types,
		string $query_var,
		string $post_type = 'gatherpress_event'
	) {
		// Regular expression to match singular event endpoints.
		// Example: 'event/my-sample-event/(custom-endpoint)(/)'.
		$reg_ex = '%s/([^/]+)/(%s)/?$';

		// A nested event's link has its parents' slugs too. A path that ends in `/feed` is another endpoint's.
		if ( get_post_type_object( $post_type )?->hierarchical ) {
			$reg_ex = '%s/(.+?)(?<!/feed)/(%s)/?$';
		}

		parent::__construct(
			$query_var,
			$post_type,
			array( $this, 'is_valid' ),
			$types,
			$reg_ex,
		);
	}

	/**
	 * Registers the endpoint, and on an event post type the same endpoints under each occurrence page.
	 *
	 * @since TBD
	 *
	 * @return self
	 */
	public function init(): self {
		/**
		 * Post type object this endpoint was registered for, or null if it isn't registered.
		 *
		 * @var WP_Post_Type|null $type_object
		 */
		$type_object = $this->type_object;

		if (
			$type_object
			&& $this->has_rewrites()
			&& post_type_supports( $type_object->name, Event::SUPPORT )
		) {
			// Before the event's own rule, which for a nested event would take the URL key as a slug.
			$this->add_occurrence_rule( $type_object );
			add_filter( 'wp_unique_post_slug_is_bad_hierarchical_slug', array( $this, 'reserve_slugs' ), 10, 4 );
		}

		parent::init();

		return $this;
	}

	/**
	 * Keeps a child event from getting an endpoint's slug, as its page would have its parent's endpoint's URL.
	 *
	 * Hooked to `wp_unique_post_slug_is_bad_hierarchical_slug`, so WordPress
	 * adds a number to the slug, as it does for `feed` and `embed`.
	 *
	 * @since TBD
	 *
	 * @param bool   $is_bad      Whether the slug is already refused.
	 * @param string $slug        The slug.
	 * @param string $post_type   The post's type.
	 * @param int    $post_parent The ID of the post's parent, or 0.
	 *
	 * @return bool True for a slug the post can't have.
	 */
	public function reserve_slugs( bool $is_bad, string $slug, string $post_type, int $post_parent ): bool {
		/**
		 * Post type object this endpoint was registered for, since `init()` only hooks this with one.
		 *
		 * @var WP_Post_Type $type_object
		 */
		$type_object = $this->type_object;

		return $is_bad || (
			$post_parent > 0
			&& $type_object->name === $post_type
			&& in_array( $slug, $this->get_slugs(), true )
		);
	}

	/**
	 * Route `<slug>/<post>/<key>/<endpoint>/` to the event, with the occurrence's URL key and the endpoint.
	 *
	 * An occurrence page's calendar links are its own URL plus the endpoint, so
	 * without this rule they are a 404 with pretty permalinks. `Occurrence_Pages`
	 * sets the page's occurrence from the URL key before the endpoint runs, so
	 * the download or redirect carries that occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Post_Type $type The event post type.
	 *
	 * @return void
	 */
	protected function add_occurrence_rule( WP_Post_Type $type ): void {
		list( $path, $named ) = Occurrence_Pages::post_route( $type );

		$regex = sprintf(
			'%s/%s/(%s)/(%s)/?$',
			$this->get_rewrite_base(),
			$path,
			Occurrence_Pages::KEY_PATTERN,
			join( '|', $this->get_slugs() )
		);
		$query = sprintf(
			'index.php?%s=$matches[1]&%s=$matches[2]&%s=$matches[3]',
			$named,
			Occurrence_Pages::QUERY_VAR,
			$this->query_var
		);

		add_rewrite_rule( $regex, $query, 'top' );
		Rewrite_Rules::get_instance()->track( $regex, $query );
	}

	/**
	 * Validates if the current query is for a singular post of the specified post type.
	 *
	 * This method uses the WordPress `is_singular()` function to check if the current request
	 * is for a single post of the post type provided when registering the endpoint. It ensures
	 * that the endpoint logic only applies to single posts, not archives or other post type queries.
	 * A password-protected post only counts once the viewer has entered its password.
	 *
	 * @since 0.34.0
	 * @since 0.36.1    Requires the post's password for a password-protected post.
	 *
	 * @return bool True if the current query is for a singular post of the post type that the
	 *              viewer may see, false otherwise.
	 */
	public function is_valid(): bool {
		/**
		 * Post type object this endpoint was registered for.
		 *
		 * `Endpoint` only finishes registration once the post type resolved,
		 * so the base class' nullable union cannot be null by the time the
		 * validation callback runs.
		 *
		 * @var WP_Post_Type $type_object
		 */
		$type_object = $this->type_object;

		return is_singular( $type_object->name ) && ! post_password_required( get_queried_object_id() );
	}
}
