<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Schedule_Change and Schedule_Change_Email.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Collection;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Email;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Core\Rsvp\Storage;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Event\Repeat\Repeat_Preview_Fixture;
use PMC\Unit_Test\Utility;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Schedule_Change.
 *
 * The series is weekly on Mondays from January 5, 2099. The change makes it
 * every four weeks, which removes January 12, 19 and 26 and keeps January 5 and
 * February 2.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Schedule_Change
 */
class Test_Schedule_Change extends Base {

	/**
	 * What the retry route answers once everything is done.
	 *
	 * @since TBD
	 *
	 * @var array<string, int|bool>
	 */
	const NOTHING_LEFT = array(
		'unfinished_rsvps'   => 0,
		'unsent_rsvp_emails' => 0,
		'finishing_rsvps'    => false,
	);

	/**
	 * The series the tests need.
	 */
	use Repeat_Preview_Fixture;

	/**
	 * Emails sent during a test, as `wp_mail()` arguments.
	 *
	 * @since TBD
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $sent = array();

	/**
	 * Take RSVPs in 2099, and capture outgoing mail.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->sent = array();
		$this->extend_index_horizon();
		Occurrence_Link::get_instance()->maybe_install();
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Remove any queued jobs.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ) );
		wp_unschedule_hook( Mailer::JOB_HOOK );
		wp_unschedule_hook( Schedule_Change_Job::HOOK );
		wp_unschedule_hook( Schedule_Notifier::JOB_HOOK );

		parent::tear_down();
	}

	/**
	 * Record an outgoing email and stop it from being sent.
	 *
	 * @since TBD
	 *
	 * @param mixed                $previous Short-circuit value from earlier filters.
	 * @param array<string, mixed> $atts     The `wp_mail()` arguments.
	 *
	 * @return bool Always true, so `wp_mail()` reports a send.
	 */
	public function capture_mail( $previous, array $atts ): bool {
		$this->sent[] = $atts;

		return true;
	}

	/**
	 * Save a response to an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int        $post_id The event post ID.
	 * @param string     $date    The occurrence's day in January 2099, or a full recurrence ID.
	 * @param int|string $who     The user ID or email address, or 0 for a new user.
	 * @param string     $status  The status.
	 * @param int        $hidden  Whether it is anonymous.
	 *
	 * @return int The comment ID.
	 */
	private function respond(
		int $post_id,
		string $date,
		int|string $who = 0,
		string $status = 'attending',
		int $hidden = 0
	): int {
		$who  = $who ? $who : $this->factory()->user->create();
		$id   = 2 === strlen( $date ) ? "209901{$date}T190000" : $date;
		$rsvp = new Rsvp( $post_id, $id );

		$rsvp->save( $who, $status, $hidden );

		return (int) $rsvp->get( $who )['comment_id'];
	}

