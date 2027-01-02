<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Schedule_Jobs.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Schedule_Jobs;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Schedule_Jobs.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Event\Schedule_Jobs
 */
class Test_Schedule_Jobs extends Base {

	/**
	 * Create an event.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	private function event(): int {
		return $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
	}

	/**
	 * Create an event with an RSVP whose attendee is still to be told about a change.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	private function event_to_tell(): int {
		$post_id    = $this->event();
		$comment_id = $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		add_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, array( 'id' => '20990119T190000' ) );

		return $post_id;
	}

	/**
	 * Every event with RSVPs to change, or emails about that to send, gets a job, unless it still has its own.
	 *
	 * @since TBD
	 *
	 * @covers ::resume
	 * @covers ::events_with_rsvps_to_change
	 *
	 * @return void
	 */
	public function test_resume_changing_rsvps(): void {
		$job     = Schedule_Change_Job::get_instance();
		$pending = $this->event();
		$unsent  = $this->event();
		$waiting = $this->event();
		$done    = $this->event();

		add_post_meta( $pending, Schedule_Change::PENDING_META, array( '20990119T190000' => array() ) );
		add_post_meta( $unsent, Schedule_Change::UNSENT_META, array( 1 => '20990119T190000' ) );
		add_post_meta( $waiting, Schedule_Change::PENDING_META, array( '20990119T190000' => array() ) );
		$job->check_later( $waiting, 2 );

		$retry = wp_next_scheduled( Schedule_Change_Job::HOOK, array( $waiting, 2 ) );

		( new Schedule_Jobs() )->resume();

		$this->assertNotFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( $pending, 0 ) ) );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( $unsent, 0 ) ) );
		$this->assertSame(
			$retry,
			wp_next_scheduled( Schedule_Change_Job::HOOK, array( $waiting, 2 ) ),
			'A job that is still there is left alone.'
		);
		$this->assertFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( $waiting, 0 ) ) );
		$this->assertFalse( $job->is_scheduled( $done ), 'An event with nothing left gets no job.' );
		$this->assertEqualsCanonicalizing(
			array( $pending, $unsent, $waiting ),
			Utility::invoke_hidden_method( new Schedule_Jobs(), 'events_with_rsvps_to_change' )
		);
	}

	/**
	 * Every event with attendees to tell gets a job, unless it still has its own.
	 *
	 * @since TBD
	 *
	 * @covers ::resume
	 * @covers ::events_with_attendees_to_tell
	 * @covers \GatherPress\Core\Event\Schedule_Notifier::schedule
	 *
	 * @return void
	 */
	public function test_resume_telling_attendees(): void {
		$dropped = $this->event_to_tell();
		$waiting = $this->event_to_tell();
		$done    = $this->event();
		$time    = time() + MINUTE_IN_SECONDS;

		wp_schedule_single_event( $time, Schedule_Notifier::JOB_HOOK, array( $waiting ) );

		( new Schedule_Jobs() )->resume();

		$this->assertEqualsWithDelta(
			time() + Schedule_Notifier::DELAY,
			wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $dropped ) ),
			5
		);
		$this->assertSame(
			$time,
			wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $waiting ) ),
			'A job that is still there keeps its time.'
		);
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $done ) ) );
		$this->assertEqualsCanonicalizing(
			array( $dropped, $waiting ),
			Utility::invoke_hidden_method( new Schedule_Jobs(), 'events_with_attendees_to_tell' )
		);
	}
}
