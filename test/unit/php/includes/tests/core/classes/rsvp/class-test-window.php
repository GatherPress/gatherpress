<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Window.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Window;
use GatherPress\Core\Rsvp\Window_Offset;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Window.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Window
 */
class Test_Window extends Base {

	/**
	 * A repeating event's date further ahead than its RSVP limit takes no RSVPs until that many days before it.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::moment
	 * @covers ::message
	 * @covers ::format
	 *
	 * @return void
	 */
	public function test_moment_limits_how_far_ahead(): void {
		$post_id = $this->factory()->post->create(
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
		$date = '20990105T190000';

		$this->assertNull( ( new Rsvp( $post_id, $date ) )->window()->moment(), 'No limit is set.' );
		$this->assertSame( '', ( new Rsvp( $post_id, $date ) )->window()->message() );
		$this->assertTrue( ( new Rsvp( $post_id, $date ) )->is_enabled() );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$rsvp = new Rsvp( $post_id, $date );

		$this->assertSame(
			'2098-12-06 00:00',
			$rsvp->window()->moment()?->format( 'Y-m-d H:i' ),
			'The day 30 days before.'
		);
		$this->assertSame( 'RSVPs for this occurrence open on December 6, 2098.', $rsvp->window()->message() );
		$this->assertTrue( $rsvp->is_enabled(), 'RSVP is still enabled for the occurrence.' );
		$this->assertNotNull(
			( new Rsvp( $post_id ) )->window()->moment(),
			'As on the event\'s own page, which shows that occurrence.'
		);

		$this->assertNull(
			( new Rsvp( $post_id, '20990106T190000' ) )->window()->moment(),
			'An occurrence the schedule doesn\'t have never opens.'
		);
	}

	/**
	 * An event that doesn't repeat opens for RSVPs its set time before it starts.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::message
	 * @covers ::format
	 *
	 * @return void
	 */
	public function test_moment_for_an_event_that_does_not_repeat(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$this->assertNull( ( new Rsvp( $post_id ) )->window()->moment(), 'There is no start to count from.' );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$rsvp = new Rsvp( $post_id );

		$this->assertSame( '2098-12-06T00:00:00-05:00', $rsvp->window()->moment()?->format( 'c' ), 'In its timezone.' );
		$this->assertSame( 'RSVPs open on December 6, 2098.', $rsvp->window()->message() );
		$this->assertSame( 'Dec 6, 2098', $rsvp->window()->format( 'M j, Y g:i a' ), 'RSVPs open with the day.' );
		$this->assertSame( '12:00 am', $rsvp->window()->format( 'g:i a' ), 'A time by itself stays.' );

		( new Event_Status( $post_id ) )->set( Event_Status::STATUS_CANCELED );

		$this->assertSame( '', ( new Rsvp( $post_id ) )->window()->message(), 'A canceled event never opens.' );

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		$this->assertNull( ( new Rsvp( $post_id ) )->window()->moment(), 'Nor does one with RSVP disabled.' );
	}

	/**
	 * RSVPs open as the opening day begins, whatever time the event starts.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_moment_opens_for_the_whole_day(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start   = new DateTimeImmutable( '+7 days', new DateTimeZone( 'UTC' ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d 23:59:59' ),
				'datetime_end'   => $start->modify( '+1 day' )->format( 'Y-m-d 23:59:59' ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '7*24' );

		$this->assertNull( ( new Rsvp( $post_id ) )->window()->moment(), 'Open all day, 7 days before.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '5*24' );

		$this->assertNotNull( ( new Rsvp( $post_id ) )->window()->moment() );
	}

	/**
	 * RSVPs that open hours before say the time too, in the viewer's timezone when they set one.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::message
	 * @covers ::format
	 * @covers ::shows_timezone
	 *
	 * @return void
	 */
	public function test_message_in_hours(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*1' );

		$rsvp = new Rsvp( $post_id );

		$this->assertSame( '2099-01-05T17:00:00-05:00', $rsvp->window()->moment()?->format( 'c' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $rsvp->window(), 'shows_timezone' ) );
		$this->assertSame( 'RSVPs open on January 5, 2099 at 5:00 pm EST.', $rsvp->window()->message() );
		$this->assertSame( 'Jan 5 5:00 pm EST', $rsvp->window()->format( 'M j g:i a' ) );
		$this->assertSame( '5:00 pm -05:00', $rsvp->window()->format( 'g:i a P' ), 'It names its own timezone.' );
		$this->assertSame( 'Jan 5 at 5:00 pm EST', $rsvp->window()->format( 'M j \\a\\t g:i a' ) );
		$this->assertSame( 'January 5', $rsvp->window()->format( 'F j' ), 'An occurrence alone has no timezone.' );

		update_post_meta( $post_id, 'gatherpress_show_timezone', 'never' );
		$this->assertSame( 'RSVPs open on January 5, 2099 at 5:00 pm.', $rsvp->window()->message() );
		delete_post_meta( $post_id, 'gatherpress_show_timezone' );

		add_filter( 'gatherpress_timezone', static fn(): string => 'Europe/London' );

		$this->assertSame( 'RSVPs open on January 5, 2099 at 10:00 pm GMT.', $rsvp->window()->message() );
	}

	/**
	 * The browser can add its own time under the Event Date block's rules.
	 *
	 * @since TBD
	 *
	 * @covers ::viewer_time
	 *
	 * @return void
	 */
	public function test_viewer_time(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp    = new Rsvp( $post_id );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		Settings::get_instance()->set( 'show_viewer_timezone', true );

		$this->assertSame( array(), $rsvp->window()->viewer_time(), 'RSVPs are open.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*24' );
		$this->assertSame( array(), $rsvp->window()->viewer_time(), 'A whole day has no time.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*1' );
		$this->assertSame(
			array(
				'startGmt'      => '2099-01-05 22:00:00',
				'endGmt'        => '',
				'eventTimezone' => 'America/New_York',
				'singleFormat'  => '%s your time',
			),
			$rsvp->window()->viewer_time()
		);

		update_post_meta( $post_id, 'gatherpress_show_timezone', 'never' );
		$this->assertSame( array(), $rsvp->window()->viewer_time(), 'The time has no label.' );
		delete_post_meta( $post_id, 'gatherpress_show_timezone' );

		$user_id = $this->factory()->user->create();
		update_user_meta( $user_id, 'gatherpress_timezone', 'Europe/London' );
		wp_set_current_user( $user_id );
		$this->assertSame( array(), $rsvp->window()->viewer_time(), 'The message is already in their timezone.' );
		wp_set_current_user( 0 );

		Settings::get_instance()->set( 'show_viewer_timezone', false );
		$this->assertSame( array(), $rsvp->window()->viewer_time(), 'The site does not show it.' );
	}

	/**
	 * An opening that isn't an offset is stored as none.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_opens_before_meta_is_sanitized(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '99999999999999999999*24' );
		$this->assertSame( '999*24', get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, true ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, 'soon' );
		$this->assertSame( '', get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, true ) );
	}

	/**
	 * The site's default is stored on an event once, and never over the event's own.
	 *
	 * @since TBD
	 *
	 * @covers ::initialize
	 *
	 * @return void
	 */
	public function test_initialize(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other   = $this->factory()->post->create();

		Window::initialize( $post_id );

		$this->assertFalse( metadata_exists( 'post', $post_id, Rsvp::OPENS_BEFORE_META ), 'No default opens at once.' );

		Settings::get_instance()->set( 'rsvp_opens_before', 2 );
		Settings::get_instance()->set( 'rsvp_opens_unit', '168' );
		Window::initialize( $post_id );
		Window::initialize( $other );

		$this->assertSame( array( '2*168' ), get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, false ) );
		$this->assertFalse( metadata_exists( 'post', $other, Rsvp::OPENS_BEFORE_META ), 'Only events store it.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '' );
		Window::initialize( $post_id );

		$this->assertSame( array( '' ), get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, false ) );
	}

