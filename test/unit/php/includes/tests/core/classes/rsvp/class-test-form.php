<?php
/**
 * Class file for Test_Form.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Blocks\Dropdown;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp\Email;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Form.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Form
 */
class Test_Form extends Base {

	/**
	 * Enable open RSVP for all tests in this class so form processing paths are exercisable.
	 *
	 * The test submissions carry no form signature, so each is also taken as
	 * coming from a form. The test of the signature check removes that.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		add_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );
	}

	/**
	 * Restore open RSVP to its default disabled state after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		$this->reset_returned_submission();
		parent::tearDown();
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Form::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'initialize_rsvp_form_handling' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wp_headers',
				'priority' => 10,
				'callback' => array( $instance, 'prevent_caching_returned_submission' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for has_duplicate_rsvp method.
	 *
	 * @covers ::has_duplicate_rsvp
	 *
	 * @return void
	 */
	public function test_has_duplicate_rsvp(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$instance = Form::get_instance();

		// Test with no existing RSVP.
		$result = $instance->has_duplicate_rsvp( $post_id, 'new@example.com' );
		$this->assertFalse( $result );

		// Create an RSVP comment.
		$this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
			)
		);

		// Test with duplicate email.
		$result = $instance->has_duplicate_rsvp( $post_id, 'test@example.com' );
		$this->assertTrue( $result );

		// Test with different email.
		$result = $instance->has_duplicate_rsvp( $post_id, 'different@example.com' );
		$this->assertFalse( $result );
	}

	/**
	 * Coverage for has_duplicate_rsvp method with user ID.
	 *
	 * @covers ::has_duplicate_rsvp
	 * @covers ::get_existing_rsvp_id
	 *
	 * @return void
	 */
	public function test_has_duplicate_rsvp_with_user(): void {
		$user_id = $this->factory->user->create(
			array(
				'user_email' => 'user@example.com',
			)
		);

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP comment with user ID.
		$this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'user@example.com',
				'user_id'              => $user_id,
			)
		);

		$instance = Form::get_instance();

		// Test with same email (should detect duplicate by user_id OR email).
		$result = $instance->has_duplicate_rsvp( $post_id, 'user@example.com' );
		$this->assertTrue( $result );
	}

	/**
	 * Coverage for process_rsvp method success case.
	 *
	 * @covers ::process_rsvp
	 * @covers ::process_fields
	 *
	 * @return void
	 */
	public function test_process_rsvp_success(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$data = array(
			'post_id' => $post_id,
			'author'  => 'Test User',
			'email'   => 'test@example.com',
		);

		$instance = Form::get_instance();
		$result   = $instance->process_rsvp( $data );

		$this->assertTrue( $result['success'] );
		$this->assertStringContainsString( 'RSVP has been submitted successfully', $result['message'] );
		$this->assertGreaterThan( 0, $result['comment_id'] );
	}

	/**
	 * Tests process_rsvp keeps a backslash in the attendee name.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_keeps_backslash_in_author(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$result = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'D\\Angelo',
				'email'   => 'dangelo@example.com',
			)
		);

		$this->assertSame( 'D\\Angelo', get_comment( $result['comment_id'] )->comment_author );
	}

	/**
	 * Tests process_rsvp answers a repeat submission the way it answers a first one.
	 *
	 * The address gets a fresh link to the RSVP it has, and no second RSVP is saved.
	 *
	 * @covers ::process_rsvp
	 * @covers ::get_existing_rsvp_id
	 * @covers ::send_rsvp_link
	 * @covers ::get_success_result
	 *
	 * @return void
	 */
	public function test_process_rsvp_duplicate(): void {
		// Every submission here comes from one IP within seconds, which the limit would refuse.
		add_filter( 'comment_flood_filter', '__return_false' );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$first = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'First User',
				'email'   => 'first@example.com',
			)
		);

		$this->move_back_a_minute( $first['comment_id'] );

		// An RSVP made a minute ago, past the 15-second limit.
		$existing_id = $this->create_earlier_rsvp( $post_id, 'test@example.com' );
		$this->run_mail_jobs();

		$result = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'Test User',
				'email'   => 'test@example.com',
			)
		);

		$this->assertTrue( $result['success'], 'A repeat should be answered as a success.' );
		$this->assertSame( $first['message'], $result['message'], 'A repeat should get the first answer.' );
		$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, 'test@example.com' ) );
		$this->assertTrue( $this->is_confirmation_queued( $existing_id ), 'A fresh link should go out.' );
	}

	/**
	 * Tests a repeat submission sends a fresh link when the first one has expired.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::send_rsvp_link
	 *
	 * @return void
	 */
	public function test_process_rsvp_repeat_sends_fresh_link_after_expiry(): void {
		$post_id     = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$existing_id = $this->create_earlier_rsvp( $post_id, 'late@example.com' );
		$old_token   = ( new Token( $existing_id ) )->generate_token()->get_token();

		update_comment_meta( $existing_id, '_gatherpress_rsvp_token_issued', time() - 25 * HOUR_IN_SECONDS );

		$this->assertSame( '', ( new Token( $existing_id ) )->get_token(), 'The first link should have expired.' );

		$result = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'Late User',
				'email'   => 'late@example.com',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, 'late@example.com' ) );
		$this->assertTrue( $this->is_confirmation_queued( $existing_id ), 'A confirmation should be queued.' );

		$sent    = array();
		$capture = static function ( $previous, array $atts ) use ( &$sent ): bool {
			$sent[] = $atts;

			return true;
		};

		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		$this->run_mail_jobs();
		remove_filter( 'pre_wp_mail', $capture );

		$new_token = ( new Token( $existing_id ) )->get_token();

		$this->assertNotSame( '', $new_token, 'The RSVP should have a working link again.' );
		$this->assertNotSame( $old_token, $new_token, 'The link should be new.' );
		$this->assertCount( 1, $sent );
		$this->assertSame( 'late@example.com', $sent[0]['to'] );
		$this->assertStringContainsString( $existing_id . '_' . $new_token, $sent[0]['message'] );
	}

	/**
	 * Tests a repeat submission leaves a working link alone.
	 *
	 * The answer is the same, but no email goes out and the link, and any
	 * session opened with it, keep working.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::send_rsvp_link
	 *
	 * @return void
	 */
	public function test_process_rsvp_repeat_keeps_a_working_link(): void {
		$post_id      = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$existing_id  = $this->create_earlier_rsvp( $post_id, 'early@example.com', array( 'comment_approved' => '1' ) );
		$token        = ( new Token( $existing_id ) )->generate_token();
		$token_string = $token->get_token_string();
		$issued       = time() - HOUR_IN_SECONDS;

		update_comment_meta( $existing_id, '_gatherpress_rsvp_token_issued', $issued );

		$result = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'Early User',
				'email'   => 'early@example.com',
			)
		);

		$this->assertSame(
			array( 'success', 'message', 'comment_id' ),
			array_keys( $result ),
			'The answer should have the usual shape.'
		);
		$this->assertTrue( $result['success'] );
		$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, 'early@example.com' ) );
		$this->assertFalse( $this->is_confirmation_queued( $existing_id ), 'No email should go out.' );
		$this->assertSame( $token_string, ( new Token( $existing_id ) )->get_token_string(), 'The link should stay.' );
		$this->assertSame( $issued, ( new Token( $existing_id ) )->get_issued_time(), 'Its 24 hours should stay.' );

		$this->set_rsvp_session_cookie( $post_id, $token_string );
		$this->assertNotNull( Token::from_cookie( $post_id ), 'An open session should keep working.' );
	}

	/**
	 * Tests repeat submissions after a link expired send one fresh link.
	 *
	 * Mailer keeps one job per RSVP until it runs, and the new link works
	 * from then on, so the repeats that follow send nothing.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::send_rsvp_link
	 *
	 * @return void
	 */
	public function test_process_rsvp_repeats_after_expiry_send_one_link(): void {
		// Every submission here comes from one IP within seconds, which the limit would refuse.
		add_filter( 'comment_flood_filter', '__return_false' );

		$post_id     = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$existing_id = $this->create_earlier_rsvp( $post_id, 'late@example.com' );
		$data        = array(
			'post_id' => $post_id,
			'author'  => 'Late User',
			'email'   => 'late@example.com',
		);
		$jobs        = static function () use ( $existing_id ): int {
			$args  = array( Email::CONFIRMATION_TYPE, array( 'comment_id' => $existing_id ), Mailer::FIRST_BATCH );
			$count = 0;

			foreach ( (array) _get_cron_array() as $hooks ) {
				foreach ( $hooks[ Mailer::JOB_HOOK ] ?? array() as $event ) {
					$count += (int) ( $args === $event['args'] );
				}
			}

			return $count;
		};

		( new Token( $existing_id ) )->generate_token();
		update_comment_meta( $existing_id, '_gatherpress_rsvp_token_issued', time() - 25 * HOUR_IN_SECONDS );

		// Before the email goes out, the RSVP still has no working link.
		$this->assertTrue(
			Form::get_instance()->process_rsvp( $data )['success'],
			'The first repeat should be answered.'
		);
		$this->assertTrue(
			Form::get_instance()->process_rsvp( $data )['success'],
			'The second repeat should be answered.'
		);

		$this->assertSame( 1, $jobs(), 'Two repeats before the email goes out should queue one email.' );

		$this->run_mail_jobs();
		$token_string = ( new Token( $existing_id ) )->get_token_string();

		$this->assertNotSame( '', $token_string, 'The email should issue a working link.' );

		$this->assertTrue(
			Form::get_instance()->process_rsvp( $data )['success'],
			'The repeat with a working link should be answered.'
		);

		$this->assertSame( 0, $jobs(), 'Once the link works, a repeat should queue nothing.' );
		$this->assertSame( $token_string, ( new Token( $existing_id ) )->get_token_string() );
		$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, 'late@example.com' ) );
	}

	/**
	 * Tests a repeat submission sends nothing for an RSVP that belongs to an account or was removed.
	 *
	 * A member can log in to change their RSVP, and an RSVP a moderator
	 * removed stays that way.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::send_rsvp_link
	 *
	 * @return void
	 */
	public function test_process_rsvp_repeat_sends_no_link_for_member_or_removed_rsvp(): void {
		// Every submission here comes from one IP within seconds, which the limit would refuse.
		add_filter( 'comment_flood_filter', '__return_false' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory->user->create( array( 'user_email' => 'member@example.com' ) );
		$cases   = array(
			'member@example.com'  => array( 'user_id' => $user_id ),
			'removed@example.com' => array( 'comment_approved' => 'trash' ),
		);

		foreach ( $cases as $email => $args ) {
			$cases[ $email ] = $this->create_earlier_rsvp( $post_id, $email, $args );
		}

		foreach ( $cases as $email => $existing_id ) {
			$result = Form::get_instance()->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Someone',
					'email'   => $email,
				)
			);

			$this->assertTrue( $result['success'], $email );
			$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, $email ), $email );
			$this->assertFalse( $this->is_confirmation_queued( $existing_id ), $email );
		}
	}

	/**
	 * Tests a repeat submission sends no link for an RSVP a moderator unapproved.
	 *
	 * Its status is the same as an RSVP nobody confirmed yet, which does get
	 * a fresh link, and that link would approve it again.
	 *
	 * @since 0.37.3
	 * @covers ::process_rsvp
	 * @covers ::send_rsvp_link
	 *
	 * @return void
	 */
	public function test_process_rsvp_repeat_sends_no_link_for_an_unapproved_rsvp(): void {
		$post_id     = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$existing_id = $this->create_earlier_rsvp( $post_id, 'held@example.com', array( 'comment_approved' => '1' ) );

		wp_set_comment_status( $existing_id, 'hold' );

		$result = Form::get_instance()->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'Held User',
				'email'   => 'held@example.com',
			)
		);

		$this->assertTrue( $result['success'], 'Failed to assert the answer is the same as any other.' );
		$this->assertSame( array( $existing_id ), $this->get_rsvp_ids( $post_id, 'held@example.com' ) );
		$this->assertFalse( $this->is_confirmation_queued( $existing_id ), 'Failed to assert no email goes out.' );
		$this->assertSame( '0', get_comment( $existing_id )->comment_approved, 'Failed to assert it stays held.' );
	}

	/**
	 * Tests process_rsvp holds submissions to the 15-second limit of the comment form.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::is_flood
	 *
	 * @return void
	 */
	public function test_process_rsvp_refuses_submissions_too_close_together(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$form    = Form::get_instance();
		$first   = $form->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'First',
				'email'   => 'one@example.com',
			)
		);

		$this->assertTrue( $first['success'] );
		$this->run_mail_jobs();

		// A new address and a repeat of the first both wait.
		foreach ( array( 'two@example.com', 'one@example.com' ) as $email ) {
			$result = $form->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Second',
					'email'   => $email,
				)
			);

			$this->assertFalse( $result['success'], $email );
			$this->assertSame( 429, $result['error_code'], $email );
			$this->assertSame( 0, $result['comment_id'], $email );
		}

		$this->assertSame( array(), $this->get_rsvp_ids( $post_id, 'two@example.com' ), 'No RSVP should be saved.' );
		$this->assertFalse( $this->is_confirmation_queued( $first['comment_id'] ), 'No email should be queued.' );

		// Someone who moderates comments is not held to it, as on the comment form.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$result = $form->process_rsvp(
			array(
				'post_id' => $post_id,
				'author'  => 'Third',
				'email'   => 'three@example.com',
			)
		);

		$this->assertTrue( $result['success'] );
		wp_set_current_user( 0 );
	}

	/**
	 * Coverage for process_rsvp method with missing required fields.
	 *
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_missing_required_fields(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$instance = Form::get_instance();

		// Test missing author.
		$data = array(
			'post_id' => $post_id,
			'email'   => 'test@example.com',
			// Missing author field.
		);

		$result = $instance->process_rsvp( $data );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Missing required fields', $result['message'] );
		$this->assertSame( 400, $result['error_code'] );

		// Test missing email.
		$data = array(
			'post_id' => $post_id,
			'author'  => 'Test User',
			// Missing email field.
		);

		$result = $instance->process_rsvp( $data );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Missing required fields', $result['message'] );
		$this->assertSame( 400, $result['error_code'] );

		// Test missing post_id.
		$data = array(
			'author' => 'Test User',
			'email'  => 'test@example.com',
			// Missing post_id field.
		);

		$result = $instance->process_rsvp( $data );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Missing required fields', $result['message'] );
		$this->assertSame( 400, $result['error_code'] );
	}

	/**
	 * Coverage for process_rsvp method with guest count validation.
	 *
	 * @covers ::process_fields
	 *
	 * @return void
	 */
	public function test_process_rsvp_with_guest_limit(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set max guest limit.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 3 );

		$data = array(
			'post_id'                 => $post_id,
			'author'                  => 'Test User',
			'email'                   => 'test@example.com',
			'gatherpress_rsvp_guests' => 5, // Exceeds limit.
		);

		$instance = Form::get_instance();
		$result   = $instance->process_rsvp( $data );

		$this->assertTrue( $result['success'] );

		// Check that guest count was capped at the limit.
		$guest_count = get_comment_meta( $result['comment_id'], 'gatherpress_rsvp_guests', true );
		$this->assertEquals( 3, $guest_count );
	}

	/**
	 * Coverage for process_rsvp method with anonymous RSVP validation.
	 *
	 * @covers ::process_fields
	 *
	 * @return void
	 */
	public function test_process_rsvp_with_anonymous_validation(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Enable anonymous RSVP for this event.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '1' );

		$data = array(
			'post_id'                    => $post_id,
			'author'                     => 'Test User',
			'email'                      => 'test@example.com',
			'gatherpress_rsvp_anonymous' => true,
		);

		$instance = Form::get_instance();
		$result   = $instance->process_rsvp( $data );

		$this->assertTrue( $result['success'] );

		// Check that anonymous flag was saved.
		$anonymous = get_comment_meta( $result['comment_id'], 'gatherpress_rsvp_anonymous', true );
		$this->assertEquals( 1, $anonymous );
	}

	/**
	 * Coverage for process_rsvp method with anonymous RSVP disabled.
	 *
	 * @covers ::process_rsvp
	 * @covers ::refuses_anonymous
	 * @covers ::get_anonymous_refusal
	 *
	 * @return void
	 */
	public function test_process_rsvp_anonymous_disabled(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Do NOT enable anonymous RSVP for this event.

		$data = array(
			'post_id'                    => $post_id,
			'author'                     => 'Test User',
			'email'                      => 'test@example.com',
			'gatherpress_rsvp_anonymous' => true, // Try to be anonymous.
		);

		$instance = Form::get_instance();
		$result   = $instance->process_rsvp( $data );

		$this->assertFalse( $result['success'], 'It is refused rather than saved with the name.' );
		$this->assertSame( 400, $result['error_code'] );
		$this->assertStringContainsString( 'allow anonymous RSVPs', $result['message'] );
		$this->assertFalse( $instance->has_duplicate_rsvp( $post_id, 'test@example.com' ), 'Nothing is saved.' );

		unset( $data['gatherpress_rsvp_anonymous'] );

		$this->assertTrue( $instance->process_rsvp( $data )['success'], 'With the name it is saved.' );
	}

	/**
	 * A form posted without JavaScript that asks to be anonymous is refused when the event doesn't allow it.
	 *
	 * @since TBD
	 *
	 * @covers ::preprocess_rsvp_comment
	 * @covers ::refuses_anonymous
	 * @covers ::get_anonymous_refusal
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_refuses_anonymous(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 days' ) ),
				'timezone'       => 'UTC',
			)
		);
		$this->set_post_params(
			array(
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_anonymous' => 'on',
			)
		);

		foreach ( array( 'on', '' ) as $anonymous ) {
			$this->assertSame(
				'on' === $anonymous,
				Utility::invoke_hidden_method(
					Form::get_instance(),
					'refuses_anonymous',
					array( $post_id, $anonymous )
				)
			);
		}

		$this->expectException( 'WPDieException' );
		$this->expectExceptionMessage( 'allow anonymous RSVPs' );

		Form::get_instance()->preprocess_rsvp_comment( array( 'comment_post_ID' => $post_id ) );
	}

	/**
	 * Coverage for is_rsvp_form_submission method.
	 *
	 * @covers ::is_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_is_rsvp_form_submission(): void {
		$instance = Form::get_instance();

		// Test with no POST data.
		$result = $instance->is_rsvp_form_submission();
		$this->assertFalse( $result );

		// Mock POST request with required fields.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'comment_post_ID' === $var_name ) {
					return '123';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form';
				}
				return null;
			},
			10,
			3
		);

		// Mock POST request method.
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$result = $instance->is_rsvp_form_submission();
		$this->assertTrue( $result );

		// Test with GET request.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$result                    = $instance->is_rsvp_form_submission();
		$this->assertFalse( $result );

		// Clean up.
		unset( $_SERVER['REQUEST_METHOD'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Coverage for initialize_rsvp_form_handling method.
	 *
	 * @covers ::initialize_rsvp_form_handling
	 *
	 * @return void
	 */
	public function test_initialize_rsvp_form_handling(): void {
		$instance = Form::get_instance();

		// Remove existing hooks first to get clean slate.
		remove_all_filters( 'preprocess_comment' );
		remove_all_actions( 'comment_post' );
		remove_all_filters( 'comment_post_redirect' );

		// Test that hooks are not registered initially.
		$this->assertFalse( has_filter( 'preprocess_comment', array( $instance, 'preprocess_rsvp_comment' ) ) );
		$this->assertFalse( has_action( 'comment_post', array( $instance, 'handle_rsvp_comment_post' ) ) );
		$this->assertFalse( has_filter( 'comment_post_redirect', array( $instance, 'handle_rsvp_comment_redirect' ) ) );

		// Mock RSVP form submission.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'comment_post_ID' === $var_name ) {
					return '123';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form';
				}
				return null;
			},
			10,
			3
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$instance->initialize_rsvp_form_handling();

		// Verify hooks are registered (returns priority, not boolean).
		$this->assertNotFalse( has_filter( 'preprocess_comment', array( $instance, 'preprocess_rsvp_comment' ) ) );
		$this->assertNotFalse( has_action( 'comment_post', array( $instance, 'handle_rsvp_comment_post' ) ) );
		$this->assertNotFalse(
			has_filter( 'comment_post_redirect', array( $instance, 'handle_rsvp_comment_redirect' ) )
		);

		// Clean up.
		unset( $_SERVER['REQUEST_METHOD'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Create an event carrying a form schema with a required custom field.
	 *
	 * @since 0.36.0
	 *
	 * @return int The event post ID.
	 */
	private function create_event_with_required_field(): int {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'hash'   => 'test',
					'fields' => array(
						'dietary' => array(
							'name'        => 'dietary',
							'type'        => 'text',
							'required'    => true,
							'label'       => 'Dietary needs',
							'placeholder' => '',
						),
						'contact' => array(
							'name'        => 'contact',
							'type'        => 'email',
							'required'    => false,
							'label'       => 'Backup email',
							'placeholder' => '',
						),
					),
				),
			)
		);

		return $post_id;
	}

	/**
	 * Tests process_rsvp rejects a submission missing a required custom field.
	 *
	 * The RSVP must not be created, because a stored RSVP triggers a
	 * confirmation email for an answer the organizer never receives.
	 *
	 * @since 0.36.0
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_rejects_missing_required_custom_field(): void {
		$instance = Form::get_instance();
		$post_id  = $this->create_event_with_required_field();
		$result   = $instance->process_rsvp(
			array(
				'post_id'                         => $post_id,
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_0',
			)
		);

		$this->assertFalse( $result['success'], 'A missing required answer should fail the submission.' );
		$this->assertSame( 400, $result['error_code'], 'A validation failure should answer 400.' );
		$this->assertSame( 0, $result['comment_id'], 'No RSVP should be created.' );
		$this->assertSame(
			array( 'dietary' => 'Dietary needs is required.' ),
			$result['errors'],
			'The failing field should be named in the response.'
		);
		$this->assertSame(
			0,
			count(
				get_comments(
					array(
						'post_id' => $post_id,
						'type'    => Rsvp::COMMENT_TYPE,
					)
				)
			),
			'The event should hold no RSVP after a rejected submission.'
		);
	}

	/**
	 * Tests process_rsvp rejects a submission carrying an invalid custom value.
	 *
	 * @since 0.36.0
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_rejects_invalid_custom_field(): void {
		$instance = Form::get_instance();
		$post_id  = $this->create_event_with_required_field();
		$result   = $instance->process_rsvp(
			array(
				'post_id'                         => $post_id,
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_0',
				'dietary'                         => 'none',
				'contact'                         => 'not-an-email',
			)
		);

		$this->assertFalse( $result['success'], 'An invalid answer should fail the submission.' );
		$this->assertSame( 0, $result['comment_id'], 'No RSVP should be created.' );
		$this->assertSame(
			array( 'contact' ),
			array_keys( $result['errors'] ),
			'The failing field should be named in the response.'
		);
	}

	/**
	 * Tests process_rsvp accepts a submission whose custom fields are valid.
	 *
	 * @since 0.36.0
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_accepts_valid_custom_fields(): void {
		$instance = Form::get_instance();
		$post_id  = $this->create_event_with_required_field();
		$result   = $instance->process_rsvp(
			array(
				'post_id'                         => $post_id,
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_0',
				'dietary'                         => 'Vegan',
				'contact'                         => 'backup@example.com',
			)
		);

		$this->assertTrue( $result['success'], 'A complete submission should succeed.' );
		$this->assertArrayNotHasKey( 'errors', $result, 'A successful submission reports no field errors.' );
		$this->assertSame(
			'Vegan',
			get_comment_meta( $result['comment_id'], 'gatherpress_custom_dietary', true ),
			'The answer should be stored against the RSVP.'
		);
	}

	/**
	 * Tests process_fields does not store a value the sanitizer rejects.
	 *
	 * Validation happens before the RSVP is created, so this is the
	 * defensive half: a rejected value is left unset rather than written
	 * as the sanitizer's false.
	 *
	 * @since 0.36.0
	 * @covers ::process_fields
	 *
	 * @return void
	 */
	public function test_process_fields_does_not_store_a_rejected_value(): void {
		$instance   = Form::get_instance();
		$post_id    = $this->create_event_with_required_field();
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$instance->process_fields(
			$comment_id,
			array(
				'gatherpress_rsvp_form_schema_id' => 'form_0',
				'dietary'                         => 'Vegan',
				'contact'                         => 'not-an-email',
			)
		);

		$this->assertSame(
			'Vegan',
			get_comment_meta( $comment_id, 'gatherpress_custom_dietary', true ),
			'An accepted answer should be stored.'
		);
		$this->assertSame(
			'',
			get_comment_meta( $comment_id, 'gatherpress_custom_contact', true ),
			'A rejected answer should not be stored at all.'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_contact', false ),
			'A rejected answer should leave no meta row behind.'
		);
	}

	/**
	 * Tests process_custom_fields skips a rejected value.
	 *
	 * Invoked directly because the method is private and called from
	 * process_fields() in the same class, which xdebug does not trace
	 * reliably.
	 *
	 * @since 0.36.0
	 * @covers ::process_custom_fields
	 *
	 * @return void
	 */
	public function test_process_custom_fields_skips_a_rejected_value(): void {
		$instance   = Form::get_instance();
		$post_id    = $this->create_event_with_required_field();
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array(
				$comment_id,
				array(
					'gatherpress_rsvp_form_schema_id' => 'form_0',
					'dietary'                         => 'Vegan',
					'contact'                         => 'not-an-email',
				),
			)
		);

		$this->assertSame(
			'Vegan',
			get_comment_meta( $comment_id, 'gatherpress_custom_dietary', true ),
			'An accepted answer should be stored.'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_contact', false ),
			'A rejected answer should leave no meta row behind.'
		);
	}

	/**
	 * Tests preprocess_rsvp_comment rejects a missing required custom field.
	 *
	 * The `required` attribute in the markup is browser-side only, so the
	 * traditional POST path has to enforce it itself.
	 *
	 * @since 0.36.0
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_rejects_missing_required_custom_field(): void {
		$post_id = $this->create_event_with_required_field();

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST !== $type ) {
					return $pre_value;
				}

				$values = array(
					'author'                          => 'Test Author',
					'email'                           => 'test@example.com',
					'gatherpress_rsvp_form_schema_id' => 'form_0',
				);

				return $values[ $var_name ] ?? '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'RSVP comment',
			)
		);
	}

	/**
	 * Coverage for preprocess_rsvp_comment method.
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Mock form submission data for RSVP.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) use ( $post_id ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		// Test RSVP comment data - the method always processes when called.
		$comment_data = array(
			'comment_post_ID' => $post_id,
			'comment_content' => 'RSVP comment',
		);

		$result = $instance->preprocess_rsvp_comment( $comment_data );

		// Should modify comment data for RSVP.
		$this->assertEquals( $post_id, $result['comment_post_ID'] );
		$this->assertEquals( '', $result['comment_content'] );
		$this->assertEquals( Rsvp::COMMENT_TYPE, $result['comment_type'] );
		$this->assertEquals( 0, $result['comment_parent'] );

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests preprocess_rsvp_comment keeps a backslash in the attendee name.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_keeps_backslash_in_author(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$this->set_post_params(
			array(
				'author' => 'O\\Brien',
				'email'  => 'obrien@example.com',
			)
		);

		$result = Form::get_instance()->preprocess_rsvp_comment(
			array( 'comment_post_ID' => $post_id )
		);

		$comment = get_comment( wp_insert_comment( $result ) );

		$this->assertSame( 'O\\Brien', $comment->comment_author );
		$this->assertSame( 'obrien@example.com', $comment->comment_author_email );
	}

	/**
	 * Coverage for handle_rsvp_comment_post method.
	 *
	 * @covers ::handle_rsvp_comment_post
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_post(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		update_post_meta( $post_id, 'gatherpress_guest_limit', 2 );

		// Create RSVP comment.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock form data.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_guests' === $var_name ) {
					return '2';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form';
				}
				return null;
			},
			10,
			3
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$instance = Form::get_instance();
		$instance->handle_rsvp_comment_post( $comment_id );

		// Check that guest count was saved.
		$guest_count = get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true );
		$this->assertEquals( 2, $guest_count );

		// Clean up.
		unset( $_SERVER['REQUEST_METHOD'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Submissions for the capacity test of handle_rsvp_comment_post.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, array{0: string, 1: int, 2: int, 3: string}> Approval, capacity, guests, expected status.
	 */
	public function data_handle_rsvp_comment_post_capacity(): array {
		return array(
			'pending on a full event'            => array( '0', 1, 0, Status::ATTENDING->value ),
			'approved on a full event'           => array( '1', 1, 0, Status::WAITING_LIST->value ),
			'approved with room'                 => array( '1', 2, 0, Status::ATTENDING->value ),
			'approved with guests over capacity' => array( '1', 2, 1, Status::WAITING_LIST->value ),
			'approved with negative guests'      => array( '1', 1, -1000, Status::WAITING_LIST->value ),
		);
	}

	/**
	 * Coverage for handle_rsvp_comment_post placing a submission against capacity.
	 *
	 * @since 0.37.0
	 *
	 * @dataProvider data_handle_rsvp_comment_post_capacity
	 * @covers ::handle_rsvp_comment_post
	 *
	 * @param string $approved The submission's approval value.
	 * @param int    $capacity The event capacity.
	 * @param int    $guests   The guests submitted.
	 * @param string $expected The expected RSVP status.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_post_capacity(
		string $approved,
		int $capacity,
		int $guests,
		string $expected
	): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', $capacity );
		update_post_meta( $post_id, 'gatherpress_guest_limit', 1 );

		$attendee = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '1',
				'user_id'          => $this->factory->user->create(),
			)
		);

		wp_set_object_terms( $attendee, Status::ATTENDING->value, Status::TAXONOMY );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => $approved,
				'comment_author_email' => 'form@example.org',
			)
		);

		$this->set_post_params( array( 'gatherpress_rsvp_form_guests' => (string) $guests ) );

		Form::get_instance()->handle_rsvp_comment_post( $comment_id );

		$this->assertSame(
			$expected,
			wp_get_object_terms( $comment_id, Status::TAXONOMY, array( 'fields' => 'slugs' ) )[0],
			'Failed to assert the submission is placed against capacity.'
		);
	}

	/**
	 * Coverage for handle_rsvp_comment_redirect method.
	 *
	 * @covers ::handle_rsvp_comment_redirect
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_redirect(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create RSVP comment.
		$comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock form data and referer.
		$event_url = get_permalink( $post_id );
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form_id';
				}
				return null;
			},
			10,
			3
		);

		// Mock wp_get_referer.
		add_filter(
			'gatherpress_pre_get_wp_referer',
			function () use ( $event_url ) {
				return $event_url;
			}
		);

		$instance = Form::get_instance();

		// Test with RSVP comment - should redirect to referer with success param.
		$original_location = 'https://example.com/original';
		$result            = $instance->handle_rsvp_comment_redirect( $original_location, $comment );

		// Should redirect to event page with success param and form anchor.
		$expected_location = add_query_arg( 'gatherpress_rsvp_success', 'true', $event_url ) . '#test_form_id';
		$this->assertEquals( $expected_location, $result );

		// Clean up.
		remove_all_filters( 'gatherpress_pre_get_wp_referer' );
		remove_all_filters( 'gatherpress_pre_get_http_input' );

		// Test with regular comment.
		$regular_comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
			)
		);

		$result = $instance->handle_rsvp_comment_redirect( $original_location, $regular_comment );

		// Should return original location.
		$this->assertEquals( $original_location, $result );
	}

	/**
	 * Coverage for prepare_comment_data method.
	 *
	 * @covers ::prepare_comment_data
	 *
	 * @return void
	 */
	public function test_prepare_comment_data(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$instance = Form::get_instance();

		// Test with anonymous user.
		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Test Author', 'test@example.com' )
		);

		$this->assertEquals( $post_id, $result['comment_post_ID'] );
		$this->assertEquals( 'Test Author', $result['comment_author'] );
		$this->assertEquals( 'test@example.com', $result['comment_author_email'] );
		$this->assertEquals( Rsvp::COMMENT_TYPE, $result['comment_type'] );
		$this->assertEquals( 0, $result['user_id'] );
		$this->assertEquals( 0, $result['comment_approved'] );
	}

	/**
	 * Coverage for prepare_comment_data method with logged-in user.
	 *
	 * @covers ::prepare_comment_data
	 *
	 * @return void
	 */
	public function test_prepare_comment_data_logged_in_user(): void {
		$user_id = $this->factory->user->create(
			array(
				'user_email'   => 'user@example.com',
				'display_name' => 'Test User',
			)
		);

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		wp_set_current_user( $user_id );

		$instance = Form::get_instance();

		// Test with matching email.
		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Form Author', 'user@example.com' )
		);

		// Should use logged-in user data.
		$this->assertEquals( $user_id, $result['user_id'] );
		$this->assertEquals( 'Test User', $result['comment_author'] );
		$this->assertEquals( 'user@example.com', $result['comment_author_email'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Tests prepare_comment_data keeps the typed name for an address a site account has.
	 *
	 * Only a logged-in user's own address takes their account, as on the comment form.
	 *
	 * @since 0.37.2
	 * @covers ::prepare_comment_data
	 *
	 * @return void
	 */
	public function test_prepare_comment_data_existing_user_by_email(): void {
		$this->factory->user->create(
			array(
				'user_email'   => 'existing@example.com',
				'display_name' => 'Existing User',
			)
		);

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$instance = Form::get_instance();

		// Test with email of existing user (but not logged in as that user).
		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Form Author', 'existing@example.com' )
		);

		$this->assertSame( 0, $result['user_id'], 'The RSVP should not take the account.' );
		$this->assertSame( 'Form Author', $result['comment_author'], 'The typed name should be kept.' );
		$this->assertSame( 'existing@example.com', $result['comment_author_email'] );
		$this->assertSame( '', $result['comment_author_url'], 'The account has no say in the RSVP.' );
	}

	/**
	 * Tests process_fields method with meta and custom fields.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_fields_with_meta_and_custom_fields(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set up event meta for guest limit and anonymous RSVP.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		// Create a comment (RSVP).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'user_id'         => 0,
			)
		);

		// Set up form schema for custom fields.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'custom_field_1' => array(
						'name' => 'custom_field_1',
						'type' => 'text',
					),
					'custom_field_2' => array(
						'name' => 'custom_field_2',
						'type' => 'email',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$data = array(
			'gatherpress_event_updates_opt_in' => '1',
			'gatherpress_rsvp_guests'          => '3',
			'gatherpress_rsvp_anonymous'       => '1',
			'gatherpress_rsvp_form_schema_id'  => 'form_0',
			'custom_field_1'                   => 'Test Value',
			'custom_field_2'                   => 'test@example.com',
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Check that meta fields were processed.
		$this->assertEquals( '1', get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true ) );
		$this->assertEquals( '3', get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
		$this->assertEquals( '1', get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );

		// Check that custom fields were processed.
		$this->assertEquals( 'Test Value', get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true ) );
		$this->assertEquals(
			'test@example.com',
			get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_2', true )
		);
	}

	/**
	 * Tests process_fields method with guest limit cap enforcement.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_fields_enforces_guest_limit(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set guest limit to 2.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 2 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_guests' => '5', // Try to add 5 guests.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should be capped at 2.
		$this->assertEquals( '2', get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
	}

	/**
	 * Tests process_fields method with anonymous RSVP validation.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_fields_validates_anonymous_setting(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Anonymous RSVP is disabled.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 0 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_anonymous' => '1', // Try to set anonymous.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not be saved since anonymous is disabled.
		$this->assertEquals( '', get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );
	}

	/**
	 * Tests process_fields method with invalid comment ID.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_fields_with_invalid_comment(): void {
		$data = array(
			'gatherpress_event_updates_opt_in' => '1',
		);

		$instance = Form::get_instance();

		// Should not throw errors with invalid comment ID.
		$instance->process_fields( 99999, $data );

		// No exception should be thrown.
		$this->assertTrue( true );
	}

	/**
	 * Tests preprocess_rsvp_comment with invalid post type.
	 *
	 * @covers ::preprocess_rsvp_comment
	 */
	public function test_preprocess_rsvp_comment_invalid_post_type(): void {
		// Create a regular post (not an event).
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'post',
			)
		);

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests preprocess_rsvp_comment with past event.
	 *
	 * @covers ::preprocess_rsvp_comment
	 */
	public function test_preprocess_rsvp_comment_past_event(): void {
		// Create a past event.
		$post    = $this->mock->post()->get();
		$post_id = $post->ID;
		$event   = new Event( $post_id );

		// Set event datetime to past.
		$start = new \DateTime( 'now' );
		$end   = new \DateTime( 'now' );

		$start->modify( '-3 hours' );
		$end->modify( '-1 hours' );

		$params = array(
			'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
			'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
		);

		$event->save_datetimes( $params );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests preprocess_rsvp_comment with canceled event.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::preprocess_rsvp_comment
	 */
	public function test_preprocess_rsvp_comment_canceled_event(): void {
		$post    = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$post_id = $post->ID;
		$this->assertTrue( ( new Event_Status( $post_id ) )->set( 'canceled' ) );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$this->expectExceptionMessage( 'has been canceled' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests preprocess_rsvp_comment when RSVP is disabled for the event.
	 *
	 * @covers ::preprocess_rsvp_comment
	 */
	public function test_preprocess_rsvp_comment_rsvp_disabled(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set rsvp_mode to per_event_enabled so that per-event disabling is respected.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		// Explicitly disable RSVP for this event.
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );

		// Restore the setting for other tests.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests preprocess_rsvp_comment when open RSVP is disabled sitewide.
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_open_rsvp_disabled(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Disable open RSVP sitewide (overrides setUp default).
		Settings::get_instance()->set( 'enable_open_rsvp', false );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance     = Form::get_instance();
		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests preprocess_rsvp_comment when open RSVP is disabled per event.
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_open_rsvp_disabled_per_event(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Sitewide open RSVP is enabled (setUp default), but disabled for this event.
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 0 );

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance     = Form::get_instance();
		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$this->expectException( 'WPDieException' );
		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * The comment form path takes Open RSVP only with the signature of an RSVP
	 * Form shown for the event, and refuses before core saves the comment.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_needs_the_form_signature(): void {
		remove_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );

		$post_id   = $this->factory->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_content' => '<!-- wp:gatherpress/event-date /-->',
			)
		);
		$preflight = static function ( string $signature ) use ( $post_id ): string {
			remove_all_filters( 'gatherpress_pre_get_http_input' );
			add_filter(
				'gatherpress_pre_get_http_input',
				static fn( $pre_value, int $type, string $var_name ) => INPUT_POST === $type
					? ( array(
						'author'                   => 'Test Author',
						'email'                    => 'test@example.com',
						Rsvp_Form::SIGNATURE_FIELD => $signature,
					)[ $var_name ] ?? $pre_value )
					: $pre_value,
				10,
				3
			);

			try {
				Form::get_instance()->preprocess_rsvp_comment( array( 'comment_post_ID' => $post_id ) );
			} catch ( \WPDieException $exception ) {
				return $exception->getMessage();
			}

			return '';
		};

		// Core saves the comment only after this filter returns, so a refusal saves nothing.
		$this->assertStringContainsString(
			'Open RSVP is disabled',
			$preflight( '' ),
			'Failed to assert a submission without the signature is refused.'
		);
		$this->assertStringContainsString(
			'Open RSVP is disabled',
			$preflight( Rsvp_Form::sign_form( $post_id + 1 ) ),
			'Failed to assert another event\'s signature is refused.'
		);
		$this->assertStringNotContainsString(
			'Open RSVP is disabled',
			$preflight( Rsvp_Form::sign_form( $post_id ) ),
			'Failed to assert the event\'s own signature goes on.'
		);
	}

	/**
	 * Tests preprocess_rsvp_comment lets a repeat RSVP go on to core's checks.
	 *
	 * The repeat is answered once core's checks have passed, so no error page
	 * stops it here.
	 *
	 * @covers ::preprocess_rsvp_comment
	 * @covers ::get_existing_rsvp_id
	 */
	public function test_preprocess_rsvp_comment_duplicate_rsvp(): void {
		$post_id     = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);
		$existing_id = $this->create_earlier_rsvp( $post_id, 'test@example.com' );
		$instance    = Form::get_instance();

		$this->mock_submission(
			array(
				'author' => 'Test Author',
				'email'  => 'test@example.com',
			),
			get_permalink( $post_id )
		);

		$result = $instance->preprocess_rsvp_comment( array( 'comment_post_ID' => $post_id ) );

		$this->assertSame( Rsvp::COMMENT_TYPE, $result['comment_type'] );
		$this->assertSame(
			$existing_id,
			Utility::get_hidden_property( $instance, 'repeat_rsvp_id' ),
			'The RSVP the address has should wait for the answer.'
		);
		$this->assertSame( 10, has_filter( 'duplicate_comment_id', '__return_zero' ), 'Core should not refuse it.' );
		$this->assertSame(
			PHP_INT_MAX,
			has_filter( 'pre_comment_approved', array( $instance, 'answer_repeat_submission' ) ),
			'The answer should come after core checks the submission.'
		);

		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', 0 );
	}

	/**
	 * Tests answer_repeat_submission leaves a refused or new submission to core.
	 *
	 * @since 0.37.2
	 * @covers ::answer_repeat_submission
	 *
	 * @return void
	 */
	public function test_answer_repeat_submission_passes_through(): void {
		$instance = Form::get_instance();
		$error    = new \WP_Error( 'refused', 'Refused.' );

		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', 0 );
		$this->assertSame( 0, $instance->answer_repeat_submission( 0, array() ), 'A first RSVP is saved as usual.' );

		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', 5 );
		$this->assertSame( $error, $instance->answer_repeat_submission( $error, array() ), 'A refusal stands.' );

		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', 0 );
	}

	/**
	 * Tests a repeat from a page that sent no referer goes to the event.
	 *
	 * @since 0.37.2
	 * @covers ::answer_repeat_submission
	 * @covers ::get_success_url
	 *
	 * @return void
	 */
	public function test_answer_repeat_submission_without_referer(): void {
		$post_id     = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$existing_id = $this->create_earlier_rsvp( $post_id, 'test@example.com' );
		$instance    = Form::get_instance();

		$this->mock_submission( array( 'gatherpress_rsvp_form_id' => 'gatherpress_rsvp_1' ), false );
		remove_all_actions( 'set_comment_cookies' );
		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', $existing_id );

		$redirect = $this->capture_redirect(
			static function () use ( $instance, $post_id ): void {
				$instance->answer_repeat_submission(
					0,
					array(
						'comment_post_ID'      => $post_id,
						'comment_author'       => 'Test Author',
						'comment_author_email' => 'test@example.com',
						'comment_author_url'   => '',
					)
				);
			}
		);

		$this->assertSame( get_permalink( $post_id ), $redirect['location'] );
		$this->assertTrue( $this->is_confirmation_queued( $existing_id ) );

		Utility::set_and_get_hidden_property( $instance, 'repeat_rsvp_id', 0 );
	}

	/**
	 * Tests preprocess_rsvp_comment with user mismatch.
	 *
	 * @covers ::preprocess_rsvp_comment
	 */
	public function test_preprocess_rsvp_comment_user_mismatch(): void {
		$user_id = $this->factory->user->create(
			array(
				'user_email' => 'user@example.com',
			)
		);

		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);
		$event   = new Event( $post_id );

		// Set event datetime to future.
		$start = new \DateTime( 'now' );
		$end   = new \DateTime( 'now' );

		$start->modify( '+1 day' );
		$end->modify( '+1 day +2 hours' );

		$params = array(
			'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
			'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
		);

		$event->save_datetimes( $params );

		// Use different email than logged-in user.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'different@example.com';
				}
				return '';
			},
			10,
			3
		);

		$instance = Form::get_instance();

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$result = $instance->preprocess_rsvp_comment( $comment_data );

		// Should set user_id to 0 when email doesn't match.
		$this->assertEquals( 0, $result['user_id'] );
		$this->assertEquals( '', $result['comment_author_url'] );

		wp_set_current_user( 0 );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests handle_rsvp_comment_post with non-RSVP comment.
	 *
	 * @covers ::handle_rsvp_comment_post
	 */
	public function test_handle_rsvp_comment_post_non_rsvp_comment(): void {
		$post_id = $this->factory->post->create();

		// Create regular comment (not RSVP).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
			)
		);

		$instance = Form::get_instance();
		$instance->handle_rsvp_comment_post( $comment_id );

		// Should not set any RSVP meta or terms.
		$terms = wp_get_object_terms( $comment_id, Status::TAXONOMY );
		$this->assertEmpty( $terms );
	}

	/**
	 * Tests handle_rsvp_comment_post with custom fields.
	 *
	 * @covers ::handle_rsvp_comment_post
	 */
	public function test_handle_rsvp_comment_post_with_custom_fields(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock custom field in $_POST.
		$_POST['gatherpress_custom_field_1'] = 'Custom Value';

		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_event_updates_opt_in' === $var_name ) {
					return '1';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_guests' === $var_name ) {
					return '2';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_anonymous' === $var_name ) {
					return '0';
				}
				return null;
			},
			10,
			3
		);

		$instance = Form::get_instance();
		$instance->handle_rsvp_comment_post( $comment_id );

		// Verify the custom field processing was attempted.
		$this->assertTrue( true );

		// Clean up.
		unset( $_POST['gatherpress_custom_field_1'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Without a referer, a first submission goes to the event, as a repeat does, not to the new RSVP's comment link.
	 *
	 * @covers ::handle_rsvp_comment_redirect
	 */
	public function test_handle_rsvp_comment_redirect_no_referer(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock no referer.
		add_filter(
			'gatherpress_pre_get_wp_referer',
			function () {
				return false;
			}
		);

		$instance          = Form::get_instance();
		$original_location = 'https://example.com/original';
		$result            = $instance->handle_rsvp_comment_redirect( $original_location, $comment );

		$this->assertSame(
			get_permalink( $post_id ),
			$result,
			'Failed to assert a first submission without a referer goes to the event.'
		);

		remove_all_filters( 'gatherpress_pre_get_wp_referer' );
	}

	/**
	 * Tests prepare_comment_data with REMOTE_ADDR.
	 *
	 * @covers ::prepare_comment_data
	 */
	public function test_prepare_comment_data_with_remote_addr(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set REMOTE_ADDR.
		$_SERVER['REMOTE_ADDR'] = '192.168.1.1';

		$instance = Form::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Test Author', 'test@example.com' )
		);

		$this->assertEquals( '192.168.1.1', $result['comment_author_IP'] );

		// Clean up.
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * Tests prepare_comment_data with invalid IP.
	 *
	 * @covers ::prepare_comment_data
	 */
	public function test_prepare_comment_data_with_invalid_ip(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set invalid REMOTE_ADDR.
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';

		$instance = Form::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Test Author', 'test@example.com' )
		);

		// Should fall back to default IP.
		$this->assertEquals( '127.0.0.1', $result['comment_author_IP'] );

		// Clean up.
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * Tests that process_rsvp runs wp_filter_comment so WordPress-native
	 * privacy filters like pre_comment_user_ip and pre_comment_user_agent
	 * are honored on the stored RSVP.
	 *
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_applies_comment_privacy_filters(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$_SERVER['REMOTE_ADDR']     = '203.0.113.42';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (test browser)';

		$redact_ip    = static function () {
			return '127.0.0.1';
		};
		$redact_agent = static function () {
			return '';
		};
		add_filter( 'pre_comment_user_ip', $redact_ip );
		add_filter( 'pre_comment_user_agent', $redact_agent );

		try {
			$data = array(
				'post_id' => $post_id,
				'author'  => 'Privacy User',
				'email'   => 'privacy@example.com',
			);

			$instance = Form::get_instance();
			$result   = $instance->process_rsvp( $data );

			$this->assertTrue( $result['success'] );

			$comment = get_comment( $result['comment_id'] );
			$this->assertSame( '127.0.0.1', $comment->comment_author_IP );
			$this->assertSame( '', $comment->comment_agent );
		} finally {
			remove_filter( 'pre_comment_user_ip', $redact_ip );
			remove_filter( 'pre_comment_user_agent', $redact_agent );
			unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
		}
	}

	/**
	 * Tests process_custom_fields with traditional form submission.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_custom_fields_traditional_form(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// No form_schema_id - should use traditional form processing.
		$data = array(
			'gatherpress_event_updates_opt_in' => '1',
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should complete without errors.
		$this->assertTrue( true );
	}

	/**
	 * Tests process_custom_fields with non-RSVP comment.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_custom_fields_non_rsvp_comment(): void {
		$post_id = $this->factory->post->create();

		// Create regular comment (not RSVP).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
			)
		);

		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'custom_field_1'                  => 'Test Value',
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not process custom fields for non-RSVP comments.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true ) );
	}

	/**
	 * Tests process_custom_fields with no schemas.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_custom_fields_no_schemas(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// No schemas saved for this post.
		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'custom_field_1'                  => 'Test Value',
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not process custom fields when schemas are missing.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true ) );
	}

	/**
	 * Tests process_custom_fields with field not in data.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_custom_fields_field_not_in_data(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema with fields.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'field_1' => array(
						'name' => 'field_1',
						'type' => 'text',
					),
					'field_2' => array(
						'name' => 'field_2',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		// Only include field_1 in data, not field_2.
		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'field_1'                         => 'Value 1',
			// field_2 is missing.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// field_1 should be saved.
		$this->assertEquals( 'Value 1', get_comment_meta( $comment_id, 'gatherpress_custom_field_1', true ) );

		// field_2 should not be saved.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_field_2', true ) );
	}

	/**
	 * Tests process_meta_fields with non-numeric guests value.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_meta_fields_non_numeric_guests(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_guests' => 'not-a-number',
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not save non-numeric guest count.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
	}

	/**
	 * Tests process_meta_fields with email opt-out.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_meta_fields_email_opt_out(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_event_updates_opt_in' => false, // Opted out.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should save 0 for opt-out.
		$this->assertEquals( '0', get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true ) );
	}

	/**
	 * Tests process_meta_fields with zero guests.
	 *
	 * @covers ::process_fields
	 */
	public function test_process_meta_fields_zero_guests(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set guest limit.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 5 );

		$data = array(
			'gatherpress_rsvp_guests' => 0,
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		$this->assertFalse(
			metadata_exists( 'comment', $comment_id, 'gatherpress_rsvp_guests' ),
			'Failed to assert an RSVP without guests stores no guest count.'
		);
	}

	/**
	 * Test that initialize_rsvp_form_handling returns early when not an RSVP form submission.
	 *
	 * @covers ::initialize_rsvp_form_handling
	 * @covers ::is_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_initialize_rsvp_form_handling_not_rsvp_submission(): void {
		$instance = Form::get_instance();

		// Remove existing hooks to get clean slate.
		remove_all_filters( 'preprocess_comment' );
		remove_all_actions( 'comment_post' );

		// Set up non-RSVP request (missing required fields).
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$instance->initialize_rsvp_form_handling();

		// Verify hooks were NOT registered since this isn't an RSVP form submission.
		$this->assertFalse( has_filter( 'preprocess_comment', array( $instance, 'preprocess_rsvp_comment' ) ) );
		$this->assertFalse( has_action( 'comment_post', array( $instance, 'handle_rsvp_comment_post' ) ) );

		// Clean up.
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	/**
	 * Test handle_rsvp_comment_redirect with non-RSVP comment type.
	 *
	 * @covers ::handle_rsvp_comment_redirect
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_redirect_non_rsvp_comment(): void {
		$post_id = $this->factory->post->create();

		// Create regular comment (not RSVP type).
		$comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => '', // Regular comment.
			)
		);

		$instance          = Form::get_instance();
		$original_location = 'https://example.com/original';
		$result            = $instance->handle_rsvp_comment_redirect( $original_location, $comment );

		// Should return original location unchanged for non-RSVP comments.
		$this->assertEquals( $original_location, $result );
	}

	/**
	 * Test process_meta_fields with invalid comment ID.
	 *
	 * @covers ::process_meta_fields
	 *
	 * @return void
	 */
	public function test_process_meta_fields_invalid_comment(): void {
		$instance = Form::get_instance();
		$data     = array(
			'gatherpress_event_updates_opt_in' => true,
			'gatherpress_rsvp_guests'          => 2,
		);

		// Use non-existent comment ID.
		$invalid_comment_id = 999999;

		// Should return early without errors.
		$instance->process_fields( $invalid_comment_id, $data );

		// Verify no meta was created.
		$this->assertEmpty( get_comment_meta( $invalid_comment_id, 'gatherpress_event_updates_opt_in', true ) );
		$this->assertEmpty( get_comment_meta( $invalid_comment_id, 'gatherpress_rsvp_guests', true ) );
	}

	/**
	 * Test process_meta_fields when fields are not set in data array.
	 *
	 * @covers ::process_meta_fields
	 *
	 * @return void
	 */
	public function test_process_meta_fields_unset_fields(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$instance = Form::get_instance();

		// Call with empty data array (no fields set).
		$data = array();
		$instance->process_fields( $comment_id, $data );

		// Verify no meta was saved.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true ) );
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );
	}

	/**
	 * Test process_meta_fields when anonymous is false (not trying to be anonymous).
	 *
	 * @covers ::process_meta_fields
	 *
	 * @return void
	 */
	public function test_process_meta_fields_anonymous_false(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Enable anonymous RSVP.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_anonymous' => false, // Explicitly not anonymous.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not save anonymous meta when value is false.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );
	}

	/**
	 * Test handle_rsvp_comment_post with non-RSVP comment (early return).
	 *
	 * @covers ::handle_rsvp_comment_post
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_post_wrong_comment_type(): void {
		$post_id = $this->factory->post->create();

		// Create regular comment (not RSVP type).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => '', // Regular comment.
			)
		);

		// Mock POST data.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_event_updates_opt_in' === $var_name ) {
					return '1';
				}
				return null;
			},
			10,
			3
		);

		$instance = Form::get_instance();
		$instance->handle_rsvp_comment_post( $comment_id );

		// Should not process any fields since it's not an RSVP comment.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true ) );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test prepare_comment_data when REMOTE_ADDR is not set.
	 *
	 * @covers ::prepare_comment_data
	 *
	 * @return void
	 */
	public function test_prepare_comment_data_no_remote_addr(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Ensure REMOTE_ADDR is not set.
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		}

		$instance = Form::get_instance();
		$result   = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Test Author', 'test@example.com' )
		);

		// Should default to 127.0.0.1 when REMOTE_ADDR is not set.
		$this->assertEquals( '127.0.0.1', $result['comment_author_IP'] );
	}

	/**
	 * Submitted guest counts, and what is stored for each.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{mixed, int, string}> Guests submitted, guest limit, guests stored ('' for none).
	 */
	public function data_process_meta_fields_guest_count(): array {
		return array(
			'within the limit'               => array( '2', 3, '2' ),
			'at the limit'                   => array( '3', 3, '3' ),
			'over the limit'                 => array( '5', 2, '2' ),
			'guests not allowed'             => array( '5', 0, '' ),
			'negative'                       => array( '-5', 2, '' ),
			'negative, guests not allowed'   => array( '-1000', 0, '' ),
			'less than one guest'            => array( '0.9', 2, '' ),
			'too large for an integer'       => array( '1e30', 2, '2' ),
			'negative, too large to convert' => array( '-1e30', 2, '' ),
			'not a number'                   => array( 'two', 2, '' ),
			'empty'                          => array( '', 2, '' ),
		);
	}

	/**
	 * The guest count is kept between zero and the event's guest limit.
	 *
	 * @since 0.37.3
	 *
	 * @dataProvider data_process_meta_fields_guest_count
	 *
	 * @covers ::process_meta_fields
	 *
	 * @param mixed  $guests   The guests submitted.
	 * @param int    $limit    The event's guest limit.
	 * @param string $expected The guests stored, or an empty string when none are.
	 *
	 * @return void
	 */
	public function test_process_meta_fields_guest_count( $guests, int $limit, string $expected ): void {
		$post_id    = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		update_post_meta( $post_id, 'gatherpress_guest_limit', $limit );

		Form::get_instance()->process_fields( $comment_id, array( 'gatherpress_rsvp_guests' => $guests ) );

		$this->assertSame(
			$expected,
			get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ),
			'Failed to assert the stored guest count.'
		);
		$this->assertSame(
			'' !== $expected,
			metadata_exists( 'comment', $comment_id, 'gatherpress_rsvp_guests' ),
			'Failed to assert a guest count is stored only when there are guests.'
		);
	}

	/**
	 * Test process_meta_fields enforces guest limit cap.
	 *
	 * @covers ::process_meta_fields
	 *
	 * @return void
	 */
	public function test_process_meta_fields_guest_limit_cap(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set max guest limit to 2.
		add_post_meta( $post_id, 'gatherpress_guest_limit', 2 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_guests' => 10, // Try to add 10 guests.
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should cap at max limit of 2.
		$this->assertEquals( '2', get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );
	}

	/**
	 * Test is_rsvp_form_submission with missing gatherpress_rsvp_form_id.
	 *
	 * @covers ::is_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_is_rsvp_form_submission_missing_form_id(): void {
		$instance = Form::get_instance();

		// Mock POST with comment_post_ID but missing gatherpress_rsvp_form_id.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'comment_post_ID' === $var_name ) {
					return '123';
				}
				return null;
			},
			10,
			3
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$result = $instance->is_rsvp_form_submission();

		// Should return false when form ID is missing.
		$this->assertFalse( $result );

		unset( $_SERVER['REQUEST_METHOD'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test is_rsvp_form_submission with missing comment_post_ID.
	 *
	 * @covers ::is_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_is_rsvp_form_submission_missing_post_id(): void {
		$instance = Form::get_instance();

		// Mock POST with gatherpress_rsvp_form_id but missing comment_post_ID.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form';
				}
				return null;
			},
			10,
			3
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$result = $instance->is_rsvp_form_submission();

		// Should return false when post ID is missing.
		$this->assertFalse( $result );

		unset( $_SERVER['REQUEST_METHOD'] );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test has_duplicate_rsvp without existing user.
	 *
	 * @covers ::has_duplicate_rsvp
	 *
	 * @return void
	 */
	public function test_has_duplicate_rsvp_no_existing_user(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP with a non-user email.
		$this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'nonuser@example.com',
			)
		);

		$instance = Form::get_instance();

		// Check for duplicate with same email (no user account).
		$result = $instance->has_duplicate_rsvp( $post_id, 'nonuser@example.com' );
		$this->assertTrue( $result );

		// Check for different email.
		$result = $instance->has_duplicate_rsvp( $post_id, 'different@example.com' );
		$this->assertFalse( $result );
	}

	/**
	 * Test preprocess_rsvp_comment with logged-in user matching email.
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_logged_in_user_matching(): void {
		$user_id = $this->factory->user->create(
			array(
				'user_email'   => 'loggedin@example.com',
				'display_name' => 'Logged In User',
			)
		);

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set future event date.
		add_post_meta( $post_id, 'gatherpress_datetime_start', gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ) );

		wp_set_current_user( $user_id );

		// Mock form input.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Logged In User';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'loggedin@example.com';
				}
				return null;
			},
			10,
			3
		);

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$instance = Form::get_instance();
		$result   = $instance->preprocess_rsvp_comment( $comment_data );

		// When logged-in user email matches, should NOT apply pre_comment_approved filter.
		$this->assertEquals( Rsvp::COMMENT_TYPE, $result['comment_type'] );
		$this->assertEquals( '', $result['comment_content'] );
		$this->assertEquals( 0, $result['comment_parent'] );

		wp_set_current_user( 0 );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test handle_rsvp_comment_post when comment cannot be retrieved.
	 *
	 * @covers ::handle_rsvp_comment_post
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_post_null_comment(): void {
		// Use a non-existent comment ID.
		$invalid_comment_id = 999999;

		// Mock POST data.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_event_updates_opt_in' === $var_name ) {
					return '1';
				}
				return null;
			},
			10,
			3
		);

		$instance = Form::get_instance();
		$instance->handle_rsvp_comment_post( $invalid_comment_id );

		// Should not throw errors when comment is null.
		$this->assertTrue( true );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test process_rsvp with anonymous enabled.
	 *
	 * @covers ::process_rsvp
	 *
	 * @return void
	 */
	public function test_process_rsvp_anonymous_enabled(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set future event date.
		add_post_meta( $post_id, 'gatherpress_datetime_start', gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ) );
		// Enable anonymous RSVP.
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$data = array(
			'post_id'                    => $post_id,
			'author'                     => 'Test User',
			'email'                      => 'test-anon@example.com',
			'gatherpress_rsvp_anonymous' => true,
		);

		$instance = Form::get_instance();
		$result   = $instance->process_rsvp( $data );

		$this->assertTrue( $result['success'] );

		// Check that anonymous flag was saved.
		$anonymous = get_comment_meta( $result['comment_id'], 'gatherpress_rsvp_anonymous', true );
		$this->assertEquals( '1', $anonymous );
	}

	/**
	 * Test is_rsvp_form_submission when REQUEST_METHOD is not set.
	 *
	 * @covers ::is_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_is_rsvp_form_submission_no_request_method(): void {
		$instance = Form::get_instance();

		// Ensure REQUEST_METHOD is not set.
		if ( isset( $_SERVER['REQUEST_METHOD'] ) ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		}

		// Mock POST data.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'comment_post_ID' === $var_name ) {
					return '123';
				}
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return 'test_form';
				}
				return null;
			},
			10,
			3
		);

		$result = $instance->is_rsvp_form_submission();

		// Should return false when REQUEST_METHOD is not set.
		$this->assertFalse( $result );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Test process_meta_fields when anonymous is true but setting is empty string.
	 *
	 * @covers ::process_meta_fields
	 *
	 * @return void
	 */
	public function test_process_meta_fields_anonymous_empty_setting(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Leave anonymous RSVP setting empty (not explicitly set).
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_anonymous' => true,
		);

		$instance = Form::get_instance();
		$instance->process_fields( $comment_id, $data );

		// Should not save anonymous when setting is empty.
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ) );
	}

	/**
	 * Test prepare_comment_data with logged-in user whose email doesn't match.
	 *
	 * @covers ::prepare_comment_data
	 *
	 * @return void
	 */
	public function test_prepare_comment_data_logged_in_different_email(): void {
		$user_id = $this->factory->user->create(
			array(
				'user_email'   => 'user@example.com',
				'display_name' => 'Current User',
			)
		);

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		wp_set_current_user( $user_id );

		$instance = Form::get_instance();

		// Submit with different email (not matching logged-in user).
		$result = Utility::invoke_hidden_method(
			$instance,
			'prepare_comment_data',
			array( $post_id, 'Different Author', 'different@example.com' )
		);

		// Should create anonymous RSVP (user_id = 0).
		$this->assertEquals( 0, $result['user_id'] );
		$this->assertEquals( 'Different Author', $result['comment_author'] );
		$this->assertEquals( 'different@example.com', $result['comment_author_email'] );
		$this->assertEquals( '', $result['comment_author_url'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Test handle_rsvp_comment_redirect with empty form_id.
	 *
	 * @covers ::handle_rsvp_comment_redirect
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_redirect_empty_form_id(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Mock empty form ID.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'gatherpress_rsvp_form_id' === $var_name ) {
					return '';
				}
				return null;
			},
			10,
			3
		);

		// Mock referer.
		add_filter(
			'gatherpress_pre_get_wp_referer',
			function () {
				return 'https://example.com/event';
			}
		);

		$instance          = Form::get_instance();
		$original_location = 'https://example.com/original';
		$result            = $instance->handle_rsvp_comment_redirect( $original_location, $comment );

		// Should add success param but no anchor when form_id is empty.
		$this->assertStringContainsString( 'gatherpress_rsvp_success=true', $result );
		$this->assertStringNotContainsString( '#', $result );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		remove_all_filters( 'gatherpress_pre_get_wp_referer' );
	}

	/**
	 * Tests preprocess_rsvp_comment when event has passed.
	 *
	 * Covers: wp_die when event has passed.
	 *
	 * @covers ::preprocess_rsvp_comment
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_event_passed(): void {
		// Create an event that has already ended.
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set the event to a past date using DateTimeImmutable.
		$start = new \DateTimeImmutable( 'now', wp_timezone() );
		$end   = new \DateTimeImmutable( 'now', wp_timezone() );

		$start = $start->modify( '-3 hours' );
		$end   = $end->modify( '-1 hours' );

		$params = array(
			'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
			'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
		);

		$event = new Event( $post_id );
		$event->save_datetimes( $params );

		// Mock form submission data.
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) {
				if ( INPUT_POST === $type && 'author' === $var_name ) {
					return 'Test Author';
				}
				if ( INPUT_POST === $type && 'email' === $var_name ) {
					return 'test@example.com';
				}
				return $pre_value;
			},
			10,
			3
		);

		$comment_data = array(
			'comment_post_ID' => $post_id,
		);

		$instance = Form::get_instance();

		// Expect wp_die to be called.
		$this->expectException( 'WPDieException' );
		$this->expectExceptionMessage( 'Registration for this event is now closed.' );

		$instance->preprocess_rsvp_comment( $comment_data );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Tests process_meta_fields with email updates opt-in.
	 *
	 * Covers: Email updates preference handling.
	 *
	 * @covers ::process_meta_fields
	 * @return void
	 */
	public function test_process_meta_fields_with_email_opt_in(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_event_updates_opt_in' => true,
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_meta_fields',
			array( $comment_id, $data )
		);

		$opt_in = get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true );
		$this->assertEquals( 1, $opt_in, 'Email opt-in should be saved as 1' );
	}

	/**
	 * Tests process_meta_fields with email updates opt-out.
	 *
	 * Covers: Email updates preference with false value.
	 *
	 * @covers ::process_meta_fields
	 * @return void
	 */
	public function test_process_meta_fields_with_email_opt_out(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_event_updates_opt_in' => false,
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_meta_fields',
			array( $comment_id, $data )
		);

		$opt_in = get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true );
		$this->assertEquals( 0, $opt_in, 'Email opt-in should be saved as 0' );
	}

	/**
	 * Tests process_meta_fields with anonymous RSVP enabled.
	 *
	 * Covers: Setting anonymous RSVP when enabled for the event.
	 *
	 * @covers ::process_meta_fields
	 * @return void
	 */
	public function test_process_meta_fields_with_anonymous_enabled(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Enable anonymous RSVP for the event.
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '1' );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_anonymous' => true,
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_meta_fields',
			array( $comment_id, $data )
		);

		$anonymous = get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true );
		$this->assertEquals( 1, $anonymous, 'Anonymous RSVP should be saved when enabled' );
	}

	/**
	 * Tests process_custom_fields method with form schema ID.
	 *
	 * Covers process_custom_fields method (private).
	 *
	 * @covers ::process_custom_fields
	 * @return void
	 */
	public function test_process_custom_fields_with_schema_id(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create a form schema with custom fields.
		$form_schema_id = 'test-form-schema';
		$schemas        = array(
			$form_schema_id => array(
				'fields' => array(
					'custom_field_1' => array(
						'type'  => 'text',
						'label' => 'Custom Field 1',
					),
					'custom_field_2' => array(
						'type'  => 'number',
						'label' => 'Custom Field 2',
					),
				),
			),
		);
		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_form_schema_id' => $form_schema_id,
			'custom_field_1'                  => 'C:\\Test Value',
			'custom_field_2'                  => '42',
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Verify custom fields were saved.
		$custom_value_1 = get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true );
		$custom_value_2 = get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_2', true );

		$this->assertSame( 'C:\\Test Value', $custom_value_1, 'Custom field 1 should keep its backslash' );
		$this->assertEquals( '42', $custom_value_2, 'Custom field 2 should be saved' );
	}

	/**
	 * Tests process_custom_fields without form schema ID.
	 *
	 * Covers process_custom_fields delegating to blocks class.
	 *
	 * @covers ::process_custom_fields
	 * @return void
	 */
	public function test_process_custom_fields_without_schema_id(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array();

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Should delegate to Blocks\Rsvp_Form::process_custom_fields_for_form.
		// No assertions needed, just verifying it doesn't error.
		$this->assertTrue( true );
	}

	/**
	 * Tests process_custom_fields with invalid comment type.
	 *
	 * @covers ::process_custom_fields
	 * @return void
	 */
	public function test_process_custom_fields_invalid_comment_type(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create a regular comment, not an RSVP comment.
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'comment',
			)
		);

		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'test-schema',
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Should return early without processing.
		// No custom fields should be saved.
		$custom_value = get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true );
		$this->assertEmpty( $custom_value, 'Should not save custom fields for non-RSVP comments' );
	}

	/**
	 * Tests process_custom_fields with no schema found.
	 *
	 * @covers ::process_custom_fields
	 * @return void
	 */
	public function test_process_custom_fields_no_schema_found(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'non-existent-schema',
			'custom_field_1'                  => 'Test Value',
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Should return early without processing.
		$custom_value = get_comment_meta( $comment_id, 'gatherpress_custom_custom_field_1', true );
		$this->assertEmpty( $custom_value, 'Should not save custom fields when schema not found' );
	}

	/**
	 * Tests handle_rsvp_creation when comment creation fails.
	 *
	 * @covers ::handle_rsvp_creation
	 *
	 * @return void
	 */
	public function test_handle_rsvp_creation_failure(): void {
		$instance = Form::get_instance();

		$data = array(
			'post_id' => 123,
			'author'  => 'Test User',
			'email'   => 'test@example.com',
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'handle_rsvp_creation',
			array( false, $data )
		);

		$this->assertFalse( $result['success'], 'Should return failure when comment creation fails' );
		$this->assertSame( 'Failed to create RSVP.', $result['message'] );
		$this->assertSame( 0, $result['comment_id'] );
		$this->assertSame( 500, $result['error_code'] );
	}

	/**
	 * Tests handle_rsvp_creation with successful comment creation.
	 *
	 * @covers ::handle_rsvp_creation
	 *
	 * @return void
	 */
	public function test_handle_rsvp_creation_success(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-12-25 10:00:00',
				'datetime_end'   => '2025-12-25 12:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Test User',
				'comment_author_email' => 'test@example.com',
				'comment_approved'     => 1,
			)
		);

		$instance = Form::get_instance();

		$data = array(
			'post_id' => $post_id,
			'author'  => 'Test User',
			'email'   => 'test@example.com',
		);

		$result = Utility::invoke_hidden_method(
			$instance,
			'handle_rsvp_creation',
			array( $comment_id, $data )
		);

		$this->assertTrue( $result['success'], 'Should return success when comment is created' );
		$this->assertStringContainsString( 'RSVP has been submitted successfully', $result['message'] );
		$this->assertSame( $comment_id, $result['comment_id'] );

		$terms = wp_get_object_terms( $comment_id, Status::TAXONOMY );
		$this->assertNotEmpty( $terms, 'Should set RSVP status' );
		$this->assertSame( 'attending', $terms[0]->slug, 'Should set status to attending' );
	}

	/**
	 * Tests process_custom_fields skips custom fields not present in submitted data.
	 *
	 * @covers ::process_custom_fields
	 * @group foobar
	 *
	 * @return void
	 */
	public function test_process_custom_fields_skips_missing_fields(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set up form schema with 5 custom fields BEFORE creating comment.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'field_1' => array(
						'name' => 'field_1',
						'type' => 'text',
					),
					'field_2' => array(
						'name' => 'field_2',
						'type' => 'text',
					),
					'field_3' => array(
						'name' => 'field_3',
						'type' => 'text',
					),
					'field_4' => array(
						'name' => 'field_4',
						'type' => 'text',
					),
					'field_5' => array(
						'name' => 'field_5',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		// Verify schema was stored correctly.
		$stored_schemas = get_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', true );
		$this->assertIsArray( $stored_schemas, 'Schemas should be an array' );
		$this->assertArrayHasKey( 'form_0', $stored_schemas, 'form_0 schema should exist' );
		$this->assertCount( 5, $stored_schemas['form_0']['fields'], 'Should have 5 fields in schema' );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'user_id'         => 1,
			)
		);

		// Submit data with only 2 of the 5 fields (3 fields missing to hit continue multiple times).
		$data = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'field_1'                         => 'Value 1',
			'field_5'                         => 'Value 5',
			// field_2, field_3, field_4 are intentionally missing.
		);

		$instance = Form::get_instance();

		// Call process_custom_fields directly using Utility.
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Verify submitted fields were saved (proves isset check passed for these fields).
		$this->assertEquals( 'Value 1', get_comment_meta( $comment_id, 'gatherpress_custom_field_1', true ) );
		$this->assertEquals( 'Value 5', get_comment_meta( $comment_id, 'gatherpress_custom_field_5', true ) );

		// Verify missing fields were NOT saved (isset check prevented saving).
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_field_2', true ),
			'Field 2 not in submitted data should not be saved'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_field_3', true ),
			'Field 3 not in submitted data should not be saved'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_field_4', true ),
			'Field 4 not in submitted data should not be saved'
		);
	}

	/**
	 * Tests process_custom_fields with multiple invocations to ensure continue coverage.
	 *
	 * @covers ::process_custom_fields
	 *
	 * @return void
	 */
	public function test_process_custom_fields_multiple_missing_scenarios(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'user_id'         => 1,
			)
		);

		// Set up form schema with 3 fields.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'alpha' => array(
						'name' => 'alpha',
						'type' => 'text',
					),
					'beta'  => array(
						'name' => 'beta',
						'type' => 'text',
					),
					'gamma' => array(
						'name' => 'gamma',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$instance = Form::get_instance();

		// Scenario 1: Only alpha present (beta, gamma missing).
		$data1 = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'alpha'                           => 'Value Alpha',
		);

		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data1 )
		);

		$this->assertEquals( 'Value Alpha', get_comment_meta( $comment_id, 'gatherpress_custom_alpha', true ) );
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_beta', true ) );
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_gamma', true ) );

		// Scenario 2: Only gamma present (alpha, beta missing).
		delete_comment_meta( $comment_id, 'gatherpress_custom_alpha' );

		$data2 = array(
			'gatherpress_rsvp_form_schema_id' => 'form_0',
			'gamma'                           => 'Value Gamma',
		);

		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data2 )
		);

		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_alpha', true ) );
		$this->assertEmpty( get_comment_meta( $comment_id, 'gatherpress_custom_beta', true ) );
		$this->assertEquals( 'Value Gamma', get_comment_meta( $comment_id, 'gatherpress_custom_gamma', true ) );
	}

	/**
	 * Tests that built-in fields are not saved with gatherpress_custom_ prefix (REST API path).
	 *
	 * Verifies that the built-in fields (author, email, gatherpress_rsvp_form_guests,
	 * gatherpress_rsvp_form_anonymous, gatherpress_event_updates_opt_in) are NOT saved
	 * with the gatherpress_custom_ prefix when processing through the REST API path.
	 *
	 * @covers ::process_custom_fields
	 *
	 * @return void
	 */
	public function test_built_in_fields_not_saved_with_custom_prefix_rest_api(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// Set up form schema that includes built-in fields and a custom field.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'author'                           => array(
						'name' => 'author',
						'type' => 'text',
					),
					'email'                            => array(
						'name' => 'email',
						'type' => 'email',
					),
					'gatherpress_rsvp_form_guests'     => array(
						'name' => 'gatherpress_rsvp_form_guests',
						'type' => 'number',
					),
					'gatherpress_rsvp_form_anonymous'  => array(
						'name' => 'gatherpress_rsvp_form_anonymous',
						'type' => 'checkbox',
					),
					'gatherpress_event_updates_opt_in' => array(
						'name' => 'gatherpress_event_updates_opt_in',
						'type' => 'checkbox',
					),
					'my_custom_field'                  => array(
						'name' => 'my_custom_field',
						'type' => 'text',
					),
				),
			),
		);
		add_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		// Simulate REST API submission with both built-in and custom fields.
		$data = array(
			'gatherpress_rsvp_form_schema_id'  => 'form_0',
			'author'                           => 'John Doe',
			'email'                            => 'john@example.com',
			'gatherpress_rsvp_form_guests'     => '2',
			'gatherpress_rsvp_form_anonymous'  => '1',
			'gatherpress_event_updates_opt_in' => '1',
			'my_custom_field'                  => 'Custom Value',
		);

		$instance = Form::get_instance();
		Utility::invoke_hidden_method(
			$instance,
			'process_custom_fields',
			array( $comment_id, $data )
		);

		// Verify built-in fields are NOT saved with gatherpress_custom_ prefix.
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_author', true ),
			'author should not be saved with custom prefix'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_email', true ),
			'email should not be saved with custom prefix'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_rsvp_form_guests', true ),
			'guests field should not be saved with custom prefix'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_rsvp_form_anonymous', true ),
			'anonymous field should not be saved with custom prefix'
		);
		$this->assertEmpty(
			get_comment_meta( $comment_id, 'gatherpress_custom_gatherpress_event_updates_opt_in', true ),
			'opt-in field should not be saved with custom prefix'
		);

		// Verify custom field IS saved with gatherpress_custom_ prefix.
		$this->assertEquals(
			'Custom Value',
			get_comment_meta( $comment_id, 'gatherpress_custom_my_custom_field', true ),
			'Custom field should be saved with custom prefix'
		);
	}

	/**
	 * Clears the rejected submission the Form singleton keeps for the request.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function reset_returned_submission(): void {
		$instance = Form::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'returned_submission', null );
		Utility::set_and_get_hidden_property( $instance, 'returned_submission_read', false );
	}

	/**
	 * Mocks the posted values and the referer of an RSVP Form submission.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, string> $post    Posted values keyed by name.
	 * @param string|false          $referer The page the form was on, or false when unknown.
	 *
	 * @return void
	 */
	private function mock_submission( array $post, string|false $referer ): void {
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $post ) {
				return INPUT_POST === $type ? ( $post[ $var_name ] ?? '' ) : $pre_value;
			},
			10,
			3
		);
		add_filter(
			'gatherpress_pre_get_wp_referer',
			static function () use ( $referer ) {
				return $referer;
			}
		);
	}

	/**
	 * Creates an RSVP made a minute ago, past the 15-second limit of the comment form.
	 *
	 * @since 0.37.2
	 *
	 * @param int                  $post_id The event post ID.
	 * @param string               $email   The RSVP's email address.
	 * @param array<string, mixed> $args    Optional. Comment fields to use instead of the defaults.
	 *
	 * @return int The RSVP's comment ID.
	 */
	private function create_earlier_rsvp( int $post_id, string $email, array $args = array() ): int {
		$minute_ago = time() - MINUTE_IN_SECONDS;

		return (int) $this->factory->comment->create(
			array_merge(
				array(
					'comment_post_ID'      => $post_id,
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => 'Earlier Author',
					'comment_author_email' => $email,
					'comment_author_IP'    => '127.0.0.1',
					'comment_content'      => '',
					'comment_approved'     => '0',
					'comment_date'         => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $minute_ago ) ),
					'comment_date_gmt'     => gmdate( 'Y-m-d H:i:s', $minute_ago ),
				),
				$args
			)
		);
	}

	/**
	 * Moves a comment's date back a minute, past the 15-second limit of the comment form.
	 *
	 * @since 0.37.2
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return void
	 */
	private function move_back_a_minute( int $comment_id ): void {
		global $wpdb;

		$minute_ago = time() - MINUTE_IN_SECONDS;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			$wpdb->comments,
			array(
				'comment_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $minute_ago ) ),
				'comment_date_gmt' => gmdate( 'Y-m-d H:i:s', $minute_ago ),
			),
			array( 'comment_ID' => $comment_id )
		);
		clean_comment_cache( $comment_id );
	}

	/**
	 * Gets the IDs of an event's RSVPs for an email address, in any state.
	 *
	 * @since 0.37.2
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $email   The email address.
	 *
	 * @return array<int, int> The comment IDs, oldest first.
	 */
	private function get_rsvp_ids( int $post_id, string $email ): array {
		global $wpdb;

		// Comment queries leave RSVPs out, so this reads the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments}
				WHERE comment_post_ID = %d AND comment_type = %s AND comment_author_email = %s
				ORDER BY comment_ID ASC",
				$post_id,
				Rsvp::COMMENT_TYPE,
				$email
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Whether a confirmation email for an RSVP waits in the mail queue.
	 *
	 * @since 0.37.2
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return bool True when one is queued.
	 */
	private function is_confirmation_queued( int $comment_id ): bool {
		return false !== wp_next_scheduled(
			Mailer::JOB_HOOK,
			array( Email::CONFIRMATION_TYPE, array( 'comment_id' => $comment_id ), Mailer::FIRST_BATCH )
		);
	}

	/**
	 * Mocks the token of a returned submission in the URL.
	 *
	 * @since 0.37.0
	 *
	 * @param string $token The token.
	 *
	 * @return void
	 */
	private function mock_return_token( string $token ): void {
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $token ) {
				return INPUT_GET === $type && Form::RETURN_QUERY_ARG === $var_name ? $token : $pre_value;
			},
			10,
			3
		);
	}

	/**
	 * Runs a callback expected to redirect, and returns where it went.
	 *
	 * @since 0.37.0
	 *
	 * @param callable $callback The callback.
	 *
	 * @return array{location: string, status: int, token: string} The redirect.
	 *
	 * @throws \Exception When the callback fails other than by redirecting.
	 */
	private function capture_redirect( callable $callback ): array {
		$redirect = array(
			'location' => '',
			'status'   => 0,
		);
		$filter   = static function ( $location, $status ) use ( &$redirect ) {
			$redirect = array(
				'location' => $location,
				'status'   => $status,
			);

			throw new \Exception( 'gatherpress_test_redirect' );
		};

		add_filter( 'wp_redirect', $filter, 9999, 2 );

		try {
			$callback();
		} catch ( \Exception $exception ) {
			if ( 'gatherpress_test_redirect' !== $exception->getMessage() ) {
				throw $exception;
			}
		} finally {
			remove_filter( 'wp_redirect', $filter, 9999 );
		}

		$query = array();

		wp_parse_str( (string) wp_parse_url( $redirect['location'], PHP_URL_QUERY ), $query );

		$redirect['token'] = (string) ( $query[ Form::RETURN_QUERY_ARG ] ?? '' );

		return $redirect;
	}

	/**
	 * Tests a no-JavaScript submission missing a required answer goes back to its form.
	 *
	 * @since 0.37.0
	 * @covers ::preprocess_rsvp_comment
	 * @covers ::return_to_form
	 * @covers ::get_return_url
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_returns_field_errors_to_form(): void {
		$post_id   = $this->create_event_with_required_field();
		$event_url = get_permalink( $post_id );

		$this->mock_submission(
			array(
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_0',
				'gatherpress_rsvp_form_id'        => 'gatherpress_rsvp_6718a2b4c3d5e',
				'contact'                         => 'backup@example.com',
			),
			$event_url
		);

		$redirect = $this->capture_redirect(
			static function () use ( $post_id ): void {
				Form::get_instance()->preprocess_rsvp_comment(
					array(
						'comment_post_ID' => $post_id,
						'comment_content' => 'RSVP comment',
					)
				);
			}
		);

		$this->assertSame( 303, $redirect['status'], 'The form should be reloaded with a GET.' );
		$this->assertStringStartsWith(
			$event_url,
			$redirect['location'],
			'The submitter should go back to the event.'
		);
		$this->assertMatchesRegularExpression(
			'/^[A-Za-z0-9]{20}$/',
			$redirect['token'],
			'Only a token should be in the URL.'
		);
		$this->assertStringNotContainsString(
			'example.com',
			(string) wp_parse_url( $redirect['location'], PHP_URL_QUERY ),
			'No submitted value should be in the URL.'
		);
		$this->assertStringNotContainsString(
			'#',
			$redirect['location'],
			'An anchor would stop the browser honoring autofocus.'
		);
		$this->assertSame(
			array(
				'post_id'        => $post_id,
				'form_schema_id' => 'form_0',
				'errors'         => array( 'dietary' => 'Dietary needs is required.' ),
				'form_error'     => '',
				'values'         => array(
					'author'                           => 'Test Author',
					'email'                            => 'test@example.com',
					'gatherpress_rsvp_form_guests'     => '',
					'gatherpress_rsvp_form_anonymous'  => '',
					'gatherpress_event_updates_opt_in' => '',
					'dietary'                          => '',
					'contact'                          => 'backup@example.com',
				),
			),
			get_transient( Form::RETURN_TRANSIENT_PREFIX . $redirect['token'] ),
			'The errors and the values should wait for the form under the token.'
		);
	}

	/**
	 * Tests the comment form gives a repeat RSVP the answer a first one gets.
	 *
	 * Runs each submission through core's comment handling, then does what
	 * wp-comments-post.php does with a saved comment. Both are held to the
	 * 15-second limit, both go to the same page with the same cookies, and
	 * the repeat saves nothing and leaves the working link alone.
	 *
	 * @since 0.37.2
	 * @covers ::preprocess_rsvp_comment
	 * @covers ::answer_repeat_submission
	 * @covers ::handle_rsvp_comment_redirect
	 * @covers ::get_success_url
	 *
	 * @return void
	 */
	public function test_comment_form_answers_repeat_like_first(): void {
		$post_id   = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event_url = get_permalink( $post_id );
		$server    = $_SERVER;
		$cookies   = array();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REMOTE_ADDR']    = '127.0.0.1';

		// Record what wp-comments-post.php would send as cookies, instead of sending them.
		remove_all_actions( 'set_comment_cookies' );
		add_action(
			'set_comment_cookies',
			static function ( $comment, $user, $consent ) use ( &$cookies ): void {
				$cookies[] = array( $comment->comment_author, $comment->comment_author_email, $user->ID, $consent );
			},
			10,
			3
		);

		$submit = function ( string $email ) use ( $post_id, $event_url ): array {
			$result = null;

			$this->mock_submission(
				array(
					'comment_post_ID'          => (string) $post_id,
					'gatherpress_rsvp_form_id' => 'gatherpress_rsvp_6718a2b4c3d5e',
					'author'                   => 'Pat',
					'email'                    => $email,
				),
				$event_url
			);
			Form::get_instance()->initialize_rsvp_form_handling();

			$redirect = $this->capture_redirect(
				static function () use ( $post_id, $email, &$result ): void {
					$result = wp_handle_comment_submission(
						array(
							'comment_post_ID' => $post_id,
							'author'          => 'Pat',
							'email'           => $email,
							'comment'         => '',
						)
					);

					// What wp-comments-post.php does with a saved comment.
					// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					if ( $result instanceof \WP_Comment ) {
						do_action( 'set_comment_cookies', $result, wp_get_current_user(), false );
						wp_safe_redirect(
							apply_filters( 'comment_post_redirect', get_comment_link( $result ), $result )
						);
					}
					// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
			);

			return array( $redirect, $result );
		};

		list( $first, $comment ) = $submit( 'pat@example.com' );

		$this->assertInstanceOf( \WP_Comment::class, $comment );
		$this->run_mail_jobs();

		// Right after, a new address and a repeat both meet core's limit.
		foreach ( array( 'other@example.com', 'pat@example.com' ) as $email ) {
			list( $redirect, $result ) = $submit( $email );

			$this->assertSame( '', $redirect['location'], $email );
			$this->assertWPError( $result, $email );
			$this->assertSame( 'comment_flood', $result->get_error_code(), $email );
			$this->assertSame( 429, $result->get_error_data(), $email );
		}

		$this->assertFalse( $this->is_confirmation_queued( (int) $comment->comment_ID ), 'No email should wait.' );

		$this->move_back_a_minute( (int) $comment->comment_ID );
		set_transient( 'gatherpress_rsvp_last_' . wp_hash( '127.0.0.1' ), time() - MINUTE_IN_SECONDS, HOUR_IN_SECONDS );
		$cookies = array_slice( $cookies, 0, 1 );

		list( $repeat, $result ) = $submit( 'pat@example.com' );

		$this->assertNull( $result, 'The repeat should end with its redirect.' );
		$this->assertSame( $first, $repeat, 'The repeat should go where the first went.' );
		$this->assertSame(
			add_query_arg( 'gatherpress_rsvp_success', 'true', $event_url ) . '#gatherpress_rsvp_6718a2b4c3d5e',
			$repeat['location']
		);
		$this->assertCount( 2, $cookies );
		$this->assertSame( $cookies[0], $cookies[1], 'The repeat should send the same cookies.' );
		$this->assertSame( array( (int) $comment->comment_ID ), $this->get_rsvp_ids( $post_id, 'pat@example.com' ) );
		$this->assertFalse(
			$this->is_confirmation_queued( (int) $comment->comment_ID ),
			'The first email has issued a working link, so none should go out again.'
		);

		// A repeat saves nothing, yet a new address right after it still waits.
		list( $redirect, $result ) = $submit( 'new@example.com' );

		$this->assertSame( '', $redirect['location'] );
		$this->assertWPError( $result );
		$this->assertSame( 'comment_flood', $result->get_error_code() );
		$this->assertSame( array(), $this->get_rsvp_ids( $post_id, 'new@example.com' ) );

		$_SERVER = $server;
		Utility::set_and_get_hidden_property( Form::get_instance(), 'repeat_rsvp_id', 0 );
	}

	/**
	 * Tests a cancelled redirect falls back to the error page.
	 *
	 * @since 0.37.0
	 * @covers ::preprocess_rsvp_comment
	 * @covers ::return_to_form
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_falls_back_when_the_redirect_is_cancelled(): void {
		$post_id = $this->create_event_with_required_field();

		$this->mock_submission(
			array(
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_0',
			),
			get_permalink( $post_id )
		);
		add_filter( 'wp_redirect', '__return_empty_string' );

		$this->expectException( 'WPDieException' );
		Form::get_instance()->preprocess_rsvp_comment( array( 'comment_post_ID' => $post_id ) );
	}

	/**
	 * Tests a submission naming a form schema the event no longer has keeps the error page.
	 *
	 * @since 0.37.0
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_keeps_the_error_page_for_an_unknown_form(): void {
		$post_id    = $this->create_event_with_required_field();
		$redirected = false;

		$this->mock_submission(
			array(
				'author'                          => 'Test Author',
				'email'                           => 'test@example.com',
				'gatherpress_rsvp_form_schema_id' => 'form_9',
			),
			get_permalink( $post_id )
		);
		add_filter(
			'wp_redirect',
			static function () use ( &$redirected ) {
				$redirected = true;

				return '';
			}
		);

		try {
			Form::get_instance()->preprocess_rsvp_comment( array( 'comment_post_ID' => $post_id ) );
			$this->fail( 'An unknown form should end on an error page.' );
		} catch ( \WPDieException $exception ) {
			$this->assertStringContainsString( 'This form could not be verified.', $exception->getMessage() );
		}

		$this->assertFalse( $redirected, 'No form on the page can show the submission.' );
	}

	/**
	 * Tests get_return_values cuts each value to its field's length limit.
	 *
	 * @since 0.37.0
	 * @covers ::get_return_values
	 *
	 * @return void
	 */
	public function test_get_return_values_caps_each_value(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'hash'   => 'test',
					'fields' => array(
						'bio'      => array(
							'name'       => 'bio',
							'type'       => 'textarea',
							'max_length' => 5000,
						),
						'nickname' => array(
							'name' => 'nickname',
							'type' => 'text',
						),
					),
				),
			)
		);
		$this->mock_submission(
			array(
				'author'   => str_repeat( 'a', 1200 ),
				'bio'      => str_repeat( 'b', 3000 ),
				'nickname' => str_repeat( 'c', 1500 ),
			),
			false
		);

		$instance = Form::get_instance();
		$values   = Utility::invoke_hidden_method( $instance, 'get_return_values', array( $post_id, 'form_0' ) );

		$this->assertSame( 1000, strlen( $values['author'] ), 'A built-in field keeps the default limit.' );
		$this->assertSame( 3000, strlen( $values['bio'] ), 'A field allowing more keeps its whole answer.' );
		$this->assertSame( 1000, strlen( $values['nickname'] ), 'A field without a limit keeps the default limit.' );
		$this->assertSame(
			array(
				'author',
				'email',
				'gatherpress_rsvp_form_guests',
				'gatherpress_rsvp_form_anonymous',
				'gatherpress_event_updates_opt_in',
			),
			array_keys( Utility::invoke_hidden_method( $instance, 'get_return_values', array( $post_id, 'form_9' ) ) ),
			'Without a schema only the built-in fields come back.'
		);
	}

	/**
	 * Tests return_to_form leaves the caller to show an error page when the form's page is unknown.
	 *
	 * @since 0.37.0
	 * @covers ::return_to_form
	 *
	 * @return void
	 */
	public function test_return_to_form_without_referer(): void {
		$this->mock_submission( array(), false );

		$this->assert_not_redirect(
			static function (): void {
				Utility::invoke_hidden_method(
					Form::get_instance(),
					'return_to_form',
					array( 1, array(), 'Message.' )
				);
			}
		);
	}

	/**
	 * Tests get_return_url returns nothing when the page the form was on is unknown.
	 *
	 * @since 0.37.0
	 * @covers ::get_return_url
	 *
	 * @return void
	 */
	public function test_get_return_url_without_referer(): void {
		$this->mock_submission( array( 'gatherpress_rsvp_form_schema_id' => 'form_0' ), false );

		$this->assertSame(
			'',
			Form::get_instance()->get_return_url( 1, array( 'dietary' => 'Required.' ), '' ),
			'Without a referer the caller falls back to an error page.'
		);
	}

	/**
	 * Tests get_return_url keeps the values the schema names, and replaces old return args.
	 *
	 * @since 0.37.0
	 * @covers ::get_return_url
	 *
	 * @return void
	 */
	public function test_get_return_url_keeps_the_schema_values(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'hash'   => 'test',
					'fields' => array(
						'author' => array(
							'name' => 'author',
							'type' => 'text',
						),
						'notes'  => array(
							'name' => 'notes',
							'type' => 'textarea',
						),
						'source' => array(
							'name' => 'source',
							'type' => 'hidden',
						),
					),
				),
			)
		);

		$referer = add_query_arg(
			array(
				'page_id'                  => '7',
				Form::RETURN_QUERY_ARG     => 'AAAAAAAAAAAAAAAAAAAA',
				'gatherpress_rsvp_success' => 'true',
				Dropdown::OPEN_QUERY_ARG   => '7-1',
			),
			home_url( '/' )
		);

		$this->mock_submission(
			array(
				'gatherpress_rsvp_form_schema_id' => 'form_0',
				'author'                          => "Test\nAuthor",
				'notes'                           => "Line one\nLine two",
				'source'                          => 'newsletter',
			),
			$referer
		);

		$url   = Form::get_instance()->get_return_url( $post_id, array(), '' );
		$query = array();

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame( '7', $query['page_id'], 'The rest of the page URL should be kept.' );
		$this->assertArrayNotHasKey( 'gatherpress_rsvp_success', $query, 'An earlier success should not be reported.' );
		$this->assertArrayNotHasKey( Dropdown::OPEN_QUERY_ARG, $query, 'An open dropdown should close.' );
		$this->assertNotSame(
			'AAAAAAAAAAAAAAAAAAAA',
			$query[ Form::RETURN_QUERY_ARG ],
			'An earlier token should be replaced.'
		);

		$returned = get_transient( Form::RETURN_TRANSIENT_PREFIX . $query[ Form::RETURN_QUERY_ARG ] );

		$this->assertSame(
			array(
				'author'                           => 'Test Author',
				'email'                            => '',
				'gatherpress_rsvp_form_guests'     => '',
				'gatherpress_rsvp_form_anonymous'  => '',
				'gatherpress_event_updates_opt_in' => '',
				'notes'                            => "Line one\nLine two",
			),
			$returned['values'],
			'Visible fields should keep their values, line breaks only in a textarea, and hidden fields none.'
		);
	}

	/**
	 * Tests get_returned_submission reads the token's transient once per request.
	 *
	 * @since 0.37.0
	 * @covers ::get_returned_submission
	 * @covers ::read_returned_submission
	 *
	 * @return void
	 */
	public function test_get_returned_submission_reads_the_token_once(): void {
		$token    = 'abcdefghijABCDEFGHIJ';
		$instance = Form::get_instance();

		$this->reset_returned_submission();
		$this->mock_return_token( $token );
		set_transient(
			Form::RETURN_TRANSIENT_PREFIX . $token,
			array(
				'post_id'        => '12',
				'form_schema_id' => 'form_0',
				'errors'         => array( 'dietary' => 'Dietary needs is required.' ),
				'form_error'     => '',
				'values'         => array( 'dietary' => '' ),
			),
			Form::RETURN_EXPIRATION
		);

		$expected = array(
			'token'          => $token,
			'post_id'        => 12,
			'form_schema_id' => 'form_0',
			'errors'         => array( 'dietary' => 'Dietary needs is required.' ),
			'form_error'     => '',
			'values'         => array( 'dietary' => '' ),
		);

		$this->assertSame(
			$expected,
			$instance->get_returned_submission(),
			'The stored submission should be returned.'
		);

		delete_transient( Form::RETURN_TRANSIENT_PREFIX . $token );

		$this->assertSame(
			$expected,
			$instance->get_returned_submission(),
			'The submission should outlive its transient for the request.'
		);
	}

	/**
	 * Tests get_returned_submission fills in what a stored submission lacks.
	 *
	 * @since 0.37.0
	 * @covers ::read_returned_submission
	 *
	 * @return void
	 */
	public function test_get_returned_submission_normalizes_a_partial_transient(): void {
		$token = 'KLMNOPQRSTklmnopqrst';

		$this->reset_returned_submission();
		$this->mock_return_token( $token );
		set_transient( Form::RETURN_TRANSIENT_PREFIX . $token, array( 'post_id' => 5 ), Form::RETURN_EXPIRATION );

		$this->assertSame(
			array(
				'token'          => $token,
				'post_id'        => 5,
				'form_schema_id' => '',
				'errors'         => array(),
				'form_error'     => '',
				'values'         => array(),
			),
			Form::get_instance()->get_returned_submission()
		);
	}

	/**
	 * Tests get_returned_submission ignores a malformed or expired token.
	 *
	 * @since 0.37.0
	 * @covers ::read_returned_submission
	 *
	 * @return void
	 */
	public function test_get_returned_submission_ignores_a_bad_token(): void {
		$instance = Form::get_instance();

		set_transient( Form::RETURN_TRANSIENT_PREFIX . 'short', array( 'post_id' => 5 ), Form::RETURN_EXPIRATION );

		$this->reset_returned_submission();
		$this->mock_return_token( 'short' );
		$this->assertNull( $instance->get_returned_submission(), 'A malformed token should not be looked up.' );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->reset_returned_submission();
		$this->mock_return_token( 'ZZZZZZZZZZZZZZZZZZZZ' );
		$this->assertNull( $instance->get_returned_submission(), 'An expired token should find nothing.' );
	}

	/**
	 * Tests consume_returned_submission deletes the transient, so it is shown once.
	 *
	 * @since 0.37.0
	 * @covers ::consume_returned_submission
	 *
	 * @return void
	 */
	public function test_consume_returned_submission(): void {
		$token    = 'abcdefghij0123456789';
		$instance = Form::get_instance();

		$this->reset_returned_submission();
		$instance->consume_returned_submission();

		$this->mock_return_token( $token );
		set_transient( Form::RETURN_TRANSIENT_PREFIX . $token, array( 'post_id' => 5 ), Form::RETURN_EXPIRATION );

		$this->reset_returned_submission();
		$instance->get_returned_submission();
		$instance->consume_returned_submission();

		$this->assertFalse(
			get_transient( Form::RETURN_TRANSIENT_PREFIX . $token ),
			'The submission should be gone once its form has it.'
		);
	}

	/**
	 * Tests prevent_caching_returned_submission adds no-cache headers only to a returned form.
	 *
	 * @since 0.37.0
	 * @covers ::prevent_caching_returned_submission
	 *
	 * @return void
	 */
	public function test_prevent_caching_returned_submission(): void {
		$token    = '0123456789abcdefghij';
		$instance = Form::get_instance();
		$headers  = array( 'Content-Type' => 'text/html; charset=UTF-8' );

		$this->reset_returned_submission();
		$this->assertSame(
			$headers,
			$instance->prevent_caching_returned_submission( $headers ),
			'An ordinary page should keep its headers.'
		);

		$this->mock_return_token( $token );
		set_transient( Form::RETURN_TRANSIENT_PREFIX . $token, array( 'post_id' => 5 ), Form::RETURN_EXPIRATION );
		$this->reset_returned_submission();

		$this->assertSame(
			array_merge( $headers, wp_get_nocache_headers() ),
			$instance->prevent_caching_returned_submission( $headers ),
			'A page showing a submission should not be cached.'
		);
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ), 'Page cache plugins should skip the page too.' );
	}

	/**
	 * Tests handle_rsvp_comment_redirect drops the token of an earlier rejection, and an open dropdown.
	 *
	 * @since 0.37.0
	 * @covers ::handle_rsvp_comment_redirect
	 * @covers ::get_success_url
	 *
	 * @return void
	 */
	public function test_handle_rsvp_comment_redirect_drops_the_return_token(): void {
		$post_id   = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment   = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$event_url = get_permalink( $post_id );

		$this->mock_submission(
			array(),
			add_query_arg(
				array(
					Form::RETURN_QUERY_ARG   => 'abcdefghijABCDEFGHIJ',
					Dropdown::OPEN_QUERY_ARG => $post_id . '-1',
				),
				$event_url
			)
		);

		$this->assertSame(
			add_query_arg( 'gatherpress_rsvp_success', 'true', $event_url ),
			Form::get_instance()->handle_rsvp_comment_redirect( 'https://example.com/original', $comment )
		);
	}

	/**
	 * Each IP waits out the limit after its last submission, first or repeat.
	 *
	 * @covers ::is_throttled
	 *
	 * @return void
	 */
	public function test_is_throttled(): void {
		$instance = Form::get_instance();

		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '203.0.113.7' ) ),
			'Failed to assert an IP\'s first submission is not limited.'
		);
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '203.0.113.7' ) ),
			'Failed to assert the same IP right after is limited.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '203.0.113.8' ) ),
			'Failed to assert another IP is not limited.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '' ) ),
			'Failed to assert a request without an IP is not limited.'
		);

		add_filter( 'comment_flood_filter', '__return_false' );

		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '203.0.113.7' ) ),
			'Failed to assert comment_flood_filter decides.'
		);

		remove_filter( 'comment_flood_filter', '__return_false' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_throttled', array( '203.0.113.7' ) ),
			'Failed to assert a moderator is not limited.'
		);
	}

	/**
	 * Whether the next submission waits does not tell whether the last address had an RSVP.
	 *
	 * A repeat saves no comment, so core's check alone would let the next
	 * submission through after a repeat but not after a first one.
	 *
	 * @covers ::process_rsvp
	 * @covers ::is_flood
	 * @covers ::is_throttled
	 *
	 * @return void
	 */
	public function test_process_rsvp_waits_after_a_repeat_too(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$event   = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$instance               = Form::get_instance();
		$submit                 = static function ( string $email ) use ( $instance, $post_id ): array {
			return $instance->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Sam',
					'email'   => $email,
				)
			);
		};

		$this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'known@example.org',
				'comment_date_gmt'     => '2000-01-01 00:00:00',
			)
		);

		$repeat = $submit( 'known@example.org' );
		$next   = $submit( 'other@example.org' );

		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertTrue( $repeat['success'], 'Failed to assert the repeat is answered as a success.' );
		$this->assertSame(
			429,
			$next['error_code'] ?? 0,
			'Failed to assert the next submission waits after a repeat.'
		);
	}

	/**
	 * A logged-in user is limited by IP too, since RSVPs are saved without their account.
	 *
	 * @covers ::process_rsvp
	 * @covers ::is_flood
	 * @covers ::is_throttled
	 *
	 * @return void
	 */
	public function test_process_rsvp_limits_a_logged_in_user_by_ip(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$event   = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		$instance               = Form::get_instance();
		$results                = array();

		foreach ( array( 'one@example.org', 'two@example.org' ) as $email ) {
			$results[] = $instance->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Sam',
					'email'   => $email,
				)
			);
		}

		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertTrue( $results[0]['success'], 'Failed to assert the first submission is saved.' );
		$this->assertSame( 429, $results[1]['error_code'] ?? 0, 'Failed to assert the second address waits.' );
	}

	/**
	 * The limit goes by each person's own IP when a site redacts the saved one.
	 *
	 * @since TBD
	 * @covers ::process_rsvp
	 * @covers ::is_flood
	 *
	 * @return void
	 */
	public function test_process_rsvp_limits_by_ip_before_it_is_redacted(): void {
		$post_id   = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$instance  = Form::get_instance();
		$results   = array();
		$checked   = array();
		$redact_ip = static function (): string {
			// Not 127.0.0.1, which is also saved when a request has no valid IP.
			return '0.0.0.0';
		};
		$record_ip = static function ( string $ip ) use ( &$checked ): void {
			$checked[] = $ip;
		};

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		add_filter( 'pre_comment_user_ip', $redact_ip );
		add_action( 'check_comment_flood', $record_ip );

		$submissions = array(
			'one@example.org'   => '203.0.113.14',
			'two@example.org'   => '203.0.113.15',
			'three@example.org' => '203.0.113.14',
		);

		foreach ( $submissions as $email => $ip ) {
			$_SERVER['REMOTE_ADDR'] = $ip;
			$results[]              = $instance->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Sam',
					'email'   => $email,
				)
			);
		}

		remove_filter( 'pre_comment_user_ip', $redact_ip );
		remove_action( 'check_comment_flood', $record_ip );
		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertTrue( $results[0]['success'], 'Failed to assert the first submission is saved.' );
		$this->assertTrue( $results[1]['success'], 'Failed to assert another IP does not wait.' );
		$this->assertSame( 429, $results[2]['error_code'] ?? 0, 'Failed to assert the first IP still waits.' );
		$this->assertSame(
			array( '203.0.113.14', '203.0.113.15' ),
			$checked,
			'Failed to assert the flood check gets the real IPs. The refused submission never reaches it.'
		);

		foreach ( array( $results[0], $results[1] ) as $result ) {
			$this->assertSame(
				'0.0.0.0',
				get_comment( $result['comment_id'] )->comment_author_IP,
				'Failed to assert the redacted IP is saved.'
			);
		}
	}

	/**
	 * A form-encoded REST submission is limited once, not refused by its own record.
	 *
	 * Its POST fields make initialize_rsvp_form_handling() attach the comment
	 * form's limit too, which must not read the record process_rsvp() just made.
	 *
	 * @since 0.37.2
	 * @covers ::process_rsvp
	 * @covers ::is_flood
	 *
	 * @return void
	 */
	public function test_process_rsvp_limits_a_form_encoded_submission_once(): void {
		$post_id  = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$instance = Form::get_instance();

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		$this->set_post_params(
			array(
				'comment_post_ID'          => (string) $post_id,
				'gatherpress_rsvp_form_id' => 'gatherpress_rsvp_' . $post_id,
			)
		);
		$instance->initialize_rsvp_form_handling();

		$_SERVER['REMOTE_ADDR'] = '203.0.113.13';
		$results                = array();

		foreach ( array( 'one@example.org', 'two@example.org' ) as $email ) {
			$results[] = $instance->process_rsvp(
				array(
					'post_id' => $post_id,
					'author'  => 'Sam',
					'email'   => $email,
				)
			);
		}

		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertTrue( $results[0]['success'], 'Failed to assert the first submission is saved.' );
		$this->assertSame( 429, $results[1]['error_code'] ?? 0, 'Failed to assert the second address waits.' );
	}

	/**
	 * Tests the IP limit adds to core's flood check without overriding it.
	 *
	 * @since 0.37.2
	 * @covers ::limit_by_ip
	 * @covers ::initialize_rsvp_form_handling
	 *
	 * @return void
	 */
	public function test_limit_by_ip(): void {
		$instance = Form::get_instance();

		$this->assertTrue( $instance->limit_by_ip( true, '203.0.113.11' ), 'Core found a flood.' );
		$this->assertFalse(
			get_transient( 'gatherpress_rsvp_last_' . wp_hash( '203.0.113.11' ) ),
			'Core refused it, so the wait does not start again.'
		);
		$this->assertFalse( $instance->limit_by_ip( false, '203.0.113.11' ), 'The first submission.' );
		$this->assertTrue( $instance->limit_by_ip( false, '203.0.113.11' ), 'The next one comes too soon.' );
	}

	/**
	 * The submitter's IP is read from the request, and a value that is not an IP is ignored.
	 *
	 * @covers ::get_remote_ip
	 *
	 * @return void
	 */
	public function test_get_remote_ip(): void {
		$instance = Form::get_instance();

		$_SERVER['REMOTE_ADDR'] = '203.0.113.12';
		$valid                  = Utility::invoke_hidden_method( $instance, 'get_remote_ip' );

		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		$invalid                = Utility::invoke_hidden_method( $instance, 'get_remote_ip' );

		unset( $_SERVER['REMOTE_ADDR'] );
		$missing = Utility::invoke_hidden_method( $instance, 'get_remote_ip' );

		$this->assertSame( '203.0.113.12', $valid );
		$this->assertSame( '', $invalid );
		$this->assertSame( '', $missing );
	}

	/**
	 * The form refuses an occurrence further ahead than the event takes RSVPs, and says when it opens.
	 *
	 * @since TBD
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_refuses_an_occurrence_not_open_yet(): void {
		add_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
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
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$this->expectException( 'WPDieException' );
		$this->expectExceptionMessage( 'RSVPs for this occurrence open on December 6, 2098.' );

		Form::get_instance()->preprocess_rsvp_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'RSVP comment',
			)
		);
	}

	/**
	 * After RSVPs close, the form is refused and says when they did.
	 *
	 * @since TBD
	 *
	 * @covers ::preprocess_rsvp_comment
	 *
	 * @return void
	 */
	public function test_preprocess_rsvp_comment_after_rsvps_close(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '2*1' );

		$this->expectException( 'WPDieException' );
		$this->expectExceptionMessage( 'RSVPs closed on ' );

		Form::get_instance()->preprocess_rsvp_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'RSVP comment',
			)
		);
	}
}
