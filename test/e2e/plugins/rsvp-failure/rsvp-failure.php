<?php
/**
 * Plugin Name: GatherPress E2E RSVP Failure
 * Description: Makes the database refuse to move or cancel the RSVPs of removed occurrences. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Rsvp_Failure;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use GatherPress\Core\Rsvp\Schedule_Change;

/**
 * Drop the queries that link an RSVP to the one it moved to, or mark it moved or canceled.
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
	$links = str_starts_with( $query, 'INSERT' ) && str_contains( $query, Schedule_Change::MOVED_TO_META );
	$marks = str_starts_with( $query, 'UPDATE' )
		&& ( str_contains( $query, Schedule_Change::MOVED ) || str_contains( $query, Schedule_Change::CANCELED ) );

	return $links || $marks ? '' : $query;
}

add_filter( 'query', __NAMESPACE__ . '\refuse' );