	/**
	 * A site whose date format shows nothing still refuses RSVPs before they open.
	 *
	 * @since TBD
	 *
	 * @covers ::message
	 *
	 * @return void
	 */
	public function test_message_with_an_empty_date_format(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		foreach ( array( '', ' ' ) as $format ) {
			add_filter( 'gatherpress_date_format', static fn(): string => $format );
			$this->assertSame( 'RSVPs open on December 6, 2098.', ( new Rsvp( $post_id ) )->window()->message() );
		}
	}

	/**
	 * An event that started this many hours from now, in New York, and lasts 2 hours.
	 *
	 * @since TBD
	 *
	 * @param int    $hours  The hours until it starts.
	 * @param string $closes When it closes for RSVPs.
	 *
	 * @return int The event's post ID.
	 */
	private function event_in( int $hours, string $closes ): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start   = new DateTimeImmutable( sprintf( '%+d hours', $hours ), new DateTimeZone( 'America/New_York' ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+2 hours' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, $closes );

		return $post_id;
	}

	/**
	 * RSVPs close at their time, and stay closed until the event ends.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::state
	 * @covers ::moment
	 *
	 * @return void
	 */
	public function test_state_closed(): void {
		$state = fn( int $hours, string $closes ): string => ( new Rsvp( $this->event_in( $hours, $closes ) ) )
			->window()->state();

		$this->assertSame( '', $state( 3, '2*1' ), 'An hour to go.' );
		$this->assertSame( Window::CLOSED, $state( 1, '2*1' ) );
		$this->assertSame( Window::CLOSED, $state( 72, '4*24' ) );
		$this->assertSame( '', $state( 72, '2*24' ) );
		$this->assertSame( '', $state( 1, '0*24' ), '0 waits for the start.' );
		$this->assertSame( Window::CLOSED, $state( -1, '0*24' ), 'It has started.' );
		$this->assertSame( '', $state( -1, '' ), 'Empty takes RSVPs until it ends.' );
		$this->assertSame( '', $state( -5, '2*1' ), 'A past event is past, not closed.' );
	}

	/**
	 * RSVPs set to close before they open say they closed once that has passed.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_state_when_rsvps_close_before_they_open(): void {
		$post_id = $this->event_in( 72, '5*24' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '1*24' );
		$this->assertSame( Window::CLOSED, ( new Rsvp( $post_id ) )->window()->state() );

		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '1*1' );
		$this->assertSame( Window::NOT_OPEN_YET, ( new Rsvp( $post_id ) )->window()->state() );
	}

	/**
	 * The message says when RSVPs closed, as a day or a time of day, and for one occurrence of a repeating event.
	 *
	 * @since TBD
	 *
	 * @covers ::message
	 * @covers ::format
	 * @covers ::cancel_warning
	 *
	 * @return void
	 */
	public function test_message_when_closed(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );
		$post_id = $this->event_in( 72, '4*24' );
		$zone    = new DateTimeZone( 'America/New_York' );
		$start   = new DateTimeImmutable( '+72 hours', $zone );
		$day     = $start->modify( '-4 days' )->format( 'F j, Y' );
		$window  = ( new Rsvp( $post_id ) )->window();

		$this->assertSame( sprintf( 'RSVPs closed on %s.', $day ), $window->message() );
		$this->assertSame( $day, $window->format( 'F j, Y g:i a' ), 'It closed with the day.' );
		$this->assertSame(
			sprintf( 'RSVPs closed on %s. If you cancel now, you can\'t RSVP again.', $day ),
			$window->cancel_warning()
		);

		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '80*1' );
		$this->assertMatchesRegularExpression(
			'/^RSVPs closed on \w+ \d+, \d{4} at \d+:\d\d [ap]m E[SD]T\.$/',
			( new Rsvp( $post_id ) )->window()->message()
		);

