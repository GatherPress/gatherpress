<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Preview.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event\Repeat\Preview as Repeat_Preview;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Tests\Base;

/**
 * Class Test_Preview.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Preview
 */
class Test_Preview extends Base {

	/**
	 * The series, RSVPs and requests the tests need.
	 */
	use Repeat_Preview_Fixture;

	/**
	 * Log in as an administrator, who can edit events, and add the route again.
	 *
	 * The REST server is built once and kept, while hooks are restored after
	 * each test, so `rest_api_init` wouldn't add the route again on its own.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Repeat_Preview::get_instance()->register();
	}

	/**
	 * The class's hooks, and its route.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register(): void {
		$instance = Repeat_Preview::get_instance();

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

		$this->assertArrayHasKey( '/gatherpress/v1/event/repeat-preview', rest_get_server()->get_routes() );
	}

	/**
	 * Only someone who can edit the event may ask, and only about an event.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_permission_and_args(): void {
		$post_id = $this->series();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->preview( $post_id, array( 'pattern' => $this->weekly() ) )->get_status() );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			400,
			$this->preview( $this->factory()->post->create(), array( 'pattern' => null ) )->get_status(),
			'Not an event.'
		);
	}

	/**
	 * A value a save would refuse gives the save's error.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 *
	 * @return void
	 */
	public function test_refused_change(): void {
		$response = $this->preview( $this->series(), array( 'from' => '2099-01-01' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
	}

	/**
	 * A date past the latest year a rule can have is refused with a message, not a server error.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 *
	 * @return void
	 */
	public function test_dates_past_the_latest_year_are_refused(): void {
		$post_id = $this->series();
		$message = 'A repeating event\'s dates can\'t be after the year 9000. Choose an earlier date.';
		$yearly  = array_merge(
			$this->weekly(),
			array(
				'frequency' => 'YEARLY',
				'weekdays'  => array(),
			)
		);
		$far     = array(
			'gatherpress_datetime' => (string) wp_json_encode(
				array(
					'dateTimeStart' => '9999-06-15 19:00:00',
					'dateTimeEnd'   => '9999-06-15 20:00:00',
					'timezone'      => 'America/New_York',
				)
			),
		);
		$starts  = $this->preview( $post_id, array( 'pattern' => $yearly ), $far );
		$ends    = $this->preview(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '9001-01-01' ) ) ),
			$this->meta()
		);

		// An end before that first date is named second, since a later end wouldn't fix it.
		$early = array_merge( $yearly, array( 'ends_on' => '2100-01-01' ) );
		$both  = $this->preview( $post_id, array( 'pattern' => $early ), $far );

		$from = $this->preview(
			$post_id,
			array(
				'pattern' => $this->weekly(),
				'from'    => '9500-01-01',
			),
			$this->meta()
		);

		foreach ( array( $starts, $both, $ends, $from ) as $response ) {
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
			$this->assertSame( $message, $response->get_data()['message'] );
		}

		// Choosing not to repeat, as the editor sends it after the refusal, is still allowed.
		$none = $this->preview( $post_id, array( 'pattern' => null ), $far );

		$this->assertSame( 200, $none->get_status(), 'An event dated past the latest year can stop repeating.' );
	}

	/**
	 * An impossible date, sent or already saved, is refused with a message, not a server error.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 *
	 * @return void
	 */
	public function test_overflowing_date_is_refused(): void {
		$post_id = $this->series();
		$message = 'The event needs a valid date and timezone before it can repeat.';
		$json    = static fn( string $date ): string => (string) wp_json_encode(
			array(
				'dateTimeStart' => "{$date} 10:00:00",
				'dateTimeEnd'   => "{$date} 12:00:00",
				'timezone'      => 'UTC',
			)
		);
		$sent    = $this->preview(
			$post_id,
			array( 'pattern' => $this->weekly() ),
			array( 'gatherpress_datetime' => $json( '2026-13-45' ) )
		);

		update_post_meta( $post_id, 'gatherpress_datetime', $json( '2027-02-31' ) );

		$saved = $this->preview( $post_id, array( 'pattern' => $this->weekly() ) );

		foreach ( array( $sent, $saved ) as $response ) {
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
			$this->assertSame( $message, $response->get_data()['message'] );
		}
	}

	/**
	 * A value the field's schema refuses, as a save would, isn't previewed.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_value_checked_against_the_schema(): void {
		$post_id = $this->series();

		foreach ( array( 0, Rule::MAX_INTERVAL + 1 ) as $interval ) {
			$response = $this->preview(
				$post_id,
				array( 'pattern' => array_merge( $this->weekly(), array( 'interval' => $interval ) ) ),
				$this->meta()
			);

			$this->assertSame( 400, $response->get_status(), "Interval {$interval}." );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
	}

	/**
	 * A change that can be saved is answered with its occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 *
	 * @return void
	 */
	public function test_preview(): void {
		$data = $this->preview_data(
			$this->series(),
			array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'TH' ) ) ) ),
			$this->meta()
		);

		$this->assertSame(
			array( 'removed', 'moved', 'added', 'through', 'notifies', 'blocked' ),
			array_keys( $data )
		);
		$this->assertFalse( $data['notifies'], 'Nobody\'s date moves.' );
		$this->assertSame( '20990108T190000', $data['added']['occurrences'][0]['id'] );
	}
}
