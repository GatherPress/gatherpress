<?php
/**
 * Previews the dates an unsaved repeat schedule change adds, removes and moves.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Validate;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Repeat_Preview.
 *
 * A REST route the Repeat schedule panel asks, while a schedule change is
 * unsaved, which dates the change would add, remove and move. The route
 * and who may ask it are here; `Repeat_Changes` works out the answer for
 * one event.
 *
 * @since TBD
 */
final class Repeat_Preview {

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
	const ROUTE = 'repeat-preview';

	/**
	 * Works out what a save does with the schedule.
	 *
	 * @since TBD
	 *
	 * @var Repeat_Planner
	 */
	protected Repeat_Planner $planner;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->planner = new Repeat_Planner();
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
	 * Register the route.
	 *
	 * It takes what a save sends: the event's ID, the `gatherpress_repeat`
	 * value, checked against the field's schema as a save checks it, and
	 * the event's dates as `meta`, which the saved ones stand in for when
	 * left out. Only someone who can edit the event may ask.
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
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
				),
				'args'                => array(
					'post_id'           => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					Repeat_Field::FIELD => array_merge(
						Repeat_Field::get_instance()->schema(),
						array(
							'required' => true,
							'type'     => 'object',
						)
					),
					'meta'              => array(
						'required' => false,
						'type'     => 'object',
					),
				),
			)
		);
	}

	/**
	 * The dates a schedule change would add, remove and move, or why it can't be saved.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The `removed`, `moved` and `added` dates, or the error a save would give.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$changes = ( new Repeat_Changes( (int) $request['post_id'], $request, $this->planner ) )->get();

		return is_wp_error( $changes ) ? $changes : new WP_REST_Response( $changes );
	}
}
