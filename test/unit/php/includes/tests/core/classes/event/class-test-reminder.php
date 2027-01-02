<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Reminder.
 *
 * @package GatherPress\Core\Event
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Occurrence\Index_Rows as Occurrence_Index_Rows;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Reminder;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Event\Occurrence\Move_Fixture;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Reminder.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Reminder
 */
class Test_Reminder extends Base {

	/**
	 * Moves occurrences on their own.
	 */
	use Move_Fixture;

	/**
	 * Emails sent during a test, as recipient, subject and body.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>
	 */
	private array $sent = array();

	/**
	 * Capture outgoing mail instead of sending it.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->sent = array();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Remove the mail capture, scheduled jobs and settings.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ) );
		wp_unschedule_hook( Mailer::JOB_HOOK );
		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		wp_unschedule_hook( Reminder::SWEEP_ACTION );
		delete_option( Settings::OPTION_NAME );

		parent::tear_down();
	}

	/**
	 * Record an outgoing email and stop it from being sent.
	 *
	 * @param mixed                $previous Short-circuit value.
	 * @param array<string, mixed> $atts     The wp_mail() arguments.
	 *
	 * @return bool True, so wp_mail() reports success.
	 */
	public function capture_mail( $previous, array $atts ): bool {
		$this->sent[] = array( $atts['to'], $atts['subject'], $atts['message'] );

		return true;
	}

	/**
	 * Turn reminders on, sent at the given timings only.
	 *
	 * @param string[] $timings Timing names from Reminder::get_timings().
	 *
	 * @return void
	 */
	private function enable_reminders( array $timings = array( 'day_before' ) ): void {
		Settings::get_instance()->set( 'enable_event_reminders', true );

		foreach ( array_keys( Reminder::get_instance()->get_timings() ) as $timing ) {
			$checked = in_array( $timing, $timings, true );

			Settings::get_instance()->set( Reminder::get_timing_setting( $timing ), $checked );
		}
	}

	/**
	 * Turn reminders off, since they are on by default.
	 *
	 * @return void
	 */
	private function disable_reminders(): void {
		Settings::get_instance()->set( 'enable_event_reminders', false );
	}

