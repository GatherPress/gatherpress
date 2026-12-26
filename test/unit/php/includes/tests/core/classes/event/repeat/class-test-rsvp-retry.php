<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Rsvp_Retry.
 *
 * @package GatherPress\Core\Event\Repeat
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event\Repeat\Rsvp_Retry;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Tests\Base;
use WP_REST_Request;

/**
 * Class Test_Rsvp_Retry.
 *
 * What a retry does to RSVPs is in `Test_Schedule_Change`.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Rsvp_Retry
 */
class Test_Rsvp_Retry extends Base {

	/**
	 * The series the tests need.
	 */
	use Repeat_Preview_Fixture;

	/**
	 * The hook that adds the route.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Rsvp_Retry::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'rest_api_init',
					'priority' => 10,
					'callback' => array( $instance, 'register' ),
				),
			),
			$instance
		);
	}

	/**
	 * Only someone who can edit the event can ask, for an event, and not during another save.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 * @covers ::retry
	 *
	 * @return void
	 */
	public function test_route(): void {
		global $wpdb;

		$post_id = $this->series();
		$ask     = static function ( int $id ): array {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/repeat-rsvps-retry' );

			$request->set_param( 'post_id', $id );

			$response = rest_do_request( $request );

			return array( $response->get_status(), $response->get_data()['code'] ?? '' );
		};

		$this->assertSame( array( 401, 'rest_forbidden' ), $ask( $post_id ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( 200, '' ), $ask( $post_id ) );
		$this->assertSame( array( 400, 'rest_invalid_param' ), $ask( $this->factory()->post->create() ) );

		// Another request holds the schedule's lock.
		$name = ( new Lock( $post_id, 'rules' ) )->name;
		$busy = static fn( string $query ): string => str_contains( $query, "GET_LOCK( '{$name}'" )
			? $wpdb->prepare( 'SELECT %d', 0 )
			: $query;

		add_filter( 'query', $busy );
		$this->assertSame( array( 409, 'gatherpress_rules_busy' ), $ask( $post_id ) );
		remove_filter( 'query', $busy );
	}
}
