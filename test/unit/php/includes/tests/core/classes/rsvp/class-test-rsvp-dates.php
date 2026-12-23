<?php
/**
 * Unit tests for RSVPs kept per date of a repeating event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Blocks\Rsvp as Rsvp_Block;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Blocks\Rsvp_Template;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Aliases;
use GatherPress\Core\Event\Date_Overrides;
use GatherPress\Core\Event\Email as Event_Email;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence_Status;
use GatherPress\Core\Event\Rules;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Cache;
use GatherPress\Core\Rsvp\Email;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Rest_Api;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Rsvp\Waiting_List;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionClass;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_REST_Request;
use WPDieException;

/**
 * Class Test_Rsvp_Dates.
 *
 * Covers how RSVPs, their counts, capacity, the waiting list, the forms,
 * the REST endpoints and the blocks follow the date of a repeating event.
 */
class Test_Rsvp_Dates extends Base {

	/**
	 * Start with no current dates, no links and no cached responses.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Link::table() ) );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Leave no current dates behind for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * Forget the current dates.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function forget_shown_dates(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * A published event repeating every week at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on The first date.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $starts_on = '2099-01-05' ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $starts_on,
					'rrule'     => 'FREQ=WEEKLY',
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
	 * A user.
	 *
	 * @since TBD
	 *
	 * @return int The user ID.
	 */
	protected function user(): int {
		return (int) $this->factory()->user->create();
	}

	/**
	 * One person can answer each date differently, and each date counts only its own RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::__construct
	 * @covers \GatherPress\Core\Rsvp::recurrence_id
	 * @covers \GatherPress\Core\Rsvp::responses
	 * @covers \GatherPress\Core\Rsvp\Storage::__construct
	 * @covers \GatherPress\Core\Rsvp\Storage::get
	 * @covers \GatherPress\Core\Rsvp\Storage::save
	 * @covers \GatherPress\Core\Rsvp\Storage::all
	 * @covers \GatherPress\Core\Rsvp\Storage::query_args
	 *
	 * @return void
	 */
	public function test_rsvps_per_date(): void {
		$series  = $this->series();
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user    = $this->user();
		$first   = new Rsvp( $series, '20990105T190000' );
		$second  = new Rsvp( $series, '20990112T190000' );

		$this->assertSame( '20990112T190000', $second->recurrence_id() );
		$this->assertNull( ( new Rsvp( $one_off ) )->recurrence_id() );

		$this->assertSame( 'attending', $first->save( $user, 'attending' )['status'] );
		$this->assertSame( 'not_attending', $second->save( $user, 'not_attending' )['status'] );

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990105T190000' ) )->get( $user )['status'] );
		$this->assertSame( 'not_attending', ( new Rsvp( $series, '20990112T190000' ) )->get( $user )['status'] );
		$this->assertNull( ( new Rsvp( $series, '20990119T190000' ) )->get( $user ) );

		$this->assertSame( 1, ( new Rsvp( $series, '20990105T190000' ) )->responses()['attending']['count'] );
		$this->assertSame( 0, ( new Rsvp( $series, '20990112T190000' ) )->responses()['attending']['count'] );
		$this->assertSame( 1, ( new Rsvp( $series, '20990112T190000' ) )->responses()['not_attending']['count'] );
	}

	/**
	 * Capacity and the waiting list are each date's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::count_attendees
	 * @covers \GatherPress\Core\Rsvp::check_waiting_list
	 *
	 * @return void
	 */
	public function test_capacity_per_date(): void {
		$series = $this->series();
		$first  = $this->user();
		$second = $this->user();

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		( new Rsvp( $series, '20990105T190000' ) )->save( $first, 'attending' );

		$waits   = ( new Rsvp( $series, '20990105T190000' ) )->save( $second, 'attending' );
		$attends = ( new Rsvp( $series, '20990112T190000' ) )->save( $second, 'attending' );

		$this->assertSame( 'waiting_list', $waits['status'] );
		$this->assertSame( 'attending', $attends['status'] );

		( new Rsvp( $series, '20990105T190000' ) )->save( $first, 'not_attending' );

		$this->assertSame(
			'attending',
			( new Rsvp( $series, '20990105T190000' ) )->get( $second )['status'],
			'A place opened on the first date.'
		);
	}

	/**
	 * Each date has its own cache entry, and deleting clears every date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Cache::get
	 * @covers \GatherPress\Core\Rsvp\Cache::set
	 * @covers \GatherPress\Core\Rsvp\Cache::delete
	 * @covers \GatherPress\Core\Rsvp\Cache::generation
	 * @covers \GatherPress\Core\Rsvp\Cache::entry_key
	 *
	 * @return void
	 */
	public function test_cache_per_date(): void {
		$post_id = 123457;

		Cache::set( $post_id, array( 'all' => 1 ), '20990105T190000' );
		Cache::set( $post_id, array( 'all' => 2 ), '20990112T190000' );
		Cache::set( $post_id, array( 'all' => 3 ) );

		$this->assertSame( array( 'all' => 1 ), Cache::get( $post_id, '20990105T190000' ) );
		$this->assertSame( array( 'all' => 2 ), Cache::get( $post_id, '20990112T190000' ) );
		$this->assertSame( array( 'all' => 3 ), Cache::get( $post_id ) );
		$this->assertNull( Cache::get( $post_id, '20990119T190000' ) );

		Cache::delete( $post_id );

		$this->assertNull( Cache::get( $post_id, '20990105T190000' ) );
		$this->assertNull( Cache::get( $post_id ) );

		// A value stored before entries were kept by date isn't taken for a generation.
		set_transient( sprintf( Cache::CACHE_KEY, $post_id ), array( 'all' => 4 ), MINUTE_IN_SECONDS );
		$this->assertNull( Cache::get( $post_id ) );

		// A value built before the RSVPs changed isn't kept, and doesn't touch another date's.
		Cache::set( $post_id, array( 'all' => 5 ), '20990105T190000' );

		$generation = Cache::generation( $post_id );

		Cache::delete( $post_id );
		Cache::set( $post_id, array( 'all' => 6 ), '20990112T190000', $generation );
		Cache::set( $post_id, array( 'all' => 7 ), '20990119T190000' );

		$this->assertNull( Cache::get( $post_id, '20990105T190000' ) );
		$this->assertNull( Cache::get( $post_id, '20990112T190000' ), 'Built before the change.' );
		$this->assertSame( array( 'all' => 7 ), Cache::get( $post_id, '20990119T190000' ) );

		Cache::delete( $post_id );
	}

	/**
	 * An approval checks its RSVP's own date, and an event save works through every date's waiting list.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Setup::enforce_capacity_on_approval
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process
	 *
	 * @return void
	 */
	public function test_setup_handlers_per_date(): void {
		$series = $this->series();
		$first  = $this->user();
		$second = $this->user();

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		( new Rsvp( $series, '20990112T190000' ) )->save( $first, 'attending' );

		$pending = ( new Rsvp( $series, '20990112T190000' ) )->save( $second, 'attending' );

		// The second date is full, so its second attendee waits.
		$this->assertSame( 'waiting_list', $pending['status'] );

		wp_set_object_terms( $pending['comment_id'], 'attending', Status::TAXONOMY );
		wp_set_comment_status( $pending['comment_id'], 'hold' );
		$this->forget_shown_dates();

		// Approving fires the transition the handler listens to.
		wp_set_comment_status( $pending['comment_id'], 'approve' );

		$this->assertTrue(
			is_object_in_term( $pending['comment_id'], Status::TAXONOMY, 'waiting_list' ),
			"Over the second date's capacity, not the first's."
		);

		update_post_meta( $series, 'gatherpress_capacity', 0 );
		$this->forget_shown_dates();
		Waiting_List::get_instance()->process( $series );

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T190000' ) )->get( $second )['status'] );
	}

