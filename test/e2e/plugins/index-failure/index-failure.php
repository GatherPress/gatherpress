<?php
/**
 * Plugin Name: GatherPress E2E Index Failure
 * Description: Makes the database refuse new rows in the occurrence index. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Index_Failure;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use GatherPress\Core\Event\Occurrence\Index;

/**
 * Drop the queries that add an event's rows to the index.
 *
 * WordPress takes an empty query as a failed one.
 *
 * @since TBD
 *
 * @param string $query The query.
 *
 * @return string The query, or an empty string for one of those.
 */
function refuse( string $query ): string {
	return str_starts_with( $query, 'INSERT' ) && str_contains( $query, Index::table() ) ? '' : $query;
}

add_filter( 'query', __NAMESPACE__ . '\refuse' );
