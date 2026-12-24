<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Schedule_Notifier.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Change;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Schedule_Notifier.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Schedule_Notifier
 */
class Test_Schedule_Notifier extends Base {

	/**
	 * Emails sent, as `wp_mail()` got them.
	 *
	 * @since TBD
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $sent = array();

	/**
	 * Collect emails rather than send them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		// An occurrence past the horizon takes no RSVPs.
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();

		$this->sent = array();

		add_filter(
			'pre_wp_mail',
			function ( $check, array $mail ): bool {
				$this->sent[] = $mail;

				return true;
			},
			10,
			2
		);
	}

	/**
	 * Put the setting back.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Settings::get_instance()->set( Schedule_Notifier::SETTING, true );

		parent::tear_down();
	}

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Schedule_Notifier::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_rules_written',
					'priority' => 9,
					'callback' => array( $instance, 'record' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'transition_post_status',
					'priority' => 10,
					'callback' => array( $instance, 'resume' ),
				),
				array(
					'type'     => 'action',
					'name'     => Schedule_Notifier::JOB_HOOK,
					'priority' => 10,
					'callback' => array( $instance, 'notify' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'gatherpress_email_completed',
					'priority' => 10,
					'callback' => array( $instance, 'forget_sent' ),
				),
			),
			$instance
		);
	}

	/**
	 * Each attendee of a moved occurrence gets their own old and new date, and nobody else gets anything.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::occurrences_of
	 * @covers ::changed
	 * @covers ::notify
	 * @covers ::compare
	 * @covers ::moment
	 * @covers ::label
	 * @covers ::attending
	 * @covers ::with_meta
	 * @covers ::moved_in
	 * @covers ::recipients
	 * @covers ::people
	 * @covers ::compose
	 * @covers ::describe
	 * @covers ::forget_sent
	 * @covers ::schedule
	 * @covers \GatherPress\Core\Event\Email::recipients_of
	 * @covers \GatherPress\Core\Event\Email::build_event_email
	 *
	 * @return void
	 */
	public function test_moved_dates(): void {
		$post_id = $this->series();
		$ids     = array(
			$this->rsvp( $post_id, '20990119T190000', 'moved@example.test' ),
			$this->rsvp( $post_id, '20990126T190000', 'later@example.test' ),
		);

		$this->rsvp( $post_id, '20990112T190000', 'before@example.test' );
		$this->rsvp( $post_id, '20990119T190000', 'declined@example.test', 'not_attending' );
		$this->change( $post_id, '2099-01-19', array( 'starts_on' => '2099-01-22' ) );

		$this->assertSame( array(), $this->sent, 'Nothing is sent by the save itself.' );
		$this->assertEqualsWithDelta(
			time() + Schedule_Notifier::DELAY,
			wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ),
			5
		);

		$this->deliver( $post_id );

		$this->assertSame( array( 'moved@example.test', 'later@example.test' ), $this->recipients() );

		$body = $this->sent[0]['message'];

		$this->assertStringContainsString( 'New date for your RSVP to Weekly meetup', $this->sent[0]['subject'] );
		$this->assertStringContainsString( 'January 19, 2099 7:00 pm moved to January 22, 2099 7:00 pm.', $body );
		$this->assertStringContainsString( 'your RSVP moved with it', $body );
		$this->assertStringContainsString( 'Date: ', $body, 'With one new date, the email shows it.' );
		$this->assertStringContainsString( 'View or change your RSVP', $body );
		$this->assertStringContainsString( 'January 26, 2099 7:00 pm moved to', $this->sent[1]['message'] );
		$this->assertStringNotContainsString( 'January 19', $this->sent[1]['message'] );