	/**
	 * The form's duplicate check is per date, and form RSVPs link to the date shown.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Form::has_duplicate_rsvp
	 * @covers \GatherPress\Core\Rsvp\Form::get_existing_rsvp_id
	 * @covers \GatherPress\Core\Rsvp\Form::process_rsvp
	 * @covers \GatherPress\Core\Rsvp\Form::handle_rsvp_comment_post
	 * @covers \GatherPress\Core\Rsvp\Form::initialize_rsvp_form_handling
	 *
	 * @return void
	 */
	public function test_form_per_date(): void {
		$form   = Form::get_instance();
		$link   = Occurrence_Link::get_instance();
		$series = $this->series();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		$link->show( $series, '20990112T190000' );

		$result = $form->process_rsvp(
			array(
				'post_id' => $series,
				'author'  => 'Pat',
				'email'   => 'pat@example.org',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( '20990112T190000', $link->date_of( $result['comment_id'] ) );
		$this->assertTrue( $form->has_duplicate_rsvp( $series, 'pat@example.org' ) );

		$this->forget_shown_dates();
		$link->show( $series, '20990119T190000' );

		$this->assertFalse( $form->has_duplicate_rsvp( $series, 'pat@example.org' ), 'A different date.' );

		$comment = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$form->handle_rsvp_comment_post( $comment );
		$this->assertSame( '20990119T190000', $link->date_of( $comment ) );

		// A comment-form submission shows its posted date.
		$this->forget_shown_dates();
		$this->set_post_params(
			array(
				'comment_post_ID'           => (string) $series,
				'gatherpress_rsvp_form_id'  => 'form_1',
				Occurrence_Link::FORM_FIELD => '20990126T190000',
			)
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$form->initialize_rsvp_form_handling();
		unset( $_SERVER['REQUEST_METHOD'] );

		$this->assertNotSame( '20990126T190000', $link->resolve( $series ), 'Not until comment handling starts.' );

		$this->assertSame( 10, has_action( 'pre_comment_on_post', array( $link, 'prepare_form_submission' ) ) );

		$link->prepare_form_submission( $series );

		$this->assertSame( '20990126T190000', $link->resolve( $series ) );
		remove_all_actions( 'pre_comment_on_post' );
		remove_all_filters( 'duplicate_comment_id' );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * The RSVP endpoints read and write the requested date, and refuse one the event doesn't have.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::recurrence_id_arg
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::show_requested_date
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::update_rsvp
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::rsvp_responses
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::handle_rsvp_form_submission
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::with_date_label
	 * @covers \GatherPress\Core\Event\Occurrence::label
	 *
	 * @return void
	 */
	public function test_rest_per_date(): void {
		$utc     = new DateTimeZone( 'UTC' );
		$started = ( new DateTimeImmutable( 'today -14 days', $utc ) )->format( 'Y-m-d' );
		$series  = $this->series( $started );
		$next    = ( new DateTimeImmutable( 'today +7 days', $utc ) )->format( 'Ymd' ) . 'T190000';
		$user    = $this->user();

		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );
		// The requests below carry no form signature, as a page's RSVP Form would.
		add_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );
		$request = static function ( string $method, string $route, array $params ): array {
			$request = new WP_REST_Request( $method, '/gatherpress/v1/event/' . $route );

			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}

			$response = rest_do_request( $request );

			return array( $response->get_status(), $response->get_data() );
		};

		wp_set_current_user( $user );

		$unknown = $request(
			'POST',
			'rsvp',
			array(
				'post_id'       => $series,
				'status'        => 'attending',
				'recurrence_id' => '20200101T190000',
			)
		);

		$this->assertSame( 400, $unknown[0], 'A date the event does not have.' );

		// The series started two weeks ago, but this date is ahead.
		$saved = $request(
			'POST',
			'rsvp',
			array(
				'post_id'       => $series,
				'status'        => 'attending',
				'recurrence_id' => $next,
			)
		);

		$this->assertTrue( $saved[1]['success'] );
		$this->assertSame( 'attending', $saved[1]['status'] );
		$this->assertSame(
			( new DateTimeImmutable( substr( $next, 0, 8 ), $utc ) )->format( 'F j, Y' ) . ' 7:00 pm',
			$saved[1]['date_label'],
			'Names the date saved.'
		);

		$this->forget_shown_dates();
		$responses = $request(
			'GET',
			'rsvp-responses',
			array(
				'post_id'       => $series,
				'recurrence_id' => $next,
			)
		);

		$this->assertSame( 1, $responses[1]['data']['attending']['count'] );

		$this->forget_shown_dates();
		$past = $request( 'GET', 'rsvp-responses', array( 'post_id' => $series ) );

		$this->assertSame( 0, $past[1]['data']['attending']['count'], 'Without a date, the first.' );

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( 0 );
		$this->forget_shown_dates();

		// The RSVP above came from the same IP moments ago, inside the comment form's 15-second limit.
		add_filter( 'comment_flood_filter', '__return_false' );

		$form = $request(
			'POST',
			'rsvp-form',
			array(
				'comment_post_ID'           => $series,
				'author'                    => 'Sam',
				'email'                     => 'sam@example.org',
				Occurrence_Link::FORM_FIELD => $next,
			)
		);

		$this->assertTrue( $form[1]['success'] );

		// The answer does not name the RSVP, so it is found by its address.
		$comment_id = (int) Rsvp\Query::get_instance()->get_rsvps(
			array(
				'post_id'      => $series,
				'author_email' => 'sam@example.org',
				'status'       => 'hold',
				'fields'       => 'ids',
			)
		)[0];

		$this->assertSame( $next, Occurrence_Link::get_instance()->date_of( $comment_id ) );
	}

	/**
	 * Send a request through the REST server.
	 *
	 * @since TBD
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route, after the event namespace.
	 * @param array<string, mixed> $params The request params.
	 *
	 * @return array{0: int, 1: mixed} The status and the error code, or the data.
	 */
	protected function dispatch( string $method, string $route, array $params ): array {
		$request = new WP_REST_Request( $method, '/gatherpress/v1/event/' . $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->forget_shown_dates();

		return array( $response->get_status(), $data['code'] ?? $data );
	}

	/**
	 * A date sent as an array fails validation with a 400, not a warning.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::recurrence_id_arg
	 *
	 * @return void
	 */
	public function test_rest_rejects_a_non_string_date(): void {
		$series   = $this->series();
		$warnings = array();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Records the warnings the request raises.
		set_error_handler(
			static function ( int $errno, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;

				return true;
			},
			// Only warnings: other notices, such as deprecations a PHP version raises, aren't these bugs.
			E_WARNING
		);

		$result = $this->dispatch(
			'GET',
			'rsvp-responses',
			array(
				'post_id'       => $series,
				'recurrence_id' => array( '20990112T190000' ),
			)
		);

		restore_error_handler();

		$this->assertSame( array( 400, 'rest_invalid_param' ), $result );
		$this->assertSame( array(), $warnings );
	}

	/**
	 * A requester without access to a private or draft event learns nothing about its dates.
	 *
	 * WordPress validates args before it checks permission, so a date the
	 * event has and one it doesn't must be refused the same way.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::recurrence_id_arg
	 *
	 * @return void
	 */
	public function test_rest_hides_dates_without_access(): void {
		Settings::get_instance()->set( 'enable_open_rsvp', true );

		$series   = $this->series();
		$real     = '20990112T190000';
		$unknown  = '20990112T200000';
		$requests = array(
			array( 'GET', 'rsvp-responses', array( 'post_id' => $series ) ),
			array(
				'POST',
				'rsvp',
				array(
					'post_id' => $series,
					'status'  => 'attending',
				),
			),
			array(
				'POST',
				'rsvp-form',
				array(
					'comment_post_ID' => $series,
					'author'          => 'Sam',
					'email'           => 'sam@example.org',
				),
			),
		);

		foreach ( array( 'private', 'draft' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $series,
					'post_status' => $status,
				)
			);

			foreach ( array( 0, $this->user() ) as $user ) {
				wp_set_current_user( $user );

				foreach ( $requests as list( $method, $route, $params ) ) {
					$for_real    = $this->dispatch( $method, $route, $params + array( 'recurrence_id' => $real ) );
					$for_unknown = $this->dispatch( $method, $route, $params + array( 'recurrence_id' => $unknown ) );
					$label       = sprintf( '%s on a %s event, user %d.', $route, $status, $user );

					$this->assertSame( $for_real, $for_unknown, $label );
					$this->assertNotSame( 'rest_invalid_param', $for_unknown[1], $label );
				}
			}
		}

		wp_set_current_user( 0 );
	}

	/**
	 * Whoever may use a private event's RSVPs is still refused a date it doesn't have.
	 *
	 * An editor can read them, and a magic link lets its holder RSVP without
	 * reading them, so for both the date is checked.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::recurrence_id_arg
	 *
	 * @return void
	 */
	public function test_rest_checks_the_date_for_access(): void {
		$series = $this->series();
		$saved  = ( new Rsvp( $series, '20990112T190000' ) )->save( 'sam@example.org', 'attending', 0, 0 );
		$token  = new Token( $saved['comment_id'] );
		$params = array(
			'post_id'       => $series,
			'status'        => 'not_attending',
			'recurrence_id' => '20990112T200000',
		);

		$token->generate_token();
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'private',
			)
		);

		wp_set_current_user( (int) $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			array( 400, 'rest_invalid_param' ),
			$this->dispatch( 'POST', 'rsvp', $params ),
			'An editor.'
		);

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie( $series, sprintf( '%d_%s', $saved['comment_id'], $token->get_token() ) );

