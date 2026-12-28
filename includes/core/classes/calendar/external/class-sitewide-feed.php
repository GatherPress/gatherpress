<?php
/**
 * Sitewide Endpoint.
 *
 * This file defines the `Sitewide` class, which extends the base `Endpoint`
 * class and provides support for global endpoints that are not attached to a
 * specific post type or taxonomy.
 *
 * Example:
 * - /feed/ical
 * - /calendar/json
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Endpoint for Sitewide Requests in GatherPress.
 *
 * The `Sitewide` class extends the base `Endpoint` class to provide
 * custom endpoints that exist globally across the site rather than being tied
 * to a specific object type.
 *
 * @since 0.34.0
 */
final class Sitewide_Feed extends Endpoint {

	/**
	 * Class constructor.
	 *
	 * Initializes a sitewide endpoint.
	 *
	 * Example:
	 * - /feed/ical
	 * - /calendar/json
	 *
	 * @since 0.34.0
	 *
	 * @param Endpoint_Type[] $types     List of endpoint types (templates/redirects).
	 * @param string          $query_var The query variable used to identify the endpoint.
	 */
	public function __construct(
		array $types,
		string $query_var
	) {
		// Example:
		// 'feed/(ical)(/)'.
		$reg_ex = 'feed/(%s)/?$';

		parent::__construct(
			$query_var,
			'',
			array( $this, 'is_valid' ),
			$types,
			$reg_ex,
			'sitewide',
		);
	}

	/**
	 * Build the regular expression pattern for matching the custom endpoint URL structure,
	 * based on the rewrite base for the site.
	 *
	 * It starts with the rewrite root, `index.php/` with index permalinks and
	 * empty otherwise, so it matches whether or not the server sets `PATH_INFO`.
	 *
	 * @since 0.34.0
	 * @since TBD The pattern starts with the rewrite root.
	 *
	 * @return string The compiled regex pattern.
	 */
	protected function get_regex_pattern(): string {
		global $wp_rewrite;

		$slugs = join( '|', $this->get_slugs() );
		return $wp_rewrite->root . sprintf(
			$this->reg_ex,
			$slugs
		);
	}

	/**
	 * Determines whether the current request is valid.
	 *
	 * @since 0.34.0
	 * @since TBD    Leaves out every archive and search, as `?cat=1&feed=ical` is one.
	 *
	 * @return bool True if this is a valid feed request.
	 */
	public function is_valid(): bool {
		return is_feed() && ! is_singular() && ! is_archive() && ! is_search();
	}

	/**
	 * Defines rewrite attributes.
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, string> The rewrite replacement attributes for add_rewrite_rule().
	 */
	public function get_rewrite_atts(): array {
		return array(
			'feed'           => '$matches[1]',
			$this->query_var => '$matches[1]',
		);
	}
}
