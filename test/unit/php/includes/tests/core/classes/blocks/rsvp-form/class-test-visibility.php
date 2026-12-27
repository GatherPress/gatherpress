<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp_Form\Visibility.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Blocks\Rsvp_Form;

use GatherPress\Core\Blocks\Rsvp_Form\Visibility;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Visibility.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp_Form\Visibility
 */
class Test_Visibility extends Base {

	/**
	 * A rule that is not a JSON object changes nothing, and neither does an empty one.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::__construct
	 * @covers ::should_show
	 *
	 * @return void
	 */
	public function test_should_show_without_rules(): void {
		$visibility = new Visibility( false );

		$this->assertNull( $visibility->should_show( 'invalid-json' ), 'Should return null for invalid JSON' );
		$this->assertNull( $visibility->should_show( '{}' ), 'Should return null for an empty rule' );
	}

	/**
	 * A whenPast rule decides once the event has passed.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::should_show
	 *
	 * @return void
	 */
	public function test_should_show_when_past(): void {
		$past = new Visibility( false, 'past' );

		$this->assertTrue( $past->should_show( '{"whenPast":"show"}' ) );
		$this->assertFalse( $past->should_show( '{"whenPast":"hide"}' ) );
	}

	/**
	 * A block with only a whenPast rule is the inverse before the event has passed.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::should_show
	 *
	 * @return void
	 */
	public function test_should_show_before_past_with_only_when_past(): void {
		$upcoming = new Visibility( false );

		$this->assertFalse(
			$upcoming->should_show( '{"whenPast":"show"}' ),
			'A past-only block waits for the event to pass.'
		);
		$this->assertTrue( $upcoming->should_show( '{"whenPast":"hide"}' ) );
	}

	/**
	 * An onSuccess rule follows whether the form was just submitted.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::should_show
	 *
	 * @return void
	 */
	public function test_should_show_on_success(): void {
		$success = new Visibility( true );
		$default = new Visibility( false );

		$this->assertTrue( $success->should_show( '{"onSuccess":"show"}' ) );
		$this->assertFalse( $success->should_show( '{"onSuccess":"hide"}' ) );
		$this->assertFalse( $default->should_show( '{"onSuccess":"show"}' ) );
		$this->assertTrue( $default->should_show( '{"onSuccess":"hide"}' ) );
	}

	/**
	 * A canceled event shows what whenCanceled asks for and hides the RSVP flow.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::should_show
	 * @covers ::should_show_without_rsvps
	 * @covers ::is_notice
	 *
	 * @return void
	 */
	public function test_should_show_when_canceled(): void {
		$canceled = new Visibility( false, 'canceled' );
		$upcoming = new Visibility( false );

		$this->assertTrue( $canceled->should_show( '{"whenCanceled":"show"}' ) );
		$this->assertFalse( $canceled->should_show( '{"whenCanceled":"hide"}' ) );
		$this->assertFalse( $canceled->should_show( '{"whenPast":"show"}' ), 'A past-only block hides when canceled.' );
		$this->assertFalse( $canceled->should_show( '{"onSuccess":"hide"}' ), 'A form field hides when canceled.' );
		$this->assertNull( $canceled->should_show( '{"other":"value"}' ) );
		$this->assertFalse( $upcoming->should_show( '{"whenCanceled":"show"}' ), 'A canceled notice hides otherwise.' );
		$this->assertNull( $upcoming->should_show( '{"whenCanceled":"hide"}' ) );
	}