	/**
	 * Make the series every four weeks, and handle its RSVPs.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $choices The choices.
	 *
	 * @return int[] The changed RSVPs.
	 */
	private function change( int $post_id, array $choices ): array {
		$rules   = ( new Event( $post_id ) )->rules();
		$rows    = array(
			array_merge( $rules->all()[0]->to_meta(), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4;BYDAY=MO' ) ),
		);
		$changed = array();
		$listen  = static function ( int $comment_id ) use ( &$changed ): void {
			$changed[] = $comment_id;
		};

		add_action( 'gatherpress_rsvp_schedule_changed', $listen, 9 );

		$this->assertTrue(
			( new Schedule_Change( $post_id ) )->follow( static fn() => $rules->replace( $rows ), $choices )
		);
		remove_action( 'gatherpress_rsvp_schedule_changed', $listen, 9 );

		return $changed;
	}

	/**
	 * The RSVP a moved one was replaced by.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The old RSVP.
	 *
	 * @return int Its comment ID, or 0.
	 */
	private function moved_to( int $comment_id ): int {
		return (int) get_comment_meta( $comment_id, Schedule_Change::MOVED_TO_META, true );
	}

	/**
	 * RSVPs move to the next occurrence, as new ones, and the old ones become a record.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::follow
	 * @covers ::finish
	 * @covers ::removed
	 * @covers ::batch
	 * @covers ::query_args
	 * @covers ::apply
	 * @covers ::move
	 * @covers ::can_take
	 * @covers ::stored_identity
	 * @covers ::copy_meta
	 * @covers ::mark
	 * @covers ::label
	 *
	 * @return void
	 */
	public function test_moves(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );
		$absent  = $this->respond( $post_id, '12', 0, 'not_attending' );
		$stays   = $this->respond( $post_id, '05' );
		$fired   = array();

		add_comment_meta( $old, 'gatherpress_custom_diet', wp_slash( 'No "nuts" \\ dairy' ) );
		add_comment_meta( $old, 'gatherpress_event_updates_opt_in', '1' );
		add_comment_meta( $old, 'unrelated', 'x' );
		add_action(
			'gatherpress_rsvp_schedule_changed',
			static function ( ...$args ) use ( &$fired ): void {
				$fired[] = $args;
			},
			10,
			4
		);

		$this->assertSame( array( $old ), $this->change( $post_id, array( 'default' => 'next' ) ) );

		$new  = $this->moved_to( $old );
		$link = Occurrence_Link::get_instance();

		$this->assertNotSame( 0, $new );
		$this->assertNotSame( $old, $new );
		$this->assertSame( '20990202T190000', $link->occurrence_of( $new ) );
		$this->assertSame( '20990112T190000', $link->occurrence_of( $old ), 'It is never linked anew.' );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $new ) );
		$this->assertSame( Status::NO_STATUS, Storage::get_status( $old ) );
		$this->assertSame( Status::NOT_ATTENDING, Storage::get_status( $absent ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $stays ) );
		$this->assertSame( 'No "nuts" \\ dairy', get_comment_meta( $new, 'gatherpress_custom_diet', true ) );
		$this->assertSame( '1', get_comment_meta( $new, 'gatherpress_event_updates_opt_in', true ) );
		$this->assertSame( '', get_comment_meta( $new, 'unrelated', true ) );
		$this->assertSame( array( array( $old, Schedule_Change::MOVED, $new, $post_id ) ), $fired );
		$this->assertSame( 'Moved to another occurrence', Schedule_Change::label( $old ) );
		$this->assertSame( '', Schedule_Change::label( $new ) );
	}

	/**
	 * Without a choice, or with one to keep them, RSVPs stay as they were.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_keeps(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );

		$this->assertSame( array(), $this->change( $post_id, array() ) );
		$this->assertSame(
			array(),
			( new Schedule_Change( $this->one_off() ) )->finish(),
			'An event that does not repeat.'
		);

		$post_id = $this->series();
		$kept    = $this->respond( $post_id, '12' );
		$choices = array(
			'default'     => 'cancel',
			'occurrences' => array( '20990112T190000' => 'keep' ),
		);

		$this->assertSame( array(), $this->change( $post_id, $choices ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $kept ) );
	}

	/**
	 * RSVPs are canceled by choice, or when there is nowhere to move them, and don't stop a new response later.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers ::mark
	 * @covers ::label
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 * @covers \GatherPress\Core\Rsvp\Storage::query_args
	 * @covers \GatherPress\Core\Rsvp\Storage::get_many
	 * @covers \GatherPress\Core\Rsvp\Form::get_existing_rsvp_id
	 *
	 * @return void
	 */
	public function test_cancels_and_restores(): void {
		$post_id  = $this->series();
		$previous = ( new Event( $post_id ) )->rules()->all();
		$old      = $this->respond( $post_id, '12', 'ann@example.test' );
		$count    = static fn(): array => Occurrence_Link::get_instance()->count_rsvps(
			$post_id,
			Schedule_Change::AFFECTED_STATUSES
		);

		// One without a status.
		$this->orphan_rsvp( $post_id, '20990119T190000' );

		$this->assertSame(
			array(
				'20990112T190000' => array(
					'total'    => 1,
					'matching' => 1,
				),
				'20990119T190000' => array(
					'total'    => 1,
					'matching' => 0,
				),
			),
			$count()
		);
		$this->assertSame( array( $old ), $this->change( $post_id, array( 'default' => 'cancel' ) ) );
		$this->assertSame( array( '20990119T190000' ), array_keys( $count() ) );
		$this->assertSame( array(), Occurrence_Link::get_instance()->count_rsvps( 0, array() ) );
		$this->assertSame( 0, $this->moved_to( $old ) );
		$this->assertSame( Status::NO_STATUS, Storage::get_status( $old ) );
		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $old ) );

		// The occurrence comes back, and the old RSVP is still only a record.
		( new Event( $post_id ) )->rules()->replace( array( $previous[0]->to_meta() ) );
		Occurrence_Link::get_instance()->show( $post_id, '20990112T190000' );

		$storage = new Storage( $post_id, '20990112T190000' );

		$this->assertSame( array(), $storage->all() );
		$this->assertFalse( Form::get_instance()->has_duplicate_rsvp( $post_id, 'ann@example.test' ) );

		$new = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->assertNotSame( $old, $new );
		$this->assertCount( 1, $storage->all() );
		$this->assertTrue( Form::get_instance()->has_duplicate_rsvp( $post_id, 'ann@example.test' ) );
	}

	/**
	 * Attendees get the free spots before the waiting list, each in order, and the rest wait.
	 *
	 * @since TBD
	 *
	 * @covers ::batch
	 * @covers ::move
	 * @covers \GatherPress\Core\Rsvp\Response\Collection::waiting_list
	 *
	 * @return void
	 */
	public function test_full_occurrence(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		$attending = array( $this->respond( $post_id, '12' ), $this->respond( $post_id, '12' ) );
		$waiting   = array( $this->respond( $post_id, '12' ), $this->respond( $post_id, '12' ) );

		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $waiting[0] ) );

		$there = $this->respond( $post_id, '20990202T190000' );

		$this->assertSame(
			array_merge( $attending, $waiting ),
			$this->change( $post_id, array( 'default' => 'next' ) )
		);
		$this->assertSame( Status::ATTENDING, Storage::get_status( $there ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $this->moved_to( $attending[0] ) ) );

		// The order free spots fill in.
		$list = ( new Collection( ( new Storage( $post_id, '20990202T190000' ) )->all() ) )->waiting_list();

		$this->assertSame(
			array_map( array( $this, 'moved_to' ), array( $attending[1], $waiting[0], $waiting[1] ) ),
			array_map( static fn( State $state ): int => (int) $state->comment->comment_ID, $list )
		);
	}

	/**
	 * Someone who already answered for the new occurrence keeps that answer.
	 *
	 * @since TBD
	 *
	 * @covers ::move
	 *
	 * @return void
	 */
	public function test_existing_response_stands(): void {
		$post_id  = $this->series();
		$user_id  = $this->factory()->user->create();
		$old      = $this->respond( $post_id, '12', $user_id );
		$existing = $this->respond( $post_id, '20990202T190000', $user_id, 'not_attending' );

		$this->change( $post_id, array( 'default' => 'next' ) );

		$this->assertSame( 0, $this->moved_to( $old ) );
		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $old ) );
		$this->assertSame( Status::NOT_ATTENDING, Storage::get_status( $existing ) );

		// They aren't told they have an RSVP there, since they said they aren't going.
		$this->run_mail_jobs();
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'your RSVP for it was canceled', $this->sent[0]['message'] );
	}

	/**
	 * An RSVP to the new occurrence that isn't approved is neither doubled nor approved.
	 *
	 * @since TBD
	 *
	 * @covers ::move
	 * @covers ::holds_place
	 * @covers \GatherPress\Core\Rsvp\Storage::get
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 *
	 * @return void
	 */
	public function test_unapproved_response_on_the_target(): void {
		$expected = array(
			'hold' => 'waiting to be confirmed',
			'spam' => 'your RSVP for it was canceled',
		);

		foreach ( $expected as $approval => $message ) {
			$this->sent = array();
			$post_id    = $this->series();
			$old        = $this->respond( $post_id, '12', 'ann@example.test' );
			$existing   = $this->respond( $post_id, '20990202T190000', 'ann@example.test' );

			wp_set_comment_status( $existing, $approval );
			$this->change( $post_id, array( 'default' => 'next' ) );
			$this->run_mail_jobs();

			$this->assertSame( 'hold' === $approval ? $existing : 0, $this->moved_to( $old ) );
			$this->assertSame( array(), ( new Storage( $post_id, '20990202T190000' ) )->all(), 'No second RSVP.' );
			$this->assertStringContainsString( $message, $this->sent[0]['message'] );
		}
	}

	/**
	 * Once its RSVPs are canceled an event can stop repeating, and they aren't responses to it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::refuse_merging_occurrences
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrences_with_rsvps
	 * @covers \GatherPress\Core\Rsvp\Storage::query_args
	 * @covers \GatherPress\Core\Rsvp\Form::get_existing_rsvp_id
	 *
	 * @return void
	 */
	public function test_stops_repeating_after_canceling(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->change( $post_id, array( 'default' => 'cancel' ) );

		$this->assertContains( '20990112T190000', Occurrence_Link::get_instance()->occurrences_with_rsvps( $post_id ) );
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array() ) );
		$this->assertSame( array(), ( new Storage( $post_id ) )->all() );
		$this->assertFalse( Form::get_instance()->has_duplicate_rsvp( $post_id, 'ann@example.test' ) );

		$rsvp = new Rsvp( $post_id );

		$rsvp->save( 'ann@example.test', 'attending' );
		$this->assertNotSame( $old, (int) $rsvp->get( 'ann@example.test' )['comment_id'] );
		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $old ) );
	}

	/**
	 * When something fails partway, the people already changed are still told, and a deleted RSVP is left out.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 *
	 * @return void
	 */
	public function test_failure_partway_still_emails(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );

		$second = $this->respond( $post_id, '19', 'ann@example.test' );
		$third  = $this->respond( $post_id, '26', 'bob@example.test' );

		$calls = 0;
		$throw = static function () use ( &$calls ): void {
			if ( 3 === ++$calls ) {
				throw new RuntimeException( 'Stop.' );
			}
		};

		add_action( 'gatherpress_rsvp_schedule_changed', $throw );

		try {
			$this->change( $post_id, array( 'default' => 'cancel' ) );
			$this->fail( 'The callback throws.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Stop.', $exception->getMessage() );
		}

		wp_delete_comment( $second, true );
		$this->run_mail_jobs();

		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $third ) );
		$this->assertSame( array( 'ann@example.test', 'bob@example.test' ), array_column( $this->sent, 'to' ) );
		$this->assertSame( 1, substr_count( $this->sent[0]['message'], 'your RSVP for it was canceled' ) );
	}

	/**
	 * Everyone attending any removed occurrence gets a spot before anyone waiting for one.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_attendees_go_first_across_occurrences(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		$early = array( $this->respond( $post_id, '12' ), $this->respond( $post_id, '12' ) );
		$waits = $this->respond( $post_id, '12' );
		$later = $this->respond( $post_id, '19' );

		$this->assertSame(
			array( ...$early, $later, $waits ),
			$this->change( $post_id, array( 'default' => 'next' ) )
		);
	}

	/**
	 * The email reads what holds when it goes out: a second move, a declined RSVP, and a deleted record.
	 *
	 * @since TBD
	 *
	 * @covers ::replacement
	 * @covers ::announce
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipients
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 *
	 * @return void
	 */
	public function test_email_follows_later_changes(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12', 'ann@example.test' );
		$bob     = $this->respond( $post_id, '12', 'bob@example.test' );

		$this->respond( $post_id, '19', 'ann@example.test' );
		$this->change( $post_id, array( 'default' => 'next' ) );

		// Ann's new RSVP moves again, Bob declines the new one, and Ann's first record is deleted.
		$again = $this->respond( $post_id, '20990302T190000', 'ann@example.test' );
		$moved = $this->moved_to( $ann );

		update_comment_meta( $moved, Schedule_Change::MOVED_TO_META, $again );
		wp_delete_object_term_relationships( $moved, Status::TAXONOMY );
		( new Rsvp( $post_id, '20990202T190000' ) )->save( 'bob@example.test', 'not_attending' );

		$this->assertSame( $again, Schedule_Change::replacement( $ann ) );
		$this->assertSame( 0, Schedule_Change::replacement( $again ) );

		// A line that leads back to itself still ends.
		update_comment_meta( $again, Schedule_Change::MOVED_TO_META, $moved );
		$this->assertSame( $again, Schedule_Change::replacement( $ann ) );
		delete_comment_meta( $again, Schedule_Change::MOVED_TO_META );

		wp_delete_comment( $ann, true );
		$this->run_mail_jobs();

		$messages = array_column( $this->sent, 'message', 'to' );

		$this->assertNotSame( 0, $this->moved_to( $bob ) );
		$this->assertStringContainsString( 'Your RSVP is now for March 2, 2099', $messages['ann@example.test'] );
		$this->assertStringContainsString( 'your RSVP for it was canceled', $messages['bob@example.test'] );
		$this->assertStringNotContainsString( 'View or change your RSVP', $messages['bob@example.test'] );
	}

	/**
	 * An RSVP a moderator holds while the ones before it are moved is left as it is.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers ::attempt
	 *
	 * @return void
	 */
	public function test_held_meanwhile(): void {
		$post_id = $this->series();
		$first   = $this->respond( $post_id, '12' );
		$held    = $this->respond( $post_id, '12' );
		$hold    = static fn(): bool => wp_set_comment_status( $held, 'hold' );

		add_action( 'gatherpress_rsvp_schedule_changed', $hold );

		$this->assertSame( array( $first ), $this->change( $post_id, array( 'default' => 'next' ) ) );
		$this->assertSame( '', Schedule_Change::label( $held ) );
		$this->assertSame( 0, $this->moved_to( $held ) );
	}

	/**
	 * Someone already emailed isn't emailed again when their first RSVP is deleted between batches.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipients
	 * @covers \GatherPress\Core\Mailer::get_batch
	 * @covers \GatherPress\Core\Mailer::page_id
	 *
	 * @return void
	 */
	public function test_batches_email_each_person_once(): void {
		$post_id = $this->series();
		$first   = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->respond( $post_id, '12', 'bob@example.test' );
		$this->respond( $post_id, '19', 'ann@example.test' );

		add_filter( 'gatherpress_email_batch_size', static fn(): int => 1 );
		add_action(
			'gatherpress_email_batch_sent',
			static function () use ( $first ): void {
				wp_delete_comment( $first, true );
			}
		);

		$this->change( $post_id, array( 'default' => 'cancel' ) );
		$this->run_mail_jobs();

		$this->assertSame( array( 'ann@example.test', 'bob@example.test' ), array_column( $this->sent, 'to' ) );
	}

	/**
	 * The email doesn't offer an occurrence a later change removed too, or say that an RSVP kept there was canceled.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 *
	 * @return void
	 */
	public function test_email_leaves_out_a_removed_target(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->change( $post_id, array( 'default' => 'next' ) );

		$rules = ( new Event( $post_id ) )->rules();

		$rules->replace(
			array( array_merge( $rules->all()[0]->to_meta(), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=8;BYDAY=MO' ) ) )
		);
		$this->run_mail_jobs();

		$this->assertStringContainsString(
			'Your RSVP moved to February 2, 2099 7:00 pm, but that date is no longer on the schedule.',
			$this->sent[0]['message']
		);
		$this->assertStringNotContainsString( 'canceled', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'View or change your RSVP', $this->sent[0]['message'] );
	}

	/**
	 * Nobody is told their RSVP was canceled while a later change still has to move it.
	 *
	 * @since TBD
	 *
	 * @covers ::is_pending
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::line
	 *
	 * @return void
	 */
	public function test_email_while_a_later_change_is_unfinished(): void {
		$post_id = $this->series();
		$change  = new Schedule_Change( $post_id );

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->respond( $post_id, '12', 'bob@example.test' );
		$held = $this->respond( $post_id, '12', 'cat@example.test' );
		$this->change( $post_id, array( 'default' => 'next' ) );
		// The later change leaves one that waits for approval on its removed occurrence.
		wp_set_comment_status( $this->moved_to( $held ), 'hold' );

		// February 2 is removed too, and its RSVPs can't be moved yet.
		$rules = ( new Event( $post_id ) )->rules();
		$rows  = array(
			array_merge( $rules->all()[0]->to_meta(), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=8;BYDAY=MO' ) ),
		);

		$this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED ),
			static fn() => $change->follow( static fn() => $rules->replace( $rows ), array( 'default' => 'next' ) )
		);
		$this->assertTrue( $change->is_pending( '20990202T190000' ) );
		$this->assertFalse( $change->is_pending( '20990302T190000' ) );

		// The job has moved only the first by the time the email goes out.
		$this->assertCount( 1, $change->finish( 0 ) );
		$this->assertTrue( $change->carries_on() );
		$this->run_mail_jobs();

		$messages = array_column( $this->sent, 'message', 'to' );

		$this->assertCount( 3, $this->sent );
		$this->assertStringContainsString( 'Your RSVP is now for March 2, 2099', $messages['ann@example.test'] );
		$this->assertStringContainsString(
			'January 12, 2099 7:00 pm is no longer on the schedule. Your RSVP is still being updated.',
			$messages['bob@example.test']
		);
		$this->assertStringNotContainsString( 'canceled', $messages['bob@example.test'] );
		$this->assertStringContainsString(
			'Your RSVP moved to February 2, 2099 7:00 pm, but that date is no longer on the schedule.',
			$messages['cat@example.test']
		);

		// The email about the later change has the date it moved to.
		$this->sent = array();
		Schedule_Change_Job::get_instance()->run( $post_id );
		$this->run_mail_jobs();
		$this->assertFalse( $change->is_pending( '20990202T190000' ) );

		$messages = array_column( $this->sent, 'message', 'to' );

		$this->assertEqualsCanonicalizing( array( 'ann@example.test', 'bob@example.test' ), array_keys( $messages ) );
		$this->assertStringContainsString( 'Your RSVP is now for March 2, 2099', $messages['bob@example.test'] );
	}

	/**
	 * An anonymous RSVP keeps its stored name hidden, and is canceled where it can't stay anonymous.
	 *
	 * @since TBD
	 *
	 * @covers ::can_take
	 * @covers ::stored_identity
	 *
	 * @return void
	 */
	public function test_anonymous(): void {
		foreach ( array( true, false ) as $allowed ) {
			$post_id = $this->series();

			update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

			$old = $this->respond( $post_id, '12', 0, 'attending', 1 );

			update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', $allowed ? 1 : 0 );
			$this->change( $post_id, array( 'default' => 'next' ) );

			$new = $this->moved_to( $old );

			if ( $allowed ) {
				$this->assertSame( '1', get_comment_meta( $new, Rsvp::ANONYMOUS_META_KEY, true ) );
			} else {
				$this->assertSame( 0, $new );
				$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $old ) );
			}
		}
	}

	/**
	 * An event with RSVPs turned off has no occurrence to move to, so they are canceled.
	 *
	 * @since TBD
	 *
	 * @covers ::move
	 * @covers ::can_take
	 *
	 * @return void
	 */
	public function test_target_without_rsvps(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '0' );

		$state  = array_values( Storage::hydrate_many( array( get_comment( $old ) ) ) )[0];
		$target = ( new Event( $post_id ) )->occurrences()->find( '20990202T190000' );

		$this->assertSame(
			0,
			Utility::invoke_hidden_method( new Schedule_Change( $post_id ), 'move', array( $state, $target ) ),
			'Turned off after the target was found.'
		);
		$this->assertSame( array( $old ), $this->change( $post_id, array( 'default' => 'next' ) ) );
		$this->assertSame( 0, $this->moved_to( $old ) );
		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $old ) );
	}

	/**
	 * An RSVP saved without a name moves without one to carry over.
	 *
	 * @since TBD
	 *
	 * @covers ::stored_identity
	 *
	 * @return void
	 */
	public function test_stored_identity(): void {
		$post_id  = $this->series();
		$old      = $this->respond( $post_id, '12', 'ann@example.test' );
		$change   = new Schedule_Change( $post_id );
		$identity = static function () use ( $change, $old ): object {
			$state = array_values( Storage::hydrate_many( array( get_comment( $old ) ) ) )[0];

			return Utility::invoke_hidden_method( $change, 'stored_identity', array( $state ) );
		};

		wp_update_comment(
			array(
				'comment_ID'     => $old,
				'comment_author' => 'Ann',
			)
		);
		$this->assertSame( 'Ann', $identity()->display_name );

		wp_update_comment(
			array(
				'comment_ID'     => $old,
				'comment_author' => '',
			)
		);
		$this->assertFalse( isset( $identity()->display_name ) );
	}

	/**
	 * An RSVP that can't be saved to its new occurrence stays as it was.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 * @covers ::apply
	 * @covers ::move
	 *
	 * @return void
	 */
	public function test_failed_save_leaves_the_rsvp(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );
		$fail    = static fn( string $query ): string =>
			str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, 'gatherpress_rsvp' )
				&& str_contains( $query, 'comment_author' ) ? '' : $query;

		add_filter( 'query', $fail );
		$changed = $this->change( $post_id, array( 'default' => 'next' ) );
		remove_filter( 'query', $fail );

		$this->assertSame( array(), $changed );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( '', Schedule_Change::label( $old ) );
		$this->assertFalse( wp_next_scheduled( Mailer::JOB_HOOK ) );
	}

	/**
	 * Only upcoming occurrences this change removed count, not those an earlier one did or that have passed.
	 *
	 * @since TBD
	 *
	 * @covers ::removed
	 *
	 * @return void
	 */
	public function test_removed(): void {
		$post_id  = $this->series();
		$previous = ( new Event( $post_id ) )->rules()->all();

		$this->respond( $post_id, '05' );
		$this->respond( $post_id, '12' );
		$this->orphan_rsvp( $post_id, '20990107T190000' );
		$this->orphan_rsvp( $post_id, '20200106T190000' );
		$this->change( $post_id, array() );

		$past    = Rule::from_meta( array_merge( $previous[0]->to_meta(), array( 'starts_on' => '2020-01-06' ) ) );
		$removed = Utility::invoke_hidden_method(
			new Schedule_Change( $post_id ),
			'removed',
			array( array( $past, $previous[0] ), Occurrence_Link::get_instance()->occurrences_with_rsvps( $post_id ) )
		);

		$this->assertSame( array( '20990112T190000' ), array_column( $removed, 'recurrence_id' ) );
	}

	/**
	 * Each person gets one email with all of their RSVPs, even with event updates off.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::__construct
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::queue
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipients
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipient
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::line
	 *
	 * @return void
	 */
	public function test_emails(): void {
		// The constructor runs at boot, before coverage records, so run it again here.
		Utility::invoke_hidden_method( Schedule_Change_Email::get_instance(), '__construct' );

		$post_id = $this->series();

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Book club',
			)
		);

		$first = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->respond( $post_id, '19', 'ann@example.test' );
		$this->respond( $post_id, '19', 'bob@example.test' );
		update_comment_meta( $first, 'gatherpress_event_updates_opt_in', '0' );

		$this->change(
			$post_id,
			array(
				'default'     => 'cancel',
				'occurrences' => array( '20990112T190000' => 'next' ),
			)
		);
		$this->assertSame( array(), $this->sent, 'The email waits for the job.' );
		$this->run_mail_jobs();

		$messages = array_column( $this->sent, 'message', 'to' );

		$this->assertCount( 2, $this->sent );
		$this->assertSame( 'Your RSVP for Book club changed', $this->sent[0]['subject'] );
		$this->assertStringContainsString( 'Your RSVP is now for', $messages['ann@example.test'] );
		$this->assertStringContainsString( 'your RSVP for it was canceled', $messages['ann@example.test'] );
		$this->assertStringContainsString( 'View or change your RSVP', $messages['ann@example.test'] );
		$this->assertStringNotContainsString( 'Your RSVP is now for', $messages['bob@example.test'] );
		$this->assertStringNotContainsString( 'View or change your RSVP', $messages['bob@example.test'] );
	}

	/**
	 * The button uses the site's own word for RSVP.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::compose
	 * @covers \GatherPress\Core\Event\Email::strings
	 *
	 * @return void
	 */
	public function test_email_button_uses_filtered_string(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->change( $post_id, array( 'occurrences' => array( '20990112T190000' => 'next' ) ) );

		// Added after the change is queued: the wording is read when the email is composed, for its recipient.
		add_filter(
			'gatherpress_email_strings',
			static fn( array $strings, int $event_id ): array => $post_id === $event_id
				? array( 'change_rsvp_button' => 'Change attendance' )
				: $strings,
			10,
			2
		);
		$this->run_mail_jobs();

		$this->assertMatchesRegularExpression( '#>\s*Change attendance\s*</a>#', $this->sent[0]['message'] );
	}

	/**
	 * Someone moved to the waiting list is told so, and a deleted RSVP emails nobody.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::queue
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipients
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::recipient
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::line
	 *
	 * @return void
	 */
	public function test_email_edges(): void {
		$email   = Schedule_Change_Email::get_instance();
		$post_id = $this->series();
		$line    = static fn(
			string $old,
			?string $current,
			Status $status,
			bool $held = false,
			bool $waits = false
		): string => Utility::invoke_hidden_method(
			$email,
			'line',
			array( $post_id, $old, $current, $status, $held, $waits )
		);

		$this->assertStringContainsString(
			'on the waiting list for',
			$line( '20990112T190000', '20990202T190000', Status::WAITING_LIST )
		);
		$this->assertStringContainsString(
			'waiting to be confirmed',
			$line( '20990112T190000', '20990202T190000', Status::ATTENDING, true )
		);
		$this->assertStringContainsString( 'canceled', $line( 'gone', null, Status::NO_STATUS ) );
		$this->assertStringContainsString(
			'still being updated',
			$line( '20990112T190000', '20990209T190000', Status::ATTENDING, false, true )
		);
		$this->assertFalse( $email->queue( $post_id, array( 999999 => '20990112T190000' ) ) );
		$this->assertNull( Utility::invoke_hidden_method( $email, 'recipient', array( 0 ) ) );
		$this->assertSame( array(), Utility::invoke_hidden_method( $email, 'recipients', array( array() ) ) );

		// One is still there, and one was deleted after the email was queued.
		$payload = array(
			'rsvps' => array(
				array( $this->respond( $post_id, '12' ) => '20990112T190000' ),
				array( 999999 => '20990112T190000' ),
			),
		);

		$this->assertCount( 1, Utility::invoke_hidden_method( $email, 'recipients', array( $payload ) ) );
	}

	/**
	 * Saving the event with a choice carries it out, and leaving it out keeps RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Field::update_value
	 * @covers \GatherPress\Core\Event\Repeat\Field::apply
	 * @covers \GatherPress\Core\Event\Repeat\Field::schema
	 *
	 * @return void
	 */
	public function test_saving_the_event(): void {
		$pattern = array_merge( $this->weekly(), array( 'interval' => 4 ) );

		foreach ( array( false, true ) as $chosen ) {
			$post_id = $this->series();
			$old     = $this->respond( $post_id, '12' );
			$value   = array( 'pattern' => $pattern );

			if ( $chosen ) {
				$value['rsvps'] = array( 'default' => 'next' );
			}

			$request = new WP_REST_Request( 'POST', "/wp/v2/gatherpress_events/{$post_id}" );

			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'gatherpress_repeat' => $value ) ) );

			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( $chosen, 0 !== $this->moved_to( $old ) );
			$this->assertSame( 4, $response->get_data()['gatherpress_repeat']['pattern']['interval'] );
		}
	}

	/**
	 * RSVPs end up where the preview says, both with an occurrence that moves within its week and with one left over.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 * @covers \GatherPress\Core\Event\Repeat\Changes::changes
	 *
	 * @return void
	 */
	public function test_save_matches_the_preview(): void {
		$post_id = $this->series( array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,WE,FR' ) );
		$rsvps   = array(
			'20990114T190000' => $this->respond( $post_id, '14' ),
			'20990116T190000' => $this->respond( $post_id, '16' ),
		);
		$value   = array(
			'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'TH' ) ) ),
			'rsvps'   => array( 'default' => 'next' ),
		);
		$data    = $this->preview_data( $post_id, $value, $this->meta() );
		$moved   = array();
		$targets = array();

		foreach ( $data['moved']['occurrences'] as $pair ) {
			$moved[ $pair['from']['id'] ] = $pair['to']['id'];
		}

		foreach ( $data['removed']['occurrences'] as $entry ) {
			$targets[ $entry['id'] ] = $entry['targets']['next']['id'] ?? null;
		}

		$moved   = array_intersect_key( $moved, $rsvps );
		$targets = array_intersect_key( $targets, $rsvps );

		$this->assertSame( array( '20990115T190000' ), array_values( $moved ) );
		$this->assertCount( 1, $targets );

		$request = new WP_REST_Request( 'POST', "/wp/v2/gatherpress_events/{$post_id}" );

		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'gatherpress_repeat' => $value ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$link = Occurrence_Link::get_instance();
		$kept = $rsvps[ array_key_first( $moved ) ];
		$left = $rsvps[ array_key_first( $targets ) ];

		$this->assertSame( reset( $moved ), $link->occurrence_of( $kept ) );
		$this->assertSame( '', Schedule_Change::label( $kept ), 'It moved with its occurrence.' );
		$this->assertSame( reset( $targets ), $link->occurrence_of( $this->moved_to( $left ) ) );
	}

	/**
	 * Run something while the database refuses some queries.
	 *
	 * @since TBD
	 *
	 * @param string[] $parts    What a refused query has in it, each of them.
	 * @param callable $callback What to run.
	 *
	 * @return mixed What it returns.
	 */
	private function refusing( array $parts, callable $callback ): mixed {
		global $wpdb;

		$refuse     = static function ( string $query ) use ( $parts ): string {
			foreach ( $parts as $part ) {
				if ( ! str_contains( $query, $part ) ) {
					return $query;
				}
			}

			return 'SELECT refused FROM gatherpress_no_such_table';
		};
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $refuse );

		try {
			return $callback();
		} finally {
			remove_filter( 'query', $refuse );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Run something while emails can't be queued.
	 *
	 * @since TBD
	 *
	 * @param callable $callback What to run.
	 *
	 * @return mixed What it returns.
	 */
	private function without_queue( callable $callback ): mixed {
		$refuse = static fn( mixed $pre, object $event ): mixed => Mailer::JOB_HOOK === $event->hook ? false : $pre;

		add_filter( 'pre_schedule_event', $refuse, 10, 2 );

		try {
			return $callback();
		} finally {
			remove_filter( 'pre_schedule_event', $refuse );
		}
	}

	/**
	 * How many RSVPs the editor says are left.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $what    The property: `unfinished_rsvps`, `unsent_rsvp_emails` or `finishing_rsvps`.
	 *
	 * @return int|bool The number, or whether the job carries on.
	 */
	private function reported( int $post_id, string $what = 'unfinished_rsvps' ): int|bool {
		$response = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/gatherpress_events/{$post_id}" ) );

		return $response->get_data()['gatherpress_repeat'][ $what ];
	}

	/**
	 * Ask the route to try the RSVPs again.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return WP_REST_Response The response.
	 */
	private function retry( int $post_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/repeat-rsvps-retry' );

		$request->set_param( 'post_id', $post_id );

		return rest_do_request( $request );
	}

	/**
	 * RSVPs that can't be saved are reported to organizers, and a retry moves each once.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::finish
	 * @covers ::record
	 * @covers ::pending
	 * @covers ::save_pending
	 * @covers ::forget_finished
	 * @covers ::counts
	 * @covers ::moves
	 * @covers ::unfinished
	 * @covers \GatherPress\Core\Event\Repeat\Field::get_value
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::retry_repeat_rsvps
	 *
	 * @return void
	 */
	public function test_reports_and_retries(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12', 'ann@example.test' );
		$bob     = $this->respond( $post_id, '19', 'bob@example.test' );
		$changed = $this->refusing(
			array( 'INSERT INTO', 'comment_author', 'ann@example.test' ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( array( $bob ), $changed, 'The others are moved.' );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $ann ) );
		$this->assertSame( 1, $this->reported( $post_id ) );
		$this->assertSame(
			array(
				'20990112T190000' => array(
					'choice' => 'next',
					'start'  => '2099-01-12 19:00:00 UTC',
				),
			),
			get_post_meta( $post_id, Schedule_Change::PENDING_META, true ),
			'What was chosen is kept only for those left.'
		);

		// Only someone who can edit the event is told, or can retry.
		$organizer = get_current_user_id();

		wp_set_current_user( $this->factory()->user->create() );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertSame( 403, $this->retry( $post_id )->get_status() );
		wp_set_current_user( $organizer );

		$this->run_mail_jobs();
		$this->assertSame( array( 'bob@example.test' ), array_column( $this->sent, 'to' ) );

		$response = $this->retry( $post_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::NOTHING_LEFT, $response->get_data() );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::PENDING_META ) );
		$this->assertSame( Schedule_Change::MOVED, get_comment( $ann )->comment_approved );
		$this->assertSame(
			'20990202T190000',
			Occurrence_Link::get_instance()->occurrence_of( $this->moved_to( $ann ) )
		);

		// Again, with nothing left to do.
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->run_mail_jobs();
		$this->assertSame( array( 'bob@example.test', 'ann@example.test' ), array_column( $this->sent, 'to' ) );
		$this->assertCount( 2, ( new Storage( $post_id, '20990202T190000' ) )->all() );
	}

	/**
	 * A move whose link can't be saved is undone, and neither announced nor emailed, and a retry finishes it.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers ::together
	 * @covers ::forget_undone
	 * @covers ::mark
	 *
	 * @return void
	 */
	public function test_link_not_saved(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12', 'ann@example.test' );
		$changed = $this->refusing(
			array( 'INSERT', Schedule_Change::MOVED_TO_META ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( array(), $changed );
		$this->assertSame( array(), ( new Storage( $post_id, '20990202T190000' ) )->all(), 'Nobody has both.' );
		$this->assertSame( '', Schedule_Change::label( $old ), 'It is not a record yet.' );
		$this->assertSame( 1, $this->reported( $post_id ) );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'Nobody is told that their RSVP was canceled.' );

		$this->retry( $post_id );

		$there = ( new Storage( $post_id, '20990202T190000' ) )->all();

		$this->assertCount( 1, $there );
		$this->assertSame( (int) $there[0]->comment->comment_ID, $this->moved_to( $old ) );
		$this->run_mail_jobs();
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'Your RSVP is now for February 2, 2099', $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'canceled', $this->sent[0]['message'] );
	}

	/**
	 * An RSVP that can't be marked is left as it was, and what the attendee does meanwhile stands.
	 *
	 * @since TBD
	 *
	 * @covers ::mark
	 *
	 * @return void
	 */
	public function test_mark_not_saved(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( 0, $this->moved_to( $old ), 'The link is undone with the rest.' );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( 1, $this->reported( $post_id ) );

		// As a database without transactions leaves it.
		$new = $this->respond( $post_id, '20990202T190000', 'ann@example.test', 'not_attending' );

		update_comment_meta( $old, Schedule_Change::MOVED_TO_META, $new );
		$this->retry( $post_id );

		$this->assertSame( Schedule_Change::CANCELED, get_comment( $old )->comment_approved );
		$this->assertSame( 0, $this->moved_to( $old ), 'The link of the first try is gone.' );
	}

	/**
	 * A new RSVP saved without its status doesn't count as one, and a retry completes it.
	 *
	 * @since TBD
	 *
	 * @covers ::move
	 * @covers ::is_partly_saved
	 *
	 * @return void
	 */
	public function test_status_not_saved(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12', 'ann@example.test' );

		$this->refusing(
			array( 'INSERT', 'term_relationships' ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( 1, $this->reported( $post_id ) );
		$this->assertSame( array(), ( new Storage( $post_id, '20990202T190000' ) )->all() );

		// As a database without transactions leaves it.
		$half = $this->respond( $post_id, '20990202T190000', 'ann@example.test' );

		wp_delete_object_term_relationships( $half, Status::TAXONOMY );
		$this->retry( $post_id );

		$there = ( new Storage( $post_id, '20990202T190000' ) )->all();

		$this->assertCount( 1, $there );
		$this->assertSame( Status::ATTENDING, $there[0]->data->status );
		$this->assertSame( (int) $there[0]->comment->comment_ID, $this->moved_to( $old ) );
	}

	/**
	 * The schedule isn't saved without the choices, so none can be lost.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 * @covers ::record
	 * @covers ::save_pending
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_choices_not_saved(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );
		$rules   = ( new Event( $post_id ) )->rules();
		$before  = $rules->all()[0]->to_meta();
		$rows    = array( array_merge( $before, array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4;BYDAY=MO' ) ) );
		$refused = array(
			'The choices.'        => array( 'INSERT', Schedule_Change::PENDING_META ),
			'The RSVPs, counted.' => array( 'COUNT( r.object_id ) AS matching' ),
		);

		foreach ( $refused as $what => $parts ) {
			$result = $this->refusing(
				$parts,
				static fn() => ( new Schedule_Change( $post_id ) )->follow(
					static fn() => $rules->replace( $rows ),
					array( 'default' => 'next' )
				)
			);

			$this->assertWPError( $result, $what );
			$this->assertSame( 'gatherpress_rules_not_carried', $result->get_error_code(), $what );
			$this->assertSame( $before, ( new Event( $post_id ) )->rules()->all()[0]->to_meta(), $what );
			$this->assertSame( Status::ATTENDING, Storage::get_status( $old ), $what );
			$this->assertSame( 0, ( new Schedule_Change( $post_id ) )->unfinished(), $what );
		}
	}

	/**
	 * What an earlier callback refused, or another event's change, isn't recorded.
	 *
	 * @since TBD
	 *
	 * @covers ::follow
	 *
	 * @return void
	 */
	public function test_follows_only_its_own_write(): void {
		$post_id = $this->series();
		$rule    = ( new Event( $post_id ) )->rules()->all();
		$seen    = array();

		$this->respond( $post_id, '12' );

		$result = ( new Schedule_Change( $post_id ) )->follow(
			static function () use ( $post_id, $rule, &$seen ): bool {
				foreach ( array( array( true, 0 ), array( false, $post_id ) ) as $args ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ours.
					$seen[] = apply_filters( 'gatherpress_event_rules_write_result', $args[0], $args[1], $rule, null );
				}

				return false;
			},
			array( 'default' => 'next' )
		);

		$this->assertFalse( $result );
		$this->assertSame( array( true, false ), $seen );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::PENDING_META ) );
	}

	/**
	 * A run cut short leaves the rest to the next one, and nobody is moved or emailed twice.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_resumes_when_cut_short(): void {
		$post_id = $this->series();
		$first   = $this->respond( $post_id, '12', 'ann@example.test' );
		$second  = $this->respond( $post_id, '19', 'bob@example.test' );
		$throw   = static function (): void {
			throw new RuntimeException( 'Stop.' );
		};

		add_action( 'gatherpress_rsvp_schedule_changed', $throw );

		try {
			$this->change( $post_id, array( 'default' => 'cancel' ) );
			$this->fail( 'The callback throws.' );
		} catch ( RuntimeException ) {
			$this->assertSame( 1, $this->reported( $post_id ) );
		}

		remove_action( 'gatherpress_rsvp_schedule_changed', $throw );

		$this->assertSame( array( $second ), ( new Schedule_Change( $post_id ) )->finish() );
		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $first ) );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->run_mail_jobs();
		$this->assertSame( array( 'ann@example.test', 'bob@example.test' ), array_column( $this->sent, 'to' ) );
	}

	/**
	 * The next schedule change tries again, except for an occurrence that is back or is kept this time.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::pending
	 *
	 * @return void
	 */
	public function test_later_changes(): void {
		$post_id = $this->series();
		$weekly  = ( new Event( $post_id ) )->rules()->all()[0]->to_meta();
		$old     = $this->respond( $post_id, '12' );
		$change  = new Schedule_Change( $post_id );
		$refused = fn( array $choices ): array => $this->refusing(
			array( 'UPDATE', Schedule_Change::CANCELED ),
			fn(): array => $this->change( $post_id, $choices )
		);
		$restore = static fn(): bool|WP_Error => $change->follow(
			static fn() => ( new Event( $post_id ) )->rules()->replace( array( $weekly ) ),
			array()
		);

		$refused( array( 'default' => 'cancel' ) );
		$this->assertSame( 1, $change->unfinished() );

		// Back on the schedule, its RSVP counts again.
		$this->assertTrue( $restore() );
		$this->assertSame( 0, $change->unfinished() );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::PENDING_META ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );

		// Removed again, and kept, even with the first choice still saved.
		$this->assertNotFalse(
			update_post_meta(
				$post_id,
				Schedule_Change::PENDING_META,
				array(
					'20990112T190000' => array(
						'choice' => 'cancel',
						'start'  => '2099-01-12 19:00:00 UTC',
					),
					'20990119T190000' => 'Not one of ours.',
				)
			)
		);
		$this->assertSame( 0, $change->unfinished() );
		$this->assertSame( array(), $this->change( $post_id, array( 'default' => 'keep' ) ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( 0, $change->unfinished() );

		// Removed once more, and the next change finishes the job without a choice of its own.
		$this->assertTrue( $restore() );
		$refused( array( 'default' => 'cancel' ) );
		$this->assertSame( array( $old ), $this->change( $post_id, array() ) );
		$this->assertSame( 0, $change->unfinished() );
	}

	/**
	 * RSVPs of all-day occurrences are reported and moved too.
	 *
	 * @since TBD
	 *
	 * @covers ::moves
	 * @covers ::pending
	 * @covers ::unfinished
	 *
	 * @return void
	 */
	public function test_all_day(): void {
		$post_id = $this->series(
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 1440,
			)
		);
		$old     = $this->respond( $post_id, '20990112' );

		$this->assertNotSame( 0, $old );
		$this->refusing(
			array( 'INSERT', Schedule_Change::MOVED_TO_META ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);
		$this->assertSame( 1, $this->reported( $post_id ) );
		$this->assertSame( array( $old ), ( new Schedule_Change( $post_id ) )->finish() );
		$this->assertSame( '20990202', Occurrence_Link::get_instance()->occurrence_of( $this->moved_to( $old ) ) );
		$this->assertSame( 0, $this->reported( $post_id ) );
	}

	/**
	 * When the RSVPs can't be counted, none is taken as finished.
	 *
	 * @since TBD
	 *
	 * @covers ::counts
	 * @covers ::left
	 * @covers ::unfinished
	 * @covers ::forget_finished
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_not_counted(): void {
		$post_id = $this->series();
		$change  = new Schedule_Change( $post_id );

		$this->respond( $post_id, '12' );
		$this->respond( $post_id, '12' );
		$this->refusing(
			array( 'UPDATE', Schedule_Change::CANCELED ),
			fn(): array => $this->change( $post_id, array( 'default' => 'cancel' ) )
		);

		$pending = get_post_meta( $post_id, Schedule_Change::PENDING_META, true );

		$this->assertSame( 2, $change->unfinished() );
		$this->refusing(
			array( 'COUNT( r.object_id ) AS matching' ),
			function () use ( $change, $pending ): void {
				$this->assertSame( 1, $change->unfinished(), 'One for each occurrence.' );
				Utility::invoke_hidden_method( $change, 'forget_finished', array( $pending ) );
			}
		);
		$this->assertSame( $pending, get_post_meta( $post_id, Schedule_Change::PENDING_META, true ) );
	}

	/**
	 * Only someone who can edit the event can ask, for an event, and not during another save.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::repeat_rsvps_retry_route
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::retry_repeat_rsvps
	 *
	 * @return void
	 */
	public function test_retry_route(): void {
		global $wpdb;

		$post_id = $this->series();
		$ask     = static function ( int $id ): array {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/repeat-rsvps-retry' );

			$request->set_param( 'post_id', $id );

			$response = rest_do_request( $request );

			return array( $response->get_status(), $response->get_data()['code'] ?? '' );
		};

		wp_set_current_user( 0 );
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

	/**
	 * A date that comes back after a failed move has its RSVP, and the attendee has no other.
	 *
	 * @since TBD
	 *
	 * @covers ::together
	 *
	 * @return void
	 */
	public function test_date_back_after_a_failed_move(): void {
		$post_id = $this->series();
		$weekly  = ( new Event( $post_id ) )->rules()->all()[0]->to_meta();
		$old     = $this->respond( $post_id, '12' );

		$this->refusing(
			array( 'INSERT', Schedule_Change::MOVED_TO_META ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);
		( new Schedule_Change( $post_id ) )->follow(
			static fn() => ( new Event( $post_id ) )->rules()->replace( array( $weekly ) ),
			array()
		);

		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		$this->assertSame( array(), ( new Storage( $post_id, '20990202T190000' ) )->all() );
	}

	/**
	 * An RSVP nobody can be found for, as from a deleted account, stays as it is and isn't reported.
	 *
	 * @since TBD
	 *
	 * @covers ::left
	 * @covers ::batch
	 *
	 * @return void
	 */
	public function test_deleted_account(): void {
		$post_id = $this->series();
		$user_id = $this->factory()->user->create();
		$old     = $this->respond( $post_id, '12', $user_id );
		$bob     = $this->respond( $post_id, '12', 'bob@example.test' );

		wp_delete_user( $user_id );

		$this->refusing(
			array( 'UPDATE', Schedule_Change::CANCELED ),
			fn(): array => $this->change( $post_id, array( 'default' => 'cancel' ) )
		);
		$this->assertSame( 1, $this->reported( $post_id ), 'Only the one a retry can change.' );

		$this->retry( $post_id );

		$this->assertSame( 'Canceled with its occurrence', Schedule_Change::label( $bob ) );
		$this->assertSame( '', Schedule_Change::label( $old ) );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::PENDING_META ) );
	}

	/**
	 * RSVPs that are counted but can't be read are still left.
	 *
	 * @since TBD
	 *
	 * @covers ::left
	 *
	 * @return void
	 */
	public function test_counted_but_not_read(): void {
		$post_id = $this->series();
		$empty   = static fn(): array => array();

		$this->respond( $post_id, '12' );
		$this->refusing(
			array( 'UPDATE', Schedule_Change::CANCELED ),
			fn(): array => $this->change( $post_id, array( 'default' => 'cancel' ) )
		);

		add_filter( 'comments_pre_query', $empty );
		$this->assertSame( array(), ( new Schedule_Change( $post_id ) )->finish() );
		$this->assertSame( 1, ( new Schedule_Change( $post_id ) )->unfinished() );
		remove_filter( 'comments_pre_query', $empty );
		$this->assertCount( 1, ( new Schedule_Change( $post_id ) )->finish() );
	}

	/**
	 * Once a removed date has passed, its RSVPs are left alone, and so are entries that can't be read.
	 *
	 * @since TBD
	 *
	 * @covers ::pending
	 *
	 * @return void
	 */
	public function test_date_passed(): void {
		$post_id = $this->series();
		$old     = $this->respond( $post_id, '12' );

		Occurrence_Link::get_instance()->link( $old, $post_id, '20200106T190000' );

		foreach ( array( '2020-01-06 19:00:00 UTC', 'Not a date.' ) as $start ) {
			update_post_meta(
				$post_id,
				Schedule_Change::PENDING_META,
				array(
					'20200106T190000' => array(
						'choice' => 'next',
						'start'  => $start,
					),
				)
			);

			$this->assertSame( 0, $this->reported( $post_id ) );
			$this->assertSame( array(), ( new Schedule_Change( $post_id ) )->finish() );
			$this->assertSame( Status::ATTENDING, Storage::get_status( $old ) );
		}
	}

	/**
	 * Someone's own RSVP that was saved in part, hiding their name, still hides it once it's completed.
	 *
	 * @since TBD
	 *
	 * @covers ::move
	 * @covers ::can_take
	 *
	 * @return void
	 */
	public function test_partly_saved_stays_anonymous(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$user_id = $this->factory()->user->create();
		$old     = $this->respond( $post_id, '12', $user_id );
		$half    = $this->respond( $post_id, '20990202T190000', $user_id, 'attending', 1 );

		wp_delete_object_term_relationships( $half, Status::TAXONOMY );
		$this->change( $post_id, array( 'default' => 'next' ) );

		$this->assertSame( $half, $this->moved_to( $old ) );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $half ) );
		$this->assertSame( '1', get_comment_meta( $half, Rsvp::ANONYMOUS_META_KEY, true ) );
	}

	/**
	 * A query that failed before RSVPs are counted, as another plugin's, doesn't refuse the schedule.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_earlier_failed_query(): void {
		global $wpdb;

		$post_id = $this->series();
		$link    = Occurrence_Link::get_instance();
		$counts  = array();

		$this->respond( $post_id, '12' );

		// The first count can leave a status nobody has had in the cache, as not found.
		foreach ( array( 'first', 'again' ) as $time ) {
			$this->refusing( array( 'unrelated_option' ), static fn(): bool => delete_option( 'unrelated_option' ) );
			$this->assertNotSame( '', $wpdb->last_error );

			$counts[ $time ] = $link->count_rsvps( $post_id, array( Status::ATTENDING, Status::WAITING_LIST ) );
		}

		$this->assertSame( 1, $counts['first']['20990112T190000']['matching'] );
		$this->assertSame( $counts['first'], $counts['again'] );
	}

	/**
	 * Attendees whose email can't be queued are reported to organizers, and a retry emails each once.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::tell
	 * @covers ::unsent
	 * @covers ::untold
	 * @covers ::is_news
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::reaches
	 * @covers \GatherPress\Core\Event\Repeat\Field::get_value
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::retry_repeat_rsvps
	 *
	 * @return void
	 */
	public function test_unsent_emails(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12', 'ann@example.test' );
		$bob     = $this->respond( $post_id, '19', 'bob@example.test' );
		$changed = $this->without_queue( fn(): array => $this->change( $post_id, array( 'default' => 'next' ) ) );

		$this->assertSame( array( $ann, $bob ), $changed, 'The RSVPs are moved.' );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertSame( 2, $this->reported( $post_id, 'unsent_rsvp_emails' ) );
		$this->assertSame(
			array(
				'unfinished_rsvps'   => 0,
				'unsent_rsvp_emails' => 2,
				'finishing_rsvps'    => false,
			),
			$this->without_queue( fn(): array => $this->retry( $post_id )->get_data() )
		);

		// Only someone who can edit the event is told.
		$organizer = get_current_user_id();

		wp_set_current_user( $this->factory()->user->create() );
		$this->assertSame( 0, $this->reported( $post_id, 'unsent_rsvp_emails' ) );
		wp_set_current_user( $organizer );

		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent );

		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::UNSENT_META ) );
		$this->run_mail_jobs();

		// Again, with nobody left to tell.
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->run_mail_jobs();
		$this->assertSame( array( 'ann@example.test', 'bob@example.test' ), array_column( $this->sent, 'to' ) );
		$this->assertStringContainsString( 'Your RSVP is now for', $this->sent[0]['message'] );
	}

	/**
	 * The next schedule change sends what an earlier one couldn't, even once the event no longer repeats.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::tell
	 *
	 * @return void
	 */
	public function test_unsent_emails_go_with_the_next_change(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->without_queue( fn(): array => $this->change( $post_id, array( 'default' => 'cancel' ) ) );
		( new Schedule_Change( $post_id ) )->follow(
			static fn() => ( new Event( $post_id ) )->rules()->replace( array() ),
			array()
		);
		$this->run_mail_jobs();

		$this->assertSame( array( 'ann@example.test' ), array_column( $this->sent, 'to' ) );
		$this->assertSame( 0, ( new Schedule_Change( $post_id ) )->unsent() );
	}

	/**
	 * Changes are kept when a callback throws while their email is queued.
	 *
	 * @since TBD
	 *
	 * @covers ::tell
	 *
	 * @return void
	 */
	public function test_queue_throws(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12', 'ann@example.test' );
		$throw   = static function (): never {
			throw new RuntimeException( 'No queue.' );
		};

		add_filter( 'gatherpress_email_pre_enqueue_job', $throw );

		try {
			$this->change( $post_id, array( 'default' => 'cancel' ) );
			$this->fail( 'The exception goes on.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'No queue.', $exception->getMessage() );
		}

		remove_filter( 'gatherpress_email_pre_enqueue_job', $throw );
		$this->assertSame(
			array( $ann => '20990112T190000' ),
			get_post_meta( $post_id, Schedule_Change::UNSENT_META, true )
		);
	}

	/**
	 * Changes there is nothing left to say about, or nobody to tell, aren't reported or emailed.
	 *
	 * @since TBD
	 *
	 * @covers ::tell
	 * @covers ::untold
	 * @covers ::is_news
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::reaches
	 *
	 * @return void
	 */
	public function test_nothing_left_to_say(): void {
		$post_id  = $this->series();
		$user_id  = $this->factory()->user->create();
		$canceled = $this->respond( $post_id, '12', 'ann@example.test' );
		$moved    = $this->respond( $post_id, '19', 'bob@example.test' );
		$nobody   = $this->respond( $post_id, '12', $user_id );
		$kept     = $this->respond( $post_id, '05', 'eve@example.test' );
		$change   = new Schedule_Change( $post_id );

		$this->change(
			$post_id,
			array(
				'default'     => 'cancel',
				'occurrences' => array( '20990119T190000' => 'next' ),
			)
		);
		wp_delete_user( $user_id );

		$cases = array(
			'Not a list.'                         => array( 'x', 0 ),
			'Not an occurrence.'                  => array( array( $canceled => 5 ), 0 ),
			'The RSVP is gone.'                   => array( array( 999999 => '20990112T190000' ), 0 ),
			'The RSVP is as it was.'              => array( array( $kept => '20990105T190000' ), 0 ),
			'Nobody to email.'                    => array( array( $nobody => '20990112T190000' ), 0 ),
			'The occurrence has started.'         => array( array( $canceled => '20200106T190000' ), 0 ),
			'The date can\'t be read.'            => array( array( $canceled => 'gone' ), 0 ),
			'The one it moved to is still ahead.' => array( array( $moved => '20200106T190000' ), 1 ),
			'Still ahead.'                        => array( array( $canceled => '20990112T190000' ), 1 ),
		);

		foreach ( $cases as $case => list( $stored, $unsent ) ) {
			update_post_meta( $post_id, Schedule_Change::UNSENT_META, $stored );
			$this->assertSame( $unsent, $change->unsent(), $case );
		}

		// Nor is a change with nobody to email kept when emails can't be queued.
		delete_post_meta( $post_id, Schedule_Change::UNSENT_META );
		$changed = array( $nobody => '20990112T190000' );

		$this->without_queue( static fn() => Utility::invoke_hidden_method( $change, 'tell', array( $changed ) ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::UNSENT_META ) );
	}

	/**
	 * An email that was queued isn't queued again when a callback throws after that.
	 *
	 * @since TBD
	 *
	 * @covers ::tell
	 *
	 * @return void
	 */
	public function test_throws_once_queued(): void {
		$post_id = $this->series();
		$throw   = static function (): never {
			throw new RuntimeException( 'After.' );
		};

		$this->respond( $post_id, '12', 'ann@example.test' );
		add_action( 'gatherpress_email_queued', $throw );

		try {
			$this->change( $post_id, array( 'default' => 'cancel' ) );
			$this->fail( 'The exception goes on.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'After.', $exception->getMessage() );
		}

		remove_action( 'gatherpress_email_queued', $throw );
		$this->run_mail_jobs();
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->run_mail_jobs();
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * An email sent once the removed dates are back doesn't say that they are gone.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Email::line
	 *
	 * @return void
	 */
	public function test_unsent_emails_once_the_dates_are_back(): void {
		$post_id = $this->series();
		$weekly  = ( new Event( $post_id ) )->rules()->all()[0]->to_meta();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->respond( $post_id, '19', 'bob@example.test' );
		$this->without_queue(
			fn(): array => $this->change(
				$post_id,
				array(
					'default'     => 'cancel',
					'occurrences' => array( '20990119T190000' => 'next' ),
				)
			)
		);
		( new Schedule_Change( $post_id ) )->follow(
			static fn() => ( new Event( $post_id ) )->rules()->replace( array( $weekly ) ),
			array()
		);
		$this->run_mail_jobs();

		$messages = array_column( $this->sent, 'message', 'to' );

		$this->assertCount( 2, $messages );
		$this->assertStringContainsString(
			'put back, but your RSVP for it was canceled.',
			$messages['ann@example.test']
		);
		$this->assertStringContainsString(
			'was taken off the schedule and then put back. Your RSVP is now for February 2, 2099',
			$messages['bob@example.test']
		);
		$this->assertStringNotContainsString( 'no longer on the schedule', implode( '', $messages ) );
	}

	/**
	 * Have a schedule change move RSVPs that none of them could be saved for, so they are all left.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	private function leave_all( int $post_id ): void {
		$changed = $this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( array(), $changed );
	}

	/**
	 * RSVPs there is no time for move in the background, attendees first, and each person gets one email.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::resume
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 * @covers ::expect
	 * @covers ::carries_on
	 * @covers \GatherPress\Core\Event\Repeat\Field::get_value
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::retry_repeat_rsvps
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job
	 *
	 * @return void
	 */
	public function test_carries_on_in_the_background(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		$ann    = $this->respond( $post_id, '12', 'ann@example.test' );
		$bob    = $this->respond( $post_id, '12', 'bob@example.test' );
		$waits  = $this->respond( $post_id, '12', 'cat@example.test' );
		$later  = $this->respond( $post_id, '19', 'ann@example.test' );
		$last   = $this->respond( $post_id, '19', 'dan@example.test' );
		$change = new Schedule_Change( $post_id );
		$job    = Schedule_Change_Job::get_instance();

		$this->leave_all( $post_id );
		$this->assertFalse( $change->carries_on(), 'What fails waits for a retry.' );
		$this->assertFalse( $this->reported( $post_id, 'finishing_rsvps' ) );

		// Each run changes at least one.
		$this->assertSame( array( $ann ), $change->finish( 0 ) );
		$this->assertTrue( $this->reported( $post_id, 'finishing_rsvps' ) );
		$this->assertSame( 4, $this->reported( $post_id ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Schedule_Change_Job::HOOK, array( $post_id, 0 ) ) );
		$this->assertSame( array( $bob ), $change->finish( 0 ) );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent, 'The emails wait for the last RSVP.' );

		// Only someone who can edit the event is told.
		$organizer = get_current_user_id();

		wp_set_current_user( $this->factory()->user->create() );
		$this->assertFalse( $this->reported( $post_id, 'finishing_rsvps' ) );

		// WP-Cron runs as nobody.
		wp_set_current_user( 0 );
		Schedule_Change_Job::get_instance()->run( $post_id );
		wp_set_current_user( $organizer );

		$this->assertFalse( $job->is_scheduled( $post_id ) );
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->assertSame( $this->moved_to( $ann ), $this->moved_to( $later ), 'She has one RSVP there.' );
		$this->assertSame( Status::ATTENDING, Storage::get_status( $this->moved_to( $bob ) ) );
		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $this->moved_to( $last ) ) );
		$this->assertSame( Status::WAITING_LIST, Storage::get_status( $this->moved_to( $waits ) ) );
		$this->assertLessThan( $this->moved_to( $waits ), $this->moved_to( $last ), 'Attendees go first.' );

		$this->run_mail_jobs();

		$to = array_column( $this->sent, 'to' );

		sort( $to );
		$this->assertSame(
			array( 'ann@example.test', 'bob@example.test', 'cat@example.test', 'dan@example.test' ),
			$to
		);
	}

	/**
	 * A request that is killed leaves the job to finish, and to email those it had already moved.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::expect
	 * @covers ::untold
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job
	 *
	 * @return void
	 */
	public function test_killed_request(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12', 'ann@example.test' );
		$change  = new Schedule_Change( $post_id );
		$seen    = array();

		$this->respond( $post_id, '19', 'bob@example.test' );
		$this->leave_all( $post_id );

		// What is saved by the time the first RSVP has moved, which is all that a killed request leaves.
		$look = static function () use ( $post_id, $change, &$seen ): void {
			$seen[] = array(
				$change->unfinished(),
				$change->unsent(),
				wp_next_scheduled( Schedule_Change_Job::HOOK, array( $post_id, 1 ) ) - time(),
				get_post_meta( $post_id, Schedule_Change::UNSENT_META, true ),
			);
		};

		add_action( 'gatherpress_rsvp_schedule_changed', $look );
		$change->finish( 0 );
		remove_action( 'gatherpress_rsvp_schedule_changed', $look );

		list( $unfinished, $unsent, $delay, $kept ) = $seen[0];

		$this->assertSame( array( 1, 0 ), array( $unfinished, $unsent ), 'The job is still to email them.' );
		$this->assertEqualsWithDelta( Schedule_Change_Job::CHECK_DELAY, $delay, 5 );
		$this->assertSame( array( $ann => '20990112T190000' ), $kept, 'Only the batch being moved is noted.' );

		update_post_meta( $post_id, Schedule_Change::UNSENT_META, $kept );
		Schedule_Change_Job::get_instance()->run( $post_id );
		$this->run_mail_jobs();
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->assertEqualsCanonicalizing(
			array( 'ann@example.test', 'bob@example.test' ),
			array_column( $this->sent, 'to' )
		);
	}

	/**
	 * A callback that throws leaves the rest to the job.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_job_stays_after_an_exception(): void {
		$post_id = $this->series();
		$throw   = static function (): never {
			throw new RuntimeException( 'Stop.' );
		};

		$this->respond( $post_id, '12' );
		$this->respond( $post_id, '19' );
		add_action( 'gatherpress_rsvp_schedule_changed', $throw );

		try {
			$this->change( $post_id, array( 'default' => 'cancel' ) );
			$this->fail( 'The callback throws.' );
		} catch ( RuntimeException ) {
			$this->assertTrue( ( new Schedule_Change( $post_id ) )->carries_on() );
		}

		remove_action( 'gatherpress_rsvp_schedule_changed', $throw );
		Schedule_Change_Job::get_instance()->run( $post_id );
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
	}

	/**
	 * A job that doesn't get further is tried again, later each time, and then left to the organizer.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job
	 *
	 * @return void
	 */
	public function test_job_gives_up(): void {
		global $wpdb;

		$post_id = $this->series();
		$job     = Schedule_Change_Job::get_instance();
		$name    = ( new Lock( $post_id, 'rules' ) )->name;
		$busy    = static fn( string $query ): string => str_contains( $query, "GET_LOCK( '{$name}'" )
			? $wpdb->prepare( 'SELECT %d', 0 )
			: $query;

		add_filter( 'query', $busy );

		foreach ( range( 0, Schedule_Change_Job::MAX_RETRIES - 1 ) as $retries ) {
			$job->run( $post_id, $retries );
			$this->assertEqualsWithDelta(
				Schedule_Change_Job::CHECK_DELAY * 2 ** $retries,
				wp_next_scheduled( Schedule_Change_Job::HOOK, array( $post_id, $retries + 1 ) ) - time(),
				5
			);
		}

		// As WP-Cron does before it runs one.
		$job->clear( $post_id );
		$job->run( $post_id, Schedule_Change_Job::MAX_RETRIES );
		$this->assertFalse( $job->is_scheduled( $post_id ) );
		remove_filter( 'query', $busy );

		// Nor when it gets the lock, and is cut short before any RSVP changes.
		$seen = null;
		$look = static function ( mixed $value ) use ( $job, $post_id, &$seen ): mixed {
			$seen ??= $job->is_scheduled( $post_id );

			return $value;
		};

		$this->respond( $post_id, '12' );
		$this->leave_all( $post_id );
		add_filter( 'comments_pre_query', $look );
		$job->run( $post_id, Schedule_Change_Job::MAX_RETRIES );
		remove_filter( 'comments_pre_query', $look );
		$this->assertFalse( $seen );

		// An event deleted meanwhile has nothing left to do.
		wp_delete_post( $post_id, true );
		$job->run( $post_id );
		$this->assertFalse( $job->is_scheduled( $post_id ) );
	}

	/**
	 * A job WordPress refuses to schedule at first is scheduled on a second try.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job::schedule
	 *
	 * @return void
	 */
	public function test_job_is_scheduled_on_a_second_try(): void {
		$tries  = 0;
		$refuse = static function ( mixed $pre ) use ( &$tries ): mixed {
			return 1 === ++$tries ? false : $pre;
		};

		add_filter( 'pre_schedule_event', $refuse );
		Utility::invoke_hidden_method( Schedule_Change_Job::get_instance(), 'schedule', array( 7, 0, 2 ) );
		remove_filter( 'pre_schedule_event', $refuse );

		$this->assertSame( 2, $tries );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( 7, 2 ) ) );
	}

	/**
	 * The job an event has stays when WordPress refuses the one that replaces it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job::schedule
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job::clear_all_but
	 *
	 * @return void
	 */
	public function test_job_stays_without_a_replacement(): void {
		$job = Schedule_Change_Job::get_instance();

		$job->check_later( 7 );
		add_filter( 'pre_schedule_event', '__return_false' );
		$job->carry_on( 7 );
		remove_filter( 'pre_schedule_event', '__return_false' );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( 7, 1 ) ) );

		$job->carry_on( 7 );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( 7, 0 ) ) );
		$this->assertFalse( wp_next_scheduled( Schedule_Change_Job::HOOK, array( 7, 1 ) ) );
	}

	/**
	 * No RSVP changes when who to email about it can't be saved.
	 *
	 * @since TBD
	 *
	 * @covers ::resume
	 * @covers ::expect
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 *
	 * @return void
	 */
	public function test_who_to_email_not_saved(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->respond( $post_id, '19', 'bob@example.test' );

		$changed = $this->refusing(
			array( 'INSERT', Schedule_Change::UNSENT_META ),
			fn(): array => $this->change( $post_id, array( 'default' => 'next' ) )
		);

		$this->assertSame( array(), $changed );
		$this->assertSame( 2, $this->reported( $post_id ) );
		$this->assertFalse( $this->reported( $post_id, 'finishing_rsvps' ), 'It waits for a retry.' );

		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
		$this->run_mail_jobs();
		$this->assertEqualsCanonicalizing(
			array( 'ann@example.test', 'bob@example.test' ),
			array_column( $this->sent, 'to' )
		);
	}

	/**
	 * The job is there before the RSVPs are read, which takes long when there are many.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_job_is_scheduled_before_the_rsvps_are_read(): void {
		$post_id = $this->series();
		$job     = Schedule_Change_Job::get_instance();
		$seen    = array();

		$this->respond( $post_id, '12' );
		$this->leave_all( $post_id );
		$this->assertFalse( $job->is_scheduled( $post_id ) );

		$look = static function ( mixed $value ) use ( $job, $post_id, &$seen ): mixed {
			$seen[] = $job->is_scheduled( $post_id );

			return $value;
		};

		add_filter( 'comments_pre_query', $look );
		( new Schedule_Change( $post_id ) )->finish();
		remove_filter( 'comments_pre_query', $look );

		$this->assertTrue( $seen[0] );
	}

	/**
	 * An event that is in the trash when the job runs keeps what is left to do until it's restored.
	 *
	 * @since TBD
	 *
	 * @covers ::resume
	 * @covers ::is_left
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Job
	 *
	 * @return void
	 */
	public function test_trashed_meanwhile(): void {
		$post_id = $this->series();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->respond( $post_id, '19', 'bob@example.test' );
		$this->leave_all( $post_id );
		( new Schedule_Change( $post_id ) )->finish( 0 );

		$job = Schedule_Change_Job::get_instance();

		wp_trash_post( $post_id );
		$job->run( $post_id, Schedule_Change_Job::MAX_RETRIES );
		$job->clear( $post_id );
		wp_untrash_post( $post_id );

		$this->assertTrue( $job->is_scheduled( $post_id ) );
		$this->assertSame( 1, $this->reported( $post_id ) );
		$job->run( $post_id );
		$this->assertSame( 0, $this->reported( $post_id ) );
		$this->assertFalse( $job->is_scheduled( $post_id ) );

		// An event with nothing left to do gets no job.
		$job->resume( $post_id );
		$this->assertFalse( $job->is_scheduled( $post_id ) );
		$this->run_mail_jobs();
		$this->assertEqualsCanonicalizing(
			array( 'ann@example.test', 'bob@example.test' ),
			array_column( $this->sent, 'to' )
		);
	}

	/**
	 * The email that a date was removed waits for RSVPs still to be moved from it, whose attendees get another.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Schedule_Notifier::notify
	 *
	 * @return void
	 */
	public function test_schedule_email_waits(): void {
		$post_id  = $this->series();
		$notifier = Schedule_Notifier::get_instance();

		$this->respond( $post_id, '12', 'ann@example.test' );
		$this->respond( $post_id, '19', 'bob@example.test' );
		$this->leave_all( $post_id );
		( new Schedule_Change( $post_id ) )->finish( 0 );
		wp_clear_scheduled_hook( Schedule_Notifier::JOB_HOOK, array( $post_id ) );

		$notifier->notify( $post_id );
		$this->run_mail_jobs();
		$this->assertSame( array(), $this->sent );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );

		Schedule_Change_Job::get_instance()->run( $post_id );
		$notifier->notify( $post_id );
		$this->run_mail_jobs();
		$this->assertCount( 2, $this->sent );

		foreach ( $this->sent as $mail ) {
			$this->assertStringContainsString( 'Your RSVP is now for', $mail['message'] );
		}
	}

	/**
	 * RSVPs are read and noted a batch at a time, and attendees still move before anyone waiting.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::finish
	 * @covers ::resume
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 * @covers ::attempt
	 * @covers ::batch
	 * @covers ::query_args
	 * @covers ::moves
	 * @covers ::expect
	 *
	 * @return void
	 */
	public function test_moves_in_batches(): void {
		$post_id = $this->series();

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		$ann   = $this->respond( $post_id, '12' );
		$bob   = $this->respond( $post_id, '12' );
		$waits = $this->respond( $post_id, '12' );
		$last  = $this->respond( $post_id, '19' );

		$this->leave_all( $post_id );

		$order   = array();
		$noted   = array();
		$largest = 0;
		$moved   = static function ( int $comment_id ) use ( $post_id, &$order, &$noted ): void {
			$order[] = $comment_id;
			$noted[] = count( get_post_meta( $post_id, Schedule_Change::UNSENT_META, true ) );
		};
		$read    = static function ( array $comments, $query ) use ( &$largest ): array {
			if ( 'ids' !== $query->query_vars['fields'] && $query->query_vars['number'] ) {
				$largest = max( $largest, count( $comments ) );
			}

			return $comments;
		};

		add_action( 'gatherpress_rsvp_schedule_changed', $moved );
		add_filter( 'the_comments', $read, 10, 2 );
		( new Schedule_Change( $post_id, 1 ) )->finish();
		remove_filter( 'the_comments', $read );
		remove_action( 'gatherpress_rsvp_schedule_changed', $moved );

		$this->assertSame( array( $ann, $bob, $last, $waits ), $order, 'Attendees go first, across occurrences.' );
		$this->assertSame( array( 1, 2, 3, 4 ), $noted, 'No RSVP is noted before its batch.' );
		$this->assertSame( 1, $largest, 'No more than a batch is read at once.' );
		$this->assertSame( self::NOTHING_LEFT, $this->retry( $post_id )->get_data() );
	}

	/**
	 * RSVPs that keep failing don't take more than their time, or keep the ones after them from moving.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::resume
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 * @covers ::attempt
	 * @covers ::batch
	 * @covers ::carries_on
	 * @covers ::forget_finished
	 * @covers ::unfinished
	 * @covers ::left
	 *
	 * @return void
	 */
	public function test_failures_take_their_turn(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12' );
		$bob     = $this->respond( $post_id, '12' );
		$cat     = $this->respond( $post_id, '12' );
		$change  = new Schedule_Change( $post_id, 2 );

		$this->leave_all( $post_id );

		$fail = function () use ( $change ): array {
			return $this->refusing(
				array( 'UPDATE', Schedule_Change::MOVED ),
				static fn(): array => $change->finish( 0 )
			);
		};

		// Each run tries one, then stops.
		foreach ( array( array( $ann ), array( $ann, $bob ), array( $ann, $bob, $cat ) ) as $tried ) {
			$this->assertSame( array(), $fail() );
			$this->assertTrue( $change->carries_on(), 'There is more to try.' );
			$this->assertSame(
				$tried,
				get_post_meta( $post_id, Schedule_Change::PENDING_META, true )['20990112T190000']['skip']['attending']
			);
		}

		$this->assertSame( array(), $fail() );
		$this->assertFalse( $change->carries_on(), 'Every one was tried, so it stops.' );
		$this->assertSame( 3, $change->unfinished() );
		$this->assertArrayNotHasKey(
			'skip',
			get_post_meta( $post_id, Schedule_Change::PENDING_META, true )['20990112T190000'],
			'A retry starts from the top.'
		);

		// The first still fails, and the ones behind it move.
		$this->assertSame(
			array( $bob, $cat ),
			$this->refusing(
				array( 'UPDATE', Schedule_Change::MOVED, "`comment_ID` = {$ann}" ),
				static fn(): array => $change->finish()
			)
		);
		$this->assertSame( 1, $change->unfinished() );
	}

	/**
	 * A deleted account's RSVP is stepped past, and counting what is left loads no RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 * @covers ::attempt
	 * @covers ::batch
	 * @covers ::moves
	 * @covers ::unfinished
	 * @covers ::left
	 * @covers ::count_left
	 *
	 * @return void
	 */
	public function test_counts_without_loading_rsvps(): void {
		global $wpdb;

		$post_id = $this->series();
		$user_id = $this->factory()->user->create();
		$change  = new Schedule_Change( $post_id, 1 );

		$this->respond( $post_id, '12', $user_id );
		$bob = $this->respond( $post_id, '12' );
		wp_delete_user( $user_id );
		$this->leave_all( $post_id );
		wp_cache_flush();

		$loaded = 0;
		$watch  = static function ( string $query ) use ( $wpdb, &$loaded ): string {
			$reads_comments = str_contains( $query, "FROM {$wpdb->comments}" )
				|| str_contains( $query, "`{$wpdb->comments}`" );
			$loaded        += (int) (
				str_contains( $query, $wpdb->commentmeta )
				|| ( $reads_comments && ! str_contains( $query, 'COUNT(' ) )
			);

			return $query;
		};

		add_filter( 'query', $watch );
		$this->assertSame( 1, $change->unfinished(), 'Only the one a retry can change.' );
		remove_filter( 'query', $watch );
		$this->assertSame( 0, $loaded );

		$this->assertSame( array( $bob ), $change->finish() );
		$this->assertSame( 0, $change->unfinished() );
		$this->assertFalse( metadata_exists( 'post', $post_id, Schedule_Change::PENDING_META ) );
	}

	/**
	 * A batch reads the oldest RSVPs with a status, without those that stay.
	 *
	 * @since TBD
	 *
	 * @covers ::batch
	 * @covers ::query_args
	 *
	 * @return void
	 */
	public function test_batch(): void {
		$post_id = $this->series();

		$ann    = $this->respond( $post_id, '12' );
		$bob    = $this->respond( $post_id, '12' );
		$change = new Schedule_Change( $post_id, 1 );
		$read   = static fn( Status $status, array $stay ): array => array_map(
			static fn( object $comment ): int => (int) $comment->comment_ID,
			Utility::invoke_hidden_method( $change, 'batch', array( '20990112T190000', $status, $stay ) )
		);

		$this->assertSame( array( $ann ), $read( Status::ATTENDING, array() ) );
		$this->assertSame( array( $bob ), $read( Status::ATTENDING, array( $ann ) ) );
		$this->assertSame( array(), $read( Status::ATTENDING, array( $ann, $bob ) ) );
		$this->assertSame( array(), $read( Status::WAITING_LIST, array() ) );
	}

	/**
	 * An RSVP that can't be read is noted as one, and stepped past.
	 *
	 * @since TBD
	 *
	 * @covers ::attempt
	 *
	 * @return void
	 */
	public function test_attempt_unreadable(): void {
		$entry   = array(
			'choice' => 'next',
			'start'  => '2099-01-12 19:00:00 UTC',
		);
		$changed = array();

		Utility::invoke_hidden_method(
			new Schedule_Change( $this->series() ),
			'attempt',
			array( 1, null, Status::ATTENDING, &$entry, &$changed )
		);

		$this->assertSame( array( 1 ), $entry['unreadable'] );
		$this->assertSame( array( 'attending' => array( 1 ) ), $entry['skip'] );
		$this->assertSame( array(), $changed );
	}

	/**
	 * An RSVP that was stepped past and then leaves the query doesn't make the next run miss one behind it.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::resume
	 * @covers ::carry_out_batches
	 * @covers ::attempt
	 * @covers ::batch
	 *
	 * @return void
	 */
	public function test_stepped_past_rsvp_leaves(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12' );
		$bob     = $this->respond( $post_id, '12' );
		$cat     = $this->respond( $post_id, '12' );
		$change  = new Schedule_Change( $post_id, 1 );

		$this->leave_all( $post_id );

		// The first run tries Ann, who fails, and stops.
		$this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED ),
			static fn(): array => $change->finish( 0 )
		);
		$this->assertTrue( $change->carries_on() );

		// A moderator holds Ann before the next run.
		wp_set_comment_status( $ann, 'hold' );

		$moved = array();

		while ( $change->carries_on() ) {
			$moved = array_merge( $moved, $change->finish( 0 ) );
		}

		$this->assertSame( array( $bob, $cat ), $moved, 'Nobody behind the held one is missed.' );
		$this->assertSame( 0, $change->unfinished() );
	}

	/**
	 * A failure in a later batch is stepped past, and the rest of that batch and the next still move.
	 *
	 * @since TBD
	 *
	 * @covers ::carry_out
	 * @covers ::carry_out_batches
	 * @covers ::attempt
	 * @covers ::batch
	 * @covers ::unfinished
	 * @covers ::left
	 * @covers ::count_left
	 *
	 * @return void
	 */
	public function test_failure_in_a_later_batch(): void {
		$post_id = $this->series();
		$ann     = $this->respond( $post_id, '12' );
		$bob     = $this->respond( $post_id, '12' );
		$cat     = $this->respond( $post_id, '12' );
		$dan     = $this->respond( $post_id, '12' );
		$eve     = $this->respond( $post_id, '12' );
		$change  = new Schedule_Change( $post_id, 2 );

		$this->leave_all( $post_id );

		$moved = $this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED, "`comment_ID` = {$cat}" ),
			static fn(): array => $change->finish()
		);

		$this->assertSame( array( $ann, $bob, $dan, $eve ), $moved );
		$this->assertSame( 1, $change->unfinished() );
	}

	/**
	 * RSVPs that can't be read are counted once, and only while they are still there.
	 *
	 * @since TBD
	 *
	 * @covers ::finish
	 * @covers ::resume
	 * @covers ::attempt
	 * @covers ::unfinished
	 * @covers ::left
	 * @covers ::count_left
	 *
	 * @return void
	 */
	public function test_unreadable_counted_while_there(): void {
		$post_id = $this->series();
		$user_id = $this->factory()->user->create();
		$lost    = $this->respond( $post_id, '12', $user_id );
		$change  = new Schedule_Change( $post_id );

		$this->respond( $post_id, '12' );
		wp_delete_user( $user_id );
		wp_cache_flush();

		// Both passes leave the one that fails, and step past the one that can't be read.
		$this->leave_all( $post_id );
		$this->assertSame( 1, $change->unfinished(), 'After the first pass.' );

		$this->refusing(
			array( 'UPDATE', Schedule_Change::MOVED ),
			static fn(): array => $change->finish()
		);
		$this->assertSame( 1, $change->unfinished(), 'A second pass counts the one it can\'t read once.' );

		wp_trash_comment( $lost );

		$this->assertSame( 1, $change->unfinished(), 'Once it is gone, the one that failed is still counted.' );
	}

	/**
	 * A new schedule change starts its choices over, without what an earlier pass noted.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::pending
	 *
	 * @return void
	 */
	public function test_record_forgets_the_last_pass(): void {
		$post_id = $this->series();
		$change  = new Schedule_Change( $post_id );

		$this->respond( $post_id, '12' );
		$this->leave_all( $post_id );

		$pending                                  = get_post_meta( $post_id, Schedule_Change::PENDING_META, true );
		$pending['20990112T190000']['skip']       = array( 'attending' => array( 1 ) );
		$pending['20990112T190000']['unreadable'] = array( 1 );

		update_post_meta( $post_id, Schedule_Change::PENDING_META, $pending );

		$rules = ( new Event( $post_id ) )->rules()->all();

		$this->assertTrue( Utility::invoke_hidden_method( $change, 'record', array( $rules, array() ) ) );
		$this->assertSame(
			array( 'choice', 'start' ),
			array_keys( get_post_meta( $post_id, Schedule_Change::PENDING_META, true )['20990112T190000'] )
		);
	}

	/**
	 * A batch size below one reads one at a time, rather than every RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_batch_size_is_at_least_one(): void {
		$this->assertSame( 1, Utility::get_hidden_property( new Schedule_Change( 1, 0 ), 'batch_size' ) );
	}
}
