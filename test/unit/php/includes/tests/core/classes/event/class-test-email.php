<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Email.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Event;

use DateTime;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Email;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Notification;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Storage as Rsvp_Storage;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Comment;
use WP_REST_Request;

/**
 * Class Test_Email.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Email
 */
class Test_Email extends Base {

	/**
	 * Emails sent during a test, as recipient and subject.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>
	 */
	private array $sent = array();

	/**
	 * The registered RSVP providers before the test, put back after it.
	 *
	 * @since TBD
	 *
	 * @var array<string, Provider>
	 */
	private array $providers = array();

	/**
	 * Capture outgoing mail instead of sending it.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->extend_index_horizon();

		$this->sent      = array();
		$this->providers = Utility::get_hidden_property( Provider_Registry::get_instance(), 'providers' );

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Remove the mail capture and any queued jobs.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ) );
		wp_unschedule_hook( Mailer::JOB_HOOK );
		// The provider registry is a singleton, which WordPress doesn't reset between tests.
		Utility::set_and_get_hidden_property( Provider_Registry::get_instance(), 'providers', $this->providers );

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
	 * Check the hooks the event email class listens on.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Email::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'gatherpress_rsvp_waiting_list_promoted',
					'priority' => 10,
					'callback' => array( $instance, 'queue_promotion_email' ),
				),
			),
			$instance
		);
	}

	/**
	 * Check that send_emails() queues an event update job with Mailer.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_queues_a_mailer_job(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$send    = array( 'attending' => true );

		$this->assertTrue( Email::get_instance()->send_emails( $post_id, $send, 'Hello', 'Hi' ) );
		$this->assertNotFalse(
			wp_next_scheduled(
				Mailer::JOB_HOOK,
				array(
					Email::EVENT_TYPE,
					array(
						'post_id' => $post_id,
						'send'    => $send,
						'message' => 'Hello',
						'subject' => 'Hi',
					),
					Mailer::FIRST_BATCH,
				)
			)
		);
		$this->assertFalse(
			Email::get_instance()->send_emails( $this->factory->post->create(), $send, 'Hello' ),
			'A post without RSVPs should not be queued.'
		);
	}

	/**
	 * Check that an attendee moved off the waiting list gets a confirmation, opted out or not.
	 *
	 * @covers ::queue_promotion_email
	 * @covers ::get_promoted_attendee
	 * @covers ::compose_promotion_email
	 *
	 * @return void
	 */
	public function test_promotion_email_reaches_the_promoted_attendee(): void {
		$event  = $this->event_with_waiting_list( 'Board game night' );
		$waiter = $event['waiter'];

		update_user_meta( $waiter, 'gatherpress_event_updates_opt_in', '0' );
		( new Rsvp( $event['id'] ) )->save( $event['attendee'], 'not_attending' );
		$this->run_mail_jobs();

		$this->assertCount( 1, $this->sent );
		$this->assertSame( get_userdata( $waiter )->user_email, $this->sent[0][0] );
		$this->assertSame( 'Your RSVP for Board game night is confirmed', $this->sent[0][1] );
		$this->assertStringContainsString( 'your RSVP for Board game night is now confirmed', $this->sent[0][2] );
		$this->assertStringNotContainsString( 'RSVP Now', $this->sent[0][2], 'The attendee already holds a spot.' );
	}

	/**
	 * Check that no promotion email goes out while waiting list emails are off.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::queue_promotion_email
	 *
	 * @return void
	 */
	public function test_promotion_email_skipped_while_turned_off(): void {
		$event = $this->event_with_waiting_list( 'Board game night' );

		Settings::get_instance()->set( 'enable_waiting_list_emails', false );
		( new Rsvp( $event['id'] ) )->save( $event['attendee'], 'not_attending' );
		$this->run_mail_jobs();
		delete_option( Settings::OPTION_NAME );

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Check that no promotion email goes out when the attendee cancels before the job runs.
	 *
	 * @covers ::get_promoted_attendee
	 *
	 * @return void
	 */
	public function test_promotion_email_skips_an_attendee_who_cancelled(): void {
		$event = $this->event_with_waiting_list( 'Book club' );

		( new Rsvp( $event['id'] ) )->save( $event['attendee'], 'not_attending' );
		( new Rsvp( $event['id'] ) )->save( $event['waiter'], 'not_attending' );
		$this->run_mail_jobs();

		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Check that a change message queues attending and waiting list apart from not attending.
	 *
	 * @covers ::send_change_emails
	 * @covers ::change_payload
	 *
	 * @return void
	 */
	public function test_send_change_emails_queues_each_group(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$payload = array(
			'post_id'          => $post_id,
			'message'          => 'Moved',
			'subject'          => 'Changed',
			'every_occurrence' => true,
		);

		$this->assertTrue(
			Email::get_instance()->send_change_emails(
				$post_id,
				array(
					'attending'     => true,
					'waiting_list'  => false,
					'not_attending' => true,
				),
				'Moved',
				'Changed'
			)
		);
		$this->assertNotFalse(
			wp_next_scheduled(
				Mailer::JOB_HOOK,
				array(
					Email::CHANGE_TYPE,
					array_merge(
						$payload,
						array(
							'send' => array(
								'attending'    => true,
								'waiting_list' => false,
							),
						)
					),
					Mailer::FIRST_BATCH,
				)
			),
			'Attending goes through the change type.'
		);
		$this->assertNotFalse(
			wp_next_scheduled(
				Mailer::JOB_HOOK,
				array(
					Email::EVENT_TYPE,
					array_merge( $payload, array( 'send' => array( 'not_attending' => true ) ) ),
					Mailer::FIRST_BATCH,
				)
			),
			'Not attending goes through the event update type, which follows the opt-in.'
		);
	}

	/**
	 * Check that a change message to nobody queues nothing, and a refused job reports failure.
	 *
	 * @covers ::send_change_emails
	 *
	 * @return void
	 */
	public function test_send_change_emails_without_groups_or_cron(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$email   = Email::get_instance();
		$fail    = static fn(): bool => false;

		$this->assertTrue(
			$email->send_change_emails(
				$post_id,
				array(
					'attending'     => false,
					'waiting_list'  => false,
					'not_attending' => false,
				),
				'Moved',
				''
			)
		);
		$this->assertFalse( (bool) wp_next_scheduled( Mailer::JOB_HOOK ) );

		add_filter( 'pre_schedule_event', $fail );

		$this->assertFalse(
			$email->send_change_emails(
				$post_id,
				array(
					'attending'     => false,
					'waiting_list'  => true,
					'not_attending' => false,
				),
				'Moved',
				''
			)
		);
		$this->assertFalse(
			$email->send_change_emails(
				$post_id,
				array(
					'attending'     => false,
					'waiting_list'  => false,
					'not_attending' => true,
				),
				'Moved',
				''
			)
		);

		remove_filter( 'pre_schedule_event', $fail );
	}

	/**
	 * Check that the change type reaches only attending and waiting list, whatever the payload asks.
	 *
	 * @covers ::get_change_email_rsvps
	 *
	 * @return void
	 */
	public function test_get_change_email_rsvps(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp    = new Rsvp( $post_id );

		$rsvp->save( 'yes@example.test', 'attending' );
		$rsvp->save( 'no@example.test', 'not_attending' );

		$recipients = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_change_email_rsvps',
			array(
				array(
					'post_id' => $post_id,
					'send'    => array(
						'attending'     => true,
						'waiting_list'  => true,
						'not_attending' => true,
					),
				),
			)
		);

		$this->assertSame( array( 'yes@example.test' ), array_column( $recipients, 'email' ) );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( Email::get_instance(), 'get_change_email_rsvps', array( array() ) )
		);
	}

	/**
	 * Check that only the promoted RSVP is picked, and only while it is attending.
	 *
	 * Invoked directly because xdebug does not trace same-class helpers
	 * called by short delegation.
	 *
	 * @covers ::get_promoted_attendee
	 *
	 * @return void
	 */
	public function test_get_promoted_attendee(): void {
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id  = $this->factory->user->create();
		$other_id = $this->factory->user->create();
		$rsvp     = new Rsvp( $post_id );

		$rsvp->save( $user_id, 'attending' );
		$rsvp->save( $other_id, 'attending' );

		$comment_id = (int) $rsvp->find( $user_id )->comment->comment_ID;
		$attendee   = static fn( int $id ): array => Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_promoted_attendee',
			array(
				array(
					'post_id'    => $post_id,
					'comment_id' => $id,
				),
			)
		);

		$this->assertSame( array( $comment_id ), wp_list_pluck( $attendee( $comment_id ), 'comment_id' ) );

		$rsvp->save( $user_id, 'not_attending' );

