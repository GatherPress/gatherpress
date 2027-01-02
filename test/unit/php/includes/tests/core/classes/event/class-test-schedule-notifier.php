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
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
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
					'name'     => 'gatherpress_event_rules_write_result',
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
					'name'     => 'deleted_post',
					'priority' => 10,
					'callback' => array( $instance, 'resume_deleted' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'set_object_terms',
					'priority' => 10,
					'callback' => array( $instance, 'resume_reinstated' ),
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
	 * @covers ::queue_changes
	 * @covers ::occurrences_now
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
	 * The button uses the site's own word for RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::compose
	 * @covers \GatherPress\Core\Event\Email::strings
	 *
	 * @return void
	 */
	public function test_button_uses_filtered_string(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990119T190000', 'moved@example.test' );
		$this->change( $post_id, '2099-01-19', array( 'starts_on' => '2099-01-22' ) );

		// Added after the change is queued: the wording is read when the email is composed, for its recipient.
		add_filter(
			'gatherpress_email_strings',
			static fn( array $strings, int $event_id ): array => $post_id === $event_id
				? array( 'change_rsvp_button' => 'Change attendance' )
				: $strings,
			10,
			2
		);
		$this->deliver( $post_id );

		$this->assertMatchesRegularExpression( '#>\s*Change attendance\s*</a>#', $this->sent[0]['message'] );
	}

	/**
	 * A private event's attendees are emailed their new date, without a link to a page that isn't public (#3236).
	 *
	 * @since TBD
	 *
	 * @covers ::notifies
	 * @covers ::notify
	 * @covers ::resume
	 * @covers ::compose
	 * @covers ::wording
	 * @covers ::describe
	 * @covers \GatherPress\Core\Event\Email::build_event_email
	 *
	 * @return void
	 */
	public function test_private_event(): void {
		$post_id = $this->series();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'private',
			)
		);
		$this->rsvp( $post_id, '20990119T190000', 'moved@example.test' );
		$this->change( $post_id, '2099-01-19', array( 'starts_on' => '2099-01-22' ) );

		$this->assertTrue( Schedule_Notifier::get_instance()->notifies( $post_id ) );

		// Unpublished before the email, so it waits until the event is private again.
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->recipients() );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'private',
			)
		);
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );

		$this->deliver( $post_id );

		$this->assertSame( array( 'moved@example.test' ), $this->recipients() );
		$this->assertStringContainsString(
			'January 19, 2099 7:00 pm moved to January 22, 2099 7:00 pm.',
			$this->sent[0]['message']
		);
		$this->assertStringContainsString( 'ask the organizer.', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'change your RSVP', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'T190000', $this->sent[0]['message'], 'No link to the occurrence.' );
		$this->assertStringNotContainsString( 'Add to calendar:', $this->sent[0]['message'] );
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

		add_filter( 'gatherpress_event_rules_write_result', $listen, 9, 3 );
		$this->change( $post_id, '2099-01-01', array( 'starts_on' => '2099-01-08' ) );
		remove_filter( 'gatherpress_event_rules_write_result', $listen, 9 );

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
	 * What there is to tell about an RSVP, called directly, since xdebug misses it when `queue_changes()` calls it.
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
		$now        = ( new Event( $post_id ) )->occurrences()->find( '20990119T190000' );
		$heard      = array(
			'id'       => '20990118T190000',
			'start'    => (int) strtotime( '2099-01-18 19:00:00 UTC' ),
			'end'      => (int) strtotime( '2099-01-18 20:00:00 UTC' ),
			'timezone' => 'UTC',
			'all_day'  => false,
		);
		$compare    = static function ( array $changes = array() ) use ( $comment_id, $now, $heard ): ?array {
			update_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, array_merge( $heard, $changes ) );

			return Utility::invoke_hidden_method(
				Schedule_Notifier::get_instance(),
				'compare',
				array( $comment_id, $now )
			);
		};

		$this->assertSame( '20990119T190000', $compare()['to']['id'] );
		$this->assertNull( $compare( array( 'start' => $heard['start'] + DAY_IN_SECONDS ) ), 'It\'s back.' );
		$this->assertNull( $compare( array( 'end' => 1 ) ), 'It ended.' );

		$ended = ( new Event( $this->series( array( 'starts_on' => '2020-01-06' ) ) ) )->occurrences();

		$this->assertNull(
			Utility::invoke_hidden_method(
				Schedule_Notifier::get_instance(),
				'compare',
				array( $comment_id, $ended->find( '20200106T190000' ) )
			),
			'The new one ended.'
		);

		// An earlier email that isn't out yet is replaced, so this one starts where that one did.
		$unsent = array(
			'job'  => 'earlier',
			'from' => array( 'start' => $heard['start'] - DAY_IN_SECONDS ) + $heard,
			'to'   => $heard,
		);

		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, $unsent );
		$this->assertSame( $unsent['from'], $compare()['from'] );

		$this->assertSame(
			$unsent['from'],
			$compare( array( 'start' => $now->start->getTimestamp() ) )['from'],
			'That email is right again, but may have left them out.'
		);

		$unsent['from']['start'] = $now->start->getTimestamp();

		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, $unsent );
		$this->assertNull( $compare(), 'Back where that email started, so there is nothing to tell.' );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::MOVED_META_KEY ) );

		// Told that it's gone, so they hear that it's back, but not that it's still gone.
		$same = array( 'start' => $now->start->getTimestamp() );

		update_comment_meta( $comment_id, Schedule_Notifier::REMOVED_META_KEY, $same + $heard );
		$this->assertSame( $same['start'], $compare( $same )['to']['start'] );
		$this->assertNull(
			Utility::invoke_hidden_method( Schedule_Notifier::get_instance(), 'compare', array( $comment_id, null ) )
		);
	}

	/**
	 * A canceled event's new dates are told once it's back on, and so are a canceled occurrence's.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::queue_changes
	 * @covers ::resume_reinstated
	 *
	 * @return void
	 */
	public function test_canceled_waits_until_reinstated(): void {
		$post_id = $this->series();
		$pending = static fn(): bool => false !== wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) );

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		( new Status( $post_id ) )->set( Status::STATUS_CANCELED );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->sent );
		$this->assertFalse( $pending() );

		wp_set_object_terms( $post_id, array(), 'category' );
		$this->assertFalse( $pending(), 'Not the status.' );

		( new Status( $post_id ) )->set( Status::STATUS_SCHEDULED );
		$this->assertTrue( $pending() );

		$override = get_post( Overrides::get_instance()->save( $post_id, '20990120T190000' ) );

		Occurrence_Status::set( $override, Status::STATUS_CANCELED );
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->sent, 'Their new date is canceled.' );

		Occurrence_Status::set( $override, Status::STATUS_SCHEDULED );
		$this->assertTrue( $pending() );
		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
	}

	/**
	 * Records outlast an email that couldn't be queued, and are dropped once the setting is off.
	 *
	 * @since TBD
	 *
	 * @covers ::notify
	 * @covers ::queue_changes
	 *
	 * @return void
	 */
	public function test_failed_queue_keeps_records(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$kept       = static fn(): bool => metadata_exists( 'comment', $comment_id, Schedule_Notifier::HEARD_META_KEY );
		$refuse     = static fn( $pre, object $event ) => Mailer::JOB_HOOK === $event->hook ? false : $pre;

		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		add_filter( 'pre_schedule_event', $refuse, 10, 2 );
		$this->deliver( $post_id );
		remove_filter( 'pre_schedule_event', $refuse );

		$this->assertTrue( $kept() );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ), 'Tried again.' );

		Settings::get_instance()->set( Schedule_Notifier::SETTING, false );
		$this->deliver( $post_id );
		$this->assertFalse( $kept() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * A canceled new date is told once its override is deleted or unpublished.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_changes
	 * @covers ::resume
	 * @covers ::resume_deleted
	 * @covers ::resume_event
	 *
	 * @return void
	 */
	public function test_canceled_date_without_its_override(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$pending    = static fn(): bool
			=> false !== wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) );
		$cancel     = static function () use ( $post_id ): int {
			$override = Overrides::get_instance()->save( $post_id, '20990120T190000' );

			Occurrence_Status::set( get_post( $override ), Status::STATUS_CANCELED );
			Schedule_Notifier::get_instance()->notify( $post_id );
			wp_clear_scheduled_hook( Schedule_Notifier::JOB_HOOK, array( $post_id ) );

			return $override;
		};

		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );

		$override = $cancel();

		$this->assertFalse( $pending() );
		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => Overrides::DRAFT,
			)
		);
		$this->assertTrue( $pending(), 'Unpublished.' );

		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => Overrides::STATUS,
			)
		);
		$cancel();
		wp_delete_post( $this->factory()->post->create(), true );
		$this->assertFalse( $pending(), 'Another post.' );
		wp_delete_post( $override, true );
		$this->assertTrue( $pending(), 'Deleted.' );

		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::HEARD_META_KEY ) );
	}

	/**
	 * A canceled new date that has passed is forgotten, with nobody told.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_changes
	 *
	 * @return void
	 */
	public function test_canceled_date_that_passed_is_forgotten(): void {
		$post_id    = $this->series( array( 'starts_on' => '2020-01-06' ) );
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$override   = Overrides::get_instance()->save( $post_id, '20200106T190000' );

		$this->assertTrue( Occurrence_Status::set( get_post( $override ), Status::STATUS_CANCELED ) );

		// Without a link, an RSVP is for the first occurrence, which has ended.
		Occurrence_Link::get_instance()->unlink( $comment_id );
		update_comment_meta(
			$comment_id,
			Schedule_Notifier::HEARD_META_KEY,
			array(
				'start'    => strtotime( '2099-01-19 19:00 UTC' ),
				'end'      => strtotime( '2099-01-19 20:00 UTC' ),
				'timezone' => 'UTC',
				'all_day'  => false,
			)
		);

		$this->deliver( $post_id );

		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::HEARD_META_KEY ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * An RSVP the organizer canceled with its occurrence has an email of its own, and a kept one gets this one.
	 *
	 * @since TBD
	 *
	 * @covers ::queue_changes
	 * @covers ::people
	 * @covers ::attending
	 *
	 * @return void
	 */
	public function test_rsvps_the_organizer_chose_for_are_left_out(): void {
		$post_id  = $this->series();
		$canceled = $this->rsvp( $post_id, '20990112T190000', 'canceled@example.test' );

		$this->rsvp( $post_id, '20990126T190000', 'kept@example.test' );

		( new Schedule_Change( $post_id ) )->follow(
			function () use ( $post_id ): bool {
				$this->replace( $post_id, array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4' ) );

				return true;
			},
			array( 'occurrences' => array( '20990112T190000' => 'cancel' ) )
		);

		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $canceled ) );

		$this->deliver( $post_id );

		$this->assertSame( array( 'kept@example.test' ), $this->recipients() );
		$this->assertStringContainsString( 'January 26, 2099 7:00 pm is no longer', $this->sent[0]['message'] );
		$this->assertFalse( metadata_exists( 'comment', $canceled, Schedule_Notifier::HEARD_META_KEY ) );
		$this->assertFalse( metadata_exists( 'comment', $canceled, Schedule_Notifier::MOVED_META_KEY ) );
	}

	/**
	 * A cron event that can't be booked at first is tried again.
	 *
	 * @since TBD
	 *
	 * @covers ::schedule
	 *
	 * @return void
	 */
	public function test_schedule_tries_again(): void {
		$post_id = $this->series();
		$tries   = 0;
		$fail    = static function ( $pre ) use ( &$tries ) {
			++$tries;

			return 1 === $tries ? false : $pre;
		};

		add_filter( 'pre_schedule_event', $fail );
		Utility::invoke_hidden_method( Schedule_Notifier::get_instance(), 'schedule', array( $post_id ) );
		remove_filter( 'pre_schedule_event', $fail );

		$this->assertSame( 2, $tries );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );
	}

	/**
	 * An event taken back to draft after its email was queued tells nobody until it's published again.
	 *
	 * @since TBD
	 *
	 * @covers ::people
	 * @covers ::forget_sent
	 *
	 * @return void
	 */
	public function test_draft_after_queuing_waits(): void {
		$post_id = $this->series();
		$status  = static fn( string $status ): int => wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		Schedule_Notifier::get_instance()->notify( $post_id );
		$status( 'draft' );
		$this->send_mail();
		$this->assertSame( array(), $this->sent );

		$status( 'publish' );
		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
		$this->assertStringContainsString( 'January 19, 2099 7:00 pm moved to', $this->sent[0]['message'] );
	}

	/**
	 * Someone already emailed isn't emailed again by a later batch of the same email.
	 *
	 * @since TBD
	 *
	 * @covers ::compose
	 * @covers ::people
	 *
	 * @return void
	 */
	public function test_emailed_once_across_batches(): void {
		$post_id  = $this->series();
		$notifier = Schedule_Notifier::get_instance();
		$payload  = array();
		$listen   = static function ( string $type, array $queued ) use ( &$payload ): void {
			$payload = $queued;
		};

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );

		add_action( 'gatherpress_email_queued', $listen, 10, 2 );
		$notifier->notify( $post_id );
		remove_action( 'gatherpress_email_queued', $listen );

		$rows = Utility::invoke_hidden_method( $notifier, 'recipients', array( $payload ) );

		$this->assertCount( 1, $rows );
		Utility::invoke_hidden_method( $notifier, 'compose', array( $rows[0], $payload ) );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $notifier, 'recipients', array( $payload ) ),
			'Not even for their other date.'
		);
	}

	/**
	 * Someone a site adds to the email gets every change, each once.
	 *
	 * @since TBD
	 *
	 * @covers ::compose
	 *
	 * @return void
	 */
	public function test_added_recipient_gets_every_change(): void {
		$post_id = $this->series();
		$add     = static function ( array $rows ): array {
			$copy = array(
				'comment_id' => 0,
				'email'      => 'organizer@example.test',
			);

			return $rows ? array( ...$rows, $copy + $rows[0] ) : $rows;
		};

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->rsvp( $post_id, '20990119T190000', 'two@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'three@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );

		add_filter( 'gatherpress_email_recipients', $add );
		$this->deliver( $post_id );
		remove_filter( 'gatherpress_email_recipients', $add );

		$copy = $this->sent[ array_search( 'organizer@example.test', $this->recipients(), true ) ]['message'];

		$this->assertSame( 1, substr_count( $copy, 'January 19, 2099 7:00 pm moved to' ) );
		$this->assertSame( 1, substr_count( $copy, 'January 26, 2099 7:00 pm moved to' ) );
	}

	/**
	 * Whether a change would email anyone, for the preview.
	 *
	 * @since TBD
	 *
	 * @covers ::would_email
	 *
	 * @return void
	 */
	public function test_would_email(): void {
		$post_id  = $this->series();
		$notifier = Schedule_Notifier::get_instance();
		$previous = ( new Event( $post_id ) )->rules()->all();

		$this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'two@example.test', 'not_attending' );

		$this->assertTrue( $notifier->would_email( $post_id, $previous, array( '20990119T190000' ) ) );
		$this->assertFalse( $notifier->would_email( $post_id, $previous, array( '20990126T190000' ) ), 'Not going.' );
		$this->assertFalse( $notifier->would_email( $post_id, $previous, array() ) );
		$this->assertFalse( $notifier->would_email( $post_id, array(), array( '20990119T190000' ) ) );
	}

	/**
	 * Whether bringing a date back would email anyone, which takes someone who was told that it's gone.
	 *
	 * @since TBD
	 *
	 * @covers ::would_email
	 * @covers ::told_gone
	 *
	 * @return void
	 */
	public function test_would_email_about_a_returning_date(): void {
		$post_id    = $this->series();
		$notifier   = Schedule_Notifier::get_instance();
		$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$would      = static fn( string $id ): bool => $notifier->would_email(
			$post_id,
			( new Event( $post_id ) )->rules()->all(),
			array(),
			array( $id )
		);

		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->assertFalse( $would( '20990126T190000' ), 'Not told yet.' );

		$this->deliver( $post_id );
		$this->assertTrue( $would( '20990126T190000' ) );
		$this->assertFalse( $would( '20990202T190000' ), 'Another date.' );
		$this->assertSame(
			array( $comment_id => '20990126T190000' ),
			Utility::invoke_hidden_method( $notifier, 'told_gone', array( $post_id ) )
		);

		wp_set_comment_status( $comment_id, 'hold' );
		$this->assertFalse( $would( '20990126T190000' ), 'Not going.' );

		wp_set_comment_status( $comment_id, 'approve' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertFalse( $would( '20990126T190000' ), 'Nobody hears of a draft.' );
	}

	/**
	 * Attendees who were told that their date was removed get one email when it comes back, and nobody else does.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::returned
	 * @covers ::compare
	 * @covers ::mark_told
	 * @covers ::compose
	 * @covers ::wording
	 * @covers ::is_back
	 * @covers ::describe
	 *
	 * @return void
	 */
	public function test_returning_date(): void {
		$post_id    = $this->series();
		$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );

		$this->rsvp( $post_id, '20990119T190000', 'other@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test' ), $this->recipients() );
		$this->assertNotSame( '', get_comment_meta( $comment_id, Schedule_Notifier::REMOVED_META_KEY, true ) );

		// A change that leaves the date gone tells nothing new.
		$this->replace( $post_id, array( 'ends_on' => '2099-01-20' ) );
		$this->deliver( $post_id );
		$this->assertCount( 1, $this->sent );

		$this->replace( $post_id, array() );
		$this->deliver( $post_id );
		$this->assertSame( array( 'one@example.test', 'one@example.test' ), $this->recipients() );

		$mail = $this->sent[1];

		$this->assertStringContainsString( 'Your date for Weekly meetup is back on', $mail['subject'] );
		$this->assertStringContainsString( 'January 26, 2099 7:00 pm is back on the schedule.', $mail['message'] );
		$this->assertStringContainsString( 'your RSVP still stands', $mail['message'] );
		$this->assertStringContainsString( 'Date: ', $mail['message'] );
		$this->assertStringContainsString( 'View or change your RSVP', $mail['message'] );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::REMOVED_META_KEY ) );

		// Told once. A date removed again is told again.
		$this->replace( $post_id, array( 'ends_on' => '2099-02-16' ) );
		$this->deliver( $post_id );
		$this->assertCount( 2, $this->sent );

		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->assertStringContainsString( 'is no longer on the schedule.', $this->sent[2]['message'] );
	}

	/**
	 * A date that comes back while the email about its removal is queued sends nothing, whichever job runs first.
	 *
	 * @since TBD
	 *
	 * @covers ::returned
	 * @covers ::people
	 * @covers ::forget_sent
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_date_back_before_the_email_goes_out(): void {
		$notifier = Schedule_Notifier::get_instance();

		foreach ( array( true, false ) as $mail_first ) {
			$post_id    = $this->series();
			$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );

			$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
			$notifier->notify( $post_id );
			$this->assertTrue( metadata_exists( 'comment', $comment_id, Schedule_Notifier::MOVED_META_KEY ) );
			$this->replace( $post_id, array() );

			if ( $mail_first ) {
				$this->send_mail();
			}

			$this->deliver( $post_id );
			$this->assertSame( array(), $this->sent );

			foreach (
				array(
					Schedule_Notifier::HEARD_META_KEY,
					Schedule_Notifier::MOVED_META_KEY,
					Schedule_Notifier::REMOVED_META_KEY,
				) as $meta_key
			) {
				$this->assertFalse( metadata_exists( 'comment', $comment_id, $meta_key ), $meta_key );
			}
		}
	}

	/**
	 * A date that comes back and is gone again before anyone is told sends nothing, whichever job runs first.
	 *
	 * @since TBD
	 *
	 * @covers ::people
	 * @covers ::forget_sent
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_date_back_and_gone_again(): void {
		foreach ( array( true, false ) as $mail_first ) {
			$post_id    = $this->series();
			$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );

			$this->sent = array();

			$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
			$this->deliver( $post_id );
			$this->replace( $post_id, array() );
			Schedule_Notifier::get_instance()->notify( $post_id );
			$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );

			if ( $mail_first ) {
				$this->send_mail();
			}

			$this->deliver( $post_id );
			$this->assertCount( 1, $this->sent, 'Only that it was removed.' );
			$this->assertTrue( metadata_exists( 'comment', $comment_id, Schedule_Notifier::REMOVED_META_KEY ) );
		}
	}

	/**
	 * A date that comes back and then moves is told as moved from the one its attendee knew.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::returned
	 * @covers ::wording
	 *
	 * @return void
	 */
	public function test_returning_date_that_moves(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->replace( $post_id, array() );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->deliver( $post_id );

		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'New date for your RSVP to', $this->sent[1]['subject'] );
		$this->assertStringContainsString(
			'January 26, 2099 7:00 pm moved to January 27, 2099 7:00 pm.',
			$this->sent[1]['message']
		);

		// The other way around: moved, then removed, and back before either is told.
		$post_id    = $this->series();
		$this->sent = array();

		$this->rsvp( $post_id, '20990126T190000', 'two@example.test' );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->replace(
			$post_id,
			array(
				'starts_on' => '2099-01-06',
				'ends_on'   => '2099-01-20',
			)
		);
		Schedule_Notifier::get_instance()->notify( $post_id );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$this->deliver( $post_id );

		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'January 26, 2099 7:00 pm moved to January 27, 2099 7:00 pm.',
			$this->sent[0]['message']
		);
	}

	/**
	 * Someone who changed or canceled their RSVP once the date was back isn't told that it's back.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_returned
	 * @covers \GatherPress\Core\Rsvp::process_locked
	 *
	 * @return void
	 */
	public function test_returning_date_of_a_changed_rsvp(): void {
		$post_id = $this->series();
		$changed = $this->rsvp( $post_id, '20990126T190000', 'changed@example.test' );

		$this->rsvp( $post_id, '20990126T190000', 'canceled@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'same@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->assertCount( 3, $this->sent );

		$this->sent = array();

		$this->replace( $post_id, array() );
		$this->assertTrue( metadata_exists( 'comment', $changed, Schedule_Notifier::HEARD_META_KEY ) );
		$this->assertSame( $changed, $this->rsvp( $post_id, '20990126T190000', 'changed@example.test' ) );
		$this->assertFalse( metadata_exists( 'comment', $changed, Schedule_Notifier::HEARD_META_KEY ) );
		$this->rsvp( $post_id, '20990126T190000', 'canceled@example.test', 'not_attending' );
		$this->deliver( $post_id );

		$this->assertSame( array( 'same@example.test' ), $this->recipients() );
	}

	/**
	 * Someone whose RSVP an organizer changed is still told that their date is back.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::process_locked
	 *
	 * @return void
	 */
	public function test_returning_date_of_an_rsvp_the_organizer_changed(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->replace( $post_id, array() );
		( new Rsvp( $post_id, '20990126T190000' ) )->as_organizer()->save( 'one@example.test', 'attending' );
		$this->deliver( $post_id );

		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'is back on the schedule.', $this->sent[1]['message'] );
	}

	/**
	 * An email that a newer change overtook, and that is right again, goes out once, even to someone it skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::people
	 *
	 * @return void
	 */
	public function test_overtaken_email_that_is_right_again(): void {
		$post_id    = $this->series();
		$notifier   = Schedule_Notifier::get_instance();
		$comment_id = $this->rsvp( $post_id, '20990119T190000', 'one@example.test' );
		$job        = static fn(): string => get_comment_meta(
			$comment_id,
			Schedule_Notifier::MOVED_META_KEY,
			true
		)['job'];

		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$notifier->notify( $post_id );

		$first = $job();

		$this->replace( $post_id, array( 'starts_on' => '2099-01-07' ) );
		$this->replace( $post_id, array( 'starts_on' => '2099-01-06' ) );
		$notifier->notify( $post_id );
		$this->assertNotSame( $first, $job(), 'The first email can be past them already.' );

		$this->send_mail();
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString(
			'January 19, 2099 7:00 pm moved to January 20, 2099 7:00 pm.',
			$this->sent[0]['message']
		);
	}

	/**
	 * Someone with one date back and another removed gets one email that says both.
	 *
	 * @since TBD
	 *
	 * @covers ::compose
	 * @covers ::describe
	 *
	 * @return void
	 */
	public function test_one_date_back_and_another_removed(): void {
		$post_id = $this->series( array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,TH' ) );

		$this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$this->rsvp( $post_id, '20990129T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO' ) );
		$this->deliver( $post_id );
		$this->replace(
			$post_id,
			array(
				'starts_on' => '2099-01-08',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			)
		);
		$this->deliver( $post_id );

		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'Your RSVP for Weekly meetup changed', $this->sent[1]['subject'] );
		$this->assertMatchesRegularExpression(
			'/January 26, 2099 7:00 pm is no longer on the schedule\..*'
				. 'January 29, 2099 7:00 pm is back on the schedule\./s',
			$this->sent[1]['message']
		);
	}

	/**
	 * A date that's canceled after the email that it's back was queued is told once it's back on.
	 *
	 * @since TBD
	 *
	 * @covers ::held
	 * @covers ::people
	 * @covers ::forget_sent
	 *
	 * @return void
	 */
	public function test_returning_date_canceled_after_queuing(): void {
		$post_id  = $this->series();
		$notifier = Schedule_Notifier::get_instance();

		$this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->replace( $post_id, array() );
		$notifier->notify( $post_id );

		$override = get_post( Overrides::get_instance()->save( $post_id, '20990126T190000' ) );

		Occurrence_Status::set( $override, Status::STATUS_CANCELED );
		$this->send_mail();
		$this->deliver( $post_id );
		$this->assertCount( 1, $this->sent, 'Only that it was removed.' );

		Occurrence_Status::set( $override, Status::STATUS_SCHEDULED );
		$this->deliver( $post_id );
		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'is back on the schedule.', $this->sent[1]['message'] );
	}

	/**
	 * An email that a change overtakes while its batch runs is put right by the next one.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_told
	 * @covers ::compose
	 *
	 * @return void
	 */
	public function test_overtaken_while_sending(): void {
		$post_id    = $this->series();
		$notifier   = Schedule_Notifier::get_instance();
		$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		// The batch is looked up, the date comes and goes, and only then the email is composed.
		$overtake = function ( array $schedule ) use ( $post_id, $notifier, $comment_id ): void {
			$payload = array(
				'post_id' => $post_id,
				'job'     => get_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, true )['job'],
			);
			$rows    = Utility::invoke_hidden_method( $notifier, 'recipients', array( $payload ) );

			$this->replace( $post_id, $schedule );
			$notifier->notify( $post_id );
			Utility::invoke_hidden_method( $notifier, 'compose', array( $rows[0], $payload ) );
		};

		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$notifier->notify( $post_id );
		$overtake( array() );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );

		$notifier->notify( $post_id );
		$this->assertSame(
			'20990126T190000',
			get_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, true )['to']['id'],
			'They heard that it was gone, so they hear that it\'s back.'
		);

		$overtake( array( 'ends_on' => '2099-01-19' ) );
		$this->deliver( $post_id );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'is no longer on the schedule.', $this->sent[0]['message'] );
	}

	/**
	 * Which RSVPs an email leaves out, called directly, since xdebug misses it when `people()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::held
	 *
	 * @return void
	 */
	public function test_held(): void {
		$post_id = $this->series();
		$ids     = array(
			$this->rsvp( $post_id, '20990119T190000', 'one@example.test' ),
			$this->rsvp( $post_id, '20990126T190000', 'two@example.test' ),
			$this->rsvp( $post_id, '20990202T190000', 'three@example.test' ),
		);
		$held    = static fn( array $moved ): array => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			'held',
			array( $post_id, $moved )
		);

		Occurrence_Status::set(
			get_post( Overrides::get_instance()->save( $post_id, '20990119T190000' ) ),
			Status::STATUS_CANCELED
		);
		update_comment_meta( $ids[1], Schedule_Notifier::HEARD_META_KEY, array( 'start' => 1 ) );

		$this->assertSame( array(), $held( array() ) );
		$this->assertSame(
			array( $ids[0], $ids[1] ),
			$held(
				array(
					$ids[0] => array( 'to' => array( 'id' => '20990119T190000' ) ),
					$ids[1] => array( 'to' => null ),
					$ids[2] => array( 'to' => array( 'id' => '20990202T190000' ) ),
				)
			)
		);
	}

	/**
	 * What an email leaves behind, called directly, since xdebug misses it when `compose()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_told
	 * @covers ::is_back
	 *
	 * @return void
	 */
	public function test_mark_told(): void {
		$comment_id = $this->rsvp( $this->series(), '20990126T190000', 'one@example.test' );
		$gone       = array(
			'from' => array( 'start' => 1 ),
			'to'   => null,
		);
		$back       = array( 'to' => $gone['from'] ) + $gone;
		$call       = static fn( string $method, array $args ) => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			$method,
			$args
		);

		$call( 'mark_told', array( $comment_id, $gone ) );
		$this->assertSame(
			$gone['from'],
			get_comment_meta( $comment_id, Schedule_Notifier::REMOVED_META_KEY, true )
		);

		$call( 'mark_told', array( $comment_id, $back ) );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::REMOVED_META_KEY ) );

		// Another email took over while this one was sent, so that one is dropped, and it's compared again.
		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, array( 'job' => 'newer' ) + $back );
		$call( 'mark_told', array( $comment_id, array( 'job' => 'older' ) + $back ) );
		$this->assertFalse( metadata_exists( 'comment', $comment_id, Schedule_Notifier::MOVED_META_KEY ) );
		$this->assertSame(
			$back['to'],
			get_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, true )
		);

		$this->assertFalse( $call( 'is_back', array( $gone ) ) );
		$this->assertTrue( $call( 'is_back', array( $back ) ) );
		$this->assertFalse( $call( 'is_back', array( array( 'to' => array( 'start' => 2 ) ) + $gone ) ) );
	}

	/**
	 * Changing an RSVP keeps what there is to tell about a date that only moved.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_returned
	 *
	 * @return void
	 */
	public function test_forget_returned_leaves_moved_dates(): void {
		$comment_id = $this->rsvp( $this->series(), '20990126T190000', 'one@example.test' );

		update_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, array( 'start' => 1 ) );
		Schedule_Notifier::get_instance()->forget_returned( $comment_id );
		$this->assertTrue( metadata_exists( 'comment', $comment_id, Schedule_Notifier::HEARD_META_KEY ) );
	}

	/**
	 * Someone whose RSVP provider told them its own way, without the email, counts as told.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_sent
	 * @covers ::mark_told
	 *
	 * @return void
	 */
	public function test_told_without_composing(): void {
		$post_id    = $this->series();
		$notifier   = Schedule_Notifier::get_instance();
		$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$gone       = static fn(): bool => metadata_exists(
			'comment',
			$comment_id,
			Schedule_Notifier::REMOVED_META_KEY
		);
		$tell       = static function () use ( $post_id, $notifier, $comment_id ): void {
			$notifier->notify( $post_id );

			$change = get_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, true );

			$notifier->forget_sent(
				Schedule_Notifier::MAIL_TYPE,
				array(
					'post_id' => $post_id,
					'job'     => $change['job'],
				)
			);
		};

		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$tell();
		$this->assertTrue( $gone() );

		$this->replace( $post_id, array() );
		$tell();
		$this->assertFalse( $gone() );
	}

	/**
	 * What an email says when its changes differ, called directly, since xdebug misses it when `compose()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::wording
	 * @covers ::is_back
	 *
	 * @return void
	 */
	public function test_wording(): void {
		$change  = static fn( ?int $start ): array => array(
			'from' => array( 'start' => 1 ),
			'to'   => null === $start ? null : array( 'start' => $start ),
		);
		$wording = static fn( array $changes, bool $linked = true ): array => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			'wording',
			array( $changes, $linked )
		);
		$subject = static fn( array $changes ): string => $wording( $changes )[0];

		$this->assertSame( 'Your date for %s was removed', $subject( array( $change( null ) ) ) );
		$this->assertSame( 'Your date for %s is back on', $subject( array( $change( 1 ), $change( 1 ) ) ) );
		$this->assertSame( 'Your RSVP for %s changed', $subject( array( $change( 1 ), $change( null ) ) ) );
		$this->assertSame( 'New date for your RSVP to %s', $subject( array( $change( 1 ), $change( 2 ) ) ) );

		// A private event's email has no link to change an RSVP, so it says who to ask instead (#3236).
		$this->assertStringEndsWith( 'change your RSVP.', $wording( array( $change( 2 ) ) )[1] );
		$this->assertStringEndsWith( 'ask the organizer.', $wording( array( $change( 2 ) ), false )[1] );
		$this->assertStringEndsWith( 'change your RSVP.', $wording( array( $change( 1 ) ) )[1] );
		$this->assertStringEndsWith( 'tell the organizer.', $wording( array( $change( 1 ) ), false )[1] );
	}

	/**
	 * Which RSVPs a change brings back, called directly, since xdebug misses it when `record()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::returned
	 *
	 * @return void
	 */
	public function test_returned(): void {
		$post_id    = $this->series();
		$rules      = ( new Event( $post_id ) )->rules()->all();
		$comment_id = $this->rsvp( $post_id, '20990126T190000', 'one@example.test' );
		$moment     = array( 'start' => 1 );
		$returned   = static fn( array $previous ): array => Utility::invoke_hidden_method(
			Schedule_Notifier::get_instance(),
			'returned',
			array( $post_id, $previous )
		);

		$this->assertSame( array(), $returned( array() ), 'Nobody was told that anything is gone.' );

		$unsent = array(
			'job'  => 'this',
			'from' => $moment,
			'to'   => $moment,
		);

		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, $unsent );
		$this->assertSame( array(), $returned( array() ), 'An email about to say that it moved.' );

		update_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY, array( 'to' => null ) + $unsent );
		$this->assertSame( array( $comment_id => $moment ), $returned( array() ), 'About to say that it\'s gone.' );

		delete_comment_meta( $comment_id, Schedule_Notifier::MOVED_META_KEY );
		update_comment_meta( $comment_id, Schedule_Notifier::REMOVED_META_KEY, $moment );
		$this->assertSame( array( $comment_id => $moment ), $returned( array() ) );
		$this->assertSame( array(), $returned( $rules ), 'It was there before the change too.' );

		$this->replace( $post_id, array( 'ends_on' => '2099-01-19' ) );
		$this->assertSame( array(), $returned( array() ), 'Still gone.' );
	}

	/**
	 * A date change is told once when an event starts or stops repeating with another change still untold.
	 *
	 * @since TBD
	 *
	 * @covers ::take_recorded
	 * @covers \GatherPress\Core\Event\Change::store
	 * @covers \GatherPress\Core\Event\Change::leave_emailed_dates
	 * @covers \GatherPress\Core\Event\Logistics::with_dates
	 *
	 * @return void
	 */
	public function test_notice_follows_who_was_emailed(): void {
		$venue = static fn( int $id, string $name ) => wp_set_object_terms( $id, $name, '_gatherpress_venue' );
		$save  = static function ( int $post_id, callable $write ): ?array {
			$change = Change::get_instance();

			$change->finish();
			$change->snapshot_before_update( $post_id );
			$write();
			$change->finish();

			return $change->get( $post_id )?->keys;
		};

		$series = $this->series();

		$this->assertSame( array( 'venue' ), $save( $series, static fn() => $venue( $series, '_hall' ) ) );
		$this->assertSame(
			array( 'venue' ),
			$save( $series, fn() => $this->replace( $series, array( 'starts_on' => '2099-01-06' ) ) ),
			'Emailed.'
		);
		$this->assertSame(
			array( 'datetime_end', 'venue' ),
			$save(
				$series,
				fn() => $this->replace(
					$series,
					array(
						'starts_on' => '2099-01-06',
						'duration'  => 90,
					)
				)
			),
			'A new length after an emailed move, which moves nobody\'s date.'
		);
		$this->assertSame(
			array( 'venue' ),
			$save( $series, fn() => $this->replace( $series, array( 'starts_on' => '2099-01-06' ) ) )
		);
		$this->assertSame(
			array( 'venue' ),
			$save( $series, static fn() => ( new Event( $series ) )->rules()->replace( array() ) )
		);
		$this->assertSame(
			array( 'datetime_start', 'datetime_end', 'venue' ),
			$save(
				$series,
				static fn() => ( new Event( $series ) )->save_datetimes(
					array(
						'datetime_start' => '2099-01-08 19:00:00',
						'datetime_end'   => '2099-01-08 20:00:00',
						'timezone'       => 'UTC',
					)
				)
			),
			'It no longer repeats, so only the notice tells them.'
		);

		$series = $this->series();

		$this->assertSame(
			array( 'datetime_start', 'datetime_end' ),
			$save(
				$series,
				static function () use ( $series ): void {
					( new Event( $series ) )->rules()->replace( array() );
					( new Event( $series ) )->save_datetimes(
						array(
							'datetime_start' => '2099-01-08 19:00:00',
							'datetime_end'   => '2099-01-08 20:00:00',
							'timezone'       => 'UTC',
						)
					);
				}
			),
			'It stops repeating and moves in one save.'
		);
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

		update_comment_meta(
			$comment_id,
			Schedule_Notifier::MOVED_META_KEY,
			array(
				'job'  => 'this',
				'from' => array(),
				'to'   => null,
			)
		);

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
	 * @covers \GatherPress\Core\Event\Change::leave_emailed_dates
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
		$this->send_mail();
	}

	/**
	 * Run the queued mail jobs of schedule changes, as cron would.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	private function send_mail(): void {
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

	/**
	 * Move an occurrence on its own.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence.
	 * @param string $start         The new local start.
	 * @param string $end           The new local end.
	 *
	 * @return int Its override's post ID.
	 */
	private function move( int $post_id, string $recurrence_id, string $start, string $end ): int {
		$override = Overrides::get_instance()->save( $post_id, $recurrence_id );

		$this->assertTrue(
			( new Move( get_post( $override ) ) )->set(
				array(
					'start' => $start,
					'end'   => $end,
				)
			)
		);

		return $override;
	}

	/**
	 * Attendees of an occurrence moved on its own hear its new date once, and the organizer isn't asked to tell them.
	 *
	 * @since TBD
	 *
	 * @covers ::record_move
	 * @covers ::take_recorded
	 * @covers \GatherPress\Core\Event\Change::leave_emailed_dates
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Observer::compare
	 *
	 * @return void
	 */
	public function test_one_occurrence_moved(): void {
		$post_id = $this->series();
		$rsvp    = $this->rsvp( $post_id, '20990119T190000', 'moved@example.test' );

		$this->rsvp( $post_id, '20990126T190000', 'other@example.test' );
		$this->rsvp( $post_id, '20990119T190000', 'declined@example.test', 'not_attending' );
		Change::get_instance()->finish();

		$override = $this->move( $post_id, '20990119T190000', '2099-01-20 18:00:00', '2099-01-20 19:00:00' );
		$heard    = get_comment_meta( $rsvp, Schedule_Notifier::HEARD_META_KEY, true );

		// Moved again before the email goes out: compared with the date they know.
		$this->move( $post_id, '20990119T190000', '2099-01-21 18:00:00', '2099-01-21 19:00:00' );
		$this->assertSame( $heard, get_comment_meta( $rsvp, Schedule_Notifier::HEARD_META_KEY, true ) );
		Change::get_instance()->finish();
		$this->assertNull( Change::get_instance()->get( $override ), 'They get an email already.' );

		$this->deliver( $post_id );

		$this->assertSame( array( 'moved@example.test' ), $this->recipients() );
		$this->assertStringContainsString(
			'January 19, 2099 7:00 pm moved to January 21, 2099 6:00 pm.',
			$this->sent[0]['message']
		);
	}

	/**
	 * A move that is undone, changes no start, or is of an occurrence nobody is going to sends nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::record_move
	 * @covers ::notifies_of_move
	 * @covers ::records_move
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::is_still_attended
	 *
	 * @return void
	 */
	public function test_moves_not_told(): void {
		$post_id  = $this->series();
		$instance = Schedule_Notifier::get_instance();

		$this->rsvp( $post_id, '20990119T190000', 'going@example.test' );

		$scheduled = static fn(): bool => false !== wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) );

		$this->move( $post_id, '20990119T190000', '2099-01-19 19:00:00', '2099-01-19 21:00:00' );
		$this->assertFalse( $scheduled(), 'Only longer.' );

		$this->move( $post_id, '20990126T190000', '2099-01-27 19:00:00', '2099-01-27 21:00:00' );
		$this->assertFalse( $scheduled(), 'Nobody is going.' );

		$was  = ( new Event( $post_id ) )->occurrences()->find( '20990119T190000' );
		$now  = $was->with_dates( $was->start->modify( '+1 day' ), $was->end->modify( '+1 day' ) );
		$past = $was->with_dates( $was->start->modify( '-90 years' ), $was->end->modify( '-90 years' ) );

		$instance->record_move( 1, $was->with_status( 'canceled' ), $now );
		$this->assertFalse( $scheduled(), 'Canceled.' );

		$instance->record_move( 1, $past, $now );
		$this->assertFalse( $scheduled(), 'Ended.' );

		$this->assertTrue( $instance->notifies_of_move( $was ) );
		$this->assertFalse( $instance->notifies_of_move( $past ) );
		( new Status( $post_id ) )->set( 'canceled' );
		$instance->record_move( 1, $was, $now );
		$this->assertFalse( $scheduled(), 'Kept in a canceled event, so the organizer is asked instead.' );
		$this->assertFalse( $instance->take_recorded( 1 ) );
		$this->assertFalse( $instance->notifies_of_move( $was ) );
		( new Status( $post_id ) )->set( 'scheduled' );

		Settings::get_instance()->set( Schedule_Notifier::SETTING, false );
		$instance->record_move( 1, $was, $now );
		$this->assertFalse( $scheduled(), 'Turned off.' );
		$this->assertFalse( $instance->take_recorded( 1 ) );
		Settings::get_instance()->set( Schedule_Notifier::SETTING, true );

		$this->move( $post_id, '20990119T190000', '2099-01-20 18:00:00', '2099-01-20 19:00:00' );
		$this->assertTrue( $scheduled() );
		Overrides::get_instance()->delete( $post_id, '20990119T190000' );
		$this->deliver( $post_id );
		$this->assertSame( array(), $this->recipients(), 'Put back before the email.' );
	}

	/**
	 * A schedule change leaves a moved occurrence where it is, so its attendees hear nothing, and names its own date
	 * when it is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::changed
	 *
	 * @return void
	 */
	public function test_schedule_change_with_a_moved_occurrence(): void {
		$post_id = $this->series();

		$this->move( $post_id, '20990119T190000', '2099-01-20 18:00:00', '2099-01-20 19:00:00' );
		$this->rsvp( $post_id, '20990119T190000', 'stays@example.test' );
		$this->rsvp( $post_id, '20990126T190000', 'moves@example.test' );
		$this->change( $post_id, '2099-01-12', array( 'starts_on' => '2099-01-14' ) );

		$moved = ( new Event( $post_id ) )->occurrences()->find( '20990121T190000' );

		$this->assertSame( '2099-01-20 18:00', $moved->start->format( 'Y-m-d H:i' ), 'It keeps its own date.' );
		$this->deliver( $post_id );
		$this->assertSame( array( 'moves@example.test' ), $this->recipients() );
	}

	/**
	 * Stopping the repeat puts a moved first occurrence back, which its attendee hears.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::has_moves_to_report
	 *
	 * @return void
	 */
	public function test_stopping_the_repeat_puts_a_moved_date_back(): void {
		$plain = $this->series();
		$moved = $this->series();

		foreach ( array( $plain, $moved ) as $post_id ) {
			$this->rsvp( $post_id, '20990105T190000', "first-{$post_id}@example.org" );
		}

		$this->move( $moved, '20990105T190000', '2099-01-07 18:00:00', '2099-01-07 19:00:00' );
		$this->deliver( $moved );
		$this->sent = array();

		foreach ( array( $plain, $moved ) as $post_id ) {
			$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array() ) );
			$this->deliver( $post_id );
		}

		$this->assertSame( array( "first-{$moved}@example.org" ), $this->recipients() );
		$this->assertStringContainsString( 'January 7, 2099', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'January 5, 2099', $this->sent[0]['message'] );
	}

	/**
	 * Importing an occurrence that had moved tells nobody, and doesn't ask the organizer to.
	 *
	 * @since TBD
	 *
	 * @covers ::record_move
	 *
	 * @return void
	 */
	public function test_importing_a_moved_occurrence(): void {
		$post_id  = $this->series();
		$override = Overrides::get_instance()->save( $post_id, '20990119T190000' );
		$dates    = array(
			'start' => '2099-01-20 18:00:00',
			'end'   => '2099-01-20 19:00:00',
		);

		$this->rsvp( $post_id, '20990119T190000', 'imported@example.org' );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hooks.
		do_action( 'import_start' );
		// As the importer does, once it created the post.
		add_post_meta( $override, Move::META_KEY, $dates );
		do_action( 'import_end' );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		Change::get_instance()->finish();

		$this->assertSame( $dates, ( new Move( get_post( $override ) ) )->own() );
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );
		$this->assertNull( Change::get_instance()->get( $override ) );

		$this->deliver( $post_id );
		$this->assertSame( array(), $this->recipients() );
	}

	/**
	 * A move waits for the event's lock, so an email being queued can't drop what it records.
	 *
	 * @since TBD
	 *
	 * @covers ::record_move
	 * @covers \GatherPress\Core\Event\Occurrence\Move::set
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Observer::compare
	 *
	 * @return void
	 */
	public function test_moves_hold_the_lock(): void {
		$post_id = $this->series();
		$locks   = array();
		$name    = ( new Lock( $post_id, 'rules' ) )->name;
		$comment = $this->rsvp( $post_id, '20990119T190000', 'member@example.org' );
		$note    = static function ( mixed $check, int $object_id, string $meta_key ) use ( &$locks, $name ): mixed {
			if ( in_array( $meta_key, array( Move::META_KEY, Schedule_Notifier::HEARD_META_KEY ), true ) ) {
				$locks[ $meta_key ] = isset( Utility::get_hidden_static_property( Lock::class, 'held' )[ $name ] );
			}

			return $check;
		};

		add_filter( 'add_post_metadata', $note, 10, 3 );
		add_filter( 'update_post_metadata', $note, 10, 3 );
		add_filter( 'add_comment_metadata', $note, 10, 3 );
		$this->move( $post_id, '20990119T190000', '2099-01-20 18:00:00', '2099-01-20 19:00:00' );

		$this->assertNotEmpty( get_comment_meta( $comment, Schedule_Notifier::HEARD_META_KEY, true ) );
		$this->assertSame(
			array(
				Move::META_KEY                    => true,
				Schedule_Notifier::HEARD_META_KEY => true,
			),
			$locks
		);
	}
}
