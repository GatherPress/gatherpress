<?php
/**
 * Handles feed-based endpoints for custom taxonomies in GatherPress.
 *
 * This file defines the `Taxonomy_Feed` class, which extends the base `Endpoint`
 * class to handle custom feeds for taxonomy archives. It allows users to define custom
 * feed URLs (e.g., RSS feeds) for taxonomies such as `gatherpress_topic`, while also allowing
 * theme overrides for feed templates.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use WP_Taxonomy;
use WP_Term;

/**
 * Manages custom feed endpoints for taxonomies in GatherPress.
 *
 * The `Taxonomy_Feed` class extends the base `Endpoint` class to create
 * custom feed URLs for taxonomies. It handles URL rewriting for feeds and
 * ensures that WordPress hooks into the appropriate feed template.
 *
 * @since 0.34.0
 */
final class Taxonomy_Feed extends Endpoint {

	/**
	 * Class constructor.
	 *
	 * Initializes the `Taxonomy_Feed` for handling custom feeds for the
	 * specified taxonomy. It sets up a regular expression to match custom feed
	 * URLs (e.g., `topic/wordcamp/feed/custom-endpoint`) and hooks into WordPress to load
	 * the appropriate feed template.
	 *
	 * @since 0.34.0
	 *
	 * @param Endpoint_Type[] $types      List of endpoint types (templates/redirects) for the feed.
	 * @param string          $query_var  The query variable used to identify the feed endpoint in the URL.
	 * @param string          $taxonomy   (Optional) The taxonomy for which the feed endpoint is being created.
	 *                                    Default is `gatherpress_topic`.
	 */
	public function __construct(
		array $types,
		string $query_var,
		string $taxonomy = 'gatherpress_topic'
	) {
		// Expression for the taxonomy archive feeds,
		// for example 'topic/wordcamp/feed/(custom-endpoint)(/)'.
		$reg_ex = '%s/([^/]+)/feed/(%s)/?$';

		// A nested term's link can start with its parents' slugs, as a category's does. Only its own finds it.
		$rewrite = get_taxonomy( $taxonomy )->rewrite ?? false;

		if ( ! empty( $rewrite['hierarchical'] ) ) {
			$reg_ex = '%s/(?:.+/)?([^/]+)/feed/(%s)/?$';
		}

		parent::__construct(
			$query_var,
			$taxonomy,
			array( $this, 'is_valid' ),
			$types,
			$reg_ex,
			'taxonomy',
		);
	}

	/**
	 * Validates if the current request is for a taxonomy archive feed.
	 *
	 * This method checks if the current request is for a term archive of the
	 * specified taxonomy and if it is a valid feed request (i.e., `is_feed()`
	 * returns true).
	 *
	 * @since 0.34.0
	 * @since TBD    Accepts categories and tags, for event post types that have them.
	 *
	 * @return bool True if the current request is a valid feed request for the taxonomy archive.
	 */
	public function is_valid(): bool {
		/**
		 * The registered taxonomy object.
		 *
		 * @var WP_Taxonomy $type_object Registration resolved the object before the
		 *                               endpoint could initialize.
		 */
		$type_object = $this->type_object;

		// Not is_tax(), which is false for WordPress's own categories and tags.
		$term = get_queried_object();

		return is_feed() && $term instanceof WP_Term && $type_object->name === $term->taxonomy;
	}

	/**
	 * Defines the rewrite replacement attributes for the custom feed endpoint.
	 *
	 * This method defines the rewrite replacement attributes
	 * for the custom feed endpoint to be further processed by add_rewrite_rule().
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> The rewrite replacement attributes for add_rewrite_rule().
	 */
	public function get_rewrite_atts(): array {
		return array_merge(
			$this->get_object_atts(),
			array(
				'feed'           => '$matches[2]',
				$this->query_var => '$matches[2]',
			)
		);
	}
}
