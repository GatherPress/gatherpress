<?php
/**
 * Plugin Name: GatherPress E2E RSVP Lock
 * Description: Changes an event or an RSVP while another request works on the event's RSVPs. For tests only.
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

use GatherPress\Core\Rsvp;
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
 * Hold an event's RSVP lock until another request waits for it, then make a change before letting go.
 *
 * With a user ID in `hide`, that member's RSVP becomes anonymous. Otherwise the
 * event becomes a draft.
 *
 * @since TBD
 *
 * @param WP_REST_Request $request The request, with the event's post ID in `id`.
 *
 * @return bool|WP_Error True once the change is made, or an error when no request came to wait.
 */
function change_while_waiting( WP_REST_Request $request ): bool|WP_Error {
	$post_id = (int) $request['id'];
	$user_id = (int) $request['hide'];
	$changed = ( new Lock( $post_id ) )->run(
		static function () use ( $post_id, $user_id ): bool {
			$is_waited_for = wait_for_waiter( $post_id );

			if ( $is_waited_for && $user_id ) {
				( new Rsvp( $post_id ) )->save( $user_id, 'attending', 1 );
			} elseif ( $is_waited_for ) {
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

	return $changed ? true : new WP_Error(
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

/**
 * The option with the event whose waiting list stops after the next promotion, and whether it has.
 *
 * @since TBD
 *
 * @var string
 */
const PAUSE_OPTION = 'gatherpress_e2e_rsvp_promotion_pause';

/**
 * Count an event's approved RSVPs, as saved now.
 *
 * @since TBD
 *
 * @param int $post_id The event's post ID.
 *
 * @return int The number of RSVPs.
 */
function count_approved( int $post_id ): int {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another request changes it, which a cache wouldn't show.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1'",
			$post_id
		)
	);
}

/**
 * Stop once after someone moves up, until another request takes an RSVP off the event, for 20 seconds at most.
 *
 * @since TBD
 *
 * @param int $post_id The event's post ID.
 *
 * @return void
 */
function pause_promotion( int $post_id ): void {
	$pause = get_option( PAUSE_OPTION );

	if ( ! is_array( $pause ) || $post_id !== $pause['id'] || $pause['paused'] ) {
		return;
	}

	$approved = count_approved( $post_id );
	$deadline = time() + 20;

	update_option(
		PAUSE_OPTION,
		array(
			'id'     => $post_id,
			'paused' => true,
		)
	);

	while ( count_approved( $post_id ) === $approved && time() < $deadline ) {
		usleep( 50000 );
	}
}

add_action( 'gatherpress_rsvp_waiting_list_promoted', __NAMESPACE__ . '\pause_promotion' );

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
					'callback'            => __NAMESPACE__ . '\change_while_waiting',
					'permission_callback' => $can_manage,
				),
			)
		);

		register_rest_route(
			'gatherpress-e2e/v1',
			'/rsvp-promotion/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn(): bool => ! empty( get_option( PAUSE_OPTION )['paused'] ),
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'POST',
					'callback'            => static fn( WP_REST_Request $request ): bool => update_option(
						PAUSE_OPTION,
						array(
							'id'     => (int) $request['id'],
							'paused' => false,
						)
					),
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => static fn(): bool => delete_option( PAUSE_OPTION ),
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