		$dated = new Window(
			$post_id,
			( new Event( $post_id ) )->occurrences()->primary(),
			true,
			null,
			Window_Offset::parse( '4*24' ),
			static fn( callable $read ): mixed => $read()
		);

		$this->assertSame( sprintf( 'RSVPs for this occurrence closed on %s.', $day ), $dated->message() );
	}

	/**
	 * Someone who cancels before RSVPs open can RSVP again once they do.
	 *
	 * @since TBD
	 *
	 * @covers ::cancel_warning
	 *
	 * @return void
	 */
	public function test_cancel_warning_before_rsvps_open(): void {
		$post_id = $this->event_in( 72, '' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '1*24' );

		$this->assertStringEndsWith(
			'If you cancel now, you can\'t RSVP again until then.',
			( new Rsvp( $post_id ) )->window()->cancel_warning()
		);
	}

	/**
	 * 0 is a closing, and not an opening.
	 *
	 * @since TBD
	 *
	 * @covers ::initialize
	 *
	 * @return void
	 */
	public function test_closing_can_be_zero(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		Settings::get_instance()->set( 'rsvp_opens_before', 0 );
		Settings::get_instance()->set( 'rsvp_closes_before', 0 );
		Settings::get_instance()->set( 'rsvp_closes_unit', '1' );
		Window::initialize( $post_id );

		$this->assertFalse( metadata_exists( 'post', $post_id, Rsvp::OPENS_BEFORE_META ) );
		$this->assertSame( '0*1', get_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, true ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '0*1' );
		$this->assertSame( '', get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, true ) );
	}
}
