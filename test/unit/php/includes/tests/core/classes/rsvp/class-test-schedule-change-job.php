<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Schedule_Change_Job.
 *
 * What the job does to RSVPs is tested in `Test_Schedule_Change`.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Tests\Base;

/**
 * Class Test_Schedule_Change_Job.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Schedule_Change_Job
 */
class Test_Schedule_Change_Job extends Base {

	/**
	 * WP-Cron runs the job, with the event and how many times it has been tried again.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Schedule_Change_Job::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => Schedule_Change_Job::HOOK,
				'priority' => 10,
				'callback' => array( $instance, 'run' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'untrashed_post',
				'priority' => 10,
				'callback' => array( $instance, 'resume' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );

		$key = _wp_filter_build_unique_id( Schedule_Change_Job::HOOK, array( $instance, 'run' ), 10 );

		// Without the second, it would be tried again forever.
		$this->assertSame(
			2,
			$GLOBALS['wp_filter'][ Schedule_Change_Job::HOOK ]->callbacks[10][ $key ]['accepted_args']
		);
	}
}