	/**
	 * A canceled notice is found at any depth, unless a parent hides it.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::has_notice
	 * @covers ::should_show_without_rsvps
	 * @covers ::is_notice
	 *
	 * @return void
	 */
	public function test_has_notice(): void {
		$notice = array(
			'attrs' => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'whenCanceled' => 'show' ),
				),
			),
		);

		$this->assertFalse( Visibility::has_notice( array(), 'canceled' ) );
		$this->assertFalse( Visibility::has_notice( array( array( 'innerBlocks' => array() ) ), 'canceled' ) );
		$this->assertTrue( Visibility::has_notice( array( $notice ), 'canceled' ) );
		$this->assertTrue(
			Visibility::has_notice( array( array( 'innerBlocks' => array( $notice ) ) ), 'canceled' ),
			'A nested canceled notice is found.'
		);

		$hidden_group = array(
			'attrs'       => array(
				'metadata' => array(
					'gatherpressRsvpFormVisibility' => array( 'whenPast' => 'hide' ),
				),
			),
			'innerBlocks' => array( $notice ),
		);

		$this->assertFalse(
			Visibility::has_notice( array( $hidden_group ), 'canceled' ),
			'A notice inside a block hidden for a canceled event does not count.'
		);
	}

	/**
	 * Before RSVPs open, whenNotOpenYet decides, and the RSVP flow and other notices hide.
	 *
	 * @since TBD
	 *
	 * @covers ::should_show
	 * @covers ::should_show_without_rsvps
	 * @covers ::is_notice
	 * @covers ::has_notice
	 *
	 * @return void
	 */
	public function test_should_show_before_rsvps_open(): void {
		$not_open_yet = new Visibility( false, 'not_open_yet' );
		$canceled     = new Visibility( false, 'canceled' );
		$notice       = array( 'whenNotOpenYet' => 'show' );

		$this->assertTrue( $not_open_yet->should_show( '{"whenNotOpenYet":"show"}' ) );
		$this->assertFalse( $not_open_yet->should_show( '{"whenNotOpenYet":"hide"}' ) );
		$this->assertFalse( $not_open_yet->should_show( '{"onSuccess":"hide","whenPast":"hide"}' ), 'A field hides.' );
		$this->assertFalse( $not_open_yet->should_show( '{"whenCanceled":"show"}' ), 'It is not canceled.' );
		$this->assertFalse( $canceled->should_show( '{"whenNotOpenYet":"show"}' ), 'It will not open.' );
		$this->assertNull( $not_open_yet->should_show( '{}' ) );
		$this->assertFalse( ( new Visibility( true ) )->should_show( '{"whenNotOpenYet":"show"}' ) );
		$this->assertFalse( ( new Visibility( false, 'past' ) )->should_show( '{"whenNotOpenYet":"show"}' ) );
		$this->assertTrue(
			( new Visibility( false, 'past' ) )->should_show( '{"whenClosed":"show","whenPast":"show"}' ),
			'Its own rule for a past event decides.'
		);

		$this->assertTrue( Utility::invoke_hidden_static_method( Visibility::class, 'is_notice', array( $notice ) ) );
		$this->assertNull(
			Utility::invoke_hidden_static_method(
				Visibility::class,
				'should_show_without_rsvps',
				array( array(), 'not_open_yet' )
			)
		);

		$blocks = array(
			array( 'attrs' => array( 'metadata' => array( 'gatherpressRsvpFormVisibility' => $notice ) ) ),
		);

		$this->assertTrue( Visibility::has_notice( $blocks, 'not_open_yet' ) );
		$this->assertFalse( Visibility::has_notice( $blocks, 'canceled' ) );
	}

	/**
	 * An event's state follows whether it is canceled, not open yet or past.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_state
	 *
	 * @return void
	 */
	public function test_get_event_state(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$dates   = array(
			'datetime_start' => '2099-01-05 19:00:00',
			'datetime_end'   => '2099-01-05 21:00:00',
			'timezone'       => 'UTC',
		);

		( new Event( $post_id ) )->save_datetimes( $dates );
		$this->assertSame( '', Visibility::get_event_state( $post_id ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );
		$this->assertSame( 'not_open_yet', Visibility::get_event_state( $post_id ) );

		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '999*8760' );
		$this->assertSame( 'closed', Visibility::get_event_state( $post_id ) );

		( new Event_Status( $post_id ) )->set( Event_Status::STATUS_CANCELED );
		$this->assertSame( 'canceled', Visibility::get_event_state( $post_id ) );

		$past_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		( new Event( $past_id ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-05 19:00:00',
				'datetime_end'   => '2020-01-05 21:00:00',
			) + $dates
		);
		$this->assertSame( 'past', Visibility::get_event_state( $past_id ) );
	}

	/**
	 * A hidden block keeps its styles, and the browser can read them all.
	 *
	 * @since TBD
	 *
	 * @covers ::hide
	 *
	 * @return void
	 */
	public function test_hide(): void {
		$expected = array(
			'<p>'                              => 'display: none;',
			'<p style>'                        => 'display: none;',
			'<p style="">'                     => 'display: none;',
			'<p style="margin-bottom:1rem">'   => 'margin-bottom:1rem; display: none;',
			'<p style="margin-bottom:1rem; ">' => 'margin-bottom:1rem; display: none;',
		);

		foreach ( $expected as $html => $style ) {
			$tag = new WP_HTML_Tag_Processor( $html );
			$tag->next_tag();
			Visibility::hide( $tag );

			$this->assertSame( $style, $tag->get_attribute( 'style' ), $html );
			$this->assertSame( 'true', $tag->get_attribute( 'aria-hidden' ), $html );
		}
	}

	/**
	 * Only hiding added for the current post is taken away, and other styles stay.
	 *
	 * @since TBD
	 *
	 * @covers ::reset
	 *
	 * @return void
	 */
	public function test_reset(): void {
		$expected = array(
			'<p style="display: none;" aria-hidden="true">' => '<p  >',
			'<p style="color: red; display: none;" aria-hidden="true">' => '<p style="color: red;" >',
			'<p style="display: none;">' => '<p style="display: none;">',
		);

		foreach ( $expected as $html => $result ) {
			$tag = new WP_HTML_Tag_Processor( $html );
			$tag->next_tag();
			Visibility::reset( $tag );

			$this->assertSame( $result, $tag->get_updated_html() );
		}
	}
}
