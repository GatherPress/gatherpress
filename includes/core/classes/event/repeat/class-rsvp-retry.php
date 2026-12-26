<?php
/**
 * The REST route that finishes moving and canceling the RSVPs of removed occurrences.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Validate;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Rsvp_Retry.
 *
 * A schedule change is saved even when some of the RSVPs it should move or
 * cancel can't be. The editor says how many are left, from the field's
 * `unfinished_rsvps`, and asks this route to try them again.
 *
 * @since TBD
 */
final class Rsvp_Retry {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The route, under the event routes.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const ROUTE = 'repeat-rsvps-retry';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the route once REST starts.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Register the route. Only someone who can edit the event may ask.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ),
			sprintf( '/%s', self::ROUTE ),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
				),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
				),
			)
		);
	}

	/**
	 * Move and cancel the RSVPs still to be changed.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error How many RSVPs are left, as `unfinished_rsvps`, or an error while another
	 *                                   save of the schedule is in progress.
	 */
	public function retry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request['post_id'];
		$change  = new Schedule_Change( $post_id );
		$done    = ( new Event( $post_id ) )->rules()->locked(
			static function () use ( $change ): bool {
				$change->finish();

				return true;
			}
		);

		if ( is_wp_error( $done ) ) {
			$done->add_data( array( 'status' => 409 ) );

			return $done;
		}

		return new WP_REST_Response( array( 'unfinished_rsvps' => $change->unfinished() ) );
	}
}
