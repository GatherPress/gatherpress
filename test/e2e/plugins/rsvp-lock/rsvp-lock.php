<?php
/**
 * Plugin Name: GatherPress E2E RSVP Lock
 * Description: Switches an event to a draft while another request waits for its RSVPs. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Rsvp_Lock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use GatherPress\Core\Rsvp\Lock;
use WP_Error;
use WP_REST_Request;

/**
 * Whether a request holds an event's RSVP lock.
 *
 * @since TBD
 *
 * @param WP_REST_Request $request The request, with the event's post ID in `id`.
 *
 * @return bool True when one does.
 */
function is_held( WP_REST_Request $request ): bool {
	global $wpdb;

	$name = ( new Lock( (int) $request['id'] ) )->name;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
	return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK( %s )', $name ) );
}

/**
 * Hold an event's RSVP lock until another request waits for it, then switch the event to a draft.
 *
 * @since TBD
 *
 * @param WP_REST_Request $request The request, with the event's post ID in `id`.
 *
 * @return bool|WP_Error True once the event is a draft, or an error when no request came to wait.
 */
function draft_while_waiting( WP_REST_Request $request ): bool|WP_Error {
	$post_id = (int) $request['id'];
	$drafted = ( new Lock( $post_id ) )->run(
		static function () use ( $post_id ): bool {
			$is_waited_for = wait_for_waiter( $post_id );

			if ( $is_waited_for ) {
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'draft',
					)
				);
			}

			return $is_waited_for;
		}
	);

	return $drafted ? true : new WP_Error(
		'gatherpress_e2e_no_waiter',
		'No request waited for the RSVP lock.',
		array( 'status' => 500 )
	);
}

/**
 * Wait until another request waits for an event's RSVP lock, for 20 seconds at most.
 *
 * @since TBD
 *
 * @param int $post_id The event's post ID.
 *
 * @return bool True when one does.
 */
function wait_for_waiter( int $post_id ): bool {
	global $wpdb;

	$name     = ( new Lock( $post_id ) )->name;
	$deadline = time() + 20;

	do {
		// This query has the lock's name in it too, so it leaves itself out.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The database's running queries, not data.
		$waiting = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE %s',
				'SELECT GET_LOCK(%' . $wpdb->esc_like( $name ) . '%'
			)
		);

		if ( $waiting ) {
			return true;
		}

		usleep( 50000 );
	} while ( time() < $deadline );

	return false;
}

add_action(
	'rest_api_init',
	static function (): void {
		$can_manage = static fn(): bool => current_user_can( 'manage_options' );

		register_rest_route(
			'gatherpress-e2e/v1',
			'/rsvp-lock/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => __NAMESPACE__ . '\is_held',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'POST',
					'callback'            => __NAMESPACE__ . '\draft_while_waiting',
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