		$this->assertSame(
			array( 400, 'rest_invalid_param' ),
			$this->dispatch( 'POST', 'rsvp', $params ),
			'A magic link holder.'
		);
	}

	/**
	 * A session started on a date open to guests signs its holder up only for dates open to guests.
	 *
	 * It still changes an RSVP the holder already has on a date closed to guests.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::update_rsvp
	 *
	 * @return void
	 */
	public function test_session_signs_up_only_for_dates_open_to_guests(): void {
		$series = $this->series();
		$open   = array( '20990112T190000', '20990126T190000' );

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		update_post_meta( $series, 'gatherpress_enable_open_rsvp', 0 );

		foreach ( $open as $date ) {
			$override_id = (int) Date_Overrides::get_instance()->save( $series, $date );

			update_post_meta( $override_id, 'gatherpress_enable_open_rsvp', 1 );
		}

		$saved = ( new Rsvp( $series, $open[0] ) )->save( 'sam@example.org', 'attending', 0, 0 );
		$token = ( new Token( $saved['comment_id'] ) )->generate_token();
		// A session changes an RSVP only on the site's own POST.
		$rsvp = fn( string $date, string $status = 'attending' ): bool => (bool) $this->with_request_method(
			'POST',
			fn(): array => $this->dispatch(
				'POST',
				'rsvp',
				array(
					'post_id'       => $series,
					'status'        => $status,
					'recurrence_id' => $date,
				)
			)
		)[1]['success'];

		$this->set_rsvp_session_cookie( $series, sprintf( '%d_%s', $saved['comment_id'], $token->get_token() ) );
		( new Rsvp( $series, '20990202T190000' ) )->save( 'sam@example.org', 'attending', 0, 0 );

		$this->assertFalse( $rsvp( '20990119T190000' ), 'Failed to assert a date closed to guests refuses a signup.' );
		$this->assertNull( ( new Rsvp( $series, '20990119T190000' ) )->get( 'sam@example.org' ) );
		$this->assertTrue( $rsvp( $open[1] ), 'Another date open to guests.' );
		$this->assertTrue( $rsvp( '20990202T190000', 'not_attending' ), 'Failed to assert an RSVP held can change.' );
	}

	/**
	 * The RSVP forms carry the date shown, and an event not kept per date carries none.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp::get_rsvp_form
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::date_field
	 *
	 * @return void
	 */
	public function test_forms_carry_the_date(): void {
		$series  = $this->series();
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );

		$button_form = Utility::invoke_hidden_method(
			Rsvp_Block::get_instance(),
			'get_rsvp_form',
			array( 'form-1', $series, 'no_status', 'anchor' )
		);

		$this->assertStringContainsString( 'name="recurrence_id" value="20990112T190000"', $button_form );
		$this->assertStringNotContainsString(
			'recurrence_id',
			Utility::invoke_hidden_method(
				Rsvp_Block::get_instance(),
				'get_rsvp_form',
				array( 'form-2', $one_off, 'no_status', 'anchor' )
			)
		);

		$this->assertSame(
			'<input type="hidden" name="gatherpress_recurrence_id" value="20990112T190000">',
			Utility::invoke_hidden_method( Rsvp_Form::get_instance(), 'date_field', array( $series ) )
		);
		$this->assertSame(
			'',
			Utility::invoke_hidden_method( Rsvp_Form::get_instance(), 'date_field', array( $one_off ) )
		);
	}

	/**
	 * Approving an RSVP whose date was taken off the schedule doesn't weigh it against another date's capacity.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Setup::enforce_capacity_on_approval
	 *
	 * @return void
	 */
	public function test_approval_skips_a_removed_date(): void {
		$series = $this->series();
		$second = $this->user();

		update_post_meta( $series, 'gatherpress_capacity', 2 );

		( new Rsvp( $series, '20990105T190000' ) )->save( $this->user(), 'attending' );
		( new Rsvp( $series, '20990105T190000' ) )->save( $this->user(), 'attending' );

		$pending = ( new Rsvp( $series, '20990112T190000' ) )->save( $second, 'attending' );

		// Its date has since gone from the schedule, and the first date is now over a lowered capacity.
		update_post_meta( $series, 'gatherpress_capacity', 1 );
		Occurrence_Link::get_instance()->link( $pending['comment_id'], $series, '20990113T190000' );
		wp_set_comment_status( $pending['comment_id'], 'hold' );
		$this->forget_shown_dates();
		wp_set_comment_status( $pending['comment_id'], 'approve' );

		$this->assertTrue( is_object_in_term( $pending['comment_id'], Status::TAXONOMY, 'attending' ) );
	}

	/**
	 * An RSVP whose date can't be recorded isn't kept or confirmed, from the API or either form.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Storage::save
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::link_to_shown_date
	 * @covers \GatherPress\Core\Rsvp\Form::handle_rsvp_creation
	 * @covers \GatherPress\Core\Rsvp\Form::handle_rsvp_comment_post
	 *
	 * @return void
	 */
	public function test_unlinked_rsvp_is_not_kept(): void {
		$series = $this->series();
		$table  = Occurrence_Link::table();
		$link   = Occurrence_Link::get_instance();
		$fail   = static fn( string $query ): string => str_starts_with( $query, 'REPLACE INTO `' . $table )
			? 'SELECT * FROM gatherpress_missing_table'
			: $query;
		$rsvp   = fn(): int => (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->assertTrue( $link->link_to_shown_date( (int) $this->factory()->comment->create() ), 'Nothing to link.' );

		add_filter( 'query', $fail );

		( new Rsvp( $series, '20990112T190000' ) )->save( $this->user(), 'attending' );

		$this->assertSame( 0, $this->rsvp_count( $series ), 'The API kept nothing.' );

		$link->show( $series, '20990112T190000' );

		$created = $rsvp();
		$result  = Utility::invoke_hidden_method(
			Form::get_instance(),
			'handle_rsvp_creation',
			array( $created, array() )
		);

		$this->assertFalse( $result['success'] );
		$this->assertNull( get_comment( $created ), 'The JavaScript form kept nothing.' );

		$posted = $rsvp();

		try {
			Form::get_instance()->handle_rsvp_comment_post( $posted );
			$this->fail( 'The comment form should stop.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'could not be saved', $e->getMessage() );
		}

		remove_filter( 'query', $fail );

		$this->assertNull( get_comment( $posted ), 'The comment form kept nothing.' );
	}

	/**
	 * The comment form refuses a date the event doesn't have, rather than saving to the first.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::prepare_form_submission
	 *
	 * @return void
	 */
	public function test_form_refuses_an_unknown_date(): void {
		$series = $this->series();

		$this->set_post_params( array( Occurrence_Link::FORM_FIELD => '20990113T190000' ) );
		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'no longer on the schedule' );

		Occurrence_Link::get_instance()->prepare_form_submission( $series );
	}

	/**
	 * The RSVP form posted without JavaScript reads the status of its own date, so a canceled one is refused.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::prepare_form_submission
	 *
	 * @return void
	 */
	public function test_form_refuses_a_canceled_date(): void {
		$series = $this->series();

		Occurrence_Status::set(
			get_post( Date_Overrides::get_instance()->save( $series, '20990112T190000' ) ),
			'canceled'
		);
		$this->set_post_params( array( Occurrence_Link::FORM_FIELD => '20990112T190000' ) );
		Occurrence_Link::get_instance()->prepare_form_submission( $series );

		$this->assertTrue(
			( new Event_Status( $series ) )->is_canceled(),
			'The posted date is shown before the form checks the status.'
		);
	}

	/**
	 * A date sent for an event that has stopped repeating since the page loaded is refused, not saved to its one date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::prepare_form_submission
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::resolve
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::has_date
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::recurrence_id_arg
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::show_requested_date
	 *
	 * @return void
	 */
	public function test_stopped_series_refuses_its_dates(): void {
		$series = $this->series();

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array() ) );

		wp_set_current_user( $this->user() );

		list( $status ) = $this->dispatch(
			'POST',
			'rsvp',
			array(
				'post_id'       => $series,
				'status'        => 'attending',
				'recurrence_id' => '20990112T190000',
			)
		);

		$this->assertSame( 400, $status, 'The RSVP route.' );

		list( $status ) = $this->dispatch(
			'POST',
			'rsvp-form',
			array(
				'comment_post_ID'           => $series,
				'author'                    => 'Sam',
				'email'                     => 'sam@example.org',
				Occurrence_Link::FORM_FIELD => '20990112T190000',
			)
		);

		$this->assertSame( 400, $status, 'The form route.' );

		// A series that stops after a request's date passed validation, before its route runs.
		$racing = $this->series();
		$stop   = static function ( mixed $response ) use ( &$racing ): mixed {
			( new Event( $racing ) )->rules()->replace( array() );

			return $response;
		};

		add_filter( 'rest_request_before_callbacks', $stop );

		list( , $rsvp ) = $this->dispatch(
			'POST',
			'rsvp',
			array(
				'post_id'       => $racing,
				'status'        => 'attending',
				'recurrence_id' => '20990112T190000',
			)
		);

		$this->assertFalse( $rsvp['success'], 'The RSVP route, mid-request.' );

		$racing = $this->series();

		list( $status ) = $this->dispatch(
			'POST',
			'rsvp-form',
			array(
				'comment_post_ID'           => $racing,
				'author'                    => 'Sam',
				'email'                     => 'sam@example.org',
				Occurrence_Link::FORM_FIELD => '20990112T190000',
			)
		);

		remove_filter( 'rest_request_before_callbacks', $stop );

		$this->assertSame( 409, $status, 'The form route, mid-request.' );
		$this->assertSame( 0, $this->rsvp_count( $racing ), 'Nothing kept for its one date.' );

		// The comment form, posted without JavaScript.
		$this->set_post_params( array( Occurrence_Link::FORM_FIELD => '20990112T190000' ) );
		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'no longer on the schedule' );

		Occurrence_Link::get_instance()->prepare_form_submission( $series );
	}

	/**
	 * The RSVP response names the saved occurrence's start, only after a save for a date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::with_date_label
	 *
	 * @return void
	 */
	public function test_rsvp_response_names_the_date(): void {
		$series = $this->series();
		$saved  = array( 'success' => true );
		$api    = Rest_Api::get_instance();
		$label  = static fn( array $response, ?string $date ): array => Utility::invoke_hidden_method(
			$api,
			'with_date_label',
			array( $response, new Event( $series ), $series, $date )
		);
		$moved  = static fn( mixed $occurrence, int $post_id, string $key ): mixed => '20990112T190000' === $key
			? new Occurrence(
				$post_id,
				$key,
				new DateTimeImmutable( '2099-01-14 08:00', new DateTimeZone( 'UTC' ) ),
				new DateTimeImmutable( '2099-01-14 09:00', new DateTimeZone( 'UTC' ) )
			)
			: $occurrence;
		$date   = static fn(): string => 'F j, Y';
		$time   = static fn(): string => 'g:i a';

		add_filter( 'gatherpress_date_format', $date );
		add_filter( 'gatherpress_time_format', $time );

		$this->assertSame( 'January 12, 2099 7:00 pm', $label( $saved, '20990112T190000' )['date_label'] );

		// A moved occurrence keeps its key, so the label reads its start, not the key.
		add_filter( 'gatherpress_event_occurrence_by_key', $moved, 10, 3 );
		$this->assertSame( 'January 14, 2099 8:00 am', $label( $saved, '20990112T190000' )['date_label'], 'Moved.' );
		remove_filter( 'gatherpress_event_occurrence_by_key', $moved, 10 );

		$this->assertNull( $label( $saved, '20990113T190000' )['date_label'], 'No occurrence has the key.' );

		$none = static fn(): string => '';

		add_filter( 'gatherpress_date_format', $none, 20 );
		add_filter( 'gatherpress_time_format', $none, 20 );
		$this->assertNull( $label( $saved, '20990112T190000' )['date_label'], 'An empty label.' );
		remove_filter( 'gatherpress_date_format', $none, 20 );
		remove_filter( 'gatherpress_time_format', $none, 20 );
		$this->assertArrayNotHasKey( 'date_label', $label( $saved, null ), 'Not kept per date.' );
		$this->assertArrayNotHasKey(
			'date_label',
			$label( array( 'success' => false ), '20990112T190000' ),
			'Not saved.'
		);

		remove_filter( 'gatherpress_date_format', $date );
		remove_filter( 'gatherpress_time_format', $time );
	}

	/**
	 * A REST request's date doesn't outlive the request.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::show_requested_date
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::restore_shown_dates
	 *
	 * @return void
	 */
	public function test_rest_date_is_scoped_to_its_request(): void {
		$series  = $this->series();
		$api     = Rest_Api::get_instance();
		$link    = Occurrence_Link::get_instance();
		$request = new WP_REST_Request();

		$this->forget_shown_dates();
		$request->set_param( 'recurrence_id', '20990112T190000' );
		Utility::invoke_hidden_method( $api, 'show_requested_date', array( $series, $request ) );

		$this->assertSame( '20990112T190000', $link->resolve( $series ) );

		// Another request that ends meanwhile, such as one dispatched from a comment hook, leaves it.
		$api->restore_shown_dates( null, null, new WP_REST_Request() );

		$this->assertSame( '20990112T190000', $link->resolve( $series ), 'Only its own request puts it back.' );
		$this->assertSame( 'response', $api->restore_shown_dates( 'response', null, $request ) );
		$this->assertSame( '20990105T190000', $link->resolve( $series ), 'Back to the first date.' );

		// A date set before the request comes back.
		$link->show( $series, '20990119T190000' );
		Utility::invoke_hidden_method( $api, 'show_requested_date', array( $series, $request ) );
		$api->restore_shown_dates( null, null, $request );

		$this->assertSame( '20990119T190000', $link->resolve( $series ) );
		$this->forget_shown_dates();
	}

	/**
	 * How many RSVPs an event has, on every date.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return int The count.
	 */
	protected function rsvp_count( int $post_id ): int {
		global $wpdb;

		// Straight from the table, since comment queries leave RSVPs out. A removed RSVP is trashed.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting rows in a test.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE comment_post_ID = %d AND comment_type = %s AND comment_approved != %s',
				$wpdb->comments,
				$post_id,
				Rsvp::COMMENT_TYPE,
				'trash'
			)
		);
	}

	/**
	 * Through the API, a save whose date can't be recorded reports failure, and a retry saves one RSVP.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::update_rsvp
	 *
	 * @return void
	 */
	public function test_rest_reports_an_unlinked_save(): void {
		$series = $this->series();
		$table  = Occurrence_Link::table();
		$fail   = static fn( string $query ): string => str_starts_with( $query, 'REPLACE INTO `' . $table )
			? 'SELECT * FROM gatherpress_missing_table'
			: $query;
		$save   = static function () use ( $series ): array {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

			$request->set_param( 'post_id', $series );
			$request->set_param( 'status', 'attending' );
			$request->set_param( 'recurrence_id', '20990112T190000' );

			return rest_do_request( $request )->get_data();
		};

		wp_set_current_user( $this->user() );
		add_filter( 'query', $fail );

		$failed = $save();

		remove_filter( 'query', $fail );
		$this->forget_shown_dates();

		$this->assertFalse( $failed['success'], 'Not reported as saved.' );
		$this->assertSame( 0, $this->rsvp_count( $series ) );

		$retried = $save();

		$this->assertTrue( $retried['success'] );
		$this->assertSame( 'attending', $retried['status'] );
		$this->assertSame( 1, $this->rsvp_count( $series ), 'The retry saved one RSVP.' );
		$this->forget_shown_dates();

		// Removing it succeeds, though a removal returns no record.
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		$request->set_param( 'post_id', $series );
		$request->set_param( 'status', 'no_status' );
		$request->set_param( 'recurrence_id', '20990112T190000' );

		$removed = rest_do_request( $request )->get_data();

		$this->assertTrue( $removed['success'], 'A removal is reported as a success.' );
		$this->assertSame( 0, $this->rsvp_count( $series ) );
		$this->forget_shown_dates();
	}

	/**
	 * Imported rules that give two dates one ID can't take RSVPs to it, since they'd share a roster.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::has_date
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::is_ambiguous
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::show
	 * @covers \GatherPress\Core\Rsvp::has_date
	 * @covers \GatherPress\Core\Rsvp::responses
	 * @covers \GatherPress\Core\Rsvp\Storage::has_date
	 * @covers \GatherPress\Core\Rsvp\Storage::get
	 * @covers \GatherPress\Core\Rsvp\Storage::save
	 * @covers \GatherPress\Core\Rsvp\Storage::all
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::link_to_shown_date
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::update_rsvp
	 *
	 * @return void
	 */
	public function test_ambiguous_date_takes_no_rsvps(): void {
		$series = $this->series();
		$link   = Occurrence_Link::get_instance();
		$row    = static fn( string $timezone ): array => array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=WEEKLY',
			'times'     => array( '19:00' ),
			'timezone'  => $timezone,
			'duration'  => 60,
		);

		$this->assertTrue( $link->has_date( $series, '20990112T190000' ) );

		// RSVPs saved while the first date was unambiguous, one waiting, and a cache warmed for viewers.
		update_post_meta( $series, 'gatherpress_capacity', 1 );

		$attending = ( new Rsvp( $series ) )->save( $this->user(), 'attending' );
		$waiting   = ( new Rsvp( $series ) )->save( $this->user(), 'attending' );

		$this->assertSame( 'waiting_list', $waiting['status'] );

		wp_set_current_user( 0 );

		$this->assertSame( 2, ( new Rsvp( $series ) )->responses()['all']['count'], 'Cached for viewers.' );

		// An import writes the meta directly, past the check a save makes.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		delete_post_meta( $series, Rules::META_KEY );
		add_post_meta( $series, Rules::META_KEY, $row( 'UTC' ) );
		add_post_meta( $series, Rules::META_KEY, $row( 'Europe/Paris' ) );
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		$this->forget_shown_dates();

		$this->assertFalse( $link->has_date( $series, '20990112T190000' ), 'Two moments, one ID.' );
		$this->assertFalse( $link->show( $series, '20990112T190000' ) );
		$this->assertSame( '20990105T190000', $link->resolve( $series ), 'Nothing shown.' );

		// The first date, which a request without a date gets, is just as ambiguous.
		$user = $this->user();
		$rsvp = new Rsvp( $series );

		$this->assertFalse( $rsvp->has_date() );
		$this->assertSame( 'no_status', $rsvp->save( $user, 'attending' )['status'], 'Code is refused.' );
		$this->assertNull( $rsvp->get( $user ) );
		$this->assertSame( 0, $rsvp->responses()['all']['count'], 'Not even from the warmed cache.' );
		$this->assertSame( 2, $this->rsvp_count( $series ), 'Only the earlier two.' );

		// The waiting list isn't worked from a roster two dates share.
		update_post_meta( $series, 'gatherpress_capacity', 0 );
		( new Rsvp( $series ) )->check_waiting_list();

		$this->assertTrue( is_object_in_term( $waiting['comment_id'], Status::TAXONOMY, 'waiting_list' ) );
		$this->assertTrue( is_object_in_term( $attending['comment_id'], Status::TAXONOMY, 'attending' ) );

		// Neither form keeps an RSVP to it.
		$created = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$result  = Utility::invoke_hidden_method(
			Form::get_instance(),
			'handle_rsvp_creation',
			array( $created, array() )
		);

		$this->assertFalse( $result['success'] );
		$this->assertNull( get_comment( $created ) );

		$posted = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		try {
			Form::get_instance()->handle_rsvp_comment_post( $posted );
			$this->fail( 'The comment form should stop.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( get_comment( $posted ) );
		}

		wp_set_current_user( $user );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		$request->set_param( 'post_id', $series );
		$request->set_param( 'status', 'attending' );

		$refused = rest_do_request( $request )->get_data();

		$this->assertFalse( $refused['success'], 'A request without a date is refused.' );

		$request->set_param( 'status', 'no_status' );

		$this->assertFalse( rest_do_request( $request )->get_data()['success'], 'So is a removal.' );
		$this->assertSame( 2, $this->rsvp_count( $series ) );
	}

	/**
	 * Asking for a later date two moments share is refused, rather than answered for the first date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::resolve
	 *
	 * @return void
	 */
	public function test_ambiguous_later_date_is_not_replaced(): void {
		$series = $this->series();
		$user   = $this->user();

		( new Rsvp( $series ) )->save( $user, 'attending' );

		// From January 12, a Paris rule shares the UTC rule's IDs; the first date stays unambiguous.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta(
			$series,
			Rules::META_KEY,
			array(
				'starts_on' => '2099-01-12',
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'Europe/Paris',
				'duration'  => 60,
			)
		);
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		$this->forget_shown_dates();

		$later = new Rsvp( $series, '20990112T190000' );

		$this->assertTrue( ( new Rsvp( $series ) )->has_date(), 'The first date is fine.' );
		$this->assertSame( '20990112T190000', $later->recurrence_id(), 'Not swapped for the first date.' );
		$this->assertFalse( $later->has_date() );
		$this->assertNull( $later->get( $user ), "The first date's RSVP isn't read through it." );
		$this->assertSame( 'no_status', $later->save( $user, 'no_status' )['status'] );
		$this->assertSame( 'attending', ( new Rsvp( $series ) )->get( $user )['status'], 'Nor removed.' );
	}

	/**
	 * RSVPs stay with their occurrence when a schedule change gives it a new time, and old IDs still find it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::relink
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::current_id
	 *
	 * @return void
	 */
	public function test_rsvps_follow_their_occurrence(): void {
		$series = $this->series();
		$link   = Occurrence_Link::get_instance();
		$first  = $this->user();
		$second = $this->user();

		( new Rsvp( $series, '20990119T190000' ) )->save( $first, 'attending' );
		( new Rsvp( $series, '20990126T190000' ) )->save( $second, 'attending' );

		// Every date from January 19 moves to 18:00.
		( new Event( $series ) )->rules()->change_from(
			'2099-01-19',
			array(
				array(
					'starts_on' => '2099-01-19',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990119T180000' ) )->get( $first )['status'] );
		$this->assertSame( 'attending', ( new Rsvp( $series, '20990126T180000' ) )->get( $second )['status'] );
		$this->assertNull( ( new Rsvp( $series, '20990119T180000' ) )->get( $second ), 'Each kept apart.' );
		$this->assertSame( 1, ( new Rsvp( $series, '20990126T180000' ) )->responses()['attending']['count'] );

		// A page left open across the change still names the old ID.
		$this->assertSame( '20990119T180000', $link->current_id( $series, '20990119T190000' ) );
		$this->assertSame( '20990119T180000', $link->resolve( $series, '20990119T190000' ) );
		$this->assertTrue( $link->show( $series, '20990126T190000' ) );
		$this->assertSame( '20990126T180000', $link->resolve( $series ) );
		$this->assertSame( 'soon', $link->current_id( $series, 'soon' ), 'Never a date: unchanged.' );
		$this->forget_shown_dates();

		wp_set_current_user( $first );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		$request->set_param( 'post_id', $series );
		$request->set_param( 'status', 'not_attending' );
		$request->set_param( 'recurrence_id', '20990119T190000' );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'The old ID is accepted.' );
		$this->assertTrue( $response->get_data()['success'] );
		$this->forget_shown_dates();
		$this->assertSame( 'not_attending', ( new Rsvp( $series, '20990119T180000' ) )->get( $first )['status'] );
		$this->forget_shown_dates();
	}

	/**
	 * An RSVP's emails and magic link are for its own date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::with_date_of
	 * @covers \GatherPress\Core\Rsvp\Token::generate_url
	 * @covers \GatherPress\Core\Rsvp\Email::compose_confirmation_email
	 * @covers \GatherPress\Core\Rsvp\Email::confirmation_email
	 * @covers \GatherPress\Core\Event\Email::get_promoted_attendee
	 * @covers \GatherPress\Core\Event\Email::compose_promotion_email
	 *
	 * @covers \GatherPress\Core\Event\Email::promoted_date
	 *
	 * @return void
	 */
	public function test_emails_are_for_the_rsvps_date(): void {
		$series = $this->series();
		$later  = ( new Rsvp( $series, '20990112T190000' ) )->save( $this->user(), 'attending' );
		$first  = ( new Rsvp( $series, '20990105T190000' ) )->save( $this->user(), 'attending' );

		$this->forget_shown_dates();

		$url = ( new Token( $later['comment_id'] ) )->generate_token()->generate_url();

		$this->assertStringContainsString( '20990112T190000', $url, "The later date's page." );
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ), 'Put back.' );

		$confirmation = Utility::invoke_hidden_method(
			Email::get_instance(),
			'compose_confirmation_email',
			array( array(), array( 'comment_id' => $later['comment_id'] ) )
		);

		$this->assertStringContainsString( 'January 12, 2099', $confirmation['body'] );

		$payload  = array(
			'post_id'    => $series,
			'comment_id' => $later['comment_id'],
		);
		$email    = Event_Email::get_instance();
		$attendee = Utility::invoke_hidden_method( $email, 'get_promoted_attendee', array( $payload ) );
		$promoted = Utility::invoke_hidden_method(
			Event_Email::get_instance(),
			'compose_promotion_email',
			array( array(), $payload )
		);

		$this->assertSame( $later['comment_id'], $attendee[0]['comment_id'] ?? null, 'Found on its own date.' );
		$this->assertStringContainsString( 'January 12, 2099', $promoted['body'] );
		$this->assertStringNotContainsString(
			'20990112T190000',
			( new Token( $first['comment_id'] ) )->generate_token()->generate_url(),
			"The first date's RSVP keeps its own page."
		);
	}

	/**
	 * Date links need their table, hold while RSVPs are off, and count only RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::resolve
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::has_date
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::repeats
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::dates_with_rsvps
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_links_hold_their_dates(): void {
		global $wpdb;

		$series = $this->series();
		$link   = Occurrence_Link::get_instance();
		$user   = $this->user();

		( new Rsvp( $series, '20990112T190000' ) )->save( $user, 'attending' );

		// Without the table, a later date isn't taken for the first: every date is refused.
		delete_option( Occurrence_Link::SCHEMA_OPTION );
		set_transient( Occurrence_Link::INSTALL_FAILED_TRANSIENT, 1, MINUTE_IN_SECONDS );

		$this->assertSame( '20990112T190000', $link->resolve( $series, '20990112T190000' ) );
		$this->assertFalse( ( new Rsvp( $series, '20990112T190000' ) )->has_date() );
		$this->assertSame( 0, ( new Rsvp( $series ) )->save( $this->user(), 'attending' )['post_id'] );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-form' );

		$request->set_body_params(
			array(
				'comment_post_ID' => $series,
				'author'          => 'Sam',
				'email'           => 'sam@example.org',
			)
		);

		$this->assertSame( 409, rest_do_request( $request )->get_status(), 'The form is refused for its date.' );

		delete_transient( Occurrence_Link::INSTALL_FAILED_TRANSIENT );
		$link->maybe_install();

		// Turned off, RSVPs still move with their dates.
		remove_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );
		( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$dates = $link->dates_with_rsvps( $series );

		add_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );
		$this->forget_shown_dates();

		$this->assertContains( '20990112T200000', $dates );
		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T200000' ) )->get( $user )['status'] );

		// A comment that isn't an RSVP, linked to a later date, isn't one of its RSVPs.
		$other = ( new Event( $this->series() ) )->post->ID ?? 0;
		$note  = (int) $this->factory()->comment->create( array( 'comment_post_ID' => $other ) );

		$link->link( $note, $other, '20990119T190000' );

		$this->assertSame( array( '20990105T190000' ), $link->dates_with_rsvps( $other ) );
		$this->assertTrue( ( new Event( $other ) )->rules()->replace( array() ) );
	}

	/**
	 * An RSVP stays on a date still on the schedule past the dates a change compares, and moves with the last.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Date_Aliases::carry
	 * @covers \GatherPress\Core\Event\Date_Aliases::pair
	 * @covers \GatherPress\Core\Event\Date_Aliases::first_after
	 *
	 * @return void
	 */
	public function test_rsvp_stays_on_a_date_past_the_compared_dates(): void {
		$this->extend_index_horizon( 2101 );

		$daily  = array(
			'starts_on' => '2099-01-01',
			'rrule'     => 'FREQ=DAILY',
			'times'     => array( '19:00' ),
			'timezone'  => 'UTC',
			'duration'  => 60,
		);
		$series = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$rules  = ( new Event( $series ) )->rules();
		$user   = $this->user();

		$rules->replace( array( $daily ) );
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'publish',
			)
		);
		( new Rsvp( $series, '21010927T190000' ) )->save( $user, 'attending' );

		// The daily 19:00 stays, and a daily 20:00 starts September 26, 2101, so the new list fills sooner.
		$rules->replace(
			array(
				$daily,
				array(
					'starts_on' => '2101-09-26',
					'times'     => array( '20:00' ),
				) + $daily,
			)
		);
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $series, '21010927T190000' ) )->get( $user )['status'] );
		$this->assertNull( Date_Aliases::get_instance()->follow( $series, '21010927T190000' ) );

		// Another daily series moved to 20:00: its last date compared, September 27, 2101, takes its RSVP along.
		$moved = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $moved ) )->rules()->replace( array( $daily ) );
		wp_update_post(
			array(
				'ID'          => $moved,
				'post_status' => 'publish',
			)
		);
		( new Rsvp( $moved, '21010927T190000' ) )->save( $user, 'attending' );
		( new Event( $moved ) )->rules()->replace( array( array( 'times' => array( '20:00' ) ) + $daily ) );
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $moved, '21010927T200000' ) )->get( $user )['status'] );
	}

	/**
	 * A schedule change whose RSVPs can't follow their dates is undone, rules, aliases and links together.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Rules::in_transaction
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::__construct
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::run
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::in_open_transaction
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::end
	 * @covers \GatherPress\Core\Event\Schedule_Transaction::forget_undone
	 * @covers \GatherPress\Core\Event\Rules::written
	 * @covers \GatherPress\Core\Event\Date_Aliases::carry
	 * @covers \GatherPress\Core\Event\Date_Aliases::remember
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::relink
	 *
	 * @return void
	 */
	public function test_failed_carry_undoes_the_change(): void {
		global $wpdb;

		$series = $this->series();
		$user   = $this->user();
		$rules  = ( new Event( $series ) )->rules();
		$before = get_post_meta( $series, Rules::META_KEY, false );
		$change = static fn(): mixed => ( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$undone = function () use ( $series, $before, $user ): void {
			wp_cache_delete( $series, 'post_meta' );
			$this->forget_shown_dates();

			$this->assertSame( $before, get_post_meta( $series, Rules::META_KEY, false ), 'The rules are back.' );
			$this->assertNull( Date_Aliases::get_instance()->follow( $series, '20990112T190000' ), 'No alias.' );
			$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T190000' ) )->get( $user )['status'] );
		};

		( new Rsvp( $series, '20990112T190000' ) )->save( $user, 'attending' );

		// A listener that can't follow.
		$fail = static fn(): bool => false;

		add_filter( 'gatherpress_event_dates_carried', $fail, 20 );
		$refused = $change();
		remove_filter( 'gatherpress_event_dates_carried', $fail, 20 );

		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
		$undone();

		// A move of the links that fails in the database, in a request with a transaction of its own. Outside
		// a transaction the probe's rollback fails; its own transaction is a savepoint here, inside the test's.
		$own        = static fn( string $query ): string => match ( $query ) {
			'ROLLBACK TO SAVEPOINT gatherpress_probe' => 'ROLLBACK TO SAVEPOINT gatherpress_missing',
			'START TRANSACTION' => 'SAVEPOINT gatherpress_own',
			'COMMIT' => 'RELEASE SAVEPOINT gatherpress_own',
			'ROLLBACK' => 'ROLLBACK TO SAVEPOINT gatherpress_own',
			default => str_contains( $query, 'SET recurrence_id = CASE' ) ? 'NOT SQL' : $query,
		};
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $own );
		$failed = $change();
		remove_filter( 'query', $own );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 'gatherpress_rules_not_carried', $failed->get_error_code() );
		$undone();

		// A probe that can't tell whether a transaction is open, a transaction that can't begin, or one whose end
		// can't be confirmed keeps nothing, and never starts a transaction that would commit the caller's.
		$started = false;
		$seen    = static function ( string $query ) use ( &$started ): string {
			$started = $started || 'START TRANSACTION' === $query;

			return $query;
		};

		add_filter( 'query', $seen );

		foreach (
			array(
				'SAVEPOINT gatherpress_probe'             => 'NOT SQL',
				'ROLLBACK TO SAVEPOINT gatherpress_probe' => 'NOT SQL',
				'RELEASE SAVEPOINT gatherpress_probe'     => 'NOT SQL',
				'SAVEPOINT `gatherpress_rules_0`'         => 'NOT SQL',
				'RELEASE SAVEPOINT `gatherpress_rules_0`' => 'NOT SQL',
			) as $statement => $replacement
		) {
			$break      = static fn( string $query ): string => $statement === $query ? $replacement : $query;
			$suppressed = $wpdb->suppress_errors( true );

			add_filter( 'query', $break );
			$broken = $change();
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );

			$this->assertSame( 'gatherpress_rules_not_saved', $broken->get_error_code(), $statement );
			$undone();
		}

		remove_filter( 'query', $seen );
		$this->assertFalse( $started, 'No transaction started inside the open one.' );

		// Its own transaction, when it can't begin or commit, and a write that can't be undone.
		$own_broken = static fn( string $query ): string => match ( $query ) {
			'ROLLBACK TO SAVEPOINT gatherpress_probe' => 'ROLLBACK TO SAVEPOINT gatherpress_missing',
			'START TRANSACTION' => 'NOT SQL',
			'ROLLBACK' => 'SELECT 1',
			default => $query,
		};
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $own_broken );
		$this->assertSame( 'gatherpress_rules_not_saved', $change()->get_error_code(), 'No transaction.' );
		remove_filter( 'query', $own_broken );

		$no_commit = static fn( string $query ): string => match ( $query ) {
			'ROLLBACK TO SAVEPOINT gatherpress_probe' => 'ROLLBACK TO SAVEPOINT gatherpress_missing',
			'COMMIT' => 'NOT SQL',
			'START TRANSACTION' => 'SAVEPOINT gatherpress_own',
			'ROLLBACK' => 'ROLLBACK TO SAVEPOINT gatherpress_own',
			default => $query,
		};

		add_filter( 'query', $no_commit );
		$this->assertSame( 'gatherpress_rules_not_saved', $change()->get_error_code(), 'No commit.' );
		remove_filter( 'query', $no_commit );
		$wpdb->suppress_errors( $suppressed );
		$undone();

		// Inside a caller's transaction, a savepoint of its own: the caller's isn't committed, and can still undo it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- The caller's own transaction.
		$wpdb->query( 'SAVEPOINT gatherpress_caller' );
		$this->assertTrue( $change() );
		$this->assertNotFalse( $wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_caller' ), 'Still open.' );
		$undone();

		// A failed write whose undo fails too is refused, not reported as its own failure.
		$fail       = static fn(): bool => false;
		$no_undo    = static fn( string $query ): string => 'ROLLBACK TO SAVEPOINT `gatherpress_rules_0`' === $query
			? 'NOT SQL'
			: $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'gatherpress_event_dates_carried', $fail, 20 );
		add_filter( 'query', $no_undo );
		$this->assertSame( 'gatherpress_rules_not_saved', $change()->get_error_code(), 'No undo.' );
		remove_filter( 'query', $no_undo );
		remove_filter( 'gatherpress_event_dates_carried', $fail, 20 );
		$wpdb->suppress_errors( $suppressed );
		$wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_caller' );
		// phpcs:enable

		// A listener that returns nothing doesn't undo the write.
		$nothing = static function (): void {};

		add_filter( 'gatherpress_event_rules_written', $nothing, 20 );
		$this->assertTrue( $change(), 'Nothing returned.' );
		remove_filter( 'gatherpress_event_rules_written', $nothing, 20 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The caller's own transaction.
		$wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_caller' );
		$undone();

		// A listener that writes the rules again gets a savepoint of its own, so both writes are kept.
		$inner = null;
		$again = static function ( mixed $done, int $id ) use ( &$inner ): mixed {
			// Once: the inner write runs this listener too.
			if ( null === $inner ) {
				$inner = false;
				$inner = ( new Event( $id ) )->rules()->change_from(
					'2099-01-26',
					array(
						array(
							'starts_on' => '2099-01-26',
							'rrule'     => 'FREQ=WEEKLY',
							'times'     => array( '21:00' ),
							'timezone'  => 'UTC',
							'duration'  => 60,
						),
					)
				);
			}

			return $done;
		};

		add_filter( 'gatherpress_event_rules_written', $again, 20, 2 );
		$this->assertTrue( $change(), 'The outer write.' );
		remove_filter( 'gatherpress_event_rules_written', $again, 20 );

		$this->assertTrue( $inner, 'The inner write.' );
		$this->assertNotNull( ( new Event( $series ) )->occurrences()->find( '20990126T210000' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The caller's own transaction.
		$wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_caller' );
		$undone();

		// Aliases that can't be saved undo the write.
		$no_alias = static fn( mixed $check, int $id, string $key ): mixed => Date_Aliases::META_KEY === $key
			? false
			: $check;

		add_filter( 'update_post_metadata', $no_alias, 10, 3 );
		add_filter( 'add_post_metadata', $no_alias, 10, 3 );
		$this->assertSame( 'gatherpress_rules_not_carried', $change()->get_error_code(), 'No aliases.' );
		remove_filter( 'add_post_metadata', $no_alias, 10 );
		remove_filter( 'update_post_metadata', $no_alias, 10 );
		$undone();

		// An earlier listener's refusal, and a write that failed, are passed on as they are.
		$this->assertFalse( Date_Aliases::get_instance()->carry( false, $series, array(), null ) );
		$this->assertSame(
			'gatherpress_rules_too_many',
			Utility::invoke_hidden_method(
				$rules,
				'written',
				array( array(), null, new WP_Error( 'gatherpress_rules_too_many' ) )
			)->get_error_code()
		);

		// A reason a listener gives is passed on, and a change that follows is kept.
		$reason = static fn(): WP_Error => new WP_Error( 'busy', 'Busy.' );

		add_filter( 'gatherpress_event_dates_carried', $reason, 20 );
		$this->assertSame( 'busy', $change()->get_error_code() );
		remove_filter( 'gatherpress_event_dates_carried', $reason, 20 );

		$this->assertTrue( $change() );
		$this->forget_shown_dates();
		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T200000' ) )->get( $user )['status'] );
		$this->assertNotSame( $before, $rules->all() );
	}

	/**
	 * Run code while holding the locks a save takes: for a date, the schedule's lock and then the RSVP lock.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::locked
	 *
	 * @return void
	 */
	public function test_locked_holds_the_locks_a_save_takes(): void {
		$series = $this->series();
		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$held   = static function ( int $post_id ): array {
			$locks = ( new ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' );

			return array(
				'rules' => isset( $locks[ ( new Lock( $post_id, 'rules' ) )->name ] ),
				'rsvp'  => isset( $locks[ ( new Lock( $post_id ) )->name ] ),
			);
		};

		$this->assertSame(
			array(
				'rules' => true,
				'rsvp'  => true,
			),
			( new Rsvp( $series, '20990112T190000' ) )->locked( static fn(): array => $held( $series ) ),
			'A date holds the schedule lock and the RSVP lock.'
		);
		$this->assertSame(
			array(
				'rules' => false,
				'rsvp'  => true,
			),
			( new Rsvp( $single ) )->locked( static fn(): array => $held( $single ) ),
			'An event not kept per date holds the RSVP lock.'
		);

		$refuse = static fn( string $query ): string => str_contains( $query, 'GET_LOCK(' ) ? 'SELECT 0' : $query;
		$ran    = false;

		add_filter( 'query', $refuse );
		$result = ( new Rsvp( $single ) )->locked(
			static function () use ( &$ran ): bool {
				$ran = true;

				return true;
			}
		);
		remove_filter( 'query', $refuse );

		$this->assertNull( $result, 'A lock not granted gives null.' );
		$this->assertFalse( $ran, 'Without the lock the code does not run.' );
	}

	/**
	 * For a date a schedule change moved before the lock, the code is handed the RSVPs of the date it moved to.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::locked
	 *
	 * @return void
	 */
	public function test_locked_hands_over_the_date_a_change_moved(): void {
		$series = $this->series();
		$rsvp   = new Rsvp( $series, '20990112T190000' );

		( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertSame(
			'20990112T200000',
			$rsvp->locked( static fn( Rsvp $current ): ?string => $current->recurrence_id() ),
			'The code works with the date as the change left it.'
		);

		$single = new Rsvp( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$this->assertSame(
			$single,
			$single->locked( static fn( Rsvp $current ): Rsvp => $current ),
			'An event not kept per date hands over its own RSVPs.'
		);
	}

	/**
	 * For a date, a lock not granted runs nothing and leaves no lock held, whichever of the two it is.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::locked
	 *
	 * @return void
	 */
	public function test_locked_date_runs_nothing_without_both_locks(): void {
		$series = $this->series();

		foreach ( array( 'rules', 'rsvp' ) as $scope ) {
			$name   = ( new Lock( $series, $scope ) )->name;
			$query  = "GET_LOCK( '{$name}'";
			$refuse = static fn( string $sql ): string => str_contains( $sql, $query ) ? 'SELECT 0' : $sql;
			$ran    = false;

			add_filter( 'query', $refuse );

			try {
				$result = ( new Rsvp( $series, '20990112T190000' ) )->locked(
					static function () use ( &$ran ): bool {
						$ran = true;

						return true;
					}
				);
			} finally {
				remove_filter( 'query', $refuse );
			}

			$this->assertNull( $result, sprintf( 'Without the %s lock, locked() gives null.', $scope ) );
			$this->assertFalse( $ran, sprintf( 'Without the %s lock, nothing runs.', $scope ) );
			$this->assertSame(
				array(),
				( new ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' ),
				sprintf( 'Without the %s lock, no lock is left held.', $scope )
			);
		}
	}

	/**
	 * A dated RSVP waits out a schedule change, then saves to its date as the change left it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::process
	 *
	 * @return void
	 */
	public function test_rsvp_waits_for_the_schedule(): void {
		$series = $this->series();
		$user   = $this->user();
		$rsvp   = new Rsvp( $series, '20990112T190000' );
		$held   = null;
		$watch  = static function () use ( &$held, $series ): void {
			$locks = ( new ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' );
			$held  = isset( $locks[ ( new Lock( $series, 'rules' ) )->name ] );
		};

		// The schedule moves the date to 20:00 after the RSVP was started for 19:00.
		( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		add_action( 'wp_insert_comment', $watch );
		$saved = $rsvp->save( $user, 'attending' );
		remove_action( 'wp_insert_comment', $watch );
		$this->forget_shown_dates();

		$this->assertSame( 'attending', $saved['status'] );
		$this->assertTrue( $held, "Saved while holding the schedule's lock." );
		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T200000' ) )->get( $user )['status'] );
		// A date checked before the series stopped is checked again under the lock, not taken as still there.
		$stopped = $this->series();
		$stale   = new Rsvp( $stopped, '20990112T190000' );

		$this->assertTrue( $stale->has_date() );
		$this->assertTrue( ( new Event( $stopped ) )->rules()->replace( array() ) );
		$this->assertSame( 0, $stale->save( $this->user(), 'attending' )['post_id'], 'Not for the one date left.' );
	}

	/**
	 * An RSVP saved in a request whose cache predates a schedule change, and a form's RSVP, follow the change.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp::process
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::link_to_shown_date
	 *
	 * @return void
	 */
	public function test_rsvps_read_the_schedule_fresh(): void {
		$series = $this->series();
		$link   = Occurrence_Link::get_instance();
		$move   = static fn(): mixed => ( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		// This request read the schedule before another changed it.
		get_post_meta( $series );
		$stale = wp_cache_get( $series, 'post_meta' );
		$user  = $this->user();
		$rsvp  = new Rsvp( $series, '20990112T190000' );

		$this->assertTrue( $move() );
		wp_cache_set( $series, $stale, 'post_meta' );

		$rsvp->save( $user, 'attending' );
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T200000' ) )->get( $user )['status'] );

		// A form shows a date, the schedule moves it, then the form's RSVP links: to the date as moved.
		$this->assertTrue( $link->show( $series, '20990119T200000' ) );
		( new Event( $series ) )->rules()->change_from(
			'2099-01-19',
			array(
				array(
					'starts_on' => '2099-01-19',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '21:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$held    = null;
		$comment = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$watch   = static function ( string $query ) use ( &$held, $series ): string {
			if ( str_starts_with( $query, 'REPLACE INTO' ) ) {
				$locks = ( new ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' );
				$held  = isset( $locks[ ( new Lock( $series, 'rules' ) )->name ] );
			}

			return $query;
		};

		add_filter( 'query', $watch );
		$linked = $link->link_to_shown_date( $comment );
		remove_filter( 'query', $watch );
		$this->forget_shown_dates();

		$this->assertTrue( $linked );
		$this->assertTrue( $held, "Linked while holding the schedule's lock." );
		$this->assertSame( '20990119T210000', $link->date_of( $comment ) );
		// A form shows a later date, and the event stops repeating before the form's RSVP links: it's refused.
		$stopped = $this->series();
		$late    = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $stopped,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->assertTrue( $link->show( $stopped, '20990112T190000' ) );
		$this->assertTrue( ( new Event( $stopped ) )->rules()->replace( array() ) );
		$this->assertFalse( $link->link_to_shown_date( $late ), 'Not kept as the one date left.' );
		$this->forget_shown_dates();
	}

	/**
	 * A series that stops repeating drops its rows, so its RSVPs stay the one date's when it repeats again.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::unlink_event
	 *
	 * @return void
	 */
	public function test_stopping_drops_the_rows(): void {
		$series = $this->series();
		$user   = $this->user();
		$rules  = ( new Event( $series ) )->rules();

		( new Rsvp( $series, '20990105T190000' ) )->save( $user, 'attending' );

		$this->assertSame( 1, $this->link_count( $series ) );
		$this->assertTrue( $rules->replace( array() ) );
		$this->assertSame( 0, $this->link_count( $series ), 'No rows without rules.' );

		// It repeats again, at 20:00.
		$rules->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990105T200000' ) )->get( $user )['status'] );
		$this->assertTrue( $rules->replace( array() ), 'Still free to stop again.' );
	}

	/**
	 * An event taken back to draft keeps its RSVPs on their dates through a schedule change, without aliases.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Date_Aliases::carry
	 *
	 * @return void
	 */
	public function test_draft_change_carries_rsvps(): void {
		$series = $this->series();
		$user   = $this->user();

		( new Rsvp( $series, '20990112T190000' ) )->save( $user, 'attending' );
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'draft',
			)
		);
		( new Event( $series ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$this->forget_shown_dates();

		$this->assertSame( 'attending', ( new Rsvp( $series, '20990112T200000' ) )->get( $user )['status'] );
		$this->assertNull( Date_Aliases::get_instance()->follow( $series, '20990112T190000' ), 'No draft alias.' );
	}

	/**
	 * RSVPs from before an event repeated belong to its first date, and stay with it when the first date changes.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::pin_unlinked
	 *
	 * @return void
	 */
	public function test_unlinked_rsvps_follow_the_first_date(): void {
		$series = $this->series();
		$link   = Occurrence_Link::get_instance();
		$legacy = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $series,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->assertSame( '20990105T190000', $link->date_of( $legacy ), 'No row: the first date.' );

		// The schedule, not yet started, is replaced by one a week earlier at 18:00.
		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2098-12-29',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertNotSame( '20990105T190000', $link->first_date( $series ) );
		$this->assertSame(
			Date_Aliases::get_instance()->follow( $series, '20990105T190000' ),
			$link->date_of( $legacy ),
			'Bound to its occurrence, which carried over, not to the new first date.'
		);

		// Nothing to do for an event not kept per date.
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$link->carry( true, $one_off, array( '20990105T190000' => '20990106T190000' ), '20990105T190000' );
		$this->assertSame( 0, $this->link_count( $one_off ) );
	}

	/**
	 * The status HTML for a later date shows that date's RSVPs, not the first date's.
	 *
	 * One person answers the two dates differently, and another answers only
	 * the later one, so each date's HTML has to keep its own statuses, and
	 * neither date's attendees may leak into the other date's HTML.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::rsvp_status_html
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::show_requested_date
	 * @covers \GatherPress\Core\Blocks\Rsvp_Template::sign_template
	 * @covers \GatherPress\Core\Blocks\Rsvp_Template::verify_template
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_for_a_later_date(): void {
		$series = $this->series();
		$first  = $this->user();
		$later  = $this->user();

		$first_date = ( new Rsvp( $series, '20990105T190000' ) )->save( $first, 'attending' );
		$later_date = ( new Rsvp( $series, '20990112T190000' ) )->save( $first, 'not_attending' );
		$only_later = ( new Rsvp( $series, '20990112T190000' ) )->save( $later, 'attending' );

		wp_set_comment_status( $first_date['comment_id'], 'approve' );
		wp_set_comment_status( $later_date['comment_id'], 'approve' );
		wp_set_comment_status( $only_later['comment_id'], 'approve' );

		$block_data = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);
		$status_for = static function ( string $date, string $status ) use ( $series, $block_data ): array {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
			$request->set_param( 'post_id', $series );
			$request->set_param( 'status', $status );
			$request->set_param( 'block_data', $block_data );
			$request->set_param( 'block_signature', Rsvp_Template::sign_template( $block_data, $series ) );
			$request->set_param( 'recurrence_id', $date );
			$request->set_param( 'limit_enabled', false );
			$request->set_param( 'limit', 10 );

			$response = rest_do_request( $request );

			return array( $response->get_status(), $response->get_data() );
		};

		wp_set_current_user( $first );

		// The later date's attending list holds only the person who attends it.
		list( $code, $attending ) = $status_for( '20990112T190000', 'attending' );

		$this->assertSame( 200, $code );
		$this->assertTrue( $attending['success'] );
		$this->assertSame( 1, $attending['responses']['attending']['count'] );
		$this->assertStringContainsString(
			sprintf( 'data-id="%s"', Rsvp_Template::get_row_id( $only_later['comment_id'] ) ),
			$attending['content'],
			'Failed to assert the later date\'s attendee is in its HTML.'
		);
		$this->assertStringNotContainsString(
			sprintf( 'data-id="%s"', Rsvp_Template::get_row_id( $first_date['comment_id'] ) ),
			$attending['content'],
			'Failed to assert the first date\'s attendee does not leak into the later date.'
		);

		$this->forget_shown_dates();

		// The same person's other answer belongs to the later date alone.
		list( $code, $not_attending ) = $status_for( '20990112T190000', 'not_attending' );

		$this->assertSame( 200, $code );
		$this->assertSame( 1, $not_attending['responses']['not_attending']['count'] );
		$this->assertStringContainsString(
			sprintf( 'data-id="%s"', Rsvp_Template::get_row_id( $later_date['comment_id'] ) ),
			$not_attending['content'],
			'Failed to assert the later date\'s own answer is in its HTML.'
		);

		$this->forget_shown_dates();

		// And the first date still shows its own list.
		list( $code, $first_list ) = $status_for( '20990105T190000', 'attending' );

		$this->assertSame( 200, $code );
		$this->assertSame( 1, $first_list['responses']['attending']['count'] );
		$this->assertStringContainsString(
			sprintf( 'data-id="%s"', Rsvp_Template::get_row_id( $first_date['comment_id'] ) ),
			$first_list['content'],
			'Failed to assert the first date\'s attendee is in its HTML.'
		);
		$this->assertStringNotContainsString(
			sprintf( 'data-id="%s"', Rsvp_Template::get_row_id( $only_later['comment_id'] ) ),
			$first_list['content'],
			'Failed to assert the later date\'s attendee does not leak into the first date.'
		);
	}

	/**
	 * Rendering the RSVP block for a later date carries that date in both of its outputs.
	 *
	 * The Interactivity context names it as recurrenceId, and the form that
	 * works without JavaScript carries it as a hidden recurrence_id field. A
	 * one-off event emits neither.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp::transform_block_content
	 * @covers \GatherPress\Core\Blocks\Rsvp::submit_rsvp_without_javascript
	 * @covers \GatherPress\Core\Blocks\Rsvp::get_rsvp_form
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::context
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::show
	 *
	 * @return void
	 */
	public function test_rsvp_block_render_carries_the_shown_date(): void {
		$series  = $this->series();
		$one_off = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$render  = static function ( int $post_id ): string {
			$block   = array(
				'blockName'   => Rsvp_Block::BLOCK_NAME,
				'attrs'       => array( 'postId' => $post_id ),
				'innerBlocks' => array(),
			);
			$content = sprintf( '<div class="wp-block-gatherpress-rsvp" data-post-id="%d"></div>', $post_id );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, not a GatherPress one.
			return apply_filters( 'render_block_' . Rsvp_Block::BLOCK_NAME, $content, $block );
		};

		wp_set_current_user( $this->user() );
		Rsvp_Block::get_instance();
		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );

		$this->go_to( get_permalink( $series ) );
		$html = $render( $series );
		$tag  = new WP_HTML_Tag_Processor( $html );

		$this->assertTrue( $tag->next_tag() );

		$context = json_decode( (string) $tag->get_attribute( 'data-wp-context' ), true );

		$this->assertSame( $series, $context['postId'] ?? null );
		$this->assertSame(
			'20990112T190000',
			$context['recurrenceId'] ?? null,
			'Failed to assert the context names the shown date.'
		);
		$this->assertStringContainsString(
			'<input type="hidden" name="recurrence_id" value="20990112T190000">',
			$html,
			'Failed to assert the no-JavaScript form carries the shown date.'
		);

		$this->forget_shown_dates();
		$this->go_to( get_permalink( $one_off ) );

		$one_off_html = $render( $one_off );
		$one_off_tag  = new WP_HTML_Tag_Processor( $one_off_html );

		$this->assertTrue( $one_off_tag->next_tag() );

		$one_off_context = json_decode( (string) $one_off_tag->get_attribute( 'data-wp-context' ), true );

		$this->assertSame( $one_off, $one_off_context['postId'] ?? null );
		$this->assertArrayNotHasKey(
			'recurrenceId',
			$one_off_context ?? array(),
			'Failed to assert a one-off event names no date.'
		);
		$this->assertStringNotContainsString(
			'name="recurrence_id"',
			$one_off_html,
			'Failed to assert a one-off event emits no date field.'
		);
	}

	/**
	 * An RSVP Form block's markup, with one text field per name.
	 *
	 * @since TBD
	 *
	 * @param array<string, bool> $fields Whether each field is required, keyed by field name.
	 *
	 * @return string The block markup.
	 */
	protected function rsvp_form_markup( array $fields ): string {
		$markup = '';

		foreach ( $fields as $name => $required ) {
			$attrs   = array(
				'fieldName' => $name,
				'fieldType' => 'text',
				'label'     => ucfirst( $name ),
				'required'  => $required,
			);
			$markup .= sprintf(
				'<!-- wp:gatherpress/form-field %s -->' . "\n" .
				'<div class="wp-block-gatherpress-form-field"></div>' . "\n" .
				'<!-- /wp:gatherpress/form-field -->',
				wp_json_encode( $attrs )
			);
		}

		return '<!-- wp:gatherpress/rsvp-form -->' . "\n" .
			'<div class="wp-block-gatherpress-rsvp-form">' . $markup . '</div>' . "\n" .
			'<!-- /wp:gatherpress/rsvp-form -->';
	}

	/**
	 * A paragraph block's markup.
	 *
	 * @since TBD
	 *
	 * @param string $text The paragraph's text.
	 *
	 * @return string The block markup.
	 */
	protected function paragraph_markup( string $text ): string {
		return '<!-- wp:paragraph -->' . "\n" . '<p>' . $text . '</p>' . "\n" . '<!-- /wp:paragraph -->';
	}

	/**
	 * Set a post's content as an editor saving it does, so its RSVP Form schemas are stored.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The post ID: an event, or a date's override.
	 * @param string $content The content.
	 *
	 * @return void
	 */
	protected function save_content( int $post_id, string $content ): void {
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $content ),
			)
		);
	}

	/**
	 * The schema IDs the RSVP Forms in some content render, in order, for an event's shown date.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $content The content the forms come from: the content shown for the date.
	 *
	 * @return string[] The rendered schema IDs.
	 */
	protected function rendered_schema_ids( int $post_id, string $content ): array {
		$ids   = array();
		$forms = static function ( array $blocks ) use ( &$forms ): array {
			$found = array();

			foreach ( $blocks as $block ) {
				if ( Rsvp_Form::BLOCK_NAME === $block['blockName'] ) {
					$found[] = $block;
				}

				$found = array_merge( $found, $forms( $block['innerBlocks'] ?? array() ) );
			}

			return $found;
		};

		foreach ( $forms( parse_blocks( $content ) ) as $block ) {
			$block['attrs']['postId'] = $post_id;
			$html                     = Rsvp_Form::get_instance()->transform_block_content(
				'<div class="wp-block-gatherpress-rsvp-form"></div>',
				$block
			);

			preg_match( '/name="gatherpress_rsvp_form_schema_id" value="([^"]*)"/', $html, $matches );

			$ids[] = $matches[1] ?? '';
		}

		Utility::set_and_get_hidden_property( Rsvp_Form::get_instance(), 'form_ids', array() );

		return $ids;
	}

	/**
	 * A date with its own content takes RSVPs from the forms in its content, wherever they sit.
	 *
	 * Its forms render schema IDs from the date's content, and those IDs name
	 * the schemas stored for that content, so a filled form passes and an
	 * empty required field gets its own message. Other dates keep the event's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::transform_block_content
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_form_schema_id
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::content
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::schemas
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_schema_fields
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_date_content_forms_take_rsvps(): void {
		$series = $this->series();
		$event  = $this->rsvp_form_markup( array( 'dietary' => true ) );
		$own    = $this->paragraph_markup( 'Bring a friend.' ) . "\n\n" .
			$this->rsvp_form_markup( array( 'dietary' => true ) ) . "\n\n" .
			'<!-- wp:group -->' . "\n" . '<div class="wp-block-group">' .
			$this->rsvp_form_markup( array( 'shirt' => true ) ) .
			'</div>' . "\n" . '<!-- /wp:group -->';
		$form   = Rsvp_Form::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_content( $series, $event );

		$override_id = (int) Date_Overrides::get_instance()->save( $series, '20990112T190000' );

		$this->save_content( $override_id, $own );
		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );

		// The blank lines between blocks parse as blocks too, so the paragraph is 0 and the form 2.
		$this->assertSame(
			array( 'form_2', '4_form_0' ),
			$this->rendered_schema_ids( $series, $own ),
			'Failed to assert the date\'s forms render IDs from the date\'s content.'
		);
		$this->assertSame( array(), $form->validate_custom_fields( $series, 'form_2', array( 'dietary' => 'None' ) ) );
		$this->assertSame(
			array( 'dietary' => 'Dietary is required.' ),
			$form->validate_custom_fields( $series, 'form_2', array( 'dietary' => '' ) ),
			'Failed to assert an empty required field gets its own message on the date.'
		);
		$this->assertSame( array(), $form->validate_custom_fields( $series, '4_form_0', array( 'shirt' => 'L' ) ) );
		$this->assertSame(
			array( 'shirt' => 'Shirt is required.' ),
			$form->validate_custom_fields( $series, '4_form_0', array() ),
			'Failed to assert the nested form checks its own field.'
		);

		// A date without its own content shows the event's form.
		$this->forget_shown_dates();
		Occurrence_Link::get_instance()->show( $series, '20990119T190000' );

		$this->assertSame( array( 'form_0' ), $this->rendered_schema_ids( $series, $event ) );
		$this->assertSame( array(), $form->validate_custom_fields( $series, 'form_0', array( 'dietary' => 'None' ) ) );
		$this->assertSame(
			array( 'dietary' => 'Dietary is required.' ),
			$form->validate_custom_fields( $series, 'form_0', array() )
		);
	}

	/**
	 * A date that follows its event's content again reads the event's schemas, not the ones its own content had.
	 *
	 * Saving the date with no content of its own leaves the schemas stored
	 * for its old content behind, and they are keyed by the old content's
	 * block positions.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_form_schema_id
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::content
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::schemas
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_schema_fields
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_date_following_its_event_reads_the_event_schemas(): void {
		$series  = $this->series();
		$event   = $this->rsvp_form_markup( array( 'dietary' => true ) );
		$form    = Rsvp_Form::get_instance();
		$current = Current_Occurrence::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_content( $series, $event );

		$override_id = (int) Date_Overrides::get_instance()->save( $series, '20990112T190000' );

		$this->save_content(
			$override_id,
			$this->paragraph_markup( 'Bring a friend.' ) . "\n\n" . $this->rsvp_form_markup( array( 'shirt' => true ) )
		);
		$this->save_content( $override_id, '' );

		$this->assertArrayHasKey(
			'form_2',
			(array) get_post_meta( $override_id, 'gatherpress_rsvp_form_schemas', true ),
			'The date keeps the schemas of the content it had.'
		);

		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );
		$shown = $current->get( $series );

		$this->assertSame( array( 'form_0' ), $this->rendered_schema_ids( $series, $event ) );
		$this->assertSame( array( 'dietary' ), array_keys( $form->get_schema_fields( $series, 'form_0' ) ) );
		$this->assertSame( array(), $form->validate_custom_fields( $series, 'form_0', array( 'dietary' => 'None' ) ) );
		$this->assertSame(
			array( 'dietary' => 'Dietary is required.' ),
			$form->validate_custom_fields( $series, 'form_0', array( 'shirt' => 'L' ) )
		);
		$this->assertSame( $shown, $current->get( $series ), 'Failed to assert the shown date is put back.' );
	}

	/**
	 * A date whose own content has no RSVP Form leaves a form from its event's content working.
	 *
	 * Such as a page loaded before the date had content of its own: the date
	 * stores no schemas, so the event's are read, as before.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::schemas
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_date_content_without_a_form_reads_the_event_schemas(): void {
		$series = $this->series();
		$form   = Rsvp_Form::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_content( $series, $this->rsvp_form_markup( array( 'dietary' => true ) ) );

		$override_id = (int) Date_Overrides::get_instance()->save( $series, '20990112T190000' );

		$this->save_content( $override_id, $this->paragraph_markup( 'No form on this date.' ) );
		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );

		$this->assertSame( array(), $this->rendered_schema_ids( $series, get_post( $override_id )->post_content ) );
		$this->assertSame( array(), $form->validate_custom_fields( $series, 'form_0', array( 'dietary' => 'None' ) ) );
		$this->assertSame(
			array( 'dietary' => 'Dietary is required.' ),
			$form->validate_custom_fields( $series, 'form_0', array() )
		);
	}

	/**
	 * A date whose own forms have no custom fields asks for none of its event's.
	 *
	 * Such forms store no schemas, so reading through to the event's would
	 * ask for the event's fields, or refuse a form ID the event doesn't have.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form\Schema_Source::schemas
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_schema_fields
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::validate_custom_fields
	 *
	 * @return void
	 */
	public function test_date_form_without_custom_fields_asks_for_none(): void {
		$series = $this->series();
		$form   = Rsvp_Form::get_instance();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_content( $series, $this->rsvp_form_markup( array( 'dietary' => true ) ) );

		$first  = (int) Date_Overrides::get_instance()->save( $series, '20990112T190000' );
		$second = (int) Date_Overrides::get_instance()->save( $series, '20990119T190000' );

		// The form at the same place as the event's, and after a paragraph.
		$this->save_content( $first, $this->rsvp_form_markup( array() ) );
		$this->save_content(
			$second,
			$this->paragraph_markup( 'Just say you are coming.' ) . "\n\n" . $this->rsvp_form_markup( array() )
		);

		Occurrence_Link::get_instance()->show( $series, '20990112T190000' );
		$this->assertSame( array( 'form_0' ), $this->rendered_schema_ids( $series, get_post( $first )->post_content ) );
		$this->assertSame(
			array(),
			$form->validate_custom_fields( $series, 'form_0', array() ),
			'Failed to assert the date asks for none of the event\'s fields.'
		);
		$this->assertSame( array(), $form->get_schema_fields( $series, 'form_0' ) );

		Occurrence_Link::get_instance()->show( $series, '20990119T190000' );
		// The paragraph and the whitespace after it are blocks 0 and 1.
		$this->assertSame(
			array( 'form_2' ),
			$this->rendered_schema_ids( $series, get_post( $second )->post_content )
		);
		$this->assertSame(
			array(),
			$form->validate_custom_fields( $series, 'form_2', array() ),
			'Failed to assert the date takes a form ID its event doesn\'t have.'
		);
	}

	/**
	 * The form endpoint saves the answer to a field only the date's own form has.
	 *
	 * The endpoint picks the submitted fields from the schema, so it shows
	 * the date before it reads the schema.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::handle_rsvp_form_submission
	 * @covers \GatherPress\Core\Blocks\Rsvp_Form::get_schema_fields
	 *
	 * @return void
	 */
	public function test_rest_saves_a_field_only_the_date_has(): void {
		$series = $this->series();

		Settings::get_instance()->set( 'enable_open_rsvp', true );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_content( $series, $this->rsvp_form_markup( array( 'dietary' => true ) ) );

		$override_id = (int) Date_Overrides::get_instance()->save( $series, '20990112T190000' );

		$this->save_content(
			$override_id,
			$this->paragraph_markup( 'Bring a friend.' ) . "\n\n" .
				$this->rsvp_form_markup(
					array(
						'dietary' => true,
						'shirt'   => false,
					)
				)
		);
		wp_set_current_user( 0 );

		$result = $this->dispatch(
			'POST',
			'rsvp-form',
			array(
				'comment_post_ID'           => $series,
				'author'                    => 'Sam',
				'email'                     => 'sam@example.org',
				Rsvp_Form::SCHEMA_ID_FIELD  => 'form_2',
				'dietary'                   => 'None',
				'shirt'                     => 'L',
				Occurrence_Link::FORM_FIELD => '20990112T190000',
				Rsvp_Form::SIGNATURE_FIELD  => Rsvp_Form::sign_form( $series ),
			)
		);

		$this->assertSame( 200, $result[0], 'Date form refused: ' . wp_json_encode( $result[1] ) );

		$comment_id = (int) Rsvp\Query::get_instance()->get_rsvps(
			array(
				'post_id'      => $series,
				'author_email' => 'sam@example.org',
				'status'       => 'hold',
				'fields'       => 'ids',
			)
		)[0];

		$this->assertSame( 'L', get_comment_meta( $comment_id, 'gatherpress_custom_shirt', true ) );
		$this->assertSame( 'None', get_comment_meta( $comment_id, 'gatherpress_custom_dietary', true ) );
		$this->assertSame( '20990112T190000', Occurrence_Link::get_instance()->date_of( $comment_id ) );
	}

	/**
	 * How many date rows an event has.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return int The count.
	 */
	protected function link_count( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting rows in a test.
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE series_post_id = %d', Occurrence_Link::table(), $post_id )
		);
	}

	/**
	 * A canceled date takes no RSVPs, and the event's other dates still do.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Rest_Api::update_rsvp
	 * @covers \GatherPress\Core\Event\Date_Overrides::terms
	 *
	 * @return void
	 */
	public function test_a_canceled_date_takes_no_rsvps(): void {
		$series    = $this->series();
		$overrides = Date_Overrides::get_instance();

		Occurrence_Status::set( get_post( $overrides->save( $series, '20990112T190000' ) ), 'canceled' );
		wp_set_current_user( $this->factory()->user->create() );

		$respond = function ( string $date ) use ( $series ): bool {
			$this->forget_shown_dates();

			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'post_id', $series );
			$request->set_param( 'status', 'attending' );
			$request->set_param( 'recurrence_id', $date );

			return Rest_Api::get_instance()->update_rsvp( $request )->get_data()['success'];
		};

		$this->assertFalse( $respond( '20990112T190000' ), 'The canceled date.' );
		$this->assertTrue( $respond( '20990119T190000' ), 'Another date.' );
	}
}