	/**
	 * Create a published event lasting two hours.
	 *
	 * @param string $title        Event title.
	 * @param int    $start_offset Seconds from now to the start. Defaults to five hours, inside a day.
	 * @param string $status       Post status.
	 *
	 * @return int The event post ID.
	 */
	private function create_event(
		string $title = 'Meetup',
		int $start_offset = 5 * HOUR_IN_SECONDS,
		string $status = 'publish'
	): int {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => $title,
				'post_status' => $status,
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + $start_offset ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + $start_offset + 2 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * Check the hooks the reminder class listens on.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Reminder::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'schedule_sweep' ),
			),
			array(
				'type'     => 'action',
				'name'     => Reminder::SWEEP_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'sweep' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Check the default timings, their settings keys and the filter.
	 *
	 * @covers ::get_timings
	 * @covers ::get_timing_setting
	 *
	 * @return void
	 */
	public function test_get_timings(): void {
		$instance = Reminder::get_instance();
		$timings  = $instance->get_timings();

		$this->assertSame( array( 'day_before', 'hour_before' ), array_keys( $timings ) );
		$this->assertSame( DAY_IN_SECONDS, $timings['day_before']['seconds'] );
		$this->assertTrue( $timings['day_before']['default'], 'A day before is checked by default.' );
		$this->assertSame( HOUR_IN_SECONDS, $timings['hour_before']['seconds'] );
		$this->assertFalse( $timings['hour_before']['default'] );
		$this->assertSame( 'event_reminder_day_before', Reminder::get_timing_setting( 'day_before' ) );

		$filter = static function ( array $timings ): array {
			unset( $timings['hour_before'] );

			$timings['week_before'] = array(
				'label'   => 'A week before',
				'seconds' => WEEK_IN_SECONDS,
				'default' => false,
			);

			return $timings;
		};

		add_filter( 'gatherpress_event_reminder_timings', $filter );
		$this->assertSame( array( 'day_before', 'week_before' ), array_keys( $instance->get_timings() ) );
		remove_filter( 'gatherpress_event_reminder_timings', $filter );
	}

	/**
	 * Check that only checked timings count, a day before by default.
	 *
	 * @covers ::get_checked_timings
	 *
	 * @return void
	 */
	public function test_get_checked_timings(): void {
		$instance = Reminder::get_instance();

		$this->assertSame( array( 'day_before' => DAY_IN_SECONDS ), $instance->get_checked_timings() );

		$this->enable_reminders( array( 'day_before', 'hour_before' ) );
		$this->assertSame(
			array(
				'day_before'  => DAY_IN_SECONDS,
				'hour_before' => HOUR_IN_SECONDS,
			),
			$instance->get_checked_timings()
		);

		$this->enable_reminders( array() );
		$this->assertSame( array(), $instance->get_checked_timings() );
	}

	/**
	 * Check which checked timings are due for a start.
	 *
	 * Invoked directly because xdebug does not trace same-class helpers
	 * called from a closure.
	 *
	 * @covers ::get_due_timings
	 *
	 * @return void
	 */
	public function test_get_due_timings(): void {
		$this->enable_reminders( array( 'day_before', 'hour_before' ) );

		$due   = static fn( string $start, array $sent = array() ): array => Utility::invoke_hidden_method(
			Reminder::get_instance(),
			'get_due_timings',
			array( $start, $sent )
		);
		$soon  = gmdate( 'Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS );
		$later = gmdate( 'Y-m-d H:i:s', time() + 5 * HOUR_IN_SECONDS );

		$this->assertSame( array(), $due( gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ), 'Started.' );
		$this->assertSame( array(), $due( gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ) ), 'Not due yet.' );
		$this->assertSame( array( 'day_before' ), $due( $later ) );
		$this->assertSame( array( 'day_before', 'hour_before' ), $due( $soon ) );
		$this->assertSame( array( 'hour_before' ), $due( $soon, array( 'day_before' => $soon ) ), 'Sent is skipped.' );
	}

	/**
	 * Check that the sweep does nothing while no timing is checked.
	 *
	 * @covers ::sweep
	 *
	 * @return void
	 */
	public function test_sweep_does_nothing_without_timings(): void {
		$this->enable_reminders( array() );

		$post_id = $this->create_event();

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Check that an event reminded a day before is reminded again an hour before.
	 *
	 * @covers ::queue_reminder
	 * @covers ::get_due_timings
	 *
	 * @return void
	 */
	public function test_reminds_a_day_and_an_hour_before(): void {
		$this->enable_reminders( array( 'day_before', 'hour_before' ) );

		$post_id = $this->create_event( 'Meetup', 5 * HOUR_IN_SECONDS );
		$start   = (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();

		$this->assertCount( 1, $this->sent, 'Five hours out, only the day before is due.' );
		$this->assertSame( array( 'day_before' => $start ), get_post_meta( $post_id, Reminder::SENT_META_KEY, true ) );

		// Forty minutes out, as an hour later in the event's countdown would be.
		$soon = $this->create_event( 'Meetup', 40 * MINUTE_IN_SECONDS );

		( new Rsvp( $soon ) )->save( 'soon@example.test', 'attending', 0, 0 );
		update_post_meta(
			$soon,
			Reminder::SENT_META_KEY,
			array( 'day_before' => (string) get_post_meta( $soon, Scheduler::START_META_KEY, true ) )
		);

		Reminder::get_instance()->queue_reminder( $soon );
		$this->run_mail_jobs();

		$this->assertSame( 'soon@example.test', $this->sent[1][0], 'The hour before goes out once it is due.' );
		$this->assertArrayHasKey( 'hour_before', get_post_meta( $soon, Reminder::SENT_META_KEY, true ) );
	}

	/**
	 * Check that an event inside both windows gets one email, not two.
	 *
	 * @covers ::queue_reminder
	 * @covers ::get_due_timings
	 *
	 * @return void
	 */
	public function test_one_email_when_several_timings_are_due(): void {
		$this->enable_reminders( array( 'day_before', 'hour_before' ) );

		$post_id = $this->create_event( 'Meetup', 30 * MINUTE_IN_SECONDS );
		$start   = (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->queue_reminder( $post_id );
		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();

		$this->assertCount( 1, $this->sent );
		$this->assertSame(
			array(
				'day_before'  => $start,
				'hour_before' => $start,
			),
			get_post_meta( $post_id, Reminder::SENT_META_KEY, true )
		);
	}

	/**
	 * Check that an hour-before reminder only picks up events starting within the hour.
	 *
	 * @covers ::sweep
	 *
	 * @return void
	 */
	public function test_sweep_follows_the_timing(): void {
		$this->enable_reminders( array( 'hour_before' ) );

		$soon  = $this->create_event( 'Soon', 30 * MINUTE_IN_SECONDS );
		$later = $this->create_event( 'Later', 5 * HOUR_IN_SECONDS );

		foreach ( array( $soon, $later ) as $post_id ) {
			( new Rsvp( $post_id ) )->save( sprintf( 'guest-%d@example.test', $post_id ), 'attending', 0, 0 );
		}

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertSame( array( sprintf( 'guest-%d@example.test', $soon ) ), array_column( $this->sent, 0 ) );
	}

	/**
	 * Check that the hourly sweep is scheduled only while reminders are on.
	 *
	 * @covers ::is_enabled
	 * @covers ::schedule_sweep
	 *
	 * @return void
	 */
	public function test_schedule_sweep(): void {
		$instance = Reminder::get_instance();

		$this->assertTrue( $instance->is_enabled(), 'Reminders are on by default.' );

		$this->disable_reminders();
		$instance->schedule_sweep();
		$this->assertFalse( wp_next_scheduled( Reminder::SWEEP_ACTION ), 'Not scheduled while off.' );

		$this->enable_reminders();
		$instance->schedule_sweep();

		$timestamp = wp_next_scheduled( Reminder::SWEEP_ACTION );

		$this->assertNotFalse( $timestamp );
		$this->assertSame( 'hourly', wp_get_schedule( Reminder::SWEEP_ACTION ) );

		$instance->schedule_sweep();
		$this->assertSame( $timestamp, wp_next_scheduled( Reminder::SWEEP_ACTION ), 'The schedule is kept.' );

		Settings::get_instance()->set( 'enable_event_reminders', false );
		$instance->schedule_sweep();
		$this->assertFalse( wp_next_scheduled( Reminder::SWEEP_ACTION ), 'Turning reminders off removes it.' );
	}

	/**
	 * Check that the sweep reminds only published events starting within the window, once.
	 *
	 * @covers ::sweep
	 *
	 * @return void
	 */
	public function test_sweep_reminds_events_in_the_window(): void {
		$this->enable_reminders();

		$soon    = $this->create_event( 'Soon', 5 * HOUR_IN_SECONDS );
		$later   = $this->create_event( 'Later', 3 * DAY_IN_SECONDS );
		$started = $this->create_event( 'Started', -HOUR_IN_SECONDS );
		$draft   = $this->create_event( 'Draft', 5 * HOUR_IN_SECONDS, 'draft' );

		foreach ( array( $soon, $later, $started, $draft ) as $post_id ) {
			( new Rsvp( $post_id ) )->save( sprintf( 'guest-%d@example.test', $post_id ), 'attending', 0, 0 );
		}

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertSame( array( sprintf( 'guest-%d@example.test', $soon ) ), array_column( $this->sent, 0 ) );

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertCount( 1, $this->sent, 'The next sweep sends nothing for the same start.' );
	}

	/**
	 * Check that the sweep does nothing while reminders are off.
	 *
	 * @covers ::sweep
	 *
	 * @return void
	 */
	public function test_sweep_does_nothing_while_off(): void {
		$this->disable_reminders();

		$post_id = $this->create_event( 'Soon', 5 * HOUR_IN_SECONDS );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Check that the sweep reads past a full page of events.
	 *
	 * @covers ::sweep
	 *
	 * @return void
	 */
	public function test_sweep_reads_every_page(): void {
		$this->enable_reminders();

		$post_ids = array();

		for ( $i = 1; $i <= Reminder::BATCH_SIZE + 1; $i++ ) {
			$post_ids[] = $this->create_event( 'Event', HOUR_IN_SECONDS + $i * MINUTE_IN_SECONDS );
		}

		// Nothing to send, so the jobs are not run; the sent marker shows each one was queued.
		Reminder::get_instance()->sweep();

		$this->assertNotSame( '', get_post_meta( end( $post_ids ), Reminder::SENT_META_KEY, true ) );
	}

	/**
	 * Check that a reminder reaches attendees, in the format they will see.
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_reminder_reaches_attendees_only(): void {
		$this->enable_reminders();

		$post_id   = $this->create_event( 'Board game night' );
		$attendee  = $this->factory->user->create();
		$declined  = $this->factory->user->create();
		$opted_out = $this->factory->user->create();
		$rsvp      = new Rsvp( $post_id );

		$rsvp->save( $attendee, 'attending' );
		$rsvp->save( $declined, 'not_attending' );
		$rsvp->save( $opted_out, 'attending' );
		$rsvp->save( 'guest@example.test', 'attending', 0, 0 );
		update_user_meta( $opted_out, 'gatherpress_event_reminders_opt_in', '0' );

		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();

		$to = array_column( $this->sent, 0 );
		sort( $to );

		$expected = array( get_userdata( $attendee )->user_email, 'guest@example.test' );
		sort( $expected );

		$this->assertSame( $expected, $to );
		$this->assertSame( 'Reminder: Board game night', $this->sent[0][1] );
		$this->assertStringContainsString(
			'This is a reminder that you are attending Board game night',
			$this->sent[0][2]
		);
	}

	/**
	 * Check that a second run for the same start sends nothing, and a new start sends again.
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_queue_reminder_sends_once_per_start(): void {
		$this->enable_reminders();

		$post_id = $this->create_event();
		$start   = (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();
		$this->assertCount( 1, $this->sent );
		$this->assertSame( array( 'day_before' => $start ), get_post_meta( $post_id, Reminder::SENT_META_KEY, true ) );

		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();
		$this->assertCount( 1, $this->sent, 'The same start is not reminded twice.' );

		update_post_meta( $post_id, Scheduler::START_META_KEY, gmdate( 'Y-m-d H:i:s', time() + 6 * HOUR_IN_SECONDS ) );

		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();
		$this->assertCount( 2, $this->sent, 'A moved start is reminded again.' );
	}

	/**
	 * Check that nothing is queued while reminders are off, for a post without RSVPs, after the start,
	 * or while RSVP is off.
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_queue_reminder_skips_when_off_or_unsupported(): void {
		$post_id = $this->create_event();
		$started = $this->create_event( 'Started', -HOUR_IN_SECONDS );

		( new Rsvp( $started ) )->save( 'late@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		$this->disable_reminders();
		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'Reminders are off.' );

		$this->enable_reminders();

		Reminder::get_instance()->queue_reminder( $this->factory->post->create() );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'A post without RSVPs gets nothing.' );

		Reminder::get_instance()->queue_reminder( $started );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'An event that has started gets nothing.' );

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );
		Reminder::get_instance()->queue_reminder( $post_id );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'Nothing goes out while RSVP is off.' );
	}

	/**
	 * Check that a canceled event is not reminded, whether it was canceled before or after queuing.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_canceled_event_is_not_reminded(): void {
		$this->enable_reminders();

		$canceled = $this->create_event();
		$later    = $this->create_event();

		( new Rsvp( $canceled ) )->save( 'guest@example.test', 'attending', 0, 0 );
		( new Rsvp( $later ) )->save( 'guest@example.test', 'attending', 0, 0 );

		( new Status( $canceled ) )->set( 'canceled' );
		Reminder::get_instance()->queue_reminder( $canceled );
		$this->assertSame( '', get_post_meta( $canceled, Reminder::SENT_META_KEY, true ) );

		Reminder::get_instance()->queue_reminder( $later );
		( new Status( $later ) )->set( 'canceled' );
		$this->run_mail_jobs();

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Check that a failed enqueue leaves the event unmarked, so a later sweep can retry.
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_queue_reminder_does_not_mark_a_failed_enqueue(): void {
		$this->enable_reminders();

		$post_id = $this->create_event();

		// WP-Cron refuses the job, so Mailer reports it was not queued.
		add_filter( 'schedule_event', '__return_false' );

		Reminder::get_instance()->queue_reminder( $post_id );

		remove_filter( 'schedule_event', '__return_false' );

		$this->assertSame( '', get_post_meta( $post_id, Reminder::SENT_META_KEY, true ) );
	}

	/**
	 * Check that a reminder queued before the start moved is not sent.
	 *
	 * @covers ::queue_reminder
	 *
	 * @return void
	 */
	public function test_queued_reminder_skips_a_moved_start(): void {
		$this->enable_reminders();

		$post_id = $this->create_event();

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->queue_reminder( $post_id );
		update_post_meta( $post_id, Scheduler::START_META_KEY, gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) );
		$this->run_mail_jobs();

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * A repeating event every day at one time, from yesterday, with RSVPs kept per occurrence.
	 *
	 * @since TBD
	 *
	 * @param int                  $hours_ahead Hours from now to the time of day it repeats at.
	 * @param array<string, mixed> $rule        Optional. Changes to its rule.
	 *
	 * @return int The event post ID.
	 */
	private function create_daily_event( int $hours_ahead, array $rule = array() ): int {
		Occurrence_Link::get_instance()->maybe_install();

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Daily standup',
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array_merge(
					array(
						'starts_on' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ),
						'rrule'     => 'FREQ=DAILY',
						'times'     => array( gmdate( 'H:i', time() + $hours_ahead * HOUR_IN_SECONDS ) ),
						'timezone'  => 'UTC',
						'duration'  => 30,
					),
					$rule
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * The sweep reminds each occurrence of a repeating event, to that occurrence's attendees, once.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep
	 * @covers ::sweep_repeating
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_sweep_reminds_each_occurrence_of_a_repeating_event(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$soon    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$later   = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) ),
			new \DateTimeImmutable( '@' . ( time() + 3 * DAY_IN_SECONDS ) )
		)[0];

		( new Rsvp( $post_id, $soon->recurrence_id ) )->save( 'soon@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, $later->recurrence_id ) )->save( 'later@example.test', 'attending', 0, 0 );

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$body = $this->sent[0][2];

		$this->assertSame( array( 'soon@example.test' ), array_column( $this->sent, 0 ), 'Only that occurrence.' );
		$this->assertStringContainsString( $soon->start->format( 'F j, Y' ), $body, 'Showing that occurrence.' );
		$this->assertStringContainsString( $soon->recurrence_id, $body, "Linking to that occurrence's page." );

		Reminder::get_instance()->sweep();
		$this->run_mail_jobs();

		$this->assertCount( 1, $this->sent, 'The next sweep sends nothing more for that occurrence.' );
		$this->assertSame( array(), get_post_meta( $post_id, Reminder::SENT_META_KEY, false ), 'Not as a one-off.' );
	}

	/**
	 * An occurrence's reminder skips what isn't due, and the record keeps only occurrences still to come.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_queue_occurrence_reminder(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$date    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];

		update_post_meta(
			$post_id,
			Reminder::SENT_OCCURRENCES_META_KEY,
			array( '20000101T090000' => array( 'day_before' => '2000-01-01 09:00:00' ) )
		);

		$this->disable_reminders();
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );
		$sent = get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true );

		$this->assertArrayNotHasKey( $date->recurrence_id, $sent, 'Off.' );

		$this->enable_reminders();
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertSame(
			array( $date->recurrence_id ),
			array_keys( get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true ) ),
			'Recorded, with the occurrence already past dropped.'
		);
	}

	/**
	 * An occurrence's reminder that couldn't be queued isn't recorded, so the next sweep tries again.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_queue_occurrence_reminder_does_not_mark_a_failed_enqueue(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$date    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$sent    = static fn(): array => (array) get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true );

		add_filter( 'schedule_event', '__return_false' );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );
		remove_filter( 'schedule_event', '__return_false' );

		$this->assertArrayNotHasKey( $date->recurrence_id, $sent(), 'Not queued, not recorded.' );

		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertArrayHasKey( $date->recurrence_id, $sent(), 'Queued on the next try.' );
	}

	/**
	 * An occurrence isn't reminded while RSVPs are off, the event is canceled, or the occurrence is.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_queue_occurrence_reminder_skips_blocked_occurrences(): void {
		$this->enable_reminders();

		$post_id  = $this->create_daily_event( 5 );
		$date     = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$recorded = static fn(): bool => array_key_exists(
			$date->recurrence_id,
			(array) get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true )
		);
		$queued   = static fn(): bool => array() !== array_filter(
			(array) _get_cron_array(),
			static fn( mixed $hooks ): bool => is_array( $hooks ) && ! empty( $hooks[ Mailer::JOB_HOOK ] )
		);

		( new Rsvp( $post_id, $date->recurrence_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );

		$this->assertFalse( $queued(), 'RSVPs off: no job.' );
		$this->run_mail_jobs();

		$this->assertFalse( $recorded(), 'RSVPs off.' );
		$this->assertSame( array(), $this->sent );

		$canceled = new Occurrence(
			$post_id,
			$date->recurrence_id,
			$date->start,
			$date->end,
			false,
			Status::STATUS_CANCELED
		);

		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $canceled );

		$this->assertFalse( $queued(), 'The occurrence canceled: no job.' );
		$this->run_mail_jobs();

		$this->assertFalse( $recorded(), 'The occurrence canceled.' );

		( new Status( $post_id ) )->set( 'canceled' );
		Reminder::get_instance()->queue_occurrence_reminder(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( $date->recurrence_id )
		);

		$this->assertFalse( $queued(), 'The event canceled: no job.' );
		$this->run_mail_jobs();

		$this->assertFalse( $recorded(), 'The event canceled.' );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * In a per-event RSVP mode, an occurrence is reminded on its own RSVP setting, not the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_queue_occurrence_reminder_reads_the_occurrences_rsvp_setting(): void {
		$this->enable_reminders();

		$post_id  = $this->create_daily_event( 5 );
		$date     = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$recorded = static fn(): bool => array_key_exists(
			$date->recurrence_id,
			(array) get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true )
		);

		( new Rsvp( $post_id, $date->recurrence_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $date->recurrence_id );

		$this->assertIsInt( $override_id );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 1 );
		update_post_meta( $override_id, 'gatherpress_enable_rsvp', 0 );
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertFalse( $recorded(), "Failed to assert an occurrence with its own RSVPs off isn't reminded." );

		delete_post_meta( $override_id, 'gatherpress_enable_rsvp' );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );

		$this->assertTrue( $recorded(), "Following the event's RSVPs again, it is." );
	}

	/**
	 * An event that starts or stops repeating isn't reminded again for a start it was reminded of.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_reminder
	 * @covers ::queue_occurrence_reminder
	 * @covers ::sent_for
	 *
	 * @return void
	 */
	public function test_reminder_survives_a_switch_to_or_from_repeating(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$date    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$start   = $date->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Event::DATETIME_FORMAT );

		// Reminded as a one-off for this start, before the event started repeating.
		update_post_meta( $post_id, Reminder::SENT_META_KEY, array( 'day_before' => $start ) );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertSame(
			'',
			get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true ),
			'Not again per date.'
		);

		// Reminded per occurrence, before the event stopped repeating.
		delete_post_meta( $post_id, Reminder::SENT_META_KEY );
		update_post_meta(
			$post_id,
			Reminder::SENT_OCCURRENCES_META_KEY,
			array( $date->recurrence_id => array( 'day_before' => $start ) )
		);
		update_post_meta( $post_id, Scheduler::START_META_KEY, $start );
		Reminder::get_instance()->queue_reminder( $post_id );

		$this->assertSame( '', get_post_meta( $post_id, Reminder::SENT_META_KEY, true ), 'Not again as a one-off.' );
	}

	/**
	 * An occurrence's record drops each expired timing on its own, keeping one just queued for a later start.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 *
	 * @return void
	 */
	public function test_occurrence_record_keeps_a_later_start(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$date    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$start   = $date->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Event::DATETIME_FORMAT );

		// An hour-before reminder sent for the occurrence's earlier start, which has since passed.
		update_post_meta(
			$post_id,
			Reminder::SENT_OCCURRENCES_META_KEY,
			array( $date->recurrence_id => array( 'hour_before' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) )
		);
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertSame(
			array( $date->recurrence_id => array( 'day_before' => $start ) ),
			get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true )
		);
	}

	/**
	 * Two occurrences with one start, such as an all-day occurrence and a midnight one, are each reminded.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 * @covers ::sent_for
	 *
	 * @return void
	 */
	public function test_occurrences_sharing_a_start_are_each_reminded(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$timed   = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$other   = new Occurrence( $post_id, '20990101', $timed->start, $timed->end, true );

		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $timed );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $other );

		$this->assertEqualsCanonicalizing(
			array( $timed->recurrence_id, '20990101' ),
			array_map( 'strval', array_keys( get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true ) ) )
		);
	}

	/**
	 * The repeating sweep reads every page of repeating events.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 *
	 * @return void
	 */
	public function test_repeating_sweep_reads_every_page(): void {
		$this->enable_reminders();

		$post_ids = array();

		for ( $i = 0; $i <= Reminder::BATCH_SIZE; $i++ ) {
			$post_ids[] = $this->create_daily_event( 5 );
		}

		$orders = array();
		$order  = static function ( string $orderby, \WP_Query $query ) use ( &$orders ): string {
			if ( false === $query->get( \GatherPress\Core\Event\Query::PER_OCCURRENCE_PARAM, null ) ) {
				$orders[] = $orderby;
			}

			return $orderby;
		};

		add_filter( 'posts_orderby', $order, PHP_INT_MAX, 2 );
		Reminder::get_instance()->sweep();
		remove_filter( 'posts_orderby', $order, PHP_INT_MAX );

		// Paged in a stable order, so events saved in the same second can't move between pages.
		$this->assertNotEmpty( $orders );
		$this->assertStringContainsString( '.ID ASC', $orders[0] );

		$reminded = array_filter(
			$post_ids,
			static fn( int $post_id ): bool => ! empty(
				get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true )
			)
		);

		$this->assertCount( Reminder::BATCH_SIZE + 1, $reminded );
	}

	/**
	 * A reminder recorded under an occurrence's old ID, before a schedule change moved it, counts for the occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_occurrence_reminder
	 * @covers ::sent_for
	 *
	 * @return void
	 */
	public function test_reminder_recorded_under_a_moved_id_counts(): void {
		$this->enable_reminders();

		$post_id = $this->create_daily_event( 5 );
		$date    = ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) )
		)[0];
		$start   = $date->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Event::DATETIME_FORMAT );
		$record  = array( '20000101T090000' => array( 'day_before' => $start ) );

		update_post_meta( $post_id, Occurrence_Aliases::META_KEY, array( '20000101T090000' => $date->recurrence_id ) );
		update_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, $record );
		Reminder::get_instance()->queue_occurrence_reminder( $post_id, $date );

		$this->assertSame(
			$record,
			get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true ),
			'Not again.'
		);
	}

	/**
	 * Make the occurrence index ready, with no event waiting for a retry.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	private function ready_index(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		delete_option( Occurrence_Index::STALE_OPTION );
		Index_Retries::clear();

		$this->assertTrue( Occurrence_Index::get_instance()->is_ready(), 'The index is ready.' );
	}

	/**
	 * A repeating event whose last occurrence was about a year ago.
	 *
	 * @since TBD
	 *
	 * @return int The event post ID.
	 */
	private function create_ended_event(): int {
		$post_id = $this->create_daily_event(
			5,
			array(
				'starts_on' => gmdate( 'Y-m-d', time() - YEAR_IN_SECONDS ),
				'ends_on'   => gmdate( 'Y-m-d', time() - YEAR_IN_SECONDS + 2 * DAY_IN_SECONDS ),
			)
		);

		$this->assertCount( 1, ( new Event( $post_id ) )->rules()->all(), 'It repeats.' );

		return $post_id;
	}

	/**
	 * Run the sweep, and list the events whose rules it read.
	 *
	 * @since TBD
	 *
	 * @return int[] The event post IDs, in order.
	 */
	private function sweep_and_list_read(): array {
		$read = array();
		$note = static function ( mixed $value, int $post_id, string $key ) use ( &$read ): mixed {
			if ( Rules::META_KEY === $key ) {
				$read[] = $post_id;
			}

			return $value;
		};

		add_filter( 'get_post_metadata', $note, 10, 3 );
		Reminder::get_instance()->sweep();
		remove_filter( 'get_post_metadata', $note );

		$read = array_values( array_unique( $read ) );
		sort( $read );

		return $read;
	}

	/**
	 * The recurrence IDs of an event's occurrences that were reminded.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The recurrence IDs.
	 */
	private function reminded( int $post_id ): array {
		$records = get_post_meta( $post_id, Reminder::SENT_OCCURRENCES_META_KEY, true );

		return array_map( 'strval', array_keys( is_array( $records ) ? $records : array() ) );
	}

	/**
	 * With the index ready, the sweep doesn't read a repeating event without an occurrence in the window.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reads_only_events_due_from_the_index(): void {
		$this->enable_reminders();
		$this->ready_index();

		$running = $this->create_daily_event( 3 );

		$this->create_ended_event();
		$this->create_daily_event( 3, array( 'starts_on' => gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ) ) );

		$this->assertSame( array( $running ), $this->sweep_and_list_read(), 'Only the one with an occurrence due.' );
		$this->assertCount( 1, $this->reminded( $running ) );
	}

	/**
	 * With nothing due in the index, the sweep doesn't query the repeating events at all.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reads_no_repeating_event_when_none_is_due(): void {
		$this->enable_reminders();
		$this->ready_index();
		$this->create_ended_event();

		$queries = 0;
		$count   = static function ( \WP_Query $query ) use ( &$queries ): void {
			$queries += (int) ( false === $query->get( Query::PER_OCCURRENCE_PARAM, null ) );
		};

		add_action( 'pre_get_posts', $count );
		$read = $this->sweep_and_list_read();
		remove_action( 'pre_get_posts', $count );

		$this->assertSame( array(), $read );
		$this->assertSame( 0, $queries );
	}

	/**
	 * Without a ready index, the sweep reads every repeating event and reminds the same occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reads_every_repeating_event_without_a_ready_index(): void {
		$this->enable_reminders();
		$this->ready_index();

		$running = $this->create_daily_event( 3 );
		$ended   = $this->create_ended_event();

		Occurrence_Index::get_instance()->invalidate();

		$read = $this->sweep_and_list_read();

		$this->ready_index();

		$this->assertSame( array( $running, $ended ), $read );
		$this->assertCount( 1, $this->reminded( $running ) );
		$this->assertSame( array(), $this->reminded( $ended ) );
	}

	/**
	 * When the index can't be read, the sweep reads every repeating event instead of reminding no one.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reads_every_repeating_event_when_the_index_query_fails(): void {
		global $wpdb;

		$this->enable_reminders();
		$this->ready_index();

		$running = $this->create_daily_event( 3 );
		$ended   = $this->create_ended_event();
		$refuse  = static fn( string $query ): string => str_starts_with( $query, 'SELECT DISTINCT post_id FROM' )
			? 'SELECT post_id FROM gatherpress_no_such_table'
			: $query;

		$suppressed = $wpdb->suppress_errors();

		add_filter( 'query', $refuse );
		$read = $this->sweep_and_list_read();
		remove_filter( 'query', $refuse );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( array( $running, $ended ), $read );
		$this->assertCount( 1, $this->reminded( $running ) );
	}

	/**
	 * A timing that looks further ahead than the index surely reaches reads every repeating event.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reads_every_repeating_event_past_the_horizon(): void {
		$timings = static fn( array $timings ): array => array_merge(
			$timings,
			array(
				'weeks_before' => array(
					'label'   => 'Four weeks before',
					'seconds' => 4 * WEEK_IN_SECONDS,
					'default' => false,
				),
			)
		);
		$horizon = static fn(): int => 1;

		add_filter( 'gatherpress_event_reminder_timings', $timings );
		add_filter( 'gatherpress_event_occurrence_index_horizon', $horizon );

		$this->enable_reminders( array( 'weeks_before' ) );
		$this->ready_index();

		$running = $this->create_daily_event(
			3,
			array(
				'starts_on' => gmdate( 'Y-m-d', time() + 3 * WEEK_IN_SECONDS + 5 * DAY_IN_SECONDS ),
				'rrule'     => 'FREQ=WEEKLY',
			)
		);
		$ended   = $this->create_ended_event();

		// As if the index was last extended days ago, before its horizon reached the occurrence.
		( new Occurrence_Index_Rows( $running ) )->delete();

		$read = $this->sweep_and_list_read();

		remove_filter( 'gatherpress_event_reminder_timings', $timings );
		remove_filter( 'gatherpress_event_occurrence_index_horizon', $horizon );

		$this->assertSame( array( $running, $ended ), $read );
		$this->assertCount( 1, $this->reminded( $running ) );
	}

	/**
	 * An event whose rows couldn't be written to the index is still reminded.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @return void
	 */
	public function test_sweep_reminds_an_event_the_index_failed_to_store(): void {
		$this->enable_reminders();
		$this->ready_index();

		$post_id = $this->create_daily_event( 3 );

		( new Occurrence_Index_Rows( $post_id ) )->delete();
		Index_Retries::add( $post_id, false );
		Reminder::get_instance()->sweep();
		Index_Retries::clear();
		wp_clear_scheduled_hook( Index_Retries::ACTION );

		$this->assertCount( 1, $this->reminded( $post_id ) );
	}

	/**
	 * Moved and canceled occurrences are reminded the same with and without a ready index.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_repeating
	 * @covers ::indexed_in
	 *
	 * @dataProvider data_index_states
	 *
	 * @param bool $is_ready Whether the index is ready.
	 *
	 * @return void
	 */
	public function test_sweep_follows_moved_and_canceled_occurrences( bool $is_ready ): void {
		$this->enable_reminders();
		$this->ready_index();

		$weekly    = array(
			'starts_on' => gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ),
			'rrule'     => 'FREQ=WEEKLY',
		);
		$moved_in  = $this->create_daily_event( 0, $weekly );
		$moved_out = $this->create_daily_event(
			3,
			array(
				'starts_on' => gmdate( 'Y-m-d', time() + 3 * HOUR_IN_SECONDS ),
				'rrule'     => 'FREQ=DAILY;INTERVAL=3',
			)
		);
		$canceled  = $this->create_daily_event( 3 );
		$first     = static fn( int $post_id ): string => ( new Event( $post_id ) )->occurrences()->starting_in(
			new \DateTimeImmutable( '@' . time() ),
			new \DateTimeImmutable( '@' . ( time() + WEEK_IN_SECONDS ) )
		)[0]->recurrence_id;
		$moved_id  = $first( $moved_in );

		$this->move(
			$moved_in,
			$moved_id,
			gmdate( 'Y-m-d H:i:s', time() + 4 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() + 5 * HOUR_IN_SECONDS )
		);
		$this->move(
			$moved_out,
			$first( $moved_out ),
			gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS + HOUR_IN_SECONDS )
		);

		$override = get_post( Occurrence_Overrides::get_instance()->save( $canceled, $first( $canceled ) ) );

		$this->assertTrue( Occurrence_Status::set( $override, Status::STATUS_CANCELED ) );

		if ( ! $is_ready ) {
			Occurrence_Index::get_instance()->invalidate();
		}

		Reminder::get_instance()->sweep();
		$this->ready_index();

		$this->assertSame( array( $moved_id ), $this->reminded( $moved_in ), 'Moved into the window.' );
		$this->assertSame( array(), $this->reminded( $moved_out ), 'Moved out of the window.' );
		$this->assertSame( array(), $this->reminded( $canceled ), 'Canceled in the window.' );
	}

	/**
	 * Whether the index is ready.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{bool}> The cases.
	 */
	public static function data_index_states(): array {
		return array(
			'from the index'        => array( true ),
			'without a ready index' => array( false ),
		);
	}
}