		foreach ( $ids as $id ) {
			$this->assertSame( '', get_comment_meta( $id, Schedule_Notifier::HEARD_META_KEY, true ) );
			$this->assertSame( '', get_comment_meta( $id, Schedule_Notifier::MOVED_META_KEY, true ) );
		}
	}

	/**
	 * Attendees and the waiting list of a removed occurrence are told so, without another date shown as theirs.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::compose
	 * @covers ::describe
	 *
	 * @return void
	 */
	public function test_removed_dates(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );
		$this->rsvp( $post_id, '20990126T190000', 'going@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'waiting@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );

		$this->assertSame( array( 'going@example.test', 'waiting@example.test' ), $this->recipients() );

		$mail = $this->sent[0];

		$this->assertStringContainsString( 'Your date for Weekly meetup was removed', $mail['subject'] );
		$this->assertStringContainsString( 'January 26, 2099 7:00 pm is no longer on the schedule.', $mail['message'] );
		$this->assertStringContainsString( 'View the event', $mail['message'] );
		$this->assertStringNotContainsString( 'Date: ', $mail['message'], 'The next date isn\'t theirs.' );
	}

	/**
	 * Someone with several affected RSVPs gets one email that lists them all, in order.
	 *
	 * @since TBD
	 *
	 * @covers ::people
	 * @covers ::compose
	 *
	 * @return void
	 */
	public function test_one_email_for_several_dates(): void {
		$post_id = $this->series( array( 'ends_on' => '2099-02-02' ) );

		// Out of order, and the last date is removed while the others move.
		$this->rsvp( $post_id, '20990202T190000', 'keen@example.test' );
		$this->rsvp( $post_id, '20990119T190000', 'keen@example.test' );
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-20',
				'ends_on'   => '2099-01-27',
			)
		);
		$this->deliver( $post_id );

		$this->assertSame( array( 'keen@example.test' ), $this->recipients() );

		$body = $this->sent[0]['message'];

		$this->assertMatchesRegularExpression(
			'/January 19, 2099 7:00 pm moved to January 20, 2099 7:00 pm\..*'
				. 'February 2, 2099 7:00 pm is no longer on the schedule\./s',
			$body
		);
		$this->assertStringNotContainsString( 'Date: ', $body );
		$this->assertStringContainsString( 'View the event', $body );
	}

	/**
	 * Two quick changes give one email, from the first date to the last.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::schedule
	 *
	 * @return void
	 */
	public function test_quick_changes_share_an_email(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-07' ) );
		$this->deliver( $post_id );

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'January 19, 2099 7:00 pm moved to January 21, 2099 7:00 pm.',
			$this->sent[0]['message']
		);
	}

	/**
	 * A change that's put back before the email goes out sends nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_change_put_back_sends_nothing(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );

		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->assertNotSame( '', get_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, true ) );

		$this->replace( $post_id, array() );
		$this->deliver( $post_id );

		$this->assertSame( array(), $this->sent );
		$this->assertSame( '', get_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, true ) );
	}

	/**
	 * A timezone change keeps an occurrence's ID but moves its moment, and an RSVP without a row is the first one's.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_of
	 * @covers ::changed
	 *
	 * @return void
	 */
	public function test_timezone_change_of_an_unlinked_rsvp(): void {
		global $wpdb;

		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990105T190000', 'one@example.test' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As before the event repeated.
		$wpdb->delete( Occurrence_Link::table(), array( 'comment_id' => $comment_id ) );

		$this->replace( $post_id, array( 'timezone' => 'America/New_York' ) );
		$this->deliver( $post_id );

		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
		$this->assertStringContainsString(
			'January 5, 2099 7:00 pm UTC moved to January 5, 2099 7:00 pm EST.',
			$this->sent[0]['message']
		);
	}

	/**
	 * Changes that move nobody record nothing, and neither do those the notifier has no part in.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::is_enabled
	 * @covers ::occurrences_of
	 *
	 * @return void
	 */
	public function test_record_leaves_the_rest_alone(): void {
		$post_id  = $this->series();
		$notifier = Schedule_Notifier::get_instance();
		$previous = ( new Event( $post_id ) )->rules()->all();
		$error    = new WP_Error( 'no', 'No.' );

		$this->assertFalse( $notifier->record( false, $post_id, $previous ) );
		$this->assertSame( $error, $notifier->record( $error, $post_id, $previous ) );
		$this->assertTrue( $notifier->record( true, $post_id, array() ), 'It didn\'t repeat before.' );
		$this->assertTrue( $notifier->record( true, $post_id, $previous ), 'Without RSVPs.' );

		$this->rsvp( $post_id, '20990105T190000', 'one@example.test' );
		$this->change( $post_id, '2099-01-19', array( 'starts_on' => '2099-01-22' ) );
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ), 'Not their date.' );

		Settings::get_instance()->set( Schedule_Notifier::SETTING, false );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ), 'Turned off.' );
	}

	/**
	 * An occurrence that ended or was canceled on its own isn't recorded, nor one the schedule didn't have.
	 *
	 * Checked before the write moves the canceled occurrence's own status with it, as `record()` is.
	 *
	 * @since TBD
	 *
	 * @covers ::changed
	 *
	 * @return void
	 */
	public function test_changed_leaves_out_ended_and_canceled(): void {
		$post_id  = $this->series( array( 'starts_on' => '2020-01-06' ) );
		$override = get_post( Overrides::get_instance()->save( $post_id, '20990119T190000' ) );
		$changed  = null;
		$listen   = static function ( mixed $carried, int $id, array $previous ) use ( &$changed ): mixed {
			$changed = Utility::invoke_hidden_method(
				Schedule_Notifier::get_instance(),
				'changed',
				array(
					$id,
					$previous,
					array( '20200106T190000', '20990112T190000', '20990119T190000', '20990120T190000' ),
				)
			);

			return $carried;
		};

		$this->assertTrue( Occurrence_Status::set( $override, Status::STATUS_CANCELED ) );

		add_filter( 'gatherpress_event_rules_written', $listen, 9, 3 );
		$this->change( $post_id, '2099-01-01', array( 'starts_on' => '2099-01-08' ) );
		remove_filter( 'gatherpress_event_rules_written', $listen, 9 );

		$this->assertSame( array( '20990112T190000' ), array_keys( $changed ) );
		$this->assertSame( 'UTC', $changed['20990112T190000']['timezone'] );
		$this->assertFalse( $changed['20990112T190000']['all_day'] );
	}

	/**
	 * A timed occurrence names its timezone when asked, and an all-day one never does.
	 *
	 * @since TBD
	 *
	 * @covers ::label
	 *
	 * @return void
	 */
	public function test_label(): void {
		$moment = array(
			'id'       => '20990105T190000',
			'start'    => (int) strtotime( '2099-01-05 19:00:00 UTC' ),
			'end'      => (int) strtotime( '2099-01-05 20:00:00 UTC' ),
			'timezone' => 'UTC',
			'all_day'  => false,
		);
		$label  = static fn( array $moment, bool $zoned ): string => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			'label',
			array( 1, $moment, $zoned )
		);

		$this->assertSame( 'January 5, 2099 7:00 pm', $label( $moment, false ) );
		$this->assertSame( 'January 5, 2099 7:00 pm UTC', $label( $moment, true ) );
		$this->assertSame( 'January 5, 2099', $label( array( 'all_day' => true ) + $moment, true ) );
	}

	/**
	 * What there is to tell about an RSVP, called directly, since xdebug misses it when `notify()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_compare(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$heard      = array(
			'id'       => '20990118T190000',
			'start'    => (int) strtotime( '2099-01-18 19:00:00 UTC' ),
			'end'      => (int) strtotime( '2099-01-18 20:00:00 UTC' ),
			'timezone' => 'UTC',
			'all_day'  => false,
		);
		$compare    = static fn( array $changes = array() ): ?array => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			'compare',
			array( $post_id, $comment_id, array_merge( $heard, $changes ) )
		);

		$this->assertSame( '20990119T190000', $compare()['to']['id'] );
		$this->assertNull( $compare( array( 'start' => $heard['start'] + DAY_IN_SECONDS ) ), 'It\'s back.' );
		$this->assertNull( $compare( array( 'end' => 1 ) ), 'It ended.' );

		( new Status( $post_id ) )->set( Status::STATUS_CANCELED );

		$this->assertNull( $compare(), 'Its new date is canceled.' );
	}

	/**
	 * An event taken back to draft tells nobody until it's published again.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::notifies
	 * @covers ::resume
	 *
	 * @return void
	 */
	public function test_draft_waits_until_published(): void {
		$post_id = $this->series();
		$status  = static fn( string $status ): int => wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$status( 'draft' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->assertFalse( Schedule_Notifier::get_instance()->notifies( $post_id ) );

		$this->deliver( $post_id );
		$this->assertSame( array(), $this->sent );
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );

		$status( 'publish' );
		$this->assertTrue( Schedule_Notifier::get_instance()->notifies( $post_id ) );
		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
	}

	/**
	 * Someone who cancels before the email goes out, or whose event is canceled, gets nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::people
	 *
	 * @return void
	 */
	public function test_canceled_since(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->rsvp( $post_id, '20990120T190000', 'one@example.test', 'not_attending' );
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->sent, 'They canceled.' );

		$this->rsvp( $post_id, '20990120T190000', 'two@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-07' ) );
		( new Status( $post_id ) )->set( Status::STATUS_CANCELED );
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->sent, 'The event was canceled.' );
	}

	/**
	 * Only this class's finished email drops what it said.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_sent
	 * @covers ::moved_in
	 * @covers ::people
	 *
	 * @return void
	 */
	public function test_forget_sent(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$notifier   = Schedule_Notifier::get_instance();
		$payload    = array(
			'post_id' => $post_id,
			'job'     => 'this',
		);
		$kept       = static fn(): bool => metadata_exists( 'comment', $comment_id, Schedule_Notifier::MOVED_META_KEY );

		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, array( 'job' => 'this' ) );

		$notifier->forget_sent( 'event', $payload );
		$this->assertTrue( $kept(), 'Another kind of email.' );

		$notifier->forget_sent( Schedule_Notifier::MAIL_TYPE, array( 'job' => 'other' ) + $payload );
		$this->assertTrue( $kept(), 'Another email of this kind.' );

		$notifier->forget_sent( Schedule_Notifier::MAIL_TYPE, $payload );
		$this->assertFalse( $kept() );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $notifier, 'people', array( $payload ) ),
			'A batch that runs again has nobody left to email.'
		);
	}

	/**
	 * The notice that offers to tell attendees leaves out dates this email covers, unless it's turned off.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Change::store
	 * @covers \GatherPress\Core\Event\Logistics::from_post
	 *
	 * @return void
	 */
	public function test_notice_leaves_out_emailed_dates(): void {
		$move = function ( int $post_id, array $changes ): ?array {
			$change = Change::get_instance();

			$change->finish();
			$change->snapshot_before_update( $post_id );
			$this->replace( $post_id, $changes );
			$change->finish();

			return $change->get( $post_id )?->keys;
		};

		$this->assertNull( $move( $this->series(), array( 'starts_on' => '2099-01-06' ) ), 'The email covers it.' );
		$this->assertSame(
			array( 'datetime_end' ),
			$move( $this->series(), array( 'duration' => 90 ) ),
			'Only a longer event, which moves nobody\'s date.'
		);

		Settings::get_instance()->set( Schedule_Notifier::SETTING, false );
		$this->assertSame(
			array( 'datetime_start', 'datetime_end' ),
			$move( $this->series(), array( 'starts_on' => '2099-01-06' ) )
		);
	}

	/**
	 * A published weekly event on Mondays at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields of the rule to change.
	 *
	 * @return int The post ID.
	 */
	private function series( array $changes = array() ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Weekly meetup',
				'post_status' => 'draft',
			)
		);

		$this->replace( $post_id, $changes );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * A rule row.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function row( array $changes = array() ): array {
		return array_merge(
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
			$changes
		);
	}

	/**
	 * Replace an event's whole schedule.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $changes Fields of the rule to change.
	 *
	 * @return void
	 */
	private function replace( int $post_id, array $changes ): void {
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $this->row( $changes ) ) ) );
	}

	/**
	 * Change an event's schedule from a date on.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param string               $from    The change date.
	 * @param array<string, mixed> $changes Fields of the new rule.
	 *
	 * @return void
	 */
	private function change( int $post_id, string $from, array $changes ): void {
		$this->assertTrue(
			( new Event( $post_id ) )->rules()->change_from( $from, array( $this->row( $changes ) ) )
		);
	}

	/**
	 * RSVP to an occurrence without an account.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence.
	 * @param string $email         The attendee's email address.
	 * @param string $status        The response.
	 *
	 * @return int The comment ID.
	 */
	private function rsvp( int $post_id, string $recurrence_id, string $email, string $status = 'attending' ): int {
		$saved = ( new Rsvp( $post_id, $recurrence_id ) )->save( $email, $status );

		$this->assertGreaterThan( 0, $saved['comment_id'] );

		return (int) $saved['comment_id'];
	}

	/**
	 * Run the comparison and the mail job it queues, if any, as cron would.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	private function deliver( int $post_id ): void {
		wp_clear_scheduled_hook( Schedule_Notifier::JOB_HOOK, array( $post_id ) );
		Schedule_Notifier::get_instance()->notify( $post_id );

		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ Mailer::JOB_HOOK ] ?? array() as $job ) {
				if ( Schedule_Notifier::MAIL_TYPE === $job['args'][0] ) {
					wp_clear_scheduled_hook( Mailer::JOB_HOOK, $job['args'] );
					Mailer::get_instance()->process_job( ...$job['args'] );
				}
			}
		}
	}

	/**
	 * The addresses emails were sent to.
	 *
	 * @since TBD
	 *
	 * @return string[] The addresses, in the order they were sent.
	 */
	private function recipients(): array {
		return array_column( $this->sent, 'to' );
	}
}
