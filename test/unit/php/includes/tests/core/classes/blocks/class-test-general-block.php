<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\General_Block.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\General_Block;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Utility;
use GatherPress\Tests\Base;

/**
 * Class Test_General_Block.
 *
 * @group multisite
 * @coversDefaultClass \GatherPress\Core\Blocks\General_Block
 */
class Test_General_Block extends Base {

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for General_Block.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = General_Block::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 10,
				'callback' => array( $instance, 'process_login_block' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 10,
				'callback' => array( $instance, 'process_registration_block' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 10,
				'callback' => array( $instance, 'process_venue_detail_field' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/button',
				'priority' => 10,
				'callback' => array( $instance, 'convert_submit_button' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 10,
				'callback' => array( $instance, 'announce_new_tab_links' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Test block content is removed when user is logged in and block has login URL class.
	 *
	 * @since  0.33.0
	 * @covers ::process_login_block
	 *
	 * @return void
	 */
	public function test_block_removed_when_user_logged_in(): void {
		$general_block = General_Block::get_instance();

		// Create and log in a test user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$block_content = '<div>Test content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'wp-block-example gatherpress--has-login-url',
			),
		);

		$result = $general_block->process_login_block( $block_content, $block );

		$this->assertEmpty(
			$result,
			'Block content should be empty when user is logged in and block has login URL class.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Test login URL is dynamically set when user is not logged in and block has login URL class.
	 *
	 * This test verifies that when a user is not logged in, the block content is preserved
	 * and the placeholder login URL is correctly replaced with the actual login URL.
	 *
	 * @since  0.33.0
	 * @covers ::process_login_block
	 *
	 * @return void
	 */
	public function test_login_url_is_set_when_user_not_logged_in(): void {
		$general_block = General_Block::get_instance();
		$post          = $this->mock->post()->get();

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		$block_content = '<p class="wp-block-example gatherpress--has-login-url">' .
			'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.</p>';
		$block         = array(
			'attrs'        => array(
				'className' => 'wp-block-example gatherpress--has-login-url',
			),
			'innerHTML'    => 'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			'innerContent' => array(
				'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			),
		);

		$result = $general_block->process_login_block( $block_content, $block );

		$this->assertStringContainsString(
			Utility::get_login_url( $post->ID ),
			$result,
			'Block content should contain the correct login URL.'
		);
	}

	/**
	 * Test block content remains when user is logged in but block doesn't have login URL class.
	 *
	 * @since  0.33.0
	 * @covers ::process_login_block
	 *
	 * @return void
	 */
	public function test_block_remains_without_login_url_class(): void {
		$general_block = General_Block::get_instance();

		// Create and log in a test user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$block_content = '<p class="wp-block-example">' .
			'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.</p>';
		$block         = array(
			'attrs'        => array(
				'className' => 'wp-block-example',
			),
			'innerHTML'    => 'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			'innerContent' => array(
				'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			),
		);

		$result = $general_block->process_login_block( $block_content, $block );

		$this->assertStringContainsString(
			'wp-login.php',
			$result,
			'Login URL should always be replaced regardless of class.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Test block content remains when block has no className attribute.
	 *
	 * @since  0.33.0
	 * @covers ::process_login_block
	 *
	 * @return void
	 */
	public function test_login_block_remains_without_classname_attribute(): void {
		$general_block = General_Block::get_instance();

		// Create and log in a test user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$block_content = '<p>Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.</p>';
		$block         = array(
			'attrs'        => array(),
			'innerHTML'    => 'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			'innerContent' => array(
				'Please <a href="#gatherpress-login-url">Login to RSVP</a> to this event.',
			),
		);

		$result = $general_block->process_login_block( $block_content, $block );

		$this->assertStringContainsString(
			'wp-login.php',
			$result,
			'Login URL should always be replaced regardless of className attribute.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Test block content is removed when registration is disabled and block has registration URL class.
	 *
	 * @since  0.33.0
	 * @covers ::process_registration_block
	 *
	 * @return void
	 */
	public function test_block_removed_when_registration_disabled(): void {
		$general_block = General_Block::get_instance();

		// Disable user registration.
		update_option( 'users_can_register', 0 );

		$block_content = '<div>Test content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'wp-block-example gatherpress--has-registration-url',
			),
		);

		$result = $general_block->process_registration_block( $block_content, $block );

		$this->assertEmpty(
			$result,
			'Block content should be empty when registration is disabled and block has registration URL class.'
		);
	}

	/**
	 * Test Registration URL is dynamically set when user is not logged in and block has login URL class.
	 *
	 * This test verifies that when a user is not logged in, the block content is preserved
	 * and the placeholder registration URL is correctly replaced with the actual registration URL.
	 *
	 * @since  0.33.0
	 * @covers ::process_registration_block
	 *
	 * @return void
	 */
	public function test_registration_url_is_set_when_user_not_logged_in(): void {
		$general_block = General_Block::get_instance();
		$post          = $this->mock->post()->get();

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Enable user registration.
		update_option( 'users_can_register', 1 );

		$block_content = '<p class="wp-block-example gatherpress--has-registration-url">' .
			'Don\'t have an account? <a href="#gatherpress-registration-url">Register here</a> to create one.</p>';
		$block         = array(
			'attrs'        => array(
				'className' => 'wp-block-example gatherpress--has-registration-url',
			),
			'innerHTML'    => 'Don\'t have an account? ' .
				'<a href="#gatherpress-registration-url">Register here</a> to create one.',
			'innerContent' => array(
				'Don\'t have an account? <a href="#gatherpress-registration-url">Register here</a> to create one.',
			),
		);

		$result = $general_block->process_registration_block( $block_content, $block );

		$this->assertStringContainsString(
			Utility::get_registration_url( $post->ID ),
			html_entity_decode( $result ),
			'Block content should contain the correct registration URL.'
		);
	}

	/**
	 * Test registration URL placeholder is replaced in anchor tag href.
	 *
	 * @since  0.34.0
	 * @covers ::process_registration_block
	 *
	 * @return void
	 */
	public function test_registration_url_replaced_in_anchor_href(): void {
		$general_block = General_Block::get_instance();

		// Enable user registration.
		update_option( 'users_can_register', 1 );

		// Block without the registration URL class so early return is bypassed.
		$block_content = '<a href="#gatherpress-registration-url">Register</a>';
		$block         = array( 'attrs' => array() );

		$result = $general_block->process_registration_block( $block_content, $block );

		$this->assertStringNotContainsString(
			'#gatherpress-registration-url',
			$result,
			'Registration URL placeholder should be replaced in anchor href.'
		);
	}

	/**
	 * Test block content remains when registration is disabled but block doesn't have registration URL class.
	 *
	 * @since  0.33.0
	 * @covers ::process_registration_block
	 *
	 * @return void
	 */
	public function test_block_remains_without_registration_url_class(): void {
		$general_block = General_Block::get_instance();

		// Disable user registration.
		update_option( 'users_can_register', 0 );

		$block_content = '<div>Test content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'wp-block-example',
			),
		);

		$result = $general_block->process_registration_block( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block content should remain unchanged when block does not have registration URL class.'
		);
	}

	/**
	 * Test block content remains when block has no className attribute.
	 *
	 * @since  0.33.0
	 * @covers ::process_registration_block
	 *
	 * @return void
	 */
	public function test_registration_block_remains_without_classname_attribute(): void {
		$general_block = General_Block::get_instance();

		// Disable user registration.
		update_option( 'users_can_register', 0 );

		$block_content = '<div>Test content</div>';
		$block         = array(
			'attrs' => array(),
		);

		$result = $general_block->process_registration_block( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block content should remain unchanged when block has no className attribute.'
		);
	}

	/**
	 * Test guest count field is hidden when max guest limit is 0.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 *
	 * @return void
	 */
	public function test_process_guests_field_hides_when_limit_zero(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_guest_limit', '0' );

		$block_content = '<div class="gatherpress-rsvp-field-guests">Guest Count Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_guests_field( $block_content, $block );

		$this->assertStringContainsString(
			'gatherpress--is-hidden',
			$result,
			'Guest count field should have hidden class when max limit is 0.'
		);
	}

	/**
	 * Test guest count field is visible when max guest limit is greater than 0.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 *
	 * @return void
	 */
	public function test_process_guests_field_visible_when_limit_nonzero(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_guest_limit', '5' );

		$block_content = '<div class="gatherpress-rsvp-field-guests">Guest Count Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_guests_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Guest count field should remain unchanged when max limit is greater than 0.'
		);
	}

	/**
	 * Test anonymous field is hidden when anonymous RSVP is disabled.
	 *
	 * @since 0.33.0
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_anonymous_field_hides_when_disabled(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '' );

		$block_content = '<div class="gatherpress-rsvp-field-anonymous">Anonymous Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_anonymous_field( $block_content, $block );

		$this->assertStringContainsString(
			'gatherpress--is-hidden',
			$result,
			'Anonymous field should have hidden class when anonymous RSVP is disabled.'
		);

		foreach ( array( 'gatherpress_rsvp_anonymous', 'gatherpress_rsvp_form_anonymous' ) as $name ) {
			$result = $general_block->process_anonymous_field(
				sprintf(
					'<div class="gatherpress-rsvp-field-anonymous"><input name="%s" checked></div><input name="email">',
					$name
				),
				$block
			);

			$this->assertMatchesRegularExpression(
				sprintf( '/<input (?=[^>]*disabled)[^>]*name="%s"/', $name ),
				$result,
				'A hidden field must not be sent.'
			);
			$this->assertStringContainsString( '<input name="email">', $result, 'Other fields are left alone.' );
		}
	}

	/**
	 * Test anonymous field is visible when anonymous RSVP is enabled.
	 *
	 * @since 0.33.0
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_anonymous_field_visible_when_enabled(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '1' );

		$block_content = '<div class="gatherpress-rsvp-field-anonymous">Anonymous Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_anonymous_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Anonymous field should remain unchanged when anonymous RSVP is enabled.'
		);
	}

	/**
	 * Test process methods return unchanged content for non-event posts.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_methods_skip_non_event_posts(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Keep default post type (not gatherpress_event).
		$guest_block_content = '<div class="gatherpress-rsvp-field-guests">Guest Count Field</div>';
		$anon_block_content  = '<div class="gatherpress-rsvp-field-anonymous">Anonymous Field</div>';
		$block               = array( 'attrs' => array( 'postId' => $post_id ) );

		$guest_result = $general_block->process_guests_field( $guest_block_content, $block );
		$anon_result  = $general_block->process_anonymous_field( $anon_block_content, $block );

		$this->assertEquals(
			$guest_block_content,
			$guest_result,
			'Guest count field processing should skip non-event posts.'
		);

		$this->assertEquals(
			$anon_block_content,
			$anon_result,
			'Anonymous field processing should skip non-event posts.'
		);
	}

	/**
	 * Test that all guest fields are hidden when max guest limit is 0 (multiple fields).
	 *
	 * This test ensures that if there are multiple guest fields in the same block content,
	 * ALL of them get hidden, not just the first one. This prevents regression of break
	 * statements that would stop processing after the first match.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 *
	 * @return void
	 */
	public function test_process_guests_field_hides_all_multiple_fields(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_guest_limit', '0' );

		// Block content with multiple guest fields.
		$block_content = '<div class="form-wrapper">' .
			'<div class="gatherpress-rsvp-field-guests">First Guest Field</div>' .
			'<div class="some-other-field">Other Field</div>' .
			'<div class="gatherpress-rsvp-field-guests">Second Guest Field</div>' .
			'<div class="gatherpress-rsvp-field-guests another-class">Third Guest Field</div>' .
			'</div>';

		$block = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_guests_field( $block_content, $block );

		// Verify ALL guest fields have the hidden class.
		$this->assertEquals(
			3,
			substr_count( $result, 'gatherpress--is-hidden' ),
			'All guest fields should have the hidden class when max limit is 0.'
		);

		// Verify the structure is preserved.
		$this->assertStringContainsString( 'First Guest Field', $result );
		$this->assertStringContainsString( 'Second Guest Field', $result );
		$this->assertStringContainsString( 'Third Guest Field', $result );
		$this->assertStringContainsString( 'Other Field', $result );

		// Verify non-guest fields are not affected.
		$this->assertStringNotContainsString( 'some-other-field gatherpress--is-hidden', $result );
	}

	/**
	 * Test that all anonymous fields are hidden when anonymous RSVP is disabled (multiple fields).
	 *
	 * This test ensures that if there are multiple anonymous fields in the same block content,
	 * ALL of them get hidden, not just the first one. This prevents regression of break
	 * statements that would stop processing after the first match.
	 *
	 * @since 0.33.0
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_anonymous_field_hides_all_multiple_fields(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '' );

		// Block content with multiple anonymous fields.
		$block_content = '<div class="form-wrapper">' .
			'<div class="gatherpress-rsvp-field-anonymous">First Anonymous Field</div>' .
			'<div class="regular-field">Regular Field</div>' .
			'<div class="gatherpress-rsvp-field-anonymous">Second Anonymous Field</div>' .
			'<div class="gatherpress-rsvp-field-anonymous extra-class">Third Anonymous Field</div>' .
			'</div>';

		$block = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_anonymous_field( $block_content, $block );

		// Verify ALL anonymous fields have the hidden class.
		$this->assertEquals(
			3,
			substr_count( $result, 'gatherpress--is-hidden' ),
			'All anonymous fields should have the hidden class when anonymous RSVP is disabled.'
		);

		// Verify the structure is preserved.
		$this->assertStringContainsString( 'First Anonymous Field', $result );
		$this->assertStringContainsString( 'Second Anonymous Field', $result );
		$this->assertStringContainsString( 'Third Anonymous Field', $result );
		$this->assertStringContainsString( 'Regular Field', $result );

		// Verify non-anonymous fields are not affected.
		$this->assertStringNotContainsString( 'regular-field gatherpress--is-hidden', $result );
	}

	/**
	 * Test converting anchor tag to submit button.
	 *
	 * @since 0.33.0
	 * @covers ::convert_submit_button
	 *
	 * @return void
	 */
	public function test_convert_submit_button_converts_anchor_to_button(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div class="wp-block-button gatherpress-submit-button">' .
			'<a href="#" role="button" class="wp-block-button__link">Submit</a></div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress-submit-button',
			),
		);

		$result = $general_block->convert_submit_button( $block_content, $block );

		$this->assertStringContainsString( '<button', $result, 'Anchor should be converted to button.' );
		$this->assertStringContainsString( 'type="submit"', $result, 'Button should have type="submit".' );
		$this->assertStringContainsString( '</button>', $result, 'Should have closing button tag.' );
		$this->assertStringNotContainsString( '<a', $result, 'Should not contain anchor tag.' );
		$this->assertStringNotContainsString( 'href=', $result, 'Should not have href attribute.' );
		$this->assertStringNotContainsString( 'role=', $result, 'Should not have role attribute.' );
	}

	/**
	 * Test adding type="submit" to existing button element.
	 *
	 * @since 0.33.0
	 * @covers ::convert_submit_button
	 *
	 * @return void
	 */
	public function test_convert_submit_button_adds_type_to_button(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div class="wp-block-button gatherpress-submit-button">' .
			'<button class="wp-block-button__link">Submit</button></div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress-submit-button',
			),
		);

