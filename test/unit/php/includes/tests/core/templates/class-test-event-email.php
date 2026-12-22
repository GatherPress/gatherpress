<?php
/**
 * Class handles unit tests for the event email template.
 *
 * @package GatherPress\Core\Templates
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Templates;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Utility;
use GatherPress\Tests\Base;

/**
 * Class Test_Event_Email.
 *
 * @coversNothing
 */
class Test_Event_Email extends Base {

	/**
	 * Tests the featured image uses bounded dimensions and email-safe attributes.
	 *
	 * @return void
	 */
	public function test_featured_image_uses_bounded_dimensions(): void {
		$event_id      = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$attachment_id = $this->factory()->post->create( array( 'post_type' => 'attachment' ) );
		// Set meta directly as the test theme does not register post-thumbnail support.
		update_post_meta( $event_id, '_thumbnail_id', $attachment_id );

		$image_downsize = static function () {
			return array( 'https://example.org/event.jpg', 1200, 800, true );
		};
		add_filter( 'image_downsize', $image_downsize );
		// The fixture attachment has no real file, so let the image check pass through.
		$is_image = '__return_true';
		add_filter( 'wp_attachment_is_image', $is_image );

		$output = Utility::render_template(
			GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php',
			array(
				'event_id' => $event_id,
				'message'  => '',
			)
		);

		remove_filter( 'image_downsize', $image_downsize );
		remove_filter( 'wp_attachment_is_image', $is_image );

		$this->assertStringContainsString( 'src="https://example.org/event.jpg"', $output );
		$this->assertStringContainsString( 'width="600"', $output );
		$this->assertStringContainsString( 'height="400"', $output );
		$this->assertStringContainsString( 'max-width: 100%; height: auto;', $output );
		$this->assertStringNotContainsString( 'srcset=', $output );
		$this->assertStringNotContainsString( 'sizes=', $output );
		$this->assertStringNotContainsString( 'loading=', $output );
	}

	/**
	 * Tests the template omits the image when no featured image is set.
	 *
	 * @return void
	 */
	public function test_featured_image_is_omitted_when_not_set(): void {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$output = Utility::render_template(
			GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php',
			array(
				'event_id' => $event_id,
				'message'  => '',
			)
		);

		$this->assertStringNotContainsString( '<img', $output );
	}

	/**
	 * Tests the template omits an image when its source cannot be resolved.
	 *
	 * @return void
	 */
	public function test_featured_image_is_omitted_when_source_is_unavailable(): void {
		$event_id      = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$attachment_id = $this->factory()->post->create( array( 'post_type' => 'attachment' ) );
		// Set meta directly as the test theme does not register post-thumbnail support.
		update_post_meta( $event_id, '_thumbnail_id', $attachment_id );

		$image_downsize = static function () {
			return false;
		};
		add_filter( 'image_downsize', $image_downsize );

		$output = Utility::render_template(
			GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php',
			array(
				'event_id' => $event_id,
				'message'  => '',
			)
		);

		remove_filter( 'image_downsize', $image_downsize );

		$this->assertStringNotContainsString( '<img', $output );
	}

	/**
	 * Tests the RSVP button reserves the space its padding occupies.
	 *
	 * An inline box does not grow to fit vertical padding, so without a
	 * display the button's background paints over the excerpt beneath it.
	 *
	 * @return void
	 */
	public function test_rsvp_button_is_laid_out_as_an_inline_block(): void {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$output = Utility::render_template(
			GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php',
			array(
				'event_id' => $event_id,
				'message'  => '',
			)
		);

		$this->assertMatchesRegularExpression(
			'/<a [^>]*style="[^"]*padding: 12px 20px;[^"]*display: inline-block;[^"]*"/',
			$output
		);
	}

	/**
	 * Tests the RSVP button is left out of an email about a canceled event.
	 *
	 * A canceled event takes no RSVPs, so the button would lead nowhere.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function test_rsvp_button_is_omitted_when_event_is_canceled(): void {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$template = GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php';
		$args     = array(
			'event_id' => $event_id,
			'message'  => '',
		);

		$this->assertStringContainsString( 'RSVP Now', Utility::render_template( $template, $args ) );

		$this->assertTrue( ( new Status( $event_id ) )->set( Status::STATUS_CANCELED ) );

		$this->assertStringNotContainsString( 'RSVP Now', Utility::render_template( $template, $args ) );
	}

	/**
	 * Before RSVPs open, the email says when they do, and an attendee's keeps its button.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function test_rsvp_button_waits_for_rsvps_to_open(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$template = GATHERPRESS_CORE_PATH . '/includes/templates/admin/emails/event-email.php';
		$args     = array(
			'event_id' => $post_id,
			'message'  => '',
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		update_post_meta( $post_id, Rsvp::DAYS_AHEAD_META, 30 );

		$output = Utility::render_template( $template, $args );

		$this->assertStringContainsString( 'RSVPs open on December 6, 2098.', $output );
		$this->assertStringNotContainsString( 'RSVP Now', $output );

		$output = Utility::render_template( $template, array_merge( $args, array( 'rsvp_button_label' => 'Change' ) ) );

		$this->assertStringContainsString( 'Change', $output );
		$this->assertStringNotContainsString( 'RSVPs open on', $output );
	}
}
