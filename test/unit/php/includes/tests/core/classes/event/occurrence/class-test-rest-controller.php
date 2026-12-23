<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Rest_Controller.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Controller as Occurrence_Rest_Controller;
use GatherPress\Tests\Base;
use WP_REST_Request;

/**
 * Class Test_Rest_Controller.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Rest_Controller
 */
class Test_Rest_Controller extends Base {

	/**
	 * The post type uses this controller.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_post_type_uses_it(): void {
		$this->assertInstanceOf(
			Occurrence_Rest_Controller::class,
			get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller()
		);
	}

	/**
	 * A published date, password-protected event or not, is only read by someone who can edit its event.
	 *
	 * @since TBD
	 *
	 * @covers ::check_read_permission
	 *
	 * @return void
	 */
	public function test_check_read_permission(): void {
		$author  = $this->factory()->user->create( array( 'role' => 'author' ) );
		$other   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'draft',
				'post_author'   => $author,
				'post_password' => 'secret',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' );

		$this->assertIsInt( $override_id );
		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_content' => 'Room 4, door code 1234.',
			)
		);

		$item = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', $item ) )->get_status(), 'Logged out.' );

		wp_set_current_user( $other );
		$this->assertSame(
			403,
			rest_do_request( new WP_REST_Request( 'GET', $item ) )->get_status(),
			"Someone who can't edit the event."
		);

		wp_set_current_user( $author );
		$response = rest_do_request( new WP_REST_Request( 'GET', $item ) );

		$this->assertSame( 200, $response->get_status(), "The event's author." );
		$this->assertStringContainsString( 'Room 4', $response->get_data()['content']['rendered'] );
	}
}