		$result = $general_block->convert_submit_button( $block_content, $block );

		$this->assertStringContainsString( 'type="submit"', $result, 'Button should have type="submit" attribute.' );
		$this->assertStringContainsString( '<button', $result, 'Should contain button tag.' );
	}

	/**
	 * Test that button without gatherpress-submit-button class is not modified.
	 *
	 * @since 0.33.0
	 * @covers ::convert_submit_button
	 *
	 * @return void
	 */
	public function test_convert_submit_button_skips_without_class(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div class="wp-block-button"><a href="#" class="wp-block-button__link">Click Me</a></div>';
		$block         = array(
			'attrs' => array(
				'className' => 'wp-block-button',
			),
		);

		$result = $general_block->convert_submit_button( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block without gatherpress-submit-button class should remain unchanged.'
		);
	}

	/**
	 * Test convert_submit_button when block has class but no button/anchor elements.
	 *
	 * Tests the fallback return path when the block has the gatherpress-submit-button
	 * class but doesn't contain any anchor or button tags to process.
	 *
	 * @since 0.33.0
	 * @covers ::convert_submit_button
	 *
	 * @return void
	 */
	public function test_convert_submit_button_no_elements_to_process(): void {
		$general_block = General_Block::get_instance();

		// Block has the class but only contains a div with text (no <a> or <button>).
		$block_content = '<div class="wp-block-group gatherpress-submit-button"><p>This is just text</p></div>';
		$block         = array(
			'attrs' => array(
				'className' => 'wp-block-group gatherpress-submit-button',
			),
		);

		$result = $general_block->convert_submit_button( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block with class but no anchor/button elements should return unchanged.'
		);
	}

	/**
	 * Test process_guests_field with non-publish status returns content unchanged.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 *
	 * @return void
	 */
	public function test_process_guests_field_skips_non_published_posts(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post( array( 'post_status' => 'draft' ) )->get()->ID;

		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_guest_limit', '0' );

		$block_content = '<div class="gatherpress-rsvp-field-guests">Guest Count Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_guests_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Guest field processing should skip draft posts.'
		);
	}

	/**
	 * Test process_anonymous_field with non-publish status returns content unchanged.
	 *
	 * @since 0.33.0
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_anonymous_field_skips_non_published_posts(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post( array( 'post_status' => 'draft' ) )->get()->ID;

		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '' );

		$block_content = '<div class="gatherpress-rsvp-field-anonymous">Anonymous Field</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_anonymous_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Anonymous field processing should skip draft posts.'
		);
	}

	/**
	 * Test venue detail field returns unchanged when block has no venue conditional class.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_unchanged_without_venue_class(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div class="some-other-class">Test content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'some-other-class',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block without venue conditional class should remain unchanged.'
		);
	}

	/**
	 * Test venue detail field returns unchanged when block has no className attribute.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_unchanged_without_classname(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div>Test content</div>';
		$block         = array(
			'attrs' => array(),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block without className attribute should remain unchanged.'
		);
	}

	/**
	 * Test venue detail field returns unchanged when field name is not in mapping.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_unchanged_for_unknown_field(): void {
		$general_block = General_Block::get_instance();

		$block_content = '<div class="gatherpress--has-venue-unknown">Test content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-unknown',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block with unknown venue field should remain unchanged.'
		);
	}

	/**
	 * Test venue detail field returns unchanged when post is not a venue type.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_unchanged_for_non_venue_post(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block should remain unchanged when post is not a venue type.'
		);
	}

	/**
	 * Test venue detail field returns empty when venue field is empty.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_empty_for_empty_field(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		// Phone number meta is empty; address and website are set.
		add_post_meta( $post_id, 'gatherpress_phone', '' );
		add_post_meta( $post_id, 'gatherpress_address', '123 Main St' );
		add_post_meta( $post_id, 'gatherpress_website', 'https://example.com' );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEmpty(
			$result,
			'Block should be empty when venue phone field is empty.'
		);
	}

	/**
	 * Test venue detail field hides a value of a venue the viewer could not open.
	 *
	 * @since 0.37.3
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_follows_venue_visibility(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_venue',
				'post_status' => 'private',
			)
		);

		add_post_meta( $post_id, 'gatherpress_phone', '555-123-4567' );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
				'postId'    => $post_id,
			),
		);

		wp_set_current_user( 0 );
		$anonymous = $general_block->process_venue_detail_field( $block_content, $block );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$viewer = $general_block->process_venue_detail_field( $block_content, $block );

		wp_set_current_user( 0 );

		$this->assertSame(
			'',
			$anonymous,
			'Failed to assert the block is hidden from a viewer who cannot open the venue.'
		);
		$this->assertSame(
			$block_content,
			$viewer,
			'Failed to assert the block shows to a viewer who can read the venue.'
		);
	}

	/**
	 * Test venue detail field returns content when venue field has value.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_content_when_field_has_value(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		add_post_meta( $post_id, 'gatherpress_phone', '555-123-4567' );
		add_post_meta( $post_id, 'gatherpress_address', '123 Main St' );
		add_post_meta( $post_id, 'gatherpress_website', 'https://example.com' );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block should remain unchanged when venue phone field has value.'
		);
	}

	/**
	 * Test venue detail field works with address field.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_works_with_address_field(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		add_post_meta( $post_id, 'gatherpress_address', '123 Main St, City, State 12345' );

		$block_content = '<div class="gatherpress--has-venue-address">Address content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-address',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block should remain unchanged when venue address field has value.'
		);
	}

	/**
	 * Test venue detail field works with website field.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_works_with_website_field(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		add_post_meta( $post_id, 'gatherpress_website', 'https://example.com' );

		$block_content = '<div class="gatherpress--has-venue-website">Website content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-website',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block should remain unchanged when venue website field has value.'
		);
	}

	/**
	 * Test venue detail field returns empty when the meta key is unset.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_returns_empty_for_unset_meta(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		// Set up the post context.
		$this->go_to( get_permalink( $post_id ) );

		// Address and website are set, phone is left unset entirely.
		add_post_meta( $post_id, 'gatherpress_address', '123 Main St' );
		add_post_meta( $post_id, 'gatherpress_website', 'https://example.com' );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEmpty(
			$result,
			'Block should be empty when the venue phone meta is unset.'
		);
	}

	/**
	 * Test venue detail field uses postId attribute when provided.
	 *
	 * @since 0.34.0
	 * @covers ::process_venue_detail_field
	 *
	 * @return void
	 */
	public function test_process_venue_detail_field_uses_post_id_attribute(): void {
		$general_block = General_Block::get_instance();
		$venue_post_id = $this->factory->post->create( array( 'post_type' => 'gatherpress_venue' ) );

		add_post_meta( $venue_post_id, 'gatherpress_phone', '555-123-4567' );
		add_post_meta( $venue_post_id, 'gatherpress_address', '123 Main St' );
		add_post_meta( $venue_post_id, 'gatherpress_website', 'https://example.com' );

		$block_content = '<div class="gatherpress--has-venue-phone">Phone content</div>';
		$block         = array(
			'attrs' => array(
				'className' => 'gatherpress--has-venue-phone',
				'postId'    => $venue_post_id,
			),
		);

		$result = $general_block->process_venue_detail_field( $block_content, $block );

		$this->assertEquals(
			$block_content,
			$result,
			'Block should use postId attribute when provided.'
		);
	}

	/**
	 * Test mixed field types processing with multiple fields.
	 *
	 * This test ensures that when both guest and anonymous fields are present
	 * and both conditions are met (guest limit 0 and anonymous disabled),
	 * all appropriate fields are hidden independently.
	 *
	 * @since 0.33.0
	 * @covers ::process_guests_field
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_multiple_field_types_processed_independently(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->mock->post()->get()->ID;

		// Set the event post type with both conditions.
		set_post_type( $post_id, 'gatherpress_event' );
		add_post_meta( $post_id, 'gatherpress_guest_limit', '0' );
		add_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '' );

		// Block content with mixed field types.
		$block_content = '<div class="form-wrapper">' .
			'<div class="gatherpress-rsvp-field-guests">Guest Field 1</div>' .
			'<div class="gatherpress-rsvp-field-anonymous">Anonymous Field 1</div>' .
			'<div class="gatherpress-rsvp-field-guests">Guest Field 2</div>' .
			'<div class="normal-field">Normal Field</div>' .
			'<div class="gatherpress-rsvp-field-anonymous">Anonymous Field 2</div>' .
			'</div>';

		$block = array( 'attrs' => array( 'postId' => $post_id ) );

		// Process guest fields first.
		$result_after_guests = $general_block->process_guests_field( $block_content, $block );

		// Process anonymous fields on the result.
		$final_result = $general_block->process_anonymous_field( $result_after_guests, $block );

		// Should have 4 hidden classes total (2 guest + 2 anonymous).
		$this->assertEquals(
			4,
			substr_count( $final_result, 'gatherpress--is-hidden' ),
			'Both guest and anonymous fields should be hidden when both conditions are met.'
		);

		// Verify structure preservation.
		$this->assertStringContainsString( 'Guest Field 1', $final_result );
		$this->assertStringContainsString( 'Guest Field 2', $final_result );
		$this->assertStringContainsString( 'Anonymous Field 1', $final_result );
		$this->assertStringContainsString( 'Anonymous Field 2', $final_result );
		$this->assertStringContainsString( 'Normal Field', $final_result );

		// Verify normal field is not affected.
		$this->assertStringNotContainsString( 'normal-field gatherpress--is-hidden', $final_result );
	}

	/**
	 * Tests process_guests_field returns empty string when per-event RSVP is disabled.
	 *
	 * @covers ::process_guests_field
	 *
	 * @return void
	 */
	public function test_process_guests_field_rsvp_disabled_per_event(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		$block_content = '<div class="gatherpress-rsvp-field-guests">Guests</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_guests_field( $block_content, $block );

		$this->assertSame( '', $result, 'Should return empty string when per-event RSVP is disabled.' );

		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Tests process_anonymous_field returns empty string when per-event RSVP is disabled.
	 *
	 * @covers ::process_anonymous_field
	 *
	 * @return void
	 */
	public function test_process_anonymous_field_rsvp_disabled_per_event(): void {
		$general_block = General_Block::get_instance();
		$post_id       = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		$block_content = '<div class="gatherpress-rsvp-field-anonymous">Anonymous</div>';
		$block         = array( 'attrs' => array( 'postId' => $post_id ) );

		$result = $general_block->process_anonymous_field( $block_content, $block );

		$this->assertSame( '', $result, 'Should return empty string when per-event RSVP is disabled.' );

		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Data provider for new-tab announcements.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function data_new_tab_links(): array {
		return array(
			'a new-tab link is announced'           => array(
				'<a href="/x" target="_blank">Site</a>',
				1,
			),
			'a same-tab link is left alone'         => array(
				'<a href="/x">Site</a>',
				0,
			),
			'an unquoted target still counts'       => array(
				'<a href="/x" target=_blank>Site</a>',
				1,
			),
			'attribute order does not matter'       => array(
				'<a target="_blank" rel="noopener" href="/x">Site</a>',
				1,
			),
			'only the new-tab link is announced'    => array(
				'<a href="/a" target="_blank">A</a><a href="/b">B</a>',
				1,
			),
			'every new-tab link is announced'       => array(
				'<a href="/a" target="_blank">A</a><a href="/b" target="_blank">B</a>',
				2,
			),
			'the word in link text is not a tag'    => array(
				'<a href="/x">say _blank</a>',
				0,
			),
			'a link wrapping only an image'         => array(
				'<a href="/x" target="_blank"><img src="/m.png" alt="Map"></a>',
				1,
			),
			'an unclosed anchor is left as it is'   => array(
				'<a href="/x" target="_blank">Site',
				0,
			),
			'an uppercase target still counts'      => array(
				'<a href="/x" target="_BLANK">Site</a>',
				1,
			),
			'a mixed-case target still counts'      => array(
				'<a href="/x" target="_Blank">Site</a>',
				1,
			),
			'an uppercase closing tag is found'     => array(
				'<A HREF="/x" TARGET="_blank">Site</A>',
				1,
			),
			'a closing tag with a space is found'   => array(
				'<a href="/x" target="_blank">Site</a >',
				1,
			),
			'a closing tag in a comment is text'    => array(
				'<a href="/x" target="_blank"><!-- </a> -->Site</a>',
				1,
			),
			'a closing tag in an attribute is text' => array(
				'<a href="/x" target="_blank"><img alt="</a>" src="/m.png">Site</a>',
				1,
			),
		);
	}

	/**
	 * Coverage for announce_new_tab_links.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @dataProvider data_new_tab_links
	 *
	 * @param string $content  Markup handed to the filter.
	 * @param int    $expected Number of notices expected.
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links( string $content, int $expected ): void {
		$instance = General_Block::get_instance();
		$result   = $instance->announce_new_tab_links(
			$content,
			array( 'blockName' => 'gatherpress/venue-detail' )
		);

		$this->assertSame(
			$expected,
			substr_count( $result, General_Block::NEW_TAB_CLASS ),
			'Failed to assert the expected number of new-tab notices.'
		);
	}

	/**
	 * The notice sits inside the link, after its text.
	 *
	 * A link's accessible name is its text content, so the notice has to be a
	 * child of the anchor and follow the label rather than lead it.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_places_the_notice_inside_the_link(): void {
		$instance = General_Block::get_instance();
		$result   = $instance->announce_new_tab_links(
			'<a href="/x" target="_blank">Site</a>',
			array( 'blockName' => 'gatherpress/venue-detail' )
		);

		$expected = sprintf(
			'<a href="/x" target="_blank">Site<span class="screen-reader-text %s %s"> %s</span></a>',
			General_Block::SCREEN_READER_CLASS,
			General_Block::NEW_TAB_CLASS,
			'(opens in a new tab)'
		);

		$this->assertSame(
			$expected,
			$result,
			'Failed to assert the notice follows the link text inside the anchor.'
		);
	}

	/**
	 * Blocks from other plugins are never touched.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_ignores_other_blocks(): void {
		$instance = General_Block::get_instance();
		$content  = '<a href="/x" target="_blank">Site</a>';

		foreach ( array( 'core/paragraph', 'acme/thing', '' ) as $block_name ) {
			$this->assertSame(
				$content,
				$instance->announce_new_tab_links( $content, array( 'blockName' => $block_name ) ),
				'Failed to assert a non-GatherPress block is left alone.'
			);
		}

		$this->assertSame(
			$content,
			$instance->announce_new_tab_links( $content, array() ),
			'Failed to assert a block with no name is left alone.'
		);
	}

	/**
	 * Running twice does not announce twice.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_is_idempotent(): void {
		$instance = General_Block::get_instance();
		$block    = array( 'blockName' => 'gatherpress/venue-detail' );
		$once     = $instance->announce_new_tab_links( '<a href="/x" target="_blank">Site</a>', $block );
		$twice    = $instance->announce_new_tab_links( $once, $block );

		$this->assertSame(
			$once,
			$twice,
			'Failed to assert a second pass leaves the markup unchanged.'
		);
	}

	/**
	 * A second link is still announced when the first already carries a notice.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_announces_a_link_added_beside_an_announced_one(): void {
		$instance = General_Block::get_instance();
		$block    = array( 'blockName' => 'gatherpress/venue-detail' );
		$first    = $instance->announce_new_tab_links( '<a href="/a" target="_blank">A</a>', $block );
		$result   = $instance->announce_new_tab_links(
			$first . '<a href="/b" target="_blank">B</a>',
			$block
		);

		$this->assertSame(
			2,
			substr_count( $result, General_Block::NEW_TAB_CLASS ),
			'Failed to assert both links carry exactly one notice.'
		);
	}

	/**
	 * Other screen-reader text in the link does not count as a notice.
	 *
	 * The tooltip format puts its own `.screen-reader-text` inside the trigger,
	 * which can sit inside a link. The marker class is what tells our notice
	 * apart, so the guard against announcing twice does not mistake a tooltip
	 * for one and leave the link silent.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_looks_past_other_screen_reader_text(): void {
		$instance = General_Block::get_instance();
		$result   = $instance->announce_new_tab_links(
			'<a href="/x" target="_blank">Join<span class="gatherpress-tooltip">'
			. '<span class="screen-reader-text">Opens Zoom</span></span></a>',
			array( 'blockName' => 'gatherpress/online-event-link' )
		);

		$this->assertSame(
			1,
			substr_count( $result, General_Block::NEW_TAB_CLASS ),
			'Failed to assert a link carrying a tooltip is still announced.'
		);
		$this->assertStringEndsWith(
			sprintf(
				'<span class="screen-reader-text %s %s"> (opens in a new tab)</span></a>',
				General_Block::SCREEN_READER_CLASS,
				General_Block::NEW_TAB_CLASS
			),
			$result,
			'Failed to assert the notice is the last thing inside the link.'
		);
	}

	/**
	 * The notice lands before the closer the parser found, not before the
	 * first `</a>` a string search would hit.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::announce_new_tab_links
	 * @covers ::insert_new_tab_notices
	 *
	 * @return void
	 */
	public function test_announce_new_tab_links_splices_before_the_real_closer(): void {
		$instance = General_Block::get_instance();
		$block    = array( 'blockName' => 'gatherpress/venue-detail' );
		$notice   = sprintf(
			'<span class="screen-reader-text %s %s"> (opens in a new tab)</span>',
			General_Block::SCREEN_READER_CLASS,
			General_Block::NEW_TAB_CLASS
		);

		$this->assertSame(
			'<A HREF="/x" TARGET="_blank">Site' . $notice . '</A>',
			$instance->announce_new_tab_links( '<A HREF="/x" TARGET="_blank">Site</A>', $block ),
			'Failed to assert an uppercase closer is announced in place.'
		);
		$this->assertSame(
			'<a href="/x" target="_blank">Site' . $notice . '</a >',
			$instance->announce_new_tab_links( '<a href="/x" target="_blank">Site</a >', $block ),
			'Failed to assert a closer with trailing whitespace is announced in place.'
		);
		$this->assertSame(
			'<a href="/x" target="_blank"><!-- </a> -->Site' . $notice . '</a>',
			$instance->announce_new_tab_links( '<a href="/x" target="_blank"><!-- </a> -->Site</a>', $block ),
			'Failed to assert a closer inside a comment is passed over.'
		);
		$decoy = '<a href="/x" target="_blank"><img alt="</a>" src="/m.png">Site';

		$this->assertSame(
			$decoy . $notice . '</a>',
			$instance->announce_new_tab_links( $decoy . '</a>', $block ),
			'Failed to assert a closer inside an attribute is passed over.'
		);
	}

	/**
	 * A block whose `className` is not a string renders unchanged.
	 *
	 * Block attributes are JSON, so a saved `className` can be a list or a
	 * number. It holds no classes, so the block is left as it is.
	 *
	 * @covers ::process_login_block
	 * @covers ::process_registration_block
	 * @covers ::process_venue_detail_field
	 * @covers ::convert_submit_button
	 *
	 * @return void
	 */
	public function test_class_name_that_is_not_a_string(): void {
		$instance = General_Block::get_instance();
		$content  = '<p class="x">Text</p>';

		foreach ( array( array( 'gatherpress--has-login-url' ), 42 ) as $class_name ) {
			$block = array(
				'blockName' => 'core/paragraph',
				'attrs'     => array( 'className' => $class_name ),
			);

			$this->assertSame( $content, $instance->process_login_block( $content, $block ) );
			$this->assertSame( $content, $instance->process_registration_block( $content, $block ) );
			$this->assertSame( $content, $instance->process_venue_detail_field( $content, $block ) );
			$this->assertSame( $content, $instance->convert_submit_button( $content, $block ) );
		}

		$rendered = do_blocks(
			'<!-- wp:paragraph {"className":["gatherpress--has-venue-address"]} --><p>Text</p><!-- /wp:paragraph -->'
		);

		$this->assertStringContainsString(
			'Text',
			$rendered,
			'Failed to assert the block renders through every filter.'
		);
	}

	/**
	 * Provides block HTML that holds no account link placeholder in a link.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string}>
	 */
	public function data_content_without_account_links(): array {
		return array(
			'no links'                    => array( '<div class="wp-block-group"><p>Test content</p></div>' ),
			'other links'                 => array(
				'<p><a href="https://example.org/?a=1&b=2">One</a> <A HREF=\'#login\'>Two</A></p>',
			),
			'unclosed markup'             => array( '<p>5 < 6 <a href="#top">Top' ),
			'placeholders outside a link' => array(
				'<p id="gatherpress-login-url">#gatherpress-login-url #gatherpress-registration-url</p>',
			),
			'longer fragments'            => array(
				'<a href="#gatherpress-login-url-2">One</a><a href="#gatherpress-registration-url-2">Two</a>',
			),
		);
	}

	/**
	 * HTML with no account link to fill in is returned exactly as it was.
	 *
	 * The blocks carry the account link classes, but the viewer is logged out
	 * and registration is on, so neither block is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::process_login_block
	 * @covers ::process_registration_block
	 *
	 * @dataProvider data_content_without_account_links
	 *
	 * @param string $content The block HTML.
	 *
	 * @return void
	 */
	public function test_content_without_account_links_is_unchanged( string $content ): void {
		$instance = General_Block::get_instance();

		wp_set_current_user( 0 );
		// Multisite answers this option from the network's setting, so short-circuit it.
		add_filter( 'pre_option_users_can_register', '__return_true' );

		$this->assertSame(
			$content,
			$instance->process_login_block(
				$content,
				array( 'attrs' => array( 'className' => 'gatherpress--has-login-url' ) )
			),
			'Failed to assert the login filter leaves unrelated HTML unchanged.'
		);
		$this->assertSame(
			$content,
			$instance->process_registration_block(
				$content,
				array( 'attrs' => array( 'className' => 'gatherpress--has-registration-url' ) )
			),
			'Failed to assert the registration filter leaves unrelated HTML unchanged.'
		);
	}

	/**
	 * Provides the ways the `#` of a placeholder can be written.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string}>
	 */
	public function data_placeholder_hashes(): array {
		return array(
			'plain'   => array( '#' ),
			'encoded' => array( '&#035;' ),
		);
	}

	/**
	 * Every account link in a block's HTML is filled in, and nothing else changes.
	 *
	 * Covers links inside inner blocks, and an encoded `#`, which is the same
	 * `href` to a browser. Each form is on its own in the HTML, so that one
	 * cannot get the other past the check for the placeholder.
	 *
	 * @since TBD
	 *
	 * @covers ::process_login_block
	 * @covers ::process_registration_block
	 *
	 * @dataProvider data_placeholder_hashes
	 *
	 * @param string $hash The `#` that starts the placeholder.
	 *
	 * @return void
	 */
	public function test_every_account_link_is_replaced( string $hash ): void {
		$instance = General_Block::get_instance();
		$block    = array( 'attrs' => array() );
		$template = '<div class="wp-block-group"><p><a href="%1$s">One</a></p>' .
			'<p><a href="#other">Other</a> <a class="x" href="%2$s">Two</a></p></div>';

		wp_set_current_user( 0 );
		// Multisite answers this option from the network's setting, so short-circuit it.
		add_filter( 'pre_option_users_can_register', '__return_true' );

		$login        = esc_attr( Utility::get_login_url() );
		$registration = esc_attr( Utility::get_registration_url() );

		$this->assertNotSame( '', $registration, 'Failed to assert registration is on.' );

		$this->assertSame(
			sprintf( $template, $login, $login ),
			$instance->process_login_block(
				sprintf( $template, $hash . 'gatherpress-login-url', $hash . 'gatherpress-login-url' ),
				$block
			),
			'Failed to assert every login link is replaced.'
		);
		$this->assertSame(
			sprintf( $template, $registration, $registration ),
			$instance->process_registration_block(
				sprintf( $template, $hash . 'gatherpress-registration-url', $hash . 'gatherpress-registration-url' ),
				$block
			),
			'Failed to assert every registration link is replaced.'
		);
	}
}