		$this->assertSame( array(), $attendee( $comment_id ) );
	}

	/**
	 * Check the promotion email's subject, message and missing RSVP button.
	 *
	 * @covers ::compose_promotion_email
	 *
	 * @return void
	 */
	public function test_compose_promotion_email(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Trivia',
			)
		);
		$email   = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_promotion_email',
			array( array(), array( 'post_id' => $post_id ) )
		);

		$this->assertSame( 'Your RSVP for Trivia is confirmed', $email['subject'] );
		$this->assertStringContainsString( 'your RSVP for Trivia is now confirmed', $email['body'] );
		$this->assertStringNotContainsString( 'RSVP Now', $email['body'] );
	}

	/**
	 * Create an online event that starts tomorrow, with its start in the events table.
	 *
	 * @param string $title Event title.
	 *
	 * @return int The event post ID.
	 */
	private function create_online_event( string $title ): int {
		$post_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => $title,
			)
		);
		$event   = new Event( $post_id );

		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS + HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);
		$event->set_online( true, 'https://meet.example.test/room' );

		return $post_id;
	}

	/**
	 * Check that a reminder goes to the attending RSVPs while its start still holds.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::queue_reminder_email
	 * @covers ::get_reminder_attendees
	 *
	 * @return void
	 */
	public function test_get_reminder_attendees(): void {
		$post_id   = $this->create_online_event( 'Standup' );
		$rsvp      = new Rsvp( $post_id );
		$start     = (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true );
		$attendees = static fn( string $start ): array => Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_reminder_attendees',
			array(
				array(
					'post_id' => $post_id,
					'start'   => $start,
				),
			)
		);

		$rsvp->save( 'yes@example.test', 'attending', 0, 0 );
		$rsvp->save( 'no@example.test', 'not_attending', 0, 0 );

		$this->assertSame( array( 'yes@example.test' ), array_column( $attendees( $start ), 'email' ) );
		$this->assertSame( array(), $attendees( '2000-01-01 00:00:00' ), 'A moved start gets nobody.' );
		$this->assertTrue( Email::get_instance()->queue_reminder_email( $post_id, $start ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array(), $attendees( $start ), 'An unpublished event gets nobody.' );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$started = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
		update_post_meta( $post_id, Scheduler::START_META_KEY, $started );
		$this->assertSame( array(), $attendees( $started ), 'An event that has started gets nobody.' );
	}

	/**
	 * Check the reminder's subject, message, online link, calendar links and button.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::compose_reminder_email
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_compose_reminder_email(): void {
		$post_id = $this->create_online_event( 'Standup' );

		add_filter( 'gatherpress_email_subject', static fn( string $subject ): string => "[Site] {$subject}" );

		$email = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_reminder_email',
			array( array(), array( 'post_id' => $post_id ) )
		);

		remove_all_filters( 'gatherpress_email_subject' );

		$this->assertSame( '[Site] Reminder: Standup', $email['subject'] );
		$this->assertStringContainsString( 'This is a reminder that you are attending Standup.', $email['body'] );
		$this->assertStringContainsString( 'https://meet.example.test/room', $email['body'] );
		$this->assertStringContainsString( 'Google Calendar', $email['body'] );
		$this->assertStringContainsString( 'View or change your RSVP', $email['body'] );
		$this->assertStringNotContainsString( 'RSVP Now', $email['body'] );
	}

	/**
	 * A site can use its own word for RSVP in event emails, and strings it leaves out keep their default.
	 *
	 * @since TBD
	 *
	 * @covers ::strings
	 * @covers ::compose_event_email
	 * @covers ::compose_promotion_email
	 * @covers ::compose_reminder_email
	 *
	 * @return void
	 */
	public function test_emails_use_filtered_strings(): void {
		$post_id = $this->create_online_event( 'Standup' );
		$compose = static fn( string $type ): array => Utility::invoke_hidden_method(
			Email::get_instance(),
			"compose_{$type}_email",
			array( array(), array( 'post_id' => $post_id ) )
		);

		add_filter(
			'gatherpress_email_strings',
			// Reads a default, as the documented example does, and leaves `waiting_list_promotion_message` out.
			static fn( array $strings ): array => array(
				'rsvp_button'                    => 'Attend',
				'change_rsvp_button'             => 'Change attendance',
				'waiting_list_promotion_subject' => str_replace(
					'RSVP',
					'place',
					$strings['waiting_list_promotion_subject']
				),
			)
		);

		$promotion = $compose( 'promotion' );

		$this->assertMatchesRegularExpression( '#>\s*Attend\s*</a>#', $compose( 'event' )['body'] );
		$this->assertMatchesRegularExpression( '#>\s*Change attendance\s*</a>#', $compose( 'reminder' )['body'] );
		$this->assertSame( 'Your place for Standup is confirmed', $promotion['subject'] );
		$this->assertStringContainsString(
			'your RSVP for Standup is now confirmed',
			$promotion['body'],
			'A string left out keeps its default.'
		);

		add_filter(
			'gatherpress_email_strings',
			static fn(): array => array( 'waiting_list_promotion_message' => 'A place opened up at %s.' )
		);

		$this->assertStringContainsString( 'A place opened up at Standup.', $compose( 'promotion' )['body'] );
	}

	/**
	 * The filter gets the event's ID, so a site can word one event type's emails differently.
	 *
	 * @since TBD
	 *
	 * @covers ::strings
	 * @covers ::compose_event_email
	 * @covers ::compose_promotion_email
	 * @covers ::compose_reminder_email
	 *
	 * @return void
	 */
	public function test_email_strings_filter_gets_event_id(): void {
		$post_id = $this->create_online_event( 'Standup' );

		foreach ( array( 'event', 'promotion', 'reminder' ) as $type ) {
			$received = array();
			$callback = static function ( array $strings, int $event_id ) use ( &$received ): array {
				$received[] = $event_id;

				return $strings;
			};

			add_filter( 'gatherpress_email_strings', $callback, 10, 2 );
			Utility::invoke_hidden_method(
				Email::get_instance(),
				"compose_{$type}_email",
				array( array(), array( 'post_id' => $post_id ) )
			);
			remove_filter( 'gatherpress_email_strings', $callback );

			$this->assertSame( array( $post_id ), array_unique( $received ), "The {$type} email passes its event." );
		}
	}

	/**
	 * Check that an event update leaves out the reminder's online and calendar links.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::compose_event_email
	 *
	 * @return void
	 */
	public function test_event_email_leaves_out_reminder_sections(): void {
		$post_id = $this->create_online_event( 'Standup' );
		$email   = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_event_email',
			array( array(), array( 'post_id' => $post_id ) )
		);

		$this->assertStringNotContainsString( 'https://meet.example.test/room', $email['body'] );
		$this->assertStringNotContainsString( 'Google Calendar', $email['body'] );
		$this->assertStringContainsString( 'RSVP Now', $email['body'] );
	}

	/**
	 * Check that get_recipients() builds the list for an event update.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		$instance = Email::get_instance();

		$this->assertSame(
			array( 'guest@example.test' ),
			wp_list_pluck( $instance->get_recipients( array( 'attending' => true ), $post_id ), 'email' )
		);
		$this->assertContains(
			'guest@example.test',
			wp_list_pluck(
				$instance->get_recipients(
					array(
						'all'       => true,
						'attending' => true,
					),
					$post_id
				),
				'email'
			)
		);
	}

	/**
	 * Check that event and promotion emails register their mail types with Mailer.
	 *
	 * @covers ::__construct
	 * @covers ::register_mail_types
	 *
	 * @return void
	 */
	public function test_register_mail_types(): void {
		// The constructor registers at boot, before coverage records, so register again here.
		Utility::invoke_hidden_method( Email::get_instance(), 'register_mail_types' );

		$types = Utility::get_hidden_property( Mailer::get_instance(), 'types' );

		$this->assertArrayHasKey( Email::EVENT_TYPE, $types );
		$this->assertSame( Mailer::CONTEXT_EVENT, $types[ Email::EVENT_TYPE ]['context'] );
		$this->assertArrayHasKey( 'users', $types[ Email::EVENT_TYPE ] );
		$this->assertArrayHasKey( 'recipients', $types[ Email::EVENT_TYPE ] );
		$this->assertArrayHasKey( 'compose', $types[ Email::EVENT_TYPE ] );
		$this->assertArrayHasKey( Email::PROMOTION_TYPE, $types );
		$this->assertSame(
			Mailer::CONTEXT_RSVP,
			$types[ Email::PROMOTION_TYPE ]['context'],
			'A promotion is about the attendee\'s own RSVP, so it should skip the opt-in.'
		);
		$this->assertArrayNotHasKey( 'users', $types[ Email::PROMOTION_TYPE ] );
		$this->assertArrayHasKey( Email::REMINDER_TYPE, $types );
		$this->assertSame(
			Mailer::CONTEXT_REMINDER,
			$types[ Email::REMINDER_TYPE ]['context'],
			'A reminder follows the reminder opt-in.'
		);
		$this->assertArrayNotHasKey( 'users', $types[ Email::REMINDER_TYPE ] );
	}

	/**
	 * Check that every user gets an event email only when "all" is picked.
	 *
	 * @covers ::get_event_email_users
	 *
	 * @return void
	 */
	public function test_get_event_email_users(): void {
		$instance = Email::get_instance();

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				$instance,
				'get_event_email_users',
				array( array( 'send' => array( 'all' => true ) ) )
			)
		);
		$this->assertNull(
			Utility::invoke_hidden_method(
				$instance,
				'get_event_email_users',
				array( array( 'send' => array( 'attending' => true ) ) )
			)
		);
	}

	/**
	 * Check that RSVPs from users are left out when every user already gets the email.
	 *
	 * @covers ::get_event_email_rsvps
	 * @covers ::get_rsvp_recipients
	 *
	 * @return void
	 */
	public function test_get_event_email_rsvps(): void {
		$instance = Email::get_instance();
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id  = $this->factory->user->create();
		$rsvp     = new Rsvp( $post_id );

		$rsvp->save( $user_id, 'attending' );
		$rsvp->save( 'guest@example.test', 'attending', 0, 0 );

		$emails = static fn( array $send ): array => wp_list_pluck(
			Utility::invoke_hidden_method(
				$instance,
				'get_event_email_rsvps',
				array(
					array(
						'post_id' => $post_id,
						'send'    => $send,
					),
				)
			),
			'email'
		);

		$attending = $emails( array( 'attending' => true ) );

		sort( $attending );

		$expected = array( get_userdata( $user_id )->user_email, 'guest@example.test' );

		sort( $expected );

		$this->assertSame( $expected, $attending );
		$this->assertSame(
			array( 'guest@example.test' ),
			$emails(
				array(
					'all'       => true,
					'attending' => true,
				)
			)
		);
	}

	/**
	 * Check that no RSVPs are looked up when no status was picked.
	 *
	 * Invoked directly because xdebug does not trace same-class helpers
	 * called by short delegation.
	 *
	 * @covers ::get_rsvp_recipients
	 * @covers ::recipients_of
	 *
	 * @return void
	 */
	public function test_get_rsvp_recipients_without_statuses(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Email::get_instance(),
				'get_rsvp_recipients',
				array( array( 'all' => true ), $post_id )
			)
		);
	}

	/**
	 * Check that rows the RSVP query returns that are not comments are skipped.
	 *
	 * Invoked directly because xdebug does not trace same-class helpers
	 * called by short delegation.
	 *
	 * @covers ::get_rsvp_recipients
	 * @covers ::recipients_of
	 *
	 * @return void
	 */
	public function test_get_rsvp_recipients_skips_non_comment_rows(): void {
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$injector = static function ( $comments, $query ) {
			if ( ! empty( $query->query_vars['comment__in'] ) ) {
				$comments[] = PHP_INT_MAX;
			}

			return $comments;
		};

		( new Rsvp( $post_id ) )->save( 'guest@example.test', 'attending', 0, 0 );
		add_filter( 'the_comments', $injector, 10, 2 );

		$recipients = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_rsvp_recipients',
			array( array( 'attending' => true ), $post_id )
		);

		remove_filter( 'the_comments', $injector, 10 );

		$this->assertSame( array( 'guest@example.test' ), wp_list_pluck( $recipients, 'email' ) );
	}

	/**
	 * Check that a queued event email is built from its payload.
	 *
	 * @covers ::compose_event_email
	 *
	 * @return void
	 */
	public function test_compose_event_email(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$email   = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_event_email',
			array(
				array(),
				array(
					'post_id' => $post_id,
					'message' => 'See you there.',
					'subject' => 'Reminder',
				),
			)
		);

		$this->assertSame( 'Reminder', $email['subject'] );
		$this->assertStringContainsString( 'See you there.', $email['body'] );
	}

	/**
	 * Future-event emails include the RSVP Now CTA.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_build_event_email_includes_rsvp_cta_for_future_event(): void {
		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = new Event( $event_id );
		$start    = new DateTime( 'now' );
		$end      = new DateTime( 'now' );

		$start->modify( '+1 day' );
		$end->modify( '+1 day +2 hours' );
		$event->save_datetimes(
			array(
				'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
			)
		);

		$captured_body = Utility::invoke_hidden_method(
			$instance,
			'build_event_email',
			array( $event_id, 'Upcoming reminder.', '' )
		)['body'];

		$this->assertStringContainsString(
			'RSVP Now',
			$captured_body,
			'Future-event email should include the RSVP Now CTA.'
		);
	}

	/**
	 * Past-event emails omit the RSVP Now CTA — registration is closed.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_build_event_email_omits_rsvp_cta_for_past_event(): void {
		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = new Event( $event_id );
		$start    = new DateTime( 'now' );
		$end      = new DateTime( 'now' );

		$start->modify( '-2 days' );
		$end->modify( '-2 days +2 hours' );
		$event->save_datetimes(
			array(
				'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
			)
		);

		$captured_body = Utility::invoke_hidden_method(
			$instance,
			'build_event_email',
			array( $event_id, 'Thanks for coming.', '' )
		)['body'];

		$this->assertNotEmpty( $captured_body, 'Past-event email body should still be sent.' );
		$this->assertStringContainsString(
			'Thanks for coming.',
			$captured_body,
			'Past-event email should still include the custom message.'
		);
		$this->assertStringNotContainsString(
			'RSVP Now',
			$captured_body,
			'Past-event email must not include the RSVP Now CTA.'
		);
	}

	/**
	 * Emails omit the RSVP Now CTA when RSVP is disabled for the event.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_build_event_email_omits_rsvp_cta_when_rsvp_disabled(): void {
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = new Event( $event_id );
		$start    = new DateTime( 'now' );
		$end      = new DateTime( 'now' );

		$start->modify( '+1 day' );
		$end->modify( '+1 day +2 hours' );
		$event->save_datetimes(
			array(
				'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
			)
		);
		update_post_meta( $event_id, 'gatherpress_enable_rsvp', '0' );

		$captured_body = Utility::invoke_hidden_method(
			$instance,
			'build_event_email',
			array( $event_id, 'Event update.', '' )
		)['body'];

		$this->assertNotEmpty( $captured_body, 'Email body should still be sent.' );
		$this->assertStringNotContainsString(
			'RSVP Now',
			$captured_body,
			'Email must not include the RSVP Now CTA when RSVP is disabled.'
		);
	}

	/**
	 * Direct-invoke coverage for `build_event_email`: a caller-supplied
	 * subject skips the default branch.
	 *
	 * Reflection-invoked because xdebug doesn't reliably trace lines inside
	 * same-class private helpers called from a closure.
	 *
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_build_event_email_keeps_supplied_subject(): void {
		$instance = Email::get_instance();
		$event_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Supplied Title',
			)
		);

		$email = Utility::invoke_hidden_method(
			$instance,
			'build_event_email',
			array( $event_id, 'Hello there.', 'Custom subject' )
		);

		$this->assertIsArray( $email );
		$this->assertSame( 'Custom subject', $email['subject'] );
		$this->assertStringContainsString( 'Hello there.', $email['body'] );
		$this->assertSame( array( 'Content-Type: text/html; charset=UTF-8' ), $email['headers'] );
	}

	/**
	 * Direct-invoke coverage for `build_event_email` — an empty subject falls
	 * back to the `📅 {title}` default built from the event title.
	 *
	 * @covers ::build_event_email
	 *
	 * @return void
	 */
	public function test_build_event_email_builds_default_subject_from_title(): void {
		$instance = Email::get_instance();
		$event_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Default Title Event',
			)
		);

		$email = Utility::invoke_hidden_method(
			$instance,
			'build_event_email',
			array( $event_id, '', '' )
		);

		$this->assertIsArray( $email );
		$this->assertStringContainsString( 'Default Title Event', $email['subject'] );
		$this->assertStringContainsString( '📅', $email['subject'] );
	}

	/**
	 * Direct-invoke coverage for `build_comment_recipient` (extracted from
	 * `get_recipients`) — happy path with a registered user pulls email and
	 * display name from the user record rather than the comment fields.
	 *
	 * Reflection-invoked because xdebug doesn't reliably trace lines inside
	 * same-class protected helpers called from a foreach in the parent.
	 *
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_build_comment_recipient_uses_user_data_when_user_id_present(): void {
		$instance = Email::get_instance();
		$user_id  = $this->factory->user->create(
			array(
				'user_email'   => 'user-recipient@example.test',
				'display_name' => 'User Recipient',
			)
		);

		$comment                       = new \stdClass();
		$comment->comment_ID           = 42;
		$comment->user_id              = $user_id;
		$comment->comment_author_email = 'comment-fallback@example.test';
		$comment->comment_author       = 'Comment Author';

		$recipient = Utility::invoke_hidden_method(
			$instance,
			'build_comment_recipient',
			array( new WP_Comment( $comment ) )
		);

		$this->assertIsArray( $recipient );
		$this->assertTrue( $recipient['is_user'] );
		$this->assertSame( $user_id, $recipient['user_id'] );
		$this->assertSame( 42, $recipient['comment_id'] );
		// User data wins over comment-author fields when user_id resolves.
		$this->assertSame( 'user-recipient@example.test', $recipient['email'] );
		$this->assertSame( 'User Recipient', $recipient['name'] );
		$this->assertSame( 'user', $recipient['provider'] );
	}

	/**
	 * Direct-invoke coverage for `build_comment_recipient` — anonymous-RSVP
	 * branch (no user_id) keeps the comment's own author email/name.
	 *
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_build_comment_recipient_falls_back_to_comment_fields(): void {
		$instance = Email::get_instance();

		$comment                       = new \stdClass();
		$comment->comment_ID           = 7;
		$comment->user_id              = 0;
		$comment->comment_author_email = 'anon@example.test';
		$comment->comment_author       = 'Anon';

		$recipient = Utility::invoke_hidden_method(
			$instance,
			'build_comment_recipient',
			array( new WP_Comment( $comment ) )
		);

		$this->assertIsArray( $recipient );
		$this->assertFalse( $recipient['is_user'] );
		$this->assertSame( 0, $recipient['user_id'] );
		$this->assertSame( 'anon@example.test', $recipient['email'] );
		$this->assertSame( 'Anon', $recipient['name'] );
		$this->assertSame( 'email', $recipient['provider'] );
	}

	/**
	 * Attendees without an account get the event's emails when their RSVP is anonymous too.
	 *
	 * @since TBD
	 *
	 * @covers ::get_recipients
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_recipients_include_an_anonymous_email_attendee(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$rsvp = new Rsvp( $event_id );
		$rsvp->save( 'open@example.test', 'attending' );
		$rsvp->save( 'hidden@example.test', 'attending', 1 );

		// Queued emails are sent without a user.
		wp_set_current_user( 0 );

		$recipients = Email::get_instance()->get_recipients(
			array(
				'all'           => false,
				'attending'     => true,
				'waiting_list'  => false,
				'not_attending' => false,
			),
			$event_id
		);

		$this->assertEqualsCanonicalizing(
			array( 'open@example.test', 'hidden@example.test' ),
			wp_list_pluck( $recipients, 'email' )
		);
	}

	/**
	 * Direct-invoke coverage for `build_comment_recipient`: keeps an RSVP
	 * without an email address whose provider reaches people another way.
	 *
	 * @since TBD
	 *
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_build_comment_recipient_keeps_provider_without_email(): void {
		$this->register_fediverse_provider();

		$comment_id = $this->save_fediverse_rsvp(
			$this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ),
			'https://social.example/users/remote',
			Status::ATTENDING
		);

		$recipient = Utility::invoke_hidden_method(
			Email::get_instance(),
			'build_comment_recipient',
			array( get_comment( $comment_id ) )
		);

		$this->assertSame( $comment_id, $recipient['comment_id'] );
		$this->assertSame( '', $recipient['email'] );
		$this->assertSame(
			'fediverse',
			$recipient['provider'],
			'The row is kept, and names the provider that reaches it.'
		);
	}

	/**
	 * Direct-invoke coverage for `recipient_key`: an address, lowercased, or else the RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::recipient_key
	 *
	 * @return void
	 */
	public function test_recipient_key(): void {
		$this->register_fediverse_provider();

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$remote  = $this->save_fediverse_rsvp( $post_id, 'https://social.example/users/ana', Status::ATTENDING );
		$invalid = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'jane@example',
			)
		);
		$key     = static function ( string $email, int $comment_id, string $provider = '' ): string {
			$row = array(
				'is_user'    => false,
				'user_id'    => 0,
				'comment_id' => $comment_id,
				'email'      => $email,
				'name'       => '',
				'provider'   => $provider,
			);

			return Utility::invoke_hidden_method( Email::get_instance(), 'recipient_key', array( $row ) );
		};

		$this->assertSame( 'jane@example.test', $key( 'Jane@Example.test', 3 ) );
		$this->assertSame(
			'fediverse:https://social.example/users/ana',
			$key( '', $remote, 'fediverse' ),
			'An attendee without an address is keyed by their provider and identity.'
		);
		$this->assertSame( '#3', $key( '', 3 ), 'A row naming no provider is keyed by its RSVP.' );
		$this->assertSame( '#999999', $key( '', 999999, 'fediverse' ), 'So is a row whose RSVP is gone.' );
		$this->assertSame(
			"#{$invalid}",
			$key( 'jane@example', $invalid, 'email' ),
			'And one whose identity is not valid.'
		);
	}

	/**
	 * An attendee without an email address, attending one occurrence, isn't sent the change message to not attending.
	 *
	 * @since TBD
	 *
	 * @covers ::every_occurrence_recipients
	 * @covers ::not_attending_any_occurrence
	 * @covers ::recipient_key
	 *
	 * @return void
	 */
	public function test_every_occurrence_recipients_tell_attendees_without_email_apart(): void {
		$this->register_fediverse_provider();

		$post_id = $this->create_weekly_event();
		$ana     = 'https://social.example/users/ana';

		$first = $this->save_fediverse_rsvp( $post_id, $ana, Status::ATTENDING, '20990105T190000' );
		$this->save_fediverse_rsvp( $post_id, $ana, Status::ATTENDING, '20990112T190000' );
		$this->save_fediverse_rsvp( $post_id, $ana, Status::NOT_ATTENDING, '20990119T190000' );
		$bo = $this->save_fediverse_rsvp(
			$post_id,
			'https://social.example/users/bo',
			Status::NOT_ATTENDING,
			'20990119T190000'
		);

		$this->assertSame(
			array( $first ),
			array_column(
				Email::get_instance()->every_occurrence_recipients( array( 'attending' => true ), $post_id ),
				'comment_id'
			),
			'One row for the attendee, however many occurrences they attend.'
		);

		$recipients = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_event_email_rsvps',
			array(
				array(
					'post_id'          => $post_id,
					'send'             => array( 'not_attending' => true ),
					'every_occurrence' => true,
				),
			)
		);

		$this->assertSame(
			array( $bo ),
			array_column( $recipients, 'comment_id' ),
			'Someone attending another occurrence is left out, and a different attendee is not merged with them.'
		);
	}

	/**
	 * Each mail type reaches an RSVP provider that has no email address, with its type and payload.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_email_rsvps
	 * @covers ::get_change_email_rsvps
	 * @covers ::get_promoted_attendee
	 * @covers ::get_reminder_attendees
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_each_mail_type_reaches_a_provider_without_email(): void {
		$provider   = $this->register_fediverse_provider();
		$post_id    = $this->create_online_event( 'Standup' );
		$comment_id = $this->save_fediverse_rsvp( $post_id, 'https://social.example/users/ana', Status::ATTENDING );
		$jobs       = array(
			Email::EVENT_TYPE     => array(
				'post_id' => $post_id,
				'send'    => array( 'attending' => true ),
				'message' => 'Bring snacks.',
				'subject' => '',
			),
			Email::CHANGE_TYPE    => array(
				'post_id' => $post_id,
				'send'    => array( 'attending' => true ),
			),
			Email::PROMOTION_TYPE => array(
				'post_id'    => $post_id,
				'comment_id' => $comment_id,
			),
			Email::REMINDER_TYPE  => array(
				'post_id' => $post_id,
				'start'   => (string) get_post_meta( $post_id, Scheduler::START_META_KEY, true ),
			),
		);

		foreach ( $jobs as $type => $payload ) {
			Mailer::get_instance()->process_job( $type, $payload );
		}

		$this->assertSame(
			array( 'event', 'waiting_list_promotion', 'event_reminder' ),
			array_map( static fn( Notification $notification ): string => $notification->type, $provider->calls ),
			'The provider skips the change, which it leaves to another channel.'
		);
		$this->assertSame( $jobs[ Email::EVENT_TYPE ], $provider->calls[0]->payload );
		$this->assertSame(
			array( $comment_id ),
			array_values( array_unique( array_column( array_column( $provider->calls, 'recipient' ), 'comment_id' ) ) )
		);
		$this->assertStringContainsString(
			'Bring snacks.',
			$provider->calls[0]->email()['body'],
			'The email is there if the provider wants it.'
		);
		$this->assertSame( array(), $this->sent, 'Nothing is emailed.' );
	}

	/**
	 * Register an RSVP provider that reaches people by URL, skips change emails, and records what it delivers.
	 *
	 * @since TBD
	 *
	 * @return Provider The provider. Its `$calls` property lists the notifications it delivered.
	 */
	private function register_fediverse_provider(): Provider {
		$provider = new class() extends Provider {

			/**
			 * Notifications delivered.
			 *
			 * @var Notification[]
			 */
			public array $calls = array();

			/**
			 * Provider slug.
			 *
			 * @return string
			 */
			public static function get_slug(): string {
				return 'fediverse';
			}

			/**
			 * Identity type.
			 *
			 * @return Identity_Type
			 */
			public static function get_identity_type(): Identity_Type {
				return Identity_Type::URL;
			}

			/**
			 * Label.
			 *
			 * @return string
			 */
			public static function get_label(): string {
				return 'Fediverse';
			}

			/**
			 * Reach everyone, except with change emails.
			 *
			 * @param Notification $notification The notification.
			 *
			 * @return bool
			 */
			public function handles_notification( Notification $notification ): bool {
				return Email::CHANGE_TYPE !== $notification->type;
			}

			/**
			 * Record the notification.
			 *
			 * @param Notification $notification The notification.
			 *
			 * @return bool
			 */
			public function notify( Notification $notification ): bool {
				$this->calls[] = $notification;

				return true;
			}
		};

		Provider_Registry::get_instance()->register( $provider );

		return $provider;
	}

	/**
	 * Save an RSVP from the fediverse provider, as a companion plugin would.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event.
	 * @param string      $actor         The actor URL.
	 * @param Status      $status        The answer.
	 * @param string|null $recurrence_id The occurrence of a repeating event, or null.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function save_fediverse_rsvp(
		int $post_id,
		string $actor,
		Status $status,
		?string $recurrence_id = null
	): int {
		$state = ( new Rsvp_Storage( $post_id, $recurrence_id ) )->save(
			new Intent(
				new Data( new Identity( Identity_Type::URL, $actor ), $status ),
				Provider_Registry::get_instance()->get( 'fediverse' )
			),
			null
		);

		return (int) $state->comment->comment_ID;
	}

	/**
	 * Direct-invoke coverage for `build_comment_recipient` — returns null
	 * for a comment whose provider can't be resolved: no provider term, no
	 * user, and no valid email to infer one from.
	 *
	 * @covers ::build_comment_recipient
	 *
	 * @return void
	 */
	public function test_build_comment_recipient_returns_null_without_provider(): void {
		$instance = Email::get_instance();

		$comment                       = new \stdClass();
		$comment->comment_ID           = 1;
		$comment->user_id              = 0;
		$comment->comment_author_email = '';
		$comment->comment_author       = 'No Email';

		$recipient = Utility::invoke_hidden_method(
			$instance,
			'build_comment_recipient',
			array( new WP_Comment( $comment ) )
		);

		$this->assertNull( $recipient );

		$comment->comment_author_email = 'jane@example';

		$this->assertNull(
			Utility::invoke_hidden_method( $instance, 'build_comment_recipient', array( new WP_Comment( $comment ) ) ),
			'A malformed address should be skipped too.'
		);
	}

	/**
	 * Coverage for send_emails method.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_email(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$post_id  = $this->mock->post(
			array( 'post_type' => 'post' )
		)->get()->ID;
		$user_id  = $this->mock->user()->get()->ID;
		$message  = 'Unit test.';
		$send     = array(
			'all'           => false,
			'attending'     => true,
			'waiting_list'  => false,
			'not_attending' => false,
		);

		$rsvp = new Rsvp( $event_id );
		$rsvp->save( $user_id, 'attending' );

		$this->assertFalse(
			$instance->send_emails( $post_id, $send, $message ),
			'Failed to assert false for sending email.'
		);
		$this->assertTrue(
			$instance->send_emails( $event_id, $send, $message ),
			'Failed to assert true for sending email.'
		);
	}

	/**
	 * Coverage for get_recipients method with no send options selected.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_with_no_send_options(): void {
		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$send = array(
			'all'           => false,
			'attending'     => false,
			'waiting_list'  => false,
			'not_attending' => false,
		);

		$recipients = $instance->get_recipients( $send, $event_id );

		$this->assertEmpty( $recipients, 'Failed to assert empty recipients when no send options are selected.' );
	}

	/**
	 * Coverage for get_recipients method with 'all' option for users only.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_with_all_users_only(): void {
		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Create WordPress users - 'all' gets ALL site users, not just those who RSVP'd.
		$user_1_id = $this->factory->user->create();
		$user_2_id = $this->factory->user->create();
		$user_3_id = $this->factory->user->create();

		$send = array(
			'all'           => true,
			'attending'     => false,
			'waiting_list'  => false,
			'not_attending' => false,
		);

		$recipients    = $instance->get_recipients( $send, $event_id );
		$recipient_ids = $this->get_recipient_user_ids( $recipients );

		// Should include all site users (including the 3 we created plus any existing users).
		$this->assertContains( $user_1_id, $recipient_ids, 'Failed to assert user 1 is included in all recipients.' );
		$this->assertContains( $user_2_id, $recipient_ids, 'Failed to assert user 2 is included in all recipients.' );
		$this->assertContains( $user_3_id, $recipient_ids, 'Failed to assert user 3 is included in all recipients.' );
		$this->assertGreaterThanOrEqual(
			3,
			count( $recipients ),
			'Failed to assert minimum recipient count for all users.'
		);
	}

	/**
	 * Coverage for get_recipients method with 'attending' status filter.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_with_attending_filter(): void {
		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$rsvp     = new Rsvp( $event_id );

		// Create users and save RSVPs using the RSVP system.
		$attending_user_id     = $this->factory->user->create();
		$not_attending_user_id = $this->factory->user->create();

		$rsvp->save( $attending_user_id, 'attending' );
		$rsvp->save( $not_attending_user_id, 'not_attending' );

		// Create anonymous attending RSVP.
		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		$rsvp->save( 'attendee@example.com', 'attending', 1 );

		$send = array(
			'all'           => false,
			'attending'     => true,
			'waiting_list'  => false,
			'not_attending' => false,
		);

		$recipients = $instance->get_recipients( $send, $event_id );

		$this->assertCount( 2, $recipients, 'Failed to assert correct count for attending recipients.' );

		// Check that we have both user and anonymous attending.
		$user_recipients      = array_filter(
			$recipients,
			static function ( $recipient ) {
				return $recipient['is_user'];
			}
		);
		$anonymous_recipients = array_filter(
			$recipients,
			static function ( $recipient ) {
				return ! $recipient['is_user'];
			}
		);

		$this->assertCount( 1, $user_recipients, 'Failed to assert one attending user recipient.' );
		$this->assertCount( 1, $anonymous_recipients, 'Failed to assert one attending anonymous recipient.' );

		$user_recipient      = reset( $user_recipients );
		$anonymous_recipient = reset( $anonymous_recipients );

		$this->assertEquals(
			$attending_user_id,
			$user_recipient['user_id'],
			'Failed to assert correct attending user ID.'
		);
		$this->assertEquals(
			'attendee@example.com',
			$anonymous_recipient['email'],
			'Failed to assert correct anonymous attendee email.'
		);
	}

	/**
	 * Coverage for get_recipients method with mixed user and non-user RSVPs.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_with_mixed_recipients(): void {
		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		// Force no attendance so responses remain on waiting list, as the capacity is read again under the RSVP lock.
		$full = static fn( $value, int $object_id, string $meta_key ) => $event_id === $object_id
			&& 'gatherpress_capacity' === $meta_key ? array( -1 ) : $value;

		add_filter( 'get_post_metadata', $full, 10, 3 );

		$rsvp = new Rsvp( $event_id );

		// Create user RSVP.
		$user_id = $this->factory->user->create(
			array(
				'user_email'   => 'user@example.com',
				'display_name' => 'User Name',
			)
		);
		$rsvp->save( $user_id, 'waiting_list' );

		// Create anonymous RSVP using wp_insert_comment for better control.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Anonymous Person',
				'comment_author_email' => 'anonymous@example.com',
				'comment_approved'     => 1,
				'user_id'              => 0,
			)
		);

		$rsvp->save( 'anonymous@example.com', 'waiting_list' );
		remove_filter( 'get_post_metadata', $full );

		$send = array(
			'all'           => false,
			'attending'     => false,
			'waiting_list'  => true,
			'not_attending' => false,
		);

		$recipients = $instance->get_recipients( $send, $event_id );

		$this->assertCount( 2, $recipients, 'Failed to assert correct count for mixed recipients.' );

		// Verify recipient structure for user.
		$user_recipient = array_filter(
			$recipients,
			static function ( $recipient ) {
				return $recipient['is_user'];
			}
		);
		$user_recipient = reset( $user_recipient );

		$this->assertTrue( $user_recipient['is_user'], 'Failed to assert user recipient is marked as user.' );
		$this->assertEquals( $user_id, $user_recipient['user_id'], 'Failed to assert correct user ID.' );
		$this->assertEquals( 'user@example.com', $user_recipient['email'], 'Failed to assert correct user email.' );
		$this->assertEquals( 'User Name', $user_recipient['name'], 'Failed to assert correct user name.' );

		// Verify recipient structure for anonymous.
		$anonymous_recipient = array_filter(
			$recipients,
			static function ( $recipient ) {
				return ! $recipient['is_user'];
			}
		);
		$anonymous_recipient = reset( $anonymous_recipient );

		$this->assertFalse(
			$anonymous_recipient['is_user'],
			'Failed to assert anonymous recipient is not marked as user.'
		);
		$this->assertEquals(
			0,
			$anonymous_recipient['user_id'],
			'Failed to assert anonymous recipient has zero user ID.'
		);
		$this->assertEquals( $comment_id, $anonymous_recipient['comment_id'], 'Failed to assert correct comment ID.' );
		$this->assertEquals(
			'anonymous@example.com',
			$anonymous_recipient['email'],
			'Failed to assert correct anonymous email.'
		);
		$this->assertEquals(
			'Anonymous Person',
			$anonymous_recipient['name'],
			'Failed to assert correct anonymous name.'
		);
	}

	/**
	 * Coverage for send_emails with non-event post.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_non_event_post(): void {
		$instance = Email::get_instance();
		$post_id  = $this->factory()->post->create();

		$result = $instance->send_emails( $post_id, array( 'all' => true ), '' );

		$this->assertFalse( $result );
	}

	/**
	 * Coverage for send_emails with a custom post type that declares RSVP support.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_custom_rsvp_post_type(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance  = Email::get_instance();
		$post_type = 'gp_rsvp_custom';

		register_post_type(
			$post_type,
			array(
				'public'   => true,
				'supports' => array( 'title', Event::SUPPORT, Rsvp::SUPPORT ),
			)
		);

		$post_id = $this->factory()->post->create( array( 'post_type' => $post_type ) );
		$user_id = $this->factory()->user->create();
		$rsvp    = new Rsvp( $post_id );
		$rsvp->save( $user_id, 'attending' );

		$result = $instance->send_emails( $post_id, array( 'attending' => true ), 'Test message' );

		unregister_post_type( $post_type );
		remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertTrue(
			$result,
			'Failed to assert that a post type with RSVP support can send event emails.'
		);
	}

	/**
	 * Test send_emails with user who opted out of event updates.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_opted_out_user(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id  = $this->factory->user->create();

		// User opts out of event updates.
		update_user_meta( $user_id, 'gatherpress_event_updates_opt_in', 0 );

		$rsvp = new Rsvp( $event_id );
		$rsvp->save( $user_id, 'attending' );

		$send = array(
			'attending' => true,
		);

		// Should still return true but skip the opted-out user.
		$result = $instance->send_emails( $event_id, $send, 'Test message' );
		$this->assertTrue( $result );

		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	/**
	 * Test send_emails with non-user RSVP who opted out.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_opted_out_non_user(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create anonymous RSVP.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Anonymous User',
				'comment_author_email' => 'anonymous@example.com',
				'comment_approved'     => 1,
				'user_id'              => 0,
			)
		);

		// Set RSVP status.
		wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );

		// Opt out of event updates.
		update_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', 0 );

		$send = array(
			'attending' => true,
		);

		// Should still return true but skip the opted-out RSVP.
		$result = $instance->send_emails( $event_id, $send, 'Test message' );
		$this->assertTrue( $result );

		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	/**
	 * Test send_emails with recipient who has no email.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_no_email(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create RSVP with no email.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'No Email User',
				'comment_author_email' => '', // Empty email.
				'comment_approved'     => 1,
				'user_id'              => 0,
			)
		);

		wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );

		$send = array(
			'attending' => true,
		);

		// Should return true but skip recipient with no email.
		$result = $instance->send_emails( $event_id, $send, 'Test message' );
		$this->assertTrue( $result );

		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	/**
	 * Test get_recipients skips RSVPs with empty email.
	 *
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_skips_empty_email(): void {
		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Create RSVP with empty email.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $event_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'No Email User',
				'comment_author_email' => '', // Empty email.
				'comment_approved'     => 1,
				'user_id'              => 0,
			)
		);

		wp_set_object_terms( $comment_id, 'attending', Status::TAXONOMY );

		$send = array(
			'attending' => true,
		);

		$recipients = $instance->get_recipients( $send, $event_id );

		// Should not include the RSVP with empty email.
		$this->assertEmpty( $recipients );
	}

	/**
	 * Test get_recipients skips rows the RSVP query returns that are not comments.
	 *
	 * @since 0.37.0
	 * @covers ::get_recipients
	 *
	 * @return void
	 */
	public function test_get_recipients_skips_non_comment_rows(): void {
		$instance = Email::get_instance();
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$rsvp     = new Rsvp( $event_id );

		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		$rsvp->save( 'attendee@example.com', 'attending', 1 );

		// Append an unresolvable row to the RSVP lookup so a non-comment entry
		// reaches the recipient loop.
		$injector = static function ( $comments, $query ) {
			if ( ! empty( $query->query_vars['comment__in'] ) ) {
				$comments[] = PHP_INT_MAX;
			}

			return $comments;
		};

		add_filter( 'the_comments', $injector, 10, 2 );

		$recipients = $instance->get_recipients( array( 'attending' => true ), $event_id );

		remove_filter( 'the_comments', $injector, 10 );

		$this->assertCount(
			1,
			$recipients,
			'Failed to assert the non-comment row was skipped.'
		);
		$this->assertSame(
			'attendee@example.com',
			$recipients[0]['email'],
			'Failed to assert the surviving recipient is the real RSVP.'
		);
	}

	/**
	 * Test send_emails with locale switching for user.
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_locale_switching(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Email::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id  = $this->factory->user->create();

		// Opt in to updates.
		update_user_meta( $user_id, 'gatherpress_event_updates_opt_in', 1 );

		$rsvp = new Rsvp( $event_id );
		$rsvp->save( $user_id, 'attending' );

		$send = array(
			'attending' => true,
		);

		// Should handle locale switching for user.
		$result = $instance->send_emails( $event_id, $send, 'Test message' );
		$this->assertTrue( $result );

		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	/**
	 * Tests send_emails with non-user RSVP that has opt-out.
	 *
	 * Covers: skip sending email when comment meta opt-in is '0'.
	 *
	 * @covers ::send_emails
	 */
	public function test_send_emails_skip_non_user_opt_out(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp = new Rsvp( $post_id );

		// Create non-user RSVP using email address.
		$email   = 'nonuser@example.com';
		$comment = $rsvp->save( $email, 'attending', 0, 0 );

		// Set opt-in to '0' (opted out).
		update_comment_meta( $comment['comment_id'], 'gatherpress_event_updates_opt_in', '0' );

		$send = array( 'attending' => true );

		// Mock wp_mail to track if it was called.
		$mail_called = false;
		add_filter(
			'pre_wp_mail',
			function () use ( &$mail_called ) {
				$mail_called = true;
				return true; // Prevent actual email sending.
			}
		);

		$result = $instance->send_emails( $post_id, $send, 'Test message' );
		$this->run_mail_jobs();

		$this->assertTrue( $result, 'send_emails should return true' );
		$this->assertFalse( $mail_called, 'wp_mail should not be called for opted-out non-user RSVP' );
	}

	/**
	 * `send_emails` honors a custom subject supplied by the caller (#827).
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_custom_subject(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Custom Subject Event',
			)
		);

		$rsvp  = new Rsvp( $post_id );
		$email = 'recipient@example.test';
		$rsvp->save( $email, 'attending', 0, 0 );

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $prev, $atts ) use ( &$captured ): bool {
				$captured = $atts;

				return (bool) $prev;
			},
			10,
			2
		);

		$result = $instance->send_emails(
			$post_id,
			array( 'attending' => true ),
			'Test message',
			'Reminder: doors at 7'
		);
		$this->run_mail_jobs();

		$this->assertTrue( $result, 'send_emails should return true.' );
		$this->assertSame(
			'Reminder: doors at 7',
			$captured['subject'],
			'Subject should match the supplied custom value.'
		);
		$this->assertStringNotContainsString(
			'Custom Subject Event',
			$captured['subject'],
			'Custom subject should bypass the default title template.'
		);
	}

	/**
	 * `send_emails` falls back to the default `📅 {title}` template when no subject is supplied (#827).
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_with_default_subject(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Default Subject Event',
			)
		);

		$rsvp  = new Rsvp( $post_id );
		$email = 'recipient@example.test';
		$rsvp->save( $email, 'attending', 0, 0 );

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $prev, $atts ) use ( &$captured ): bool {
				$captured = $atts;

				return (bool) $prev;
			},
			10,
			2
		);

		$instance->send_emails(
			$post_id,
			array( 'attending' => true ),
			'Test message'
		);
		$this->run_mail_jobs();

		$this->assertStringContainsString(
			'Default Subject Event',
			$captured['subject'],
			'Default subject should interpolate the event title.'
		);
		$this->assertStringContainsString(
			'📅',
			$captured['subject'],
			'Default subject should keep the calendar emoji prefix.'
		);
	}

	/**
	 * `gatherpress_email_subject` filter lets developers customize the default subject (#827).
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_subject_filter(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Filter Event',
			)
		);

		$rsvp = new Rsvp( $post_id );
		$rsvp->save( 'recipient@example.test', 'attending', 0, 0 );

		add_filter(
			'gatherpress_email_subject',
			static function ( string $subject ): string {
				return '[Community] ' . $subject;
			}
		);

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $prev, $atts ) use ( &$captured ): bool {
				$captured = $atts;

				return (bool) $prev;
			},
			10,
			2
		);

		$instance->send_emails(
			$post_id,
			array( 'attending' => true ),
			'Test message'
		);
		$this->run_mail_jobs();

		$this->assertStringStartsWith(
			'[Community] ',
			$captured['subject'],
			'Filter should prepend the community prefix to the default subject.'
		);
		$this->assertStringContainsString(
			'Filter Event',
			$captured['subject'],
			'Filter should preserve the upstream subject value.'
		);
	}

	/**
	 * `gatherpress_email_subject` filter applies to a custom subject too (#827).
	 *
	 * @covers ::send_emails
	 *
	 * @return void
	 */
	public function test_send_emails_subject_filter_with_custom_subject(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp = new Rsvp( $post_id );
		$rsvp->save( 'recipient@example.test', 'attending', 0, 0 );

		add_filter(
			'gatherpress_email_subject',
			static function ( string $subject ): string {
				return $subject . ' [verified]';
			}
		);

		$captured = array();
		add_filter(
			'pre_wp_mail',
			static function ( $prev, $atts ) use ( &$captured ): bool {
				$captured = $atts;

				return (bool) $prev;
			},
			10,
			2
		);

		$instance->send_emails(
			$post_id,
			array( 'attending' => true ),
			'Test message',
			'Custom subject'
		);
		$this->run_mail_jobs();

		$this->assertSame(
			'Custom subject [verified]',
			$captured['subject'],
			'Filter should apply to the supplied subject as well.'
		);
	}

	/**
	 * Tests send_emails with locale switching for user.
	 *
	 * Covers: restore_previous_locale when switched_locale is true.
	 *
	 * @covers ::send_emails
	 */
	public function test_send_emails_restore_locale(): void {
		$instance = Email::get_instance();

		$user_id = $this->factory->user->create(
			array(
				'user_email' => 'user@example.com',
			)
		);

		// Set user locale different from site locale.
		update_user_meta( $user_id, 'locale', 'de_DE' );

		// Enable opt-in.
		update_user_meta( $user_id, 'gatherpress_event_updates_opt_in', '1' );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp = new Rsvp( $post_id );

		// Create RSVP for the user.
		$rsvp->save( $user_id, 'attending' );

		$send = array( 'attending' => true );

		// Set a current user (as the editor sending the email).
		wp_set_current_user( $this->factory->user->create() );

		// Mock wp_mail.
		add_filter(
			'pre_wp_mail',
			function () {
				return true;
			}
		);

		$result = $instance->send_emails( $post_id, $send, 'Test message' );
		$this->run_mail_jobs();

		$this->assertTrue( $result, 'send_emails should return true' );
		// If this test runs without errors, restore_previous_locale was called correctly.
	}

	/**
	 * Tests get_recipients skipping RSVP with empty email.
	 *
	 * Covers: skip recipient when email is empty.
	 *
	 * @covers ::get_recipients
	 */
	public function test_get_recipients_skip_empty_email(): void {
		$instance = Email::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$rsvp = new Rsvp( $post_id );

		// Create RSVP with valid email first.
		$email   = 'test@example.com';
		$comment = $rsvp->save( $email, 'attending', 0, 0 );

		// Now remove the email to test the skip logic.
		wp_update_comment(
			array(
				'comment_ID'           => $comment['comment_id'],
				'comment_author_email' => '',
			)
		);

		$send = array( 'attending' => true );

		$recipients = $instance->get_recipients( $send, $post_id );

		$this->assertEmpty( $recipients, 'Recipients should be empty when email is empty' );
	}

	/**
	 * Create an event with one spot taken and one attendee on the waiting list.
	 *
	 * @param string $title Event title.
	 *
	 * @return array{id: int, attendee: int, waiter: int} The event and the two users.
	 */
	private function event_with_waiting_list( string $title ): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => $title,
			)
		);
		$attendee = $this->factory->user->create();
		$waiter   = $this->factory->user->create();

		update_post_meta( $event_id, 'gatherpress_capacity', 1 );
		( new Rsvp( $event_id ) )->save( $attendee, 'attending' );
		( new Rsvp( $event_id ) )->save( $waiter, 'attending' );

		return array(
			'id'       => $event_id,
			'attendee' => $attendee,
			'waiter'   => $waiter,
		);
	}

	/**
	 * Helper to get user IDs from recipients array for users only.
	 *
	 * @param array $recipients Array of recipient objects.
	 *
	 * @return array
	 */
	private function get_recipient_user_ids( array $recipients ): array {
		return array_map(
			static function ( $recipient ): int {
				return $recipient['user_id'];
			},
			array_filter(
				$recipients,
				static function ( $recipient ) {
					return $recipient['is_user'];
				}
			)
		);
	}

	/**
	 * A published event repeating every Monday at 19:00 UTC from 2099.
	 *
	 * @since TBD
	 *
	 * @return int The event post ID.
	 */
	private function create_weekly_event(): int {
		Occurrence_Link::get_instance()->maybe_install();

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Weekly meetup',
				'post_status' => 'draft',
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

		return $post_id;
	}

	/**
	 * A change message reaches the RSVPs of every occurrence of a repeating event, each person once.
	 *
	 * @since TBD
	 *
	 * @covers ::send_change_emails
	 * @covers ::get_change_email_rsvps
	 * @covers ::every_occurrence_recipients
	 *
	 * @return void
	 */
	public function test_change_emails_reach_every_occurrence(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'first@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'waiting_list', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'FIRST@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990119T190000' ) )->save( 'away@example.test', 'not_attending', 0, 0 );

		// Only the change message counts, not what the RSVPs sent or queued.
		$this->run_mail_jobs();
		$this->sent = array();
		$this->assertTrue(
			Email::get_instance()->send_change_emails(
				$post_id,
				array(
					'attending'     => true,
					'waiting_list'  => true,
					'not_attending' => false,
				),
				'The venue changed.',
				'Moved'
			)
		);
		$this->run_mail_jobs();

		$sent = array_column( $this->sent, 0 );

		sort( $sent );
		$this->assertSame(
			array( 'first@example.test', 'second@example.test' ),
			$sent,
			'Every occurrence, one email each however many occurrences, and not who is not attending.'
		);
	}

	/**
	 * The every-date recipients leave out occurrences that ended and occurrences the schedule dropped.
	 *
	 * @since TBD
	 *
	 * @covers ::every_occurrence_recipients
	 *
	 * @return void
	 */
	public function test_every_occurrence_recipients_skip_ended_and_removed_occurrences(): void {
		$post_id = $this->create_weekly_event();
		$event   = new Event( $post_id );

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'next@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'dropped@example.test', 'attending', 0, 0 );

		// The series moves its start back to 2020, so its first occurrence ended, and stops after 2099-01-05.
		$this->assertTrue(
			$event->rules()->replace(
				array(
					array(
						'starts_on' => '2020-01-06',
						'ends_on'   => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
				)
			)
		);
		( new Rsvp( $post_id, '20200106T190000' ) )->save( 'past@example.test', 'attending', 0, 0 );

		$recipients = Email::get_instance()->every_occurrence_recipients( array( 'attending' => true ), $post_id );

		$this->assertSame( array( 'next@example.test' ), array_column( $recipients, 'email' ) );
	}

	/**
	 * A change's message to not attending leaves out whoever is attending another occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_email_rsvps
	 * @covers ::not_attending_any_occurrence
	 * @covers ::every_occurrence_recipients
	 *
	 * @return void
	 */
	public function test_change_message_to_not_attending_skips_other_occurrences_attendees(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'both@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'both@example.test', 'not_attending', 0, 0 );
		( new Rsvp( $post_id, '20990119T190000' ) )->save( 'away@example.test', 'not_attending', 0, 0 );

		$recipients = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_event_email_rsvps',
			array(
				array(
					'post_id'          => $post_id,
					'send'             => array( 'not_attending' => true ),
					'every_occurrence' => true,
				),
			)
		);

		$this->assertSame( array( 'away@example.test' ), array_column( $recipients, 'email' ) );

		$one_off = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Rsvp( $one_off ) )->save( 'solo@example.test', 'attending', 0, 0 );
		$this->assertSame(
			array( 'solo@example.test' ),
			array_column(
				Email::get_instance()->every_occurrence_recipients( array( 'attending' => true ), $one_off ),
				'email'
			),
			"An event that doesn't repeat reads its own RSVPs."
		);
	}

	/**
	 * The email route sends a repeating event's RSVPs one occurrence, which it needs, and passes it on.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Rest_Api::email
	 * @covers \GatherPress\Core\Event\Rest_Api::email_recurrence_id_arg
	 * @covers \GatherPress\Core\Event\Rest_Api::email_occurrences_route
	 * @covers \GatherPress\Core\Event\Rest_Api::email_occurrences
	 * @covers ::compose_event_email
	 *
	 * @return void
	 */
	public function test_email_route_sends_one_occurrence(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'first@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$email = static function ( array $send, ?string $date ) use ( $post_id ) {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/email' );

			$request->set_body_params(
				array_filter(
					array(
						'post_id'       => $post_id,
						'message'       => 'Hello',
						'send'          => $send + array(
							'all'           => false,
							'attending'     => false,
							'waiting_list'  => false,
							'not_attending' => false,
						),
						'recurrence_id' => $date,
					)
				)
			);

			return rest_do_request( $request );
		};

		$refused = $email( array( 'attending' => true ), null );

		$this->assertSame( 400, $refused->get_status(), 'RSVPs without an occurrence.' );
		$this->assertSame( 'gatherpress_email_needs_occurrence', $refused->get_data()['code'] );

		$this->assertTrue(
			$email( array( 'all' => true ), null )->get_data()['success'],
			'Every member: no occurrence.'
		);
		$this->run_mail_jobs();

		$this->sent = array();
		$this->assertTrue( $email( array( 'attending' => true ), '20990112T190000' )->get_data()['success'] );
		$this->run_mail_jobs();

		$this->assertSame(
			array( 'second@example.test' ),
			array_column( $this->sent, 0 ),
			"That occurrence's attendee."
		);
		$this->assertStringContainsString( 'January 12, 2099', $this->sent[0][2] );
		$this->assertStringContainsString( 'RSVP Now', $this->sent[0][2] );

		// An occurrence the schedule no longer has, with RSVPs: offered, sendable, and with no RSVP button.
		$gone = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'gone@example.test', 'attending', 0, 0 );

		Occurrence_Link::get_instance()->link( $gone['comment_id'], $post_id, '20990113T190000' );

		$dates = new WP_REST_Request( 'GET', '/gatherpress/v1/event/email-occurrences' );

		$dates->set_query_params( array( 'post_id' => $post_id ) );
		$this->assertSame(
			array( '20990105T190000', '20990112T190000', '20990113T190000' ),
			array_column( rest_do_request( $dates )->get_data(), 'value' ),
			'The occurrences with RSVPs, in order.'
		);

		$this->sent = array();
		$this->assertTrue( $email( array( 'attending' => true ), '20990113T190000' )->get_data()['success'] );
		$this->run_mail_jobs();

		$this->assertSame( array( 'gone@example.test' ), array_column( $this->sent, 0 ) );
		$this->assertStringContainsString( 'January 13, 2099', $this->sent[0][2] );
		$this->assertStringNotContainsString( 'RSVP Now', $this->sent[0][2], 'It takes no RSVPs.' );

		$this->assertSame(
			400,
			$email( array( 'attending' => true ), '20990120T190000' )->get_status(),
			'An occurrence with no RSVPs.'
		);

		// A one-off event has no occurrences to offer, and a post that isn't an event is refused.
		$one_off = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page    = $this->factory->post->create( array( 'post_type' => 'page' ) );

		$dates->set_query_params( array( 'post_id' => $one_off ) );
		$this->assertSame( array(), rest_do_request( $dates )->get_data(), 'A one-off event.' );
		$dates->set_query_params( array( 'post_id' => $page ) );
		$this->assertSame( 400, rest_do_request( $dates )->get_status(), 'Not an event.' );
		$dates->set_query_params( array( 'post_id' => $post_id ) );

		// Someone who can't edit the event learns nothing about its occurrences.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( $dates )->get_status() );
		$this->assertSame(
			403,
			$email( array( 'attending' => true ), '20990120T190000' )->get_status(),
			'Refused for permission, whatever the occurrence.'
		);
	}

	/**
	 * An email to a repeating event's attendees reaches one occurrence's, showing the occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::send_emails
	 * @covers ::get_event_email_rsvps
	 * @covers ::get_rsvp_recipients
	 * @covers ::rsvp_comment_ids
	 * @covers ::compose_event_email
	 * @covers ::build_event_email
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::with_occurrence
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrence_for
	 * @covers ::occurrence_of
	 *
	 * @return void
	 */
	public function test_event_email_per_occurrence(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'both@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'both@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );

		Email::get_instance()->send_emails( $post_id, array( 'attending' => true ), 'Hello', '', '20990112T190000' );
		$this->run_mail_jobs();

		$to = array_column( $this->sent, 0 );
		sort( $to );

		$this->assertSame( array( 'both@example.test', 'second@example.test' ), $to, "The occurrence's attendees." );
		$this->assertStringContainsString( 'January 12, 2099', $this->sent[0][2], 'Showing that occurrence.' );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'The occurrence shown is put back.' );

		$this->sent = array();
		Email::get_instance()->send_emails( $post_id, array( 'attending' => true ), 'Hello' );
		$this->run_mail_jobs();

		$to = array_column( $this->sent, 0 );
		sort( $to );

		// The editor's dialog sends an occurrence. Called without one, the email is for the occurrence Rsvp reads, the
		// first.
		$this->assertSame( array( 'both@example.test' ), $to, "The first occurrence's attendee only." );
		$this->assertStringContainsString( 'January 5, 2099', $this->sent[0][2] );
	}

	/**
	 * A reminder queued without an occurrence, before occurrences were kept, reaches the first occurrence's attendees
	 * only.
	 *
	 * @since TBD
	 *
	 * @covers ::get_reminder_attendees
	 * @covers ::reminder_occurrence
	 * @covers ::compose_reminder_email
	 *
	 * @return void
	 */
	public function test_reminder_without_an_occurrence_is_the_first_occurrences(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990105T190000' ) )->save( 'first@example.test', 'attending', 0, 0 );
		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );
		update_post_meta( $post_id, Scheduler::START_META_KEY, '2099-01-05 19:00:00' );

		$reached = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_reminder_attendees',
			array(
				array(
					'post_id' => $post_id,
					'start'   => '2099-01-05 19:00:00',
				),
			)
		);

		$this->assertSame( array( 'first@example.test' ), array_column( $reached, 'email' ) );

		// Composed for the first occurrence too, even while another occurrence is shown.
		Occurrence_Link::get_instance()->show( $post_id, '20990112T190000' );

		$email = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_reminder_email',
			array(
				$reached[0],
				array(
					'post_id' => $post_id,
					'start'   => '2099-01-05 19:00:00',
				),
			)
		);

		Current_Occurrence::get_instance()->clear( $post_id );

		$this->assertStringContainsString( 'January 5, 2099', $email['body'] );
		$this->assertStringNotContainsString( 'January 12, 2099', $email['body'] );
		$this->assertStringContainsString(
			'20990105T190000',
			$email['body'],
			"Its RSVP link is the first occurrence's."
		);

		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' ) ),
			'canceled'
		);

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Email::get_instance(),
				'get_reminder_attendees',
				array(
					array(
						'post_id' => $post_id,
						'start'   => '2099-01-05 19:00:00',
					),
				)
			),
			'The first occurrence is canceled on its own.'
		);

		// The other way around: the event canceled, and this occurrence kept.
		( new Event_Status( $post_id ) )->set( 'canceled' );
		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' ) ),
			'scheduled'
		);

		$this->assertCount(
			1,
			Utility::invoke_hidden_method(
				Email::get_instance(),
				'get_reminder_attendees',
				array(
					array(
						'post_id'       => $post_id,
						'start'         => '2099-01-05 19:00:00',
						'recurrence_id' => '20990105T190000',
					),
				)
			),
			'An occurrence that goes ahead is reminded.'
		);
	}

	/**
	 * An email to an occurrence the schedule no longer has reaches its RSVPs with the statuses asked for, and shows it.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp_comment_ids
	 * @covers ::linked_comment_ids
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrence_for
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::with_occurrence
	 *
	 * @return void
	 */
	public function test_email_reaches_a_removed_occurrences_rsvps(): void {
		$post_id = $this->create_weekly_event();
		$link    = Occurrence_Link::get_instance();
		$kept    = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'kept@example.test', 'attending', 0, 0 );
		$moved   = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'moved@example.test', 'attending', 0, 0 );
		$away    = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'away@example.test', 'not_attending', 0, 0 );

		// Two RSVPs whose occurrence has since gone from the schedule.
		$link->link( $moved['comment_id'], $post_id, '20990113T190000' );
		$link->link( $away['comment_id'], $post_id, '20990113T190000' );

		Email::get_instance()->send_emails( $post_id, array( 'attending' => true ), 'Hello', '', '20990113T190000' );
		$this->run_mail_jobs();

		$this->assertSame(
			array( 'moved@example.test' ),
			array_column( $this->sent, 0 ),
			"That occurrence's attendee."
		);
		$this->assertStringContainsString( 'January 13, 2099', $this->sent[0][2], 'Showing that occurrence.' );
		$this->assertStringNotContainsString( 'January 5, 2099', $this->sent[0][2] );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Email::get_instance(),
				'rsvp_comment_ids',
				array( array(), $post_id, '20990113T190000' )
			),
			'No statuses asked for.'
		);
		$this->assertNotEmpty( $kept['comment_id'] );
	}

	/**
	 * An email queued for an occurrence before a schedule change moved it reaches that occurrence's attendees.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp_comment_ids
	 *
	 * @return void
	 */
	public function test_email_follows_a_carried_occurrence(): void {
		$post_id = $this->create_weekly_event();
		$saved   = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'moved@example.test', 'attending', 0, 0 );

		( new Event( $post_id ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertSame(
			array( (int) $saved['comment_id'] ),
			Utility::invoke_hidden_method(
				Email::get_instance(),
				'rsvp_comment_ids',
				array( array( 'attending' => true ), $post_id, '20990112T190000' )
			)
		);
	}

	/**
	 * A reminder queued before a timezone change, which keeps the start but changes the occurrence's ID, still reaches
	 * it.
	 *
	 * @since TBD
	 *
	 * @covers ::get_reminder_attendees
	 * @covers ::occurrence_start
	 *
	 * @return void
	 */
	public function test_reminder_follows_a_timezone_change(): void {
		$post_id = $this->create_weekly_event();

		( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );

		// 14:00 in New York in January is 19:00 UTC.
		( new Event( $post_id ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '14:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 60,
				),
			)
		);

		$reached = Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_reminder_attendees',
			array(
				array(
					'post_id'       => $post_id,
					'start'         => '2099-01-12 19:00:00',
					'recurrence_id' => '20990112T190000',
				),
			)
		);

		$this->assertSame( array( 'second@example.test' ), array_column( $reached, 'email' ) );
	}

	/**
	 * Promotion and reminder emails for an occurrence reach that occurrence's attendee and check its start.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_promotion_email
	 * @covers ::get_promoted_attendee
	 * @covers ::promoted_occurrence
	 * @covers ::get_reminder_attendees
	 * @covers ::occurrence_start
	 *
	 * @return void
	 */
	public function test_promotion_and_reminder_per_occurrence(): void {
		$post_id = $this->create_weekly_event();
		$saved   = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );
		$state   = ( new Rsvp( $post_id, '20990112T190000' ) )->find( 'second@example.test' );

		Settings::get_instance()->set( 'enable_waiting_list_emails', true );
		Email::get_instance()->queue_promotion_email( $post_id, $state );
		$this->run_mail_jobs();

		$this->assertSame( array( 'second@example.test' ), array_column( $this->sent, 0 ) );
		$this->assertStringContainsString( 'January 12, 2099', $this->sent[0][2] );

		$attendees = static fn( string $start, string $date ): array => Utility::invoke_hidden_method(
			Email::get_instance(),
			'get_reminder_attendees',
			array(
				array(
					'post_id'       => $post_id,
					'start'         => $start,
					'recurrence_id' => $date,
				),
			)
		);

		$reached = array_column( $attendees( '2099-01-12 19:00:00', '20990112T190000' ), 'email' );

		$this->assertSame( array( 'second@example.test' ), $reached );
		$this->assertSame(
			array(),
			$attendees( '2099-01-12 20:00:00', '20990112T190000' ),
			'A moved occurrence: nobody.'
		);
		$this->assertSame(
			array(),
			$attendees( '2099-01-13 19:00:00', '20990113T190000' ),
			'Not its occurrence: nobody.'
		);

		// An occurrence canceled after its reminder was queued.
		$canceled = static fn( mixed $occurrence, int $id, string $wanted ): mixed => '20990112T190000' === $wanted
			? new Occurrence(
				$id,
				$wanted,
				$occurrence->start,
				$occurrence->end,
				false,
				Event_Status::STATUS_CANCELED
			)
			: $occurrence;

		add_filter( 'gatherpress_event_occurrence_by_recurrence_id', $canceled, 20, 3 );
		$this->assertSame( array(), $attendees( '2099-01-12 19:00:00', '20990112T190000' ), 'Canceled: nobody.' );
		remove_filter( 'gatherpress_event_occurrence_by_recurrence_id', $canceled, 20 );
		$this->assertSame( (int) $saved['comment_id'], (int) $state->comment->comment_ID );
	}

	/**
	 * A payload names an occurrence only for a repeating event's email.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrence_payload
	 * @covers ::occurrence_of
	 *
	 * @return void
	 */
	public function test_occurrence_payload(): void {
		$email = Email::get_instance();

		$this->assertSame( array(), Utility::invoke_hidden_method( $email, 'occurrence_payload', array( null ) ) );
		$this->assertSame(
			array( 'recurrence_id' => '20990112T190000' ),
			Utility::invoke_hidden_method( $email, 'occurrence_payload', array( '20990112T190000' ) )
		);
		$payload = array( 'recurrence_id' => '' );

		$this->assertNull( Utility::invoke_hidden_method( $email, 'occurrence_of', array( $payload ) ) );
	}
}
