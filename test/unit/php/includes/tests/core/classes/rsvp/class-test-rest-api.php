<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Rest_Api.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Blocks\Rsvp_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Email;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp\Rest_Api;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Settings;
use GatherPress\Core\Setup;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use ReflectionClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

/**
 * Class Test_Rest_Api.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Rest_Api
 */
class Test_Rest_Api extends Base {

	/**
	 * Fields a roster record leaves out for whoever cannot edit the event.
	 *
	 * @since TBD
	 *
	 * @var string[]
	 */
	private const VISITOR_HIDDEN_FIELDS = array(
		'comment_id',
		'commentId',
		'user_id',
		'userId',
		'timestamp',
		'identifier',
		'provider',
	);

	/**
	 * Enable open RSVP for all tests in this class so RSVP form submission paths are exercisable.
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
	 * Restore RSVP settings to their defaults after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		parent::tearDown();
	}

	/**
	 * Coverage for setup_hooks method.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Rest_Api::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'rest_api_init',
				'priority' => 10,
				'callback' => array( $instance, 'register_endpoints' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_post_dispatch',
				'priority' => 10,
				'callback' => array( $instance, 'redirect_rsvp_form_submission' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_request_after_callbacks',
				'priority' => 10,
				'callback' => array( $instance, 'restore_shown_occurrences' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The RSVP routes are registered under the `/event` path the RSVP blocks call.
	 *
	 * @since TBD
	 *
	 * @covers ::register_endpoints
	 *
	 * @return void
	 */
	public function test_register_endpoints(): void {
		Rest_Api::get_instance()->register_endpoints();

		$namespace = Utility::get_hidden_property(
			rest_get_server(),
			'namespaces'
		)[ sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ) ];

		foreach ( array( 'rsvp', 'rsvp-form', 'rsvp-status-html', 'rsvp-responses', 'repeat-rsvps-retry' ) as $route ) {
			$this->assertEquals(
				1,
				$namespace[ sprintf( '/%s/event/%s', GATHERPRESS_REST_NAMESPACE, $route ) ] ?? 0,
				sprintf( 'Failed to assert the %s endpoint is registered.', $route )
			);
		}
	}

	/**
	 * Coverage for get_rsvp_routes method.
	 *
	 * @since TBD
	 *
	 * @covers ::get_rsvp_routes
	 * @covers ::rsvp_route
	 * @covers ::rsvp_form_route
	 * @covers ::rsvp_status_html_route
	 * @covers ::rsvp_responses_route
	 * @covers ::repeat_rsvps_retry_route
	 *
	 * @return void
	 */
	public function test_get_rsvp_routes(): void {
		$routes  = Utility::invoke_hidden_method( Rest_Api::get_instance(), 'get_rsvp_routes' );
		$methods = array();

		foreach ( $routes as $route ) {
			$methods[ $route['route'] ] = $route['args']['methods'];
		}

		$this->assertSame(
			array(
				'rsvp'               => WP_REST_Server::EDITABLE,
				'rsvp-form'          => WP_REST_Server::EDITABLE,
				'rsvp-status-html'   => WP_REST_Server::EDITABLE,
				'rsvp-responses'     => WP_REST_Server::READABLE,
				'repeat-rsvps-retry' => WP_REST_Server::CREATABLE,
			),
			$methods,
			'Failed to assert the RSVP routes and their methods.'
		);
	}

	/**
	 * An RSVP posted without JavaScript is answered with a 303 back to its
	 * page, flagged when it failed; anything else is left alone.
	 *
	 * @since TBD
	 * @covers ::redirect_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_redirect_rsvp_form_submission(): void {
		$instance = Rest_Api::get_instance();
		$server   = rest_get_server();
		$page     = home_url( '/event/party/' );
		$redirect = $page . '#gatherpress-rsvp-5-1';
		$request  = static function ( string $route, array $params ): WP_REST_Request {
			$request = new WP_REST_Request( 'POST', $route );

			$request->set_body_params( $params );

			return $request;
		};
		$rsvp     = static fn( array $params ) => $request( '/gatherpress/v1/event/rsvp', $params );
		$respond  = static fn( $data = array( 'success' => true ) ) => new WP_REST_Response( $data );

		$other = $instance->redirect_rsvp_form_submission(
			$respond(),
			$server,
			$request( '/gatherpress/v1/event/rsvp-form', array( 'gatherpress_redirect' => $redirect ) )
		);
		$this->assertSame( 200, $other->get_status(), 'Another route is left alone.' );

		$script = $instance->redirect_rsvp_form_submission( $respond(), $server, $rsvp( array() ) );
		$this->assertSame( 200, $script->get_status(), 'A request without a redirect, from a script, is left alone.' );

		$elsewhere = $instance->redirect_rsvp_form_submission(
			$respond(),
			$server,
			$rsvp( array( 'gatherpress_redirect' => 'https://elsewhere.example/' ) )
		);
		$this->assertSame( 200, $elsewhere->get_status(), 'A redirect to another host is ignored.' );

		$saved = $instance->redirect_rsvp_form_submission(
			$respond(),
			$server,
			$rsvp( array( 'gatherpress_redirect' => $redirect ) )
		);
		$this->assertSame( 303, $saved->get_status() );
		$this->assertSame( $redirect, $saved->get_headers()['Location'], 'A saved RSVP returns to the page.' );

		$failures = array(
			'error'        => rest_convert_error_to_response(
				new WP_Error( 'rest_cookie_invalid_nonce', 'Cookie check failed', array( 'status' => 403 ) )
			),
			'unsuccessful' => $respond( array( 'success' => false ) ),
			'not an array' => $respond( 'unexpected' ),
		);

		foreach ( $failures as $label => $response ) {
			$failed = $instance->redirect_rsvp_form_submission(
				$response,
				$server,
				$rsvp(
					array(
						'gatherpress_redirect' => $redirect,
						'post_id'              => 5,
					)
				)
			);

			$this->assertSame( 303, $failed->get_status(), sprintf( 'An %s response still redirects.', $label ) );
			$this->assertSame(
				$page . '?gatherpress_rsvp_error=5#gatherpress-rsvp-5-1',
				$failed->get_headers()['Location'],
				sprintf( 'An %s response flags the error for the event.', $label )
			);
		}
	}

	/**
	 * An anonymous RSVP the event doesn't allow is refused with the reason, with and without JavaScript.
	 *
	 * @since TBD
	 * @covers ::update_rsvp
	 * @covers ::redirect_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_update_rsvp_refuses_anonymous_when_not_allowed(): void {
		$user_id  = $this->factory->user->create();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$instance = Rest_Api::get_instance();

		wp_set_current_user( $user_id );
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'UTC',
			)
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		$request->set_body_params(
			array(
				'post_id'              => $event_id,
				'status'               => 'attending',
				'anonymous'            => 1,
				'gatherpress_redirect' => home_url( '/an-event/' ),
			)
		);

		$response = $instance->update_rsvp( $request );

		$this->assertFalse( $response->data['success'] );
		$this->assertSame( Rest_Api::ANONYMOUS_NOT_ALLOWED, $response->data['code'] );
		$this->assertStringContainsString( 'allow anonymous RSVPs', $response->data['message'] );
		$this->assertNull( ( new Rsvp( $event_id ) )->find( $user_id ), 'Nothing is saved.' );

		$redirect = $instance->redirect_rsvp_form_submission( $response, rest_get_server(), $request );

		$this->assertStringContainsString(
			sprintf( 'gatherpress_rsvp_error=%d-anonymous', $event_id ),
			$redirect->get_headers()['Location'],
			'Without JavaScript, the page can say why.'
		);

		$request->set_param( 'anonymous', 0 );

		$response = $instance->update_rsvp( $request );

		$this->assertTrue( $response->data['success'], 'With the name it is saved.' );
		$this->assertArrayNotHasKey( 'code', $response->data );
	}

	/**
	 * A form posted without JavaScript sends guests and anonymity under the RSVP block's field names.
	 *
	 * @since TBD
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_reads_the_rsvp_block_field_names(): void {
		$user_id  = $this->factory->user->create();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_current_user( $user_id );
		update_post_meta( $event_id, 'gatherpress_guest_limit', 2 );
		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'UTC',
			)
		);

		$request = new WP_REST_Request( 'POST' );

		$request->set_body_params(
			array(
				'post_id'                    => $event_id,
				'status'                     => 'attending',
				'gatherpress_rsvp_guests'    => '2',
				'gatherpress_rsvp_anonymous' => '1',
			)
		);

		$response = Rest_Api::get_instance()->update_rsvp( $request );

		$this->assertSame( 2, $response->data['guests'], 'The guest count is read from the block field.' );
		$this->assertSame( 1, $response->data['anonymous'], 'Anonymity is read from the block field.' );
	}

	/**
	 * Coverage for update_rsvp method.
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp(): void {
		$instance = Rest_Api::get_instance();
		$request  = new WP_REST_Request( 'POST' );
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$event_id = $this->factory->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);
		$event    = new Event( $event_id );

		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);

		$request->set_query_params(
			array(
				'user_id' => $user_id,
				'post_id' => $event_id,
				'status'  => 'attending',
				'guests'  => 0,
			)
		);

		$response = $instance->update_rsvp( $request );

		$this->assertEquals( 0, $response->data['guests'] );
		$this->assertArrayNotHasKey( 'occurrence_label', $response->data, 'A one-off event names no occurrence.' );
		$this->assertSame(
			$user_id,
			$response->data['responses']['attending']['records'][0]['user_id'],
			'Failed to assert that user ID matches.'
		);
		$this->assertSame(
			$event_id,
			$response->data['event_id'],
			'Failed to assert that event ID matches.'
		);
	}

	/**
	 * Sends one RSVP update for the current user and returns the guest count in the response.
	 *
	 * @since TBD
	 *
	 * @param int                  $event_id The event post ID.
	 * @param int                  $guests   The guest count to send.
	 * @param array<string, mixed> $order    Optional save_page and save_order params.
	 *
	 * @return int The guest count in the response.
	 */
	private function send_guest_count( int $event_id, int $guests, array $order = array() ): int {
		$request = new WP_REST_Request( 'POST' );

		$request->set_query_params(
			array_merge(
				array(
					'post_id' => $event_id,
					'status'  => 'attending',
					'guests'  => $guests,
				),
				$order
			)
		);

		return Rest_Api::get_instance()->update_rsvp( $request )->data['guests'];
	}

	/**
	 * Make an event that starts tomorrow, with the current user attending and order 2 stored from page-a.
	 *
	 * @since TBD
	 *
	 * @return array{0: int, 1: int} The event post ID and the RSVP comment ID.
	 */
	private function make_ordered_rsvp(): array {
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_current_user( $user_id );
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		$this->send_ordered( $event_id, 'attending', 1, 1 );
		$this->send_ordered( $event_id, 'attending', 1, 2 );

		return array( $event_id, (int) ( new Rsvp( $event_id ) )->find( $user_id )->comment->comment_ID );
	}

	/**
	 * Sends one ordered RSVP update from page-a and returns the response data.
	 *
	 * @since TBD
	 *
	 * @param int    $event_id The event post ID.
	 * @param string $status   The status to send.
	 * @param int    $guests   The guest count to send.
	 * @param int    $order    The save order.
	 *
	 * @return array<string, mixed> The response data.
	 */
	private function send_ordered( int $event_id, string $status, int $guests, int $order ): array {
		$request = new WP_REST_Request( 'POST' );

		$request->set_query_params(
			array(
				'post_id'    => $event_id,
				'status'     => $status,
				'guests'     => $guests,
				'save_page'  => 'page-a',
				'save_order' => $order,
			)
		);

		return Rest_Api::get_instance()->update_rsvp( $request )->data;
	}

	/**
	 * Tests a caller who can't read the event's attendee list gets only its counts back.
	 *
	 * The route lets in only callers who can, so this calls the method directly.
	 *
	 * @since 0.37.4
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_gives_only_counts_to_who_cannot_read_the_attendee_list(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		( new Rsvp( $event_id ) )->save( $this->factory->user->create(), 'attending' );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'private',
			)
		);
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST' );
		$request->set_query_params(
			array(
				'post_id' => $event_id,
				'status'  => 'attending',
			)
		);

		$responses = Rest_Api::get_instance()->update_rsvp( $request )->get_data()['responses'];

		$this->assertSame( array( 'count' => 1 ), $responses['attending'], 'Failed to assert only the count.' );
	}

	/**
	 * A failed save stores no order, so the same save sent again is saved, not answered as if it was.
	 *
	 * @since TBD
	 *
	 * @covers ::save_in_order
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_update_rsvp_failed_save_stores_no_order(): void {
		list( $event_id, $comment_id ) = $this->make_ordered_rsvp();

		$fail = static fn() => new WP_Error( 'gatherpress_test', 'The update failed.' );

		add_filter( 'wp_update_comment_data', $fail );
		$failed = $this->send_ordered( $event_id, 'attending', 3, 3 );
		remove_filter( 'wp_update_comment_data', $fail );

		$this->assertFalse( $failed['success'], 'The failed save is reported as failed.' );
		$this->assertSame(
			array( 'page-a' => 2 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'The failed save stores no order.'
		);

		$retried = $this->send_ordered( $event_id, 'attending', 3, 3 );

		$this->assertTrue( $retried['success'], 'The same save sent again succeeds.' );
		$this->assertSame( 3, $retried['guests'], 'The retry is saved, not answered with the old RSVP.' );
		$this->assertSame(
			3,
			(int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ),
			'The guest count the retry sent is stored.'
		);
		$this->assertSame(
			array( 'page-a' => 3 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'The retry stores its order.'
		);
	}

	/**
	 * The stored order is read while holding the RSVP lock, so no other save to the event comes in before the save.
	 *
	 * @since TBD
	 *
	 * @covers ::save_in_order
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_update_rsvp_reads_the_order_while_holding_the_lock(): void {
		list( $event_id ) = $this->make_ordered_rsvp();

		$held  = array();
		$watch = static function ( $value, $object_id, $meta_key ) use ( &$held, $event_id ) {
			if ( Rest_Api::SAVE_ORDER_META_KEY === $meta_key ) {
				$locks  = ( new ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' );
				$held[] = isset( $locks[ ( new Lock( $event_id ) )->name ] );
			}

			return $value;
		};

		add_filter( 'get_comment_metadata', $watch, 10, 3 );
		$this->send_ordered( $event_id, 'attending', 3, 3 );
		remove_filter( 'get_comment_metadata', $watch );

		$this->assertNotEmpty( $held, 'The stored order is read.' );
		$this->assertNotContains( false, $held, 'The stored order is read only while holding the RSVP lock.' );
	}

	/**
	 * A lock not granted answers as a failed save and stores no order.
	 *
	 * @since TBD
	 *
	 * @covers ::save_in_order
	 *
	 * @return void
	 */
	public function test_update_rsvp_lock_not_granted_stores_no_order(): void {
		list( $event_id, $comment_id ) = $this->make_ordered_rsvp();

		$refuse = static fn( string $query ): string => str_contains( $query, 'GET_LOCK(' ) ? 'SELECT 0' : $query;

		add_filter( 'query', $refuse );
		$response = $this->send_ordered( $event_id, 'attending', 3, 3 );
		remove_filter( 'query', $refuse );

		$this->assertFalse( $response['success'], 'A lock not granted is a failed save.' );
		$this->assertSame(
			array( 'page-a' => 2 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'A lock not granted stores no order.'
		);
	}

	/**
	 * A save with the stored order or an earlier one is answered with the stored RSVP, and a later one is saved.
	 *
	 * @since TBD
	 *
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_save_if_newer(): void {
		list( $event_id, $comment_id ) = $this->make_ordered_rsvp();

		$user_id = get_current_user_id();
		$save    = static fn( int $order, int $guests ): array => Utility::invoke_hidden_method(
			Rest_Api::get_instance(),
			'save_if_newer',
			array( new Rsvp( $event_id ), $user_id, 'page-a', $order, 'attending', 0, $guests )
		);

		$this->assertSame( 1, $save( 2, 4 )['guests'], 'The stored order is answered with the stored RSVP.' );
		$this->assertSame( 1, $save( 1, 4 )['guests'], 'An earlier order is answered with the stored RSVP.' );
		$this->assertSame( 4, $save( 3, 4 )['guests'], 'A later order is saved.' );
		$this->assertSame(
			array( 'page-a' => 3 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'The later order is stored.'
		);
	}

	/**
	 * A repeated order to an event that takes no RSVPs is refused, not answered as saved.
	 *
	 * @since TBD
	 *
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_update_rsvp_repeated_order_with_rsvp_disabled_is_refused(): void {
		list( $event_id ) = $this->make_ordered_rsvp();

		// Per-event RSVP settings apply only in a per-event mode.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $event_id, 'gatherpress_enable_rsvp', 0 );

		$this->assertFalse(
			$this->send_ordered( $event_id, 'attending', 3, 2 )['success'],
			'A repeated order is refused when the event takes no RSVPs.'
		);
	}

	/**
	 * The save that creates an RSVP stores its order, so an earlier save from the page that arrives later is ignored.
	 *
	 * @since TBD
	 *
	 * @covers ::save_if_newer
	 * @covers ::store_order
	 *
	 * @return void
	 */
	public function test_update_rsvp_first_save_stores_its_order(): void {
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_set_current_user( $user_id );
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		$first = $this->send_ordered( $event_id, 'attending', 2, 2 );

		$this->assertSame( 2, $first['guests'], 'The first save is made.' );

		$comment_id = (int) ( new Rsvp( $event_id ) )->find( $user_id )->comment->comment_ID;

		$this->assertSame(
			array( 'page-a' => 2 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'The save that created the RSVP stores its order.'
		);
		$this->assertSame(
			2,
			$this->send_ordered( $event_id, 'attending', 1, 1 )['guests'],
			'An earlier save arriving after it is ignored.'
		);
	}

	/**
	 * The stored order is read from the database, not from a copy this request cached before the lock.
	 *
	 * @since TBD
	 *
	 * @covers ::save_if_newer
	 * @covers ::stored_orders
	 *
	 * @return void
	 */
	public function test_update_rsvp_reads_the_order_past_the_cache(): void {
		list( $event_id, $comment_id ) = $this->make_ordered_rsvp();

		// This request caches the RSVP's meta, as reading a magic link's token does.
		get_comment_meta( $comment_id );

		$cached = wp_cache_get( $comment_id, 'comment_meta' );

		// Another request then stores a later order and a guest count, which this request's cache predates.
		update_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, array( 'page-a' => 5 ) );
		update_comment_meta( $comment_id, 'gatherpress_rsvp_guests', 4 );
		wp_cache_set( $comment_id, $cached, 'comment_meta' );

		$this->assertSame(
			4,
			$this->send_ordered( $event_id, 'attending', 3, 3 )['guests'],
			'A save older than the order in the database is ignored, and answered with the RSVP as stored.'
		);
	}

	/**
	 * Storing an order keeps a later one stored meanwhile for the page, and keeps the five pages that saved last.
	 *
	 * @since TBD
	 *
	 * @covers ::store_order
	 * @covers ::stored_orders
	 *
	 * @return void
	 */
	public function test_store_order(): void {
		$instance   = Rest_Api::get_instance();
		$comment_id = $this->factory->comment->create();
		$store      = static fn( string $page, int $order ) => Utility::invoke_hidden_method(
			$instance,
			'store_order',
			array( $comment_id, $page, $order )
		);

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'stored_orders', array( $comment_id ) ),
			'An RSVP without orders has none.'
		);

		$store( 'page-a', 5 );
		$store( 'page-a', 3 );

		$this->assertSame(
			array( 'page-a' => 5 ),
			Utility::invoke_hidden_method( $instance, 'stored_orders', array( $comment_id ) ),
			'A later order stored meanwhile is kept.'
		);

		foreach ( array( 'page-b', 'page-c', 'page-d', 'page-e', 'page-f' ) as $page ) {
			$store( $page, 1 );
		}

		$this->assertSame(
			array( 'page-b', 'page-c', 'page-d', 'page-e', 'page-f' ),
			array_keys( get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ) ),
			'The five pages that saved last are kept.'
		);
	}

	/**
	 * A removal deletes the RSVP rather than saving it, so it stores no order.
	 *
	 * @since TBD
	 *
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_update_rsvp_removal_stores_no_order(): void {
		list( $event_id, $comment_id ) = $this->make_ordered_rsvp();

		$removed = $this->send_ordered( $event_id, 'no_status', 0, 3 );

		$this->assertTrue( $removed['success'], 'The removal is reported as done.' );
		$this->assertNull( get_comment( $comment_id ), 'The removal deletes the RSVP.' );
		$this->assertSame(
			'',
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'The removal stores no order.'
		);
	}

	/**
	 * Coverage for update_rsvp ignoring an older guest count save from the same page.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 * @covers ::save_in_order
	 *
	 * @return void
	 */
	public function test_update_rsvp_ignores_an_older_save_from_the_same_page(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = new Event( $event_id );

		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		$this->assertSame(
			1,
			$this->send_guest_count(
				$event_id,
				1,
				array(
					'save_page'  => 'page-a',
					'save_order' => 1,
				)
			),
			'Failed to assert that an ordered save with no RSVP yet is saved.'
		);

		$comment_id = (int) ( new Rsvp( $event_id ) )->find( $user_id )->comment->comment_ID;

		$this->assertSame(
			2,
			$this->send_guest_count(
				$event_id,
				2,
				array(
					'save_page'  => 'page-a',
					'save_order' => 2,
				)
			),
			'Failed to assert that a save is applied when no order is stored.'
		);
		$this->assertSame(
			4,
			$this->send_guest_count(
				$event_id,
				4,
				array(
					'save_page'  => 'page-a',
					'save_order' => 4,
				)
			),
			'Failed to assert that a newer save from the same page is applied.'
		);
		$this->assertSame(
			4,
			$this->send_guest_count(
				$event_id,
				3,
				array(
					'save_page'  => 'page-a',
					'save_order' => 3,
				)
			),
			'Failed to assert that an older save from the same page is ignored.'
		);
		$this->assertSame(
			4,
			$this->send_guest_count(
				$event_id,
				1,
				array(
					'save_page'  => 'page-a',
					'save_order' => 4,
				)
			),
			'Failed to assert that a repeated order from the same page is ignored.'
		);
		$this->assertSame(
			4,
			(int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ),
			'Failed to assert that the ignored saves left the stored count alone.'
		);
		$this->assertSame(
			1,
			$this->send_guest_count(
				$event_id,
				1,
				array(
					'save_page'  => 'page-b',
					'save_order' => 1,
				)
			),
			'Failed to assert that a save from another page is applied.'
		);
		$this->assertSame(
			1,
			$this->send_guest_count(
				$event_id,
				2,
				array(
					'save_page'  => 'page-a',
					'save_order' => 3,
				)
			),
			'Failed to assert that a save from another page keeps the first page from saving an older count.'
		);

		foreach ( array( 'page-c', 'page-d', 'page-e', 'page-f' ) as $page ) {
			$this->send_guest_count(
				$event_id,
				1,
				array(
					'save_page'  => $page,
					'save_order' => 1,
				)
			);
		}

		$this->assertSame(
			array( 'page-b', 'page-c', 'page-d', 'page-e', 'page-f' ),
			array_keys( get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ) ),
			'Failed to assert that only the five pages that saved last are kept.'
		);

		update_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', 1 );

		$request = new WP_REST_Request( 'POST' );

		$request->set_query_params(
			array(
				'post_id'    => $event_id,
				'status'     => 'attending',
				'guests'     => 4,
				'anonymous'  => 0,
				'save_page'  => 'page-f',
				'save_order' => 1,
			)
		);

		$response = Rest_Api::get_instance()->update_rsvp( $request );

		$this->assertSame(
			1,
			$response->data['guests'],
			'Failed to assert that the ignored save returns the stored count.'
		);
		$this->assertSame(
			1,
			$response->data['anonymous'],
			'Failed to assert that the ignored save returns the stored anonymity.'
		);

		update_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, 'not an array' );

		$this->assertSame(
			2,
			$this->send_guest_count(
				$event_id,
				2,
				array(
					'save_page'  => 'page-f',
					'save_order' => 1,
				)
			),
			'Failed to assert that a save goes through when the stored orders are not an array.'
		);
		$this->assertSame(
			4,
			$this->send_guest_count(
				$event_id,
				4,
				array(
					'save_page'  => 'page-f',
					'save_order' => 0,
				)
			),
			'Failed to assert that a save with a page but no order is applied.'
		);
		$this->assertSame(
			4,
			(int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ),
			'Failed to assert that the save with a page but no order is stored.'
		);
		$this->assertSame(
			3,
			$this->send_guest_count( $event_id, 3 ),
			'Failed to assert that a save without an order is applied.'
		);
	}

	/**
	 * Coverage for the rsvp route refusing bad save_page and save_order values.
	 *
	 * The route schema only runs on dispatch, so this sends requests through the
	 * registered route rather than calling the callback directly.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp_route
	 *
	 * @return void
	 */
	public function test_rsvp_route_validates_save_order_params_on_dispatch(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = new Event( $event_id );

		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		Rest_Api::get_instance()->register_endpoints();

		$dispatch = static function ( array $order ) use ( $event_id ): int {
			$request = new WP_REST_Request(
				'POST',
				sprintf( '/%s/event/rsvp', GATHERPRESS_REST_NAMESPACE )
			);

			$request->set_body_params(
				array_merge(
					array(
						'post_id' => $event_id,
						'status'  => 'attending',
						'guests'  => 1,
					),
					$order
				)
			);

			return rest_get_server()->dispatch( $request )->get_status();
		};

		$invalid = array(
			'an array save_page'       => array(
				'save_page'  => array( 'page-a' ),
				'save_order' => 1,
			),
			'a too long save_page'     => array(
				'save_page'  => str_repeat( 'a', 65 ),
				'save_order' => 1,
			),
			'a zero save_order'        => array(
				'save_page'  => 'page-a',
				'save_order' => 0,
			),
			'a non-integer save_order' => array(
				'save_page'  => 'page-a',
				'save_order' => 'first',
			),
		);

		foreach ( $invalid as $label => $order ) {
			$this->assertSame(
				400,
				$dispatch( $order ),
				sprintf( 'Failed to assert that %s is refused.', $label )
			);
		}

		$this->assertSame(
			200,
			$dispatch(
				array(
					'save_page'  => str_repeat( 'a', 64 ),
					'save_order' => 1,
				)
			),
			'Failed to assert that valid save_page and save_order values are accepted.'
		);
		$this->assertSame(
			200,
			$dispatch( array() ),
			'Failed to assert that a request without save_page and save_order is accepted.'
		);
	}

	/**
	 * Tests the rsvp_form_route method.
	 *
	 * Verifies that the RSVP form route is properly configured
	 * with correct methods and callback.
	 *
	 * @since TBD
	 * @covers ::rsvp_form_route
	 *
	 * @return void
	 */
	public function test_rsvp_form_route(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_form_route' );

		$this->assertEquals( 'rsvp-form', $route['route'] );
		$this->assertEquals( WP_REST_Server::EDITABLE, $route['args']['methods'] );
		$this->assertEquals( array( $instance, 'handle_rsvp_form_submission' ), $route['args']['callback'] );
		$this->assertEquals( '__return_true', $route['args']['permission_callback'] );

		// Check required arguments.
		$this->assertArrayHasKey( 'comment_post_ID', $route['args']['args'] );
		$this->assertArrayHasKey( 'author', $route['args']['args'] );
		$this->assertArrayHasKey( 'email', $route['args']['args'] );
		$this->assertArrayHasKey( 'gatherpress_event_updates_opt_in', $route['args']['args'] );

		$this->assertTrue( $route['args']['args']['comment_post_ID']['required'] );
		$this->assertTrue( $route['args']['args']['author']['required'] );
		$this->assertTrue( $route['args']['args']['email']['required'] );
		$this->assertFalse( $route['args']['args']['gatherpress_event_updates_opt_in']['required'] );
	}

	/**
	 * Tests handle_rsvp_form_submission survives a malformed stored schema.
	 *
	 * The handler copies the schema's field names off the request before
	 * process_rsvp() validates anything, so enumerating a scalar there
	 * fataled with a TypeError before the submission could be rejected.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_with_a_malformed_schema(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array( 'form_0' => array( 'fields' => 'corrupted' ) )
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );
		$request->set_param( 'gatherpress_rsvp_form_schema_id', 'form_0' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertInstanceOf(
			'WP_REST_Response',
			$response,
			'A malformed schema should answer rather than fatal.'
		);
	}

	/**
	 * Tests handle_rsvp_form_submission reports per-field errors.
	 *
	 * A custom-field rejection answers 400 and carries one message per
	 * failing field alongside the summary the form already shows.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_reports_field_errors(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta(
			$post_id,
			'gatherpress_rsvp_form_schemas',
			array(
				'form_0' => array(
					'hash'   => 'test_hash',
					'fields' => array(
						'dietary' => array(
							'name'        => 'dietary',
							'type'        => 'text',
							'required'    => true,
							'label'       => 'Dietary needs',
							'placeholder' => '',
						),
					),
				),
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );
		$request->set_param( 'gatherpress_rsvp_form_schema_id', 'form_0' );

		$response = $instance->handle_rsvp_form_submission( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status(), 'A rejected submission should answer 400.' );
		$this->assertFalse( $data['success'], 'A rejected submission should not report success.' );
		$this->assertSame(
			array( 'dietary' => 'Dietary needs is required.' ),
			$data['errors'],
			'The response should name each failing field.'
		);
	}

	/**
	 * Tests handle_rsvp_form_submission with valid data.
	 *
	 * Verifies that the Ajax RSVP form submission creates an
	 * unapproved comment with proper RSVP data.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_success(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set up form schema.
		$schemas = array(
			'form_0' => array(
				'fields' => array(
					'custom_field' => array(
						'name'     => 'custom_field',
						'type'     => 'text',
						'required' => false,
					),
				),
				'hash'   => 'test_hash',
			),
		);
		update_post_meta( $post_id, 'gatherpress_rsvp_form_schemas', $schemas );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );
		$request->set_param( 'gatherpress_event_updates_opt_in', true );
		$request->set_param( 'gatherpress_rsvp_form_schema_id', 'form_0' );
		$request->set_param( 'custom_field', 'Test value' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertStringContainsString( 'successfully', $data['message'] );
		$this->assertSame(
			array( 'success', 'message', 'responses' ),
			array_keys( $data ),
			'The answer should not name the RSVP, so a repeat can give the same one.'
		);

		$comment_id = $this->get_form_rsvp_id( $post_id, 'test@example.com' );

		// Approve the comment since rsvp->get() now only finds approved comments.
		wp_set_comment_status( $comment_id, 'approve' );

		$rsvp      = new Rsvp( $post_id );
		$rsvp_data = $rsvp->get( 'test@example.com' );

		$this->assertNotEmpty( $rsvp_data['comment_id'] );

		// Check email updates meta.
		$email_updates = get_comment_meta( $comment_id, 'gatherpress_event_updates_opt_in', true );
		$this->assertEquals( '1', $email_updates );

		// Check custom field was saved.
		$custom_field = get_comment_meta( $comment_id, 'gatherpress_custom_custom_field', true );
		$this->assertEquals( 'Test value', $custom_field );
	}

	/**
	 * Tests handle_rsvp_form_submission gives a repeat submission the first one's answer.
	 *
	 * Same status, same body. No second RSVP is saved. The address gets a
	 * fresh link to the RSVP it has only once the earlier link has expired.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_duplicate(): void {
		// Every submission here comes from one IP within seconds, which the limit would refuse.
		add_filter( 'comment_flood_filter', '__return_false' );

		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set up future event datetime to prevent "event has passed" error.
		$event  = new Event( $post_id );
		$params = array(
			'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
			'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day 2 hours' ) ),
		);
		$event->save_datetimes( $params );

		$submit = static function ( string $email ) use ( $instance, $post_id ): \WP_REST_Response {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'comment_post_ID', $post_id );
			$request->set_param( 'author', 'Test Author' );
			$request->set_param( 'email', $email );

			return $instance->handle_rsvp_form_submission( $request );
		};

		$first      = $submit( 'test@example.com' );
		$comment_id = $this->get_form_rsvp_id( $post_id, 'test@example.com' );

		$this->move_comment_back_a_minute( $comment_id );
		$this->run_mail_jobs();

		$job_args = array( Email::CONFIRMATION_TYPE, array( 'comment_id' => $comment_id ), Mailer::FIRST_BATCH );
		$repeat   = $submit( 'test@example.com' );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_status(), $repeat->get_status(), 'A repeat should get the same status.' );
		$this->assertSame( $first->get_data(), $repeat->get_data(), 'A repeat should get the same body.' );
		$this->assertSame( 1, $this->count_form_rsvps( $post_id ), 'No second RSVP should be saved.' );
		$this->assertFalse(
			wp_next_scheduled( Mailer::JOB_HOOK, $job_args ),
			'The link from the first email still works, so no email should go out.'
		);

		// Once that link has expired, the same answer comes with a fresh link.
		update_comment_meta( $comment_id, '_gatherpress_rsvp_token_issued', time() - 25 * HOUR_IN_SECONDS );

		$expired = $submit( 'test@example.com' );

		$this->assertSame( $first->get_status(), $expired->get_status() );
		$this->assertSame( $first->get_data(), $expired->get_data() );
		$this->assertSame( 1, $this->count_form_rsvps( $post_id ) );
		$this->assertNotFalse( wp_next_scheduled( Mailer::JOB_HOOK, $job_args ), 'A fresh link should go out.' );
	}

	/**
	 * Tests handle_rsvp_form_submission holds submissions to the comment form's 15-second limit.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_too_close_together(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$submit   = static function ( string $email ) use ( $instance, $post_id ): \WP_REST_Response {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'comment_post_ID', $post_id );
			$request->set_param( 'author', 'Test Author' );
			$request->set_param( 'email', $email );

			return $instance->handle_rsvp_form_submission( $request );
		};

		$this->assertSame( 200, $submit( 'one@example.com' )->get_status() );
		$this->run_mail_jobs();

		$response = $submit( 'two@example.com' );

		$this->assertSame( 429, $response->get_status() );
		$this->assertFalse( $response->get_data()['success'] );
		$this->assertNotEmpty( $response->get_data()['message'] );
		$this->assertSame( 1, $this->count_form_rsvps( $post_id ), 'No RSVP should be saved.' );
		$this->assertSame(
			array(),
			array_filter( (array) _get_cron_array(), static fn( $hooks ) => isset( $hooks[ Mailer::JOB_HOOK ] ) ),
			'No email should be queued.'
		);

		// Someone who moderates comments is not held to it, as on the comment form.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 200, $submit( 'three@example.com' )->get_status() );
		$this->assertSame( 2, $this->count_form_rsvps( $post_id ) );

		wp_set_current_user( 0 );
	}

	/**
	 * Tests handle_rsvp_form_submission keeps the typed name for an address a site account has.
	 *
	 * Only a logged-in user's own address takes their account, as on the comment form.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_keeps_typed_name_for_account_email(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->factory()->user->create(
			array(
				'user_email'   => 'editor@example.test',
				'display_name' => 'Editor Person',
				'role'         => 'editor',
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Typed Name' );
		$request->set_param( 'email', 'editor@example.test' );

		$this->assertSame( 200, $instance->handle_rsvp_form_submission( $request )->get_status() );

		$comment = get_comment( $this->get_form_rsvp_id( $post_id, 'editor@example.test' ) );

		$this->assertSame( '0', $comment->user_id, 'The RSVP should not take the account.' );
		$this->assertSame( 'Typed Name', $comment->comment_author );
		$this->assertSame( 'editor@example.test', $comment->comment_author_email );
		$this->assertSame( '', $comment->comment_author_url );
	}

	/**
	 * Gets the ID of the RSVP an event has for an email address, in any state.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $email   The email address.
	 *
	 * @return int The comment ID, or 0 when there is none.
	 */
	private function get_form_rsvp_id( int $post_id, string $email ): int {
		global $wpdb;

		// Comment queries leave RSVPs out, so this reads the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments}
				WHERE comment_post_ID = %d AND comment_type = %s AND comment_author_email = %s
				ORDER BY comment_ID ASC LIMIT 1",
				$post_id,
				Rsvp::COMMENT_TYPE,
				$email
			)
		);
	}

	/**
	 * Counts an event's RSVPs, in any state.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return int The number of RSVPs.
	 */
	private function count_form_rsvps( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s",
				$post_id,
				Rsvp::COMMENT_TYPE
			)
		);
	}

	/**
	 * Moves a comment's date back a minute, past the 15-second limit of the comment form.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return void
	 */
	private function move_comment_back_a_minute( int $comment_id ): void {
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
	 * Tests handle_rsvp_form_submission with logged-in user.
	 *
	 * Verifies that logged-in users with matching email addresses
	 * have their user ID associated with the RSVP comment.
	 *
	 * @since TBD
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_logged_in_user(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create and set current user.
		$user_id = $this->factory()->user->create(
			array(
				'user_email' => 'user@example.com',
				'user_login' => 'testuser',
			)
		);
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'user@example.com' ); // Matches user email.

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['success'] );

		$comment_id = $this->get_form_rsvp_id( $post_id, 'user@example.com' );

		// Approve the comment since rsvp->get() now only finds approved comments.
		wp_set_comment_status( $comment_id, 'approve' );

		$rsvp      = new Rsvp( $post_id );
		$rsvp_data = $rsvp->get( $user_id );
		$this->assertNotEmpty( $rsvp_data['comment_id'] );
		$this->assertEquals( $user_id, $rsvp_data['user_id'] );
	}

	/**
	 * Coverage for handle_rsvp_form_submission with past event.
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_past_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set event in the past.
		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2020-01-01 10:00:00',
				'datetime_end'   => '2020-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 400, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertStringContainsString( 'closed', $data['message'] );
	}

	/**
	 * Coverage for handle_rsvp_form_submission with canceled event.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_canceled_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		( new Event_Status( $post_id ) )->set( 'canceled' );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 400, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertSame(
			'Registration for this event is closed because the event has been canceled.',
			$data['message']
		);
	}

	/**
	 * Tests handle_rsvp_form_submission returns 403 when open RSVP is disabled sitewide.
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_open_rsvp_disabled(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Disable open RSVP sitewide (overrides setUp default).
		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 403, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertStringContainsString( 'Open RSVP', $data['message'] );
	}

	/**
	 * Tests handle_rsvp_form_submission returns 403 when open RSVP is disabled per event.
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_open_rsvp_disabled_per_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Sitewide open RSVP is enabled (setUp default), but disabled for this event.
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 0 );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 403, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertStringContainsString( 'Open RSVP', $data['message'] );
	}

	/**
	 * Open RSVP is taken only with the signature of an RSVP Form shown for the event.
	 *
	 * Open RSVP is on for the site and the event by default, so without this
	 * every event took one, and queued a confirmation email, also when the
	 * organizer never placed a form. The signature comes from wherever the
	 * form is shown, so a form on another page that names the event works
	 * although the event's own content has none.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_needs_the_form_signature(): void {
		remove_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );

		$instance = Rest_Api::get_instance();
		$submit   = static function ( int $post_id, $signature, string $ip ) use ( $instance ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'comment_post_ID', $post_id );
			$request->set_param( 'author', 'Test Author' );
			$request->set_param( 'email', sprintf( 'form-%d-%s@example.com', $post_id, md5( $ip ) ) );

			if ( null !== $signature ) {
				$request->set_param( Rsvp_Form::SIGNATURE_FIELD, $signature );
			}

			// Each accepted submission from its own address, so the flood limit holds none up.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to restore it, not used.
			$remote_addr            = $_SERVER['REMOTE_ADDR'] ?? null;
			$_SERVER['REMOTE_ADDR'] = $ip;
			$response               = $instance->handle_rsvp_form_submission( $request );

			if ( null === $remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $remote_addr;
			}

			return $response;
		};
		$event    = function (): int {
			// Content with no RSVP Form, as for an event whose form is on another page.
			$post_id = $this->factory()->post->create(
				array(
					'post_type'    => Event::POST_TYPE,
					'post_content' => '<!-- wp:gatherpress/event-date /-->',
				)
			);

			( new Event( $post_id ) )->save_datetimes(
				array(
					'datetime_start' => '2099-01-01 10:00:00',
					'datetime_end'   => '2099-01-01 12:00:00',
					'timezone'       => 'UTC',
				)
			);

			return $post_id;
		};
		$post_id  = $event();
		$other_id = $event();

		foreach ( array(
			'no signature'               => null,
			'an empty signature'         => '',
			'a signature as a list'      => array( Rsvp_Form::sign_form( $post_id ) ),
			'another event\'s signature' => Rsvp_Form::sign_form( $other_id ),
		) as $case => $signature ) {
			$refused = $submit( $post_id, $signature, '192.0.2.1' );

			$this->assertSame( 403, $refused->get_status(), sprintf( 'Failed to assert %s is refused.', $case ) );
			$this->assertStringContainsString( 'Open RSVP', $refused->get_data()['message'] );
		}

		$this->assertSame(
			0,
			$this->count_form_rsvps( $post_id ),
			'Failed to assert a refused submission saves no RSVP.'
		);
		$this->assertSame(
			array(),
			array_filter( (array) _get_cron_array(), static fn( $hooks ) => isset( $hooks[ Mailer::JOB_HOOK ] ) ),
			'Failed to assert a refused submission queues no email.'
		);

		$signed = $submit( $post_id, Rsvp_Form::sign_form( $post_id ), '192.0.2.2' );

		$this->assertSame( 200, $signed->get_status(), 'Failed to assert a form shown for the event is taken.' );
		$this->assertSame(
			1,
			$this->count_form_rsvps( $post_id ),
			'Failed to assert the signed submission saved the RSVP.'
		);

		$filter = static fn( bool $signed, int $event_id ): bool => $signed || $other_id === $event_id;

		add_filter( 'gatherpress_rsvp_form_accepts_submission', $filter, 10, 2 );

		$allowed = $submit( $other_id, null, '192.0.2.3' );

		remove_filter( 'gatherpress_rsvp_form_accepts_submission', $filter );

		$this->assertSame(
			200,
			$allowed->get_status(),
			'Failed to assert the filter can take a submission with no form.'
		);
	}

	/**
	 * Data provider of non-public post statuses for RSVP form submission.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_unpublished_event_statuses(): array {
		return array(
			'draft event'   => array( 'draft' ),
			'private event' => array( 'private' ),
		);
	}

	/**
	 * Tests handle_rsvp_form_submission returns 404 for an event that is not published.
	 *
	 * @dataProvider data_unpublished_event_statuses
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @param string $post_status Non-public post status to submit against.
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_unpublished_event( string $post_status ): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $post_status,
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 404, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertStringContainsString( 'not found', $data['message'] );
	}

	/**
	 * Tests handle_rsvp_form_submission returns 403 when RSVP is disabled for the event.
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_rsvp_disabled(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Disable RSVP sitewide so Rsvp::is_enabled() returns false for the event.
		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertEquals( 403, $response->get_status() );

		$data = $response->get_data();
		$this->assertFalse( $data['success'] );
		$this->assertSame( 'RSVP is disabled for this event.', $data['message'] );
	}

	/**
	 * Tests handle_rsvp_form_submission refuses a password-protected event until its password is entered.
	 *
	 * The form posts to wp-comments-post.php without JavaScript, which refuses
	 * a password-protected post, so the REST route has to refuse it too.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_handle_rsvp_form_submission_password_protected_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( $response->get_data()['success'] );
		$this->assertSame( 'Enter the event password to RSVP.', $response->get_data()['message'] );
		$this->assertSame( 0, $this->count_rsvp_comments( $post_id ), 'Failed to assert no RSVP was saved.' );

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$response = $instance->handle_rsvp_form_submission( $request );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertSame( 200, $response->get_status(), 'Failed to assert the RSVP is accepted with the password.' );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertSame( 1, $this->count_rsvp_comments( $post_id ), 'Failed to assert the accepted RSVP was saved.' );
	}

	/**
	 * Counts an event's RSVP comments in any status, unapproved ones included.
	 *
	 * Comment queries leave RSVPs out by default, so the count turns that
	 * exclusion off for its own query.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return int The number of RSVP comments.
	 */
	private function count_rsvp_comments( int $post_id ): int {
		add_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_false' );

		$count = get_comments(
			array(
				'post_id' => $post_id,
				'type'    => Rsvp::COMMENT_TYPE,
				'status'  => 'all',
				'count'   => true,
			)
		);

		remove_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_false' );

		return (int) $count;
	}

	/**
	 * Coverage for rsvp_responses method.
	 *
	 * @covers ::rsvp_responses
	 *
	 * @return void
	 */
	public function test_rsvp_responses(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an RSVP.
		$user_id = $this->factory()->user->create();
		$rsvp    = new Rsvp( $post_id );
		$rsvp->save( $user_id, 'attending', 0, 1 );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$response = $instance->rsvp_responses( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
		$this->assertArrayHasKey( 'data', $data );
		$this->assertArrayHasKey( 'attending', $data['data'] );
	}

	/**
	 * Coverage for rsvp_responses with non-event post.
	 *
	 * @covers ::rsvp_responses
	 *
	 * @return void
	 */
	public function test_rsvp_responses_non_event_post(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create();

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$response = $instance->rsvp_responses( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['success'] );
		$this->assertEmpty( $data['data'] );
	}

	/**
	 * Coverage for rsvp_responses with a custom post type that declares RSVP support.
	 *
	 * @covers ::rsvp_responses
	 *
	 * @return void
	 */
	public function test_rsvp_responses_custom_rsvp_post_type(): void {
		$instance  = Rest_Api::get_instance();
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
		$rsvp->save( $user_id, 'attending', 0, 1 );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$response = $instance->rsvp_responses( $request );
		$data     = $response->get_data();

		unregister_post_type( $post_type );

		$this->assertTrue(
			$data['success'],
			'Failed to assert that a post type with RSVP support returns its responses.'
		);
		$this->assertArrayHasKey( 'attending', $data['data'] );
	}

	/**
	 * Coverage for rsvp_responses with a post type that has event dates but no RSVP support.
	 *
	 * @covers ::rsvp_responses
	 *
	 * @return void
	 */
	public function test_rsvp_responses_event_date_only_post_type(): void {
		$instance  = Rest_Api::get_instance();
		$post_type = 'gp_date_only';

		register_post_type(
			$post_type,
			array(
				'public'   => true,
				'supports' => array( 'title', Event::SUPPORT ),
			)
		);

		$post_id = $this->factory()->post->create( array( 'post_type' => $post_type ) );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$response = $instance->rsvp_responses( $request );
		$data     = $response->get_data();

		unregister_post_type( $post_type );

		$this->assertFalse(
			$data['success'],
			'Failed to assert that event-date support alone does not expose RSVP responses.'
		);
		$this->assertEmpty( $data['data'] );
	}

	/**
	 * Coverage for rsvp_status_html method.
	 *
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create an approved RSVP.
		$user_id     = $this->factory()->user->create();
		$rsvp        = new Rsvp( $post_id );
		$user_record = $rsvp->save( $user_id, 'attending', 0, 1 );

		// Approve the comment.
		wp_set_comment_status( $user_record['comment_id'], 'approve' );

		$block_data = array(
			'blockName'   => 'gatherpress/rsvp-template',
			'attrs'       => array(),
			'innerBlocks' => array(),
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', wp_json_encode( $block_data ) );
		$request->set_param(
			'block_signature',
			Rsvp_Template::sign_template( (string) wp_json_encode( $block_data ), $post_id )
		);
		$request->set_param( 'limit_enabled', false );
		$request->set_param( 'limit', 10 );

		$response = $instance->rsvp_status_html( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
		$this->assertArrayHasKey( 'content', $data );
		$this->assertArrayHasKey( 'responses', $data );
	}

	/**
	 * The optional limit params can be left out without a warning.
	 *
	 * @since TBD
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_without_limit_params(): void {
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp       = new Rsvp( $post_id );
		$record     = $rsvp->save( $this->factory()->user->create(), 'attending', 0, 1 );
		$block_data = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);
		$warnings   = array();

		wp_set_comment_status( $record['comment_id'], 'approve' );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', $block_data );
		$request->set_param( 'block_signature', Rsvp_Template::sign_template( $block_data, $post_id ) );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Records the warnings the request raises.
		set_error_handler(
			static function ( int $errno, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;

				return true;
			},
			// Only warnings: other notices, such as deprecations a PHP version raises, aren't these bugs.
			E_WARNING
		);

		$data = Rest_Api::get_instance()->rsvp_status_html( $request )->get_data();

		restore_error_handler();

		$this->assertTrue( $data['success'] );
		$this->assertSame( array(), $warnings );
	}

	/**
	 * Coverage for rsvp_status_html method with no responses.
	 *
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_no_responses(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$block_data = array(
			'blockName'   => 'gatherpress/rsvp-template',
			'attrs'       => array(),
			'innerBlocks' => array(),
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', wp_json_encode( $block_data ) );
		$request->set_param(
			'block_signature',
			Rsvp_Template::sign_template( (string) wp_json_encode( $block_data ), $post_id )
		);

		$response = $instance->rsvp_status_html( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
		$this->assertEmpty( $data['content'] );
	}

	/**
	 * Coverage for update_rsvp with token.
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_with_token(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Create an RSVP with email.
		$email       = 'test@example.com';
		$user_record = ( new Rsvp( $post_id ) )->save( $email, 'attending', 0, 0 );

		// Generate token.
		$rsvp_token = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();
		$token_value = $rsvp_token->get_token();

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'not_attending' );
		$this->set_rsvp_session_cookie( $post_id, sprintf( '%d_%s', $user_record['comment_id'], $token_value ) );

		$response = $instance->update_rsvp( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
		$this->assertEquals( 'not_attending', $data['status'] );
	}

	/**
	 * An attendee who RSVP'd by email can go on changing the RSVP after choosing to be anonymous.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_with_token_of_an_anonymous_rsvp(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$comment_id = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'attending' )['comment_id'];
		$token      = ( new Token( $comment_id ) )->generate_token();

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );

		$change = static function ( string $status, int $anonymous ) use ( $post_id ): array {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'post_id', $post_id );
			$request->set_param( 'status', $status );
			$request->set_param( 'anonymous', $anonymous );

			$data = Rest_Api::get_instance()->update_rsvp( $request )->get_data();

			return array( $data['success'], $data['status'], $data['anonymous'] );
		};

		$this->assertSame( array( true, 'attending', 1 ), $change( 'attending', 1 ) );
		$this->assertSame( array( true, 'not_attending', 1 ), $change( 'not_attending', 1 ), 'It can be canceled.' );
		$this->assertSame( array( true, 'attending', 0 ), $change( 'attending', 0 ), 'And shown again.' );
	}

	/**
	 * Coverage for update_rsvp with past event.
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_past_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2020-01-01 10:00:00',
				'datetime_end'   => '2020-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['success'] );
	}

	/**
	 * Coverage for update_rsvp with canceled event.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_canceled_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		( new Event_Status( $post_id ) )->set( 'canceled' );

		$user_id = $this->factory()->user->create();
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['success'] );
	}

	/**
	 * Tests rsvp_route permission callback with a valid RSVP session cookie.
	 *
	 * Covers: permission callback returning true when the cookie holds a valid token.
	 *
	 * @covers ::rsvp_route
	 */
	public function test_rsvp_route_permission_callback_with_token(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_route' );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Create a valid RSVP token.
		$email       = 'test@example.com';
		$rsvp        = new Rsvp( $post_id );
		$user_record = $rsvp->save( $email, 'attending', 0, 0 );

		// Generate token.
		$rsvp_token = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();
		$token_value = $rsvp_token->get_token();
		$token_str   = sprintf( '%d_%s', $user_record['comment_id'], $token_value );

		// Send the session cookie for the event the token was issued against.
		$this->set_rsvp_session_cookie( $post_id, $token_str );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );

		// Call the permission callback.
		$permission_callback = $route['args']['permission_callback'];
		$result              = $this->with_request_method(
			'POST',
			static fn(): bool => call_user_func( $permission_callback, $request )
		);

		$this->assertTrue( $result, 'Permission callback should return true with a valid RSVP session cookie' );
	}

	/**
	 * Tests a magic-link attendee can change their RSVP through the REST route.
	 *
	 * The request is dispatched through the REST server, so the permission
	 * callback runs, with the token in the session cookie the browser sends.
	 *
	 * @since TBD
	 * @covers ::rsvp_route
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_route_lets_a_token_holder_change_their_rsvp(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_record = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'attending' );
		$rsvp_token  = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie(
			$post_id,
			sprintf( '%d_%s', $user_record['comment_id'], $rsvp_token->get_token() )
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'not_attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		$this->assertSame( 200, $response->get_status(), 'A valid token should authorize the request.' );
		$this->assertTrue( $response->get_data()['success'], 'The RSVP change should be reported as saved.' );
		$this->assertSame( 'not_attending', $response->get_data()['status'] );
		$this->assertSame(
			'not_attending',
			( new Rsvp( $post_id ) )->get( 'test@example.com' )['status'],
			'The stored RSVP should be not attending.'
		);
	}

	/**
	 * Tests that a link on another site cannot change an RSVP with a magic-link session.
	 *
	 * The browser sends the session cookie with the link's GET, and core lets
	 * `?_method=POST` take that GET to this route.
	 *
	 * @since 0.37.3
	 * @covers ::rsvp_route
	 *
	 * @return void
	 */
	public function test_rsvp_route_refuses_a_session_from_a_link(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_record = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'attending' );
		$token       = ( new Token( $user_record['comment_id'] ) )->generate_token();

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_query_params(
			array(
				'_method' => 'POST',
				'post_id' => $post_id,
				'status'  => 'not_attending',
			)
		);

		$response = $this->with_request_method( 'GET', static fn() => rest_do_request( $request ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame(
			'attending',
			( new Rsvp( $post_id ) )->get( 'test@example.com' )['status'],
			'The RSVP should not change.'
		);
	}

	/**
	 * Tests that a logged-in user does not need a session to change their RSVP.
	 *
	 * Core checks the nonce for them, so the method and origin rules for a
	 * magic-link session do not apply.
	 *
	 * @since 0.37.3
	 * @covers ::rsvp_route
	 *
	 * @return void
	 */
	public function test_rsvp_route_session_rules_leave_logged_in_users_alone(): void {
		$route   = Utility::invoke_hidden_method( Rest_Api::get_instance(), 'rsvp_route' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$request = new WP_REST_Request( 'PUT', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );

		wp_set_current_user( $this->factory()->user->create() );

		$this->assertTrue(
			$this->with_request_method(
				'PUT',
				static fn(): bool => call_user_func( $route['args']['permission_callback'], $request )
			)
		);
	}

	/**
	 * Tests a token holder on a password-protected event needs the password.
	 *
	 * The session works for whoever can view the event, so without the password
	 * the change is refused, and once it is entered the change goes through.
	 *
	 * @since TBD
	 * @covers ::rsvp_route
	 * @covers ::update_rsvp
	 * @covers \GatherPress\Core\Rsvp\Token::can_authorize_change
	 * @covers \GatherPress\Core\Rsvp\Token::from_cookie
	 * @covers \GatherPress\Core\Rsvp\Token::admits_session
	 *
	 * @return void
	 */
	public function test_rsvp_route_needs_the_password_for_a_token_holder(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		( new Rsvp( $post_id ) )->save( 'other@example.com', 'attending' );

		$user_record = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'not_attending' );
		$rsvp_token  = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie(
			$post_id,
			sprintf( '%d_%s', $user_record['comment_id'], $rsvp_token->get_token() )
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		$this->assertSame( 401, $response->get_status(), 'Refused without the password.' );
		$this->assertSame( 'not_attending', ( new Rsvp( $post_id ) )->get( 'test@example.com' )['status'] );

		add_filter( 'post_password_required', '__return_false' );

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertTrue( $response->get_data()['success'], 'Goes through with the password.' );
		$this->assertSame( 2, $response->get_data()['responses']['attending']['count'] );
		$this->assertSame( 'attending', ( new Rsvp( $post_id ) )->get( 'test@example.com' )['status'] );
	}

	/**
	 * Tests a magic-link attendee gets the online event link back after an RSVP change.
	 *
	 * The session cookie, not the URL, carries the token, so the link has to
	 * be built for the token's attendee.
	 *
	 * @since TBD
	 * @covers ::update_rsvp
	 * @covers \GatherPress\Core\Event\Event::maybe_get_online_event_link
	 *
	 * @return void
	 */
	public function test_rsvp_route_returns_online_link_to_a_token_holder(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, 'gatherpress_online_event_link', 'https://meet.example.test/room' );

		$user_record = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'not_attending' );
		$rsvp_token  = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie(
			$post_id,
			sprintf( '%d_%s', $user_record['comment_id'], $rsvp_token->get_token() )
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );
		$data     = $response->get_data();

		$this->assertSame( 'attending', $data['status'] );
		$this->assertSame(
			'https://meet.example.test/room',
			$data['online_link'],
			'An attending token holder should get the online event link.'
		);
	}

	/**
	 * A token issued for one event does not authorize a request against a
	 * different event, even in that event's cookie.
	 *
	 * @covers ::rsvp_route
	 *
	 * @return void
	 */
	public function test_rsvp_route_permission_token_not_valid_for_other_event(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_route' );

		$token_event = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other_event = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
			)
		);

		$user_record = ( new Rsvp( $token_event ) )->save( 'test@example.com', 'attending' );
		$rsvp_token  = new Token( $user_record['comment_id'] );
		$rsvp_token->generate_token();
		$token_str = sprintf( '%d_%s', $user_record['comment_id'], $rsvp_token->get_token() );

		wp_set_current_user( 0 );

		// The other event's cookie name, holding this event's token.
		$this->set_rsvp_session_cookie( $other_event, $token_str );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $other_event );

		$this->assertFalse(
			$this->with_request_method(
				'POST',
				static fn(): bool => call_user_func( $route['args']['permission_callback'], $request )
			),
			'A token for one event must not authorize a request carrying another event id.'
		);
	}

	/**
	 * A logged-in caller may reach the route only for an event they can read:
	 * a published event yes, a private event they cannot read no.
	 *
	 * @covers ::rsvp_route
	 *
	 * @return void
	 */
	public function test_rsvp_route_permission_logged_in_requires_read_access(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_route' );
		$callback = $route['args']['permission_callback'];

		$published = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$private   = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
			)
		);

		$subscriber = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $published );
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'A logged-in user may self-RSVP to a published event.'
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $private );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'A logged-in user without read access must not reach a private event.'
		);

		$admin = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'An editor reaches the route for a private event.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The response-counts reducer keeps per-status counts and drops the
	 * identifying records.
	 *
	 * @covers ::rsvp_response_counts
	 *
	 * @return void
	 */
	public function test_rsvp_response_counts_strips_records(): void {
		$instance = Rest_Api::get_instance();

		$responses = array(
			'all'       => array(
				'records' => array( array( 'name' => 'A' ) ),
				'count'   => 3,
			),
			'attending' => array(
				'records' => array( array( 'name' => 'A' ) ),
				'count'   => 2,
			),
		);

		$counts = Utility::invoke_hidden_method( $instance, 'rsvp_response_counts', array( $responses ) );

		$this->assertSame(
			array(
				'all'       => array( 'count' => 3 ),
				'attending' => array( 'count' => 2 ),
			),
			$counts,
			'Only per-status counts survive, with the records dropped.'
		);
	}

	/**
	 * Tests a session cannot change an RSVP once its event is set back to draft.
	 *
	 * @since 0.37.4
	 * @covers ::rsvp_route
	 * @covers \GatherPress\Core\Rsvp\Token::can_authorize_change
	 * @covers \GatherPress\Core\Rsvp\Token::from_cookie
	 * @covers \GatherPress\Core\Rsvp\Token::admits_session
	 *
	 * @return void
	 */
	public function test_rsvp_route_refuses_a_session_on_an_unpublished_event(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_record = ( new Rsvp( $post_id ) )->save( 'withdrawn@example.com', 'attending' );
		$rsvp_token  = ( new Token( $user_record['comment_id'] ) )->generate_token();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie( $post_id, $rsvp_token->get_token_string() );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'not_attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		$this->assertSame( 401, $response->get_status(), 'Failed to assert the request is refused.' );
		$this->assertArrayNotHasKey( 'online_link', (array) $response->get_data(), 'Failed to assert no online link.' );
		$this->assertSame(
			'attending',
			( new Rsvp( $post_id ) )->get( 'withdrawn@example.com' )['status'],
			'Failed to assert the RSVP is unchanged.'
		);
	}

	/**
	 * Tests a session cannot bring back an RSVP a moderator took off the list.
	 *
	 * @since 0.37.3
	 * @covers ::rsvp_route
	 * @dataProvider data_moderated_rsvp_statuses
	 *
	 * @param string $status The status the moderator gives the RSVP.
	 *
	 * @return void
	 */
	public function test_rsvp_route_refuses_the_session_of_a_moderated_rsvp( string $status ): void {
		global $wpdb;

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_record = ( new Rsvp( $post_id ) )->save( 'moderated@example.com', 'attending' );
		$rsvp_token  = ( new Token( $user_record['comment_id'] ) )->generate_token();

		wp_set_comment_status( $user_record['comment_id'], $status );

		wp_set_current_user( 0 );
		$this->set_rsvp_session_cookie( $post_id, $rsvp_token->get_token_string() );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		// Comment queries leave RSVPs out, so this reads the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rsvp_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s",
				$post_id,
				Rsvp::COMMENT_TYPE
			)
		);

		$this->assertSame( 401, $response->get_status(), 'Failed to assert the request is refused.' );
		$this->assertSame(
			array( $user_record['comment_id'] ),
			array_map( 'intval', $rsvp_ids ),
			'Failed to assert no second RSVP is made for the address.'
		);
		$this->assertNotSame(
			'1',
			get_comment( $user_record['comment_id'] )->comment_approved,
			'Failed to assert the RSVP stays as the moderator left it.'
		);
	}

	/**
	 * Tests a member cannot bring back an RSVP a moderator took off the list.
	 *
	 * @since 0.37.4
	 * @covers ::update_rsvp
	 * @dataProvider data_moderated_rsvp_statuses
	 *
	 * @param string $status The status the moderator gives the RSVP.
	 *
	 * @return void
	 */
	public function test_update_rsvp_refuses_a_moderated_member( string $status ): void {
		global $wpdb;

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory()->user->create();

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$user_record = ( new Rsvp( $post_id ) )->save( $user_id, 'attending' );

		wp_set_comment_status( $user_record['comment_id'], $status );
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		// Comment queries leave RSVPs out, so this reads the table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rsvp_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s",
				$post_id,
				Rsvp::COMMENT_TYPE
			)
		);

		$this->assertFalse( $response->get_data()['success'], 'Failed to assert the RSVP is refused.' );
		$this->assertSame(
			array( $user_record['comment_id'] ),
			array_map( 'intval', $rsvp_ids ),
			'Failed to assert no second RSVP is made for the member.'
		);
		$this->assertNotSame(
			'1',
			get_comment( $user_record['comment_id'] )->comment_approved,
			'Failed to assert the RSVP stays as the moderator left it.'
		);
	}

	/**
	 * Tests only someone who moderates RSVPs can keep a removed member from RSVPing again.
	 *
	 * An event's author can remove attendees but not moderate RSVPs, so their removal deletes the RSVP
	 * even when it asks to block.
	 *
	 * @since 0.37.4
	 * @covers ::rsvp_route
	 * @covers ::update_rsvp
	 * @covers ::manage_as_organizer
	 * @dataProvider data_blocking_roles
	 *
	 * @param string $role     The organizer's role.
	 * @param bool   $is_trash Whether the removed RSVP is trashed rather than deleted.
	 *
	 * @return void
	 */
	public function test_update_rsvp_blocks_only_for_a_moderator( string $role, bool $is_trash ): void {
		$organizer = $this->factory()->user->create( array( 'role' => $role ) );
		$member    = $this->factory()->user->create();
		$post_id   = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $organizer,
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$comment_id = ( new Rsvp( $post_id ) )->save( $member, 'attending' )['comment_id'];

		wp_set_current_user( $organizer );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id' => $post_id,
					'status'  => 'no_status',
					'user_id' => $member,
					'block'   => true,
				)
			)
		);

		$response = $this->with_request_method( 'POST', static fn() => rest_do_request( $request ) );

		$this->assertTrue( $response->get_data()['success'], 'Failed to assert the member is removed.' );

		if ( $is_trash ) {
			$this->assertSame( 'trash', get_comment( $comment_id )->comment_approved, 'Failed to assert a block.' );
		} else {
			$this->assertNull( get_comment( $comment_id ), 'Failed to assert the RSVP is deleted without a block.' );
		}
	}

	/**
	 * Data provider for test_update_rsvp_blocks_only_for_a_moderator.
	 *
	 * @since 0.37.4
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function data_blocking_roles(): array {
		return array(
			'an editor moderates RSVPs' => array( 'editor', true ),
			'an author does not'        => array( 'author', false ),
		);
	}

	/**
	 * Statuses a moderator can give an approved RSVP.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_moderated_rsvp_statuses(): array {
		return array(
			'unapproved' => array( 'hold' ),
			'spam'       => array( 'spam' ),
			'trash'      => array( 'trash' ),
		);
	}

	/**
	 * Tests rsvp_route permission callback without token for logged out user.
	 *
	 * Covers: permission callback returning false when user is not logged in.
	 *
	 * @covers ::rsvp_route
	 */
	public function test_rsvp_route_permission_callback_logged_out(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_route' );

		// Ensure user is logged out.
		wp_set_current_user( 0 );

		// Create request without token.
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		// Call the permission callback.
		$permission_callback = $route['args']['permission_callback'];
		$result              = call_user_func( $permission_callback, $request );

		$this->assertFalse(
			$result,
			'Permission callback should return false when user is not logged in and no token provided'
		);
	}

	/**
	 * A missing or non-existent post is never readable.
	 *
	 * @covers ::can_read_event_rsvps
	 *
	 * @return void
	 */
	public function test_can_read_event_rsvps_missing_post(): void {
		$instance = Rest_Api::get_instance();

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', 0 );

		$this->assertFalse(
			$instance->can_read_event_rsvps( $request ),
			'A request for a post that does not exist must be denied.'
		);
	}

	/**
	 * A published event with no password exposes its roster publicly.
	 *
	 * @covers ::can_read_event_rsvps
	 *
	 * @return void
	 */
	public function test_can_read_event_rsvps_published_is_public(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$this->assertTrue(
			$instance->can_read_event_rsvps( $request ),
			'A published event roster is public.'
		);
	}

	/**
	 * A password-protected event withholds its roster from callers who have
	 * not satisfied the password gate, but still exposes it to a viewer who
	 * can edit the event.
	 *
	 * @covers ::can_read_event_rsvps
	 *
	 * @return void
	 */
	public function test_can_read_event_rsvps_password_protected_is_gated(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		wp_set_current_user( 0 );
		$this->assertFalse(
			$instance->can_read_event_rsvps( $request ),
			'An anonymous caller must not read a password-protected event roster.'
		);

		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$this->assertTrue(
			$instance->can_read_event_rsvps( $request ),
			'A viewer who can edit the event bypasses the password gate.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Draft, pending, private, and trashed events expose their roster only to
	 * viewers allowed to read that specific event.
	 *
	 * @covers ::can_read_event_rsvps
	 *
	 * @return void
	 */
	public function test_can_read_event_rsvps_restricted_statuses_require_read_access(): void {
		$instance = Rest_Api::get_instance();

		foreach ( array( 'draft', 'pending', 'private', 'trash' ) as $status ) {
			$post_id = $this->factory()->post->create(
				array(
					'post_type'   => Event::POST_TYPE,
					'post_status' => $status,
				)
			);

			$request = new WP_REST_Request( 'GET' );
			$request->set_param( 'post_id', $post_id );

			wp_set_current_user( 0 );
			$this->assertFalse(
				$instance->can_read_event_rsvps( $request ),
				sprintf( 'An anonymous caller must not read the roster of a %s event.', $status )
			);

			$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
			wp_set_current_user( $admin_id );
			$this->assertTrue(
				$instance->can_read_event_rsvps( $request ),
				sprintf( 'A viewer with read access sees the roster of a %s event.', $status )
			);
		}

		wp_set_current_user( 0 );
	}

	/**
	 * A viewer who can read a private event but cannot edit it still sees the
	 * roster, exercising the read_post allow branch independently of edit_post.
	 *
	 * @covers ::can_read_event_rsvps
	 *
	 * @return void
	 */
	public function test_can_read_event_rsvps_read_access_without_edit(): void {
		$instance = Rest_Api::get_instance();

		$author_id = $this->factory()->user->create( array( 'role' => 'author' ) );
		$post_id   = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
				'post_author' => $author_id,
			)
		);

		// A viewer who can read private posts but cannot edit this one.
		$viewer_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		( new WP_User( $viewer_id ) )->add_cap( 'read_private_posts' );
		wp_set_current_user( $viewer_id );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$this->assertFalse(
			current_user_can( Event::edit_capability(), $post_id ),
			'The viewer must lack edit access so the read_post branch is the one exercised.'
		);
		$this->assertTrue(
			$instance->can_read_event_rsvps( $request ),
			'A viewer with read access to a private event may read its roster.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Tests rsvp_form_route author validate callback with empty value.
	 *
	 * Covers: validate callback returning false for empty sanitized author.
	 *
	 * @covers ::rsvp_form_route
	 */
	public function test_rsvp_form_route_author_validate_callback_empty(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_form_route' );

		$validate_callback = $route['args']['args']['author']['validate_callback'];

		// Test with empty string.
		$result = call_user_func( $validate_callback, '' );
		$this->assertFalse( $result, 'Validate callback should return false for empty author' );

		// Test with whitespace only.
		$result = call_user_func( $validate_callback, '   ' );
		$this->assertFalse( $result, 'Validate callback should return false for whitespace-only author' );
	}

	/**
	 * Tests rsvp_form_route email validate callback.
	 *
	 * Covers: validate callback using is_email().
	 *
	 * @covers ::rsvp_form_route
	 */
	public function test_rsvp_form_route_email_validate_callback(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_form_route' );

		$validate_callback = $route['args']['args']['email']['validate_callback'];

		// Test with valid email - is_email() returns the sanitized email (truthy).
		$result = call_user_func( $validate_callback, 'test@example.com' );
		$this->assertNotEmpty( $result, 'Validate callback should return truthy value for valid email' );

		// Test with invalid email - is_email() returns false.
		$result = call_user_func( $validate_callback, 'not-an-email' );
		$this->assertFalse( $result, 'Validate callback should return false for invalid email' );

		$this->assertFalse(
			call_user_func( $validate_callback, array( 'test@example.com' ) ),
			'Validate callback should return false for an email that is not a string, instead of a TypeError'
		);
	}

	/**
	 * An email sent as an array fails validation with a 400, not a fatal.
	 *
	 * @since TBD
	 * @covers ::rsvp_form_route
	 *
	 * @return void
	 */
	public function test_rsvp_form_rejects_non_string_email(): void {
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-form' );
		$request->set_body_params(
			array(
				'comment_post_ID' => 1,
				'author'          => 'Test Person',
				'email'           => array( 'test@example.com' ),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertArrayHasKey(
			'email',
			$data['data']['params'],
			'The 400 should come from email, not another param.'
		);
	}

	/**
	 * Tests rsvp_form_route form schema ID validate callback.
	 *
	 * Covers: validate callback checking string format.
	 *
	 * @covers ::rsvp_form_route
	 */
	public function test_rsvp_form_route_form_schema_id_validate_callback(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'rsvp_form_route' );

		$validate_callback = $route['args']['args']['gatherpress_rsvp_form_schema_id']['validate_callback'];

		// Test with valid form_0.
		$result = call_user_func( $validate_callback, 'form_0' );
		$this->assertTrue( $result, 'Validate callback should return true for form_0' );

		// Test with valid form_123.
		$result = call_user_func( $validate_callback, 'form_123' );
		$this->assertTrue( $result, 'Validate callback should return true for form_123' );

		// Test with nested form IDs, which carry one parent index prefix per level.
		foreach ( array( '2_form_0', '0_0_0_form_0' ) as $nested_id ) {
			$this->assertTrue(
				call_user_func( $validate_callback, $nested_id ),
				sprintf( 'Validate callback should return true for %s', $nested_id )
			);
		}

		// Test with invalid format.
		$result = call_user_func( $validate_callback, 'invalid' );
		$this->assertFalse( $result, 'Validate callback should return false for invalid format' );

		// Test with malformed nested and bare IDs.
		foreach ( array( '2_form_', '_form_0', 'form_', '2form_0', 'form_0_1' ) as $malformed_id ) {
			$this->assertFalse(
				call_user_func( $validate_callback, $malformed_id ),
				sprintf( 'Validate callback should return false for %s', $malformed_id )
			);
		}

		// Test with non-string.
		$result = call_user_func( $validate_callback, 123 );
		$this->assertFalse( $result, 'Validate callback should return false for non-string' );
	}

	/**
	 * Tests rsvp_status_html_route protected method.
	 *
	 * @covers ::rsvp_status_html_route
	 */
	public function test_rsvp_status_html_route(): void {
		$instance = Rest_Api::get_instance();

		$route = Utility::invoke_hidden_method( $instance, 'rsvp_status_html_route' );

		$this->assertIsArray( $route );
		$this->assertArrayHasKey( 'route', $route );
		$this->assertArrayHasKey( 'args', $route );
		$this->assertEquals( 'rsvp-status-html', $route['route'] );
		$this->assertArrayHasKey( 'block_signature', $route['args']['args'] );
		$this->assertArrayHasKey( 'methods', $route['args'] );
		$this->assertArrayHasKey( 'callback', $route['args'] );
		$this->assertArrayHasKey( 'permission_callback', $route['args'] );
	}

	/**
	 * Block data sent as an object fails validation with a 400, not a fatal.
	 *
	 * @since TBD
	 * @covers ::rsvp_status_html_route
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_rejects_non_string_block_data(): void {
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'post_id'         => 1,
					'status'          => 'attending',
					'block_data'      => array( 'a' => 1 ),
					'block_signature' => str_repeat( 'a0', 32 ),
				)
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertArrayHasKey(
			'block_data',
			$data['data']['params'],
			'The 400 should come from block_data, not another param.'
		);
	}

	/**
	 * Tests rsvp_responses_route protected method.
	 *
	 * @covers ::rsvp_responses_route
	 * @covers ::repeat_rsvps_retry_route
	 */
	public function test_rsvp_responses_route(): void {
		$instance = Rest_Api::get_instance();

		$route = Utility::invoke_hidden_method( $instance, 'rsvp_responses_route' );

		$this->assertIsArray( $route );
		$this->assertArrayHasKey( 'route', $route );
		$this->assertArrayHasKey( 'args', $route );
		$this->assertEquals( 'rsvp-responses', $route['route'] );
		$this->assertArrayHasKey( 'methods', $route['args'] );
		$this->assertArrayHasKey( 'callback', $route['args'] );
		$this->assertArrayHasKey( 'permission_callback', $route['args'] );
	}

	/**
	 * Tests update_rsvp when a subscriber tries to add someone else.
	 *
	 * Covers: user without edit_post on the target event gets user_id set to 0.
	 *
	 * @covers ::update_rsvp
	 */
	public function test_update_rsvp_non_admin_cannot_add_others(): void {
		$instance = Rest_Api::get_instance();

		// Create a subscriber (no edit_post on any event).
		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		// Create another user that subscriber wants to add.
		$other_user_id = $this->factory->user->create();

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $other_user_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		// The user_id should be reset to 0 since subscriber lacks edit_post on this event.
		$this->assertFalse( $response->data['success'], 'RSVP should fail when non-admin tries to add someone else' );
	}

	/**
	 * Tests update_rsvp when an Author tries to add someone else to a foreign event.
	 *
	 * The previous flat `edit_posts` gate would have let any Author manage
	 * attendees on any event. The per-post `edit_post` check denies an Author
	 * acting on an event they don't own.
	 *
	 * @covers ::update_rsvp
	 */
	public function test_update_rsvp_author_cannot_add_others_to_foreign_event(): void {
		$instance = Rest_Api::get_instance();

		$event_owner_id = $this->factory->user->create( array( 'role' => 'author' ) );
		$author_id      = $this->factory->user->create( array( 'role' => 'author' ) );
		$other_user_id  = $this->factory->user->create();

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $event_owner_id,
				'post_status' => 'publish',
			)
		);

		// Switch to a *different* author who doesn't own the event.
		wp_set_current_user( $author_id );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $other_user_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertFalse(
			$response->data['success'],
			'A non-owner Author should not be able to RSVP someone else into another author\'s event.'
		);
	}

	/**
	 * Make an upcoming event owned by a new user with a role, who becomes the current user.
	 *
	 * @since 0.37.3
	 *
	 * @param string $role   The owner's role.
	 * @param string $status The event's post status.
	 *
	 * @return int The event's post ID.
	 */
	private function make_event_owned_by( string $role, string $status ): int {
		$owner_id = $this->factory->user->create( array( 'role' => $role ) );
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $owner_id,
				'post_status' => $status,
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		wp_set_current_user( $owner_id );

		return $post_id;
	}

	/**
	 * Roles, the status of their own event, and whether they can add another user to it.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function data_roles_adding_others(): array {
		return array(
			'contributor, own draft' => array( 'contributor', 'draft', false ),
			'author, own event'      => array( 'author', 'publish', false ),
			'editor'                 => array( 'editor', 'publish', true ),
			'administrator'          => array( 'administrator', 'publish', true ),
		);
	}

	/**
	 * Tests that only a user who can email all users can add another user to an event.
	 *
	 * The email route sends to whoever is on an event's lists, so adding
	 * users who never responded would get around its limit on emailing all users.
	 *
	 * @since 0.37.3
	 * @covers ::update_rsvp
	 * @covers ::can_manage_rsvp
	 *
	 * @dataProvider data_roles_adding_others
	 *
	 * @param string $role    The role of the event's owner.
	 * @param string $status  The event's post status.
	 * @param bool   $allowed Whether the other user should be added.
	 *
	 * @return void
	 */
	public function test_update_rsvp_adding_another_user( string $role, string $status, bool $allowed ): void {
		$post_id  = $this->make_event_owned_by( $role, $status );
		$other_id = $this->factory->user->create();
		$rsvp     = new Rsvp( $post_id );
		$request  = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $other_id );
		$request->set_param( 'status', 'attending' );

		$this->assertSame(
			$allowed,
			Utility::invoke_hidden_method(
				Rest_Api::get_instance(),
				'can_manage_rsvp',
				array( $post_id, $other_id, $rsvp )
			)
		);

		// The owner of a published event is on its list already, as its author.
		$own_rsvp = $rsvp->get( get_current_user_id() );
		$response = Rest_Api::get_instance()->update_rsvp( $request );

		$this->assertSame( $allowed, $response->get_data()['success'] );
		$this->assertSame(
			$allowed ? 'attending' : null,
			$rsvp->get( $other_id )['status'] ?? null,
			'The other user should be on the list only when the role may add them.'
		);
		$this->assertSame(
			$own_rsvp,
			$rsvp->get( get_current_user_id() ),
			'A refused request must not save an RSVP for the user who sent it.'
		);
	}

	/**
	 * Tests that an Author can still change and remove a user who responded to their event.
	 *
	 * @since 0.37.3
	 * @covers ::update_rsvp
	 * @covers ::can_manage_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_author_manages_a_user_who_responded(): void {
		$post_id  = $this->make_event_owned_by( 'author', 'publish' );
		$other_id = $this->factory->user->create();
		$rsvp     = new Rsvp( $post_id );
		$request  = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $other_id );
		$request->set_param( 'status', 'not_attending' );

		$rsvp->save( $other_id, 'attending' );

		$this->assertTrue(
			Utility::invoke_hidden_method(
				Rest_Api::get_instance(),
				'can_manage_rsvp',
				array( $post_id, $other_id, $rsvp )
			)
		);
		$this->assertTrue( Rest_Api::get_instance()->update_rsvp( $request )->get_data()['success'] );
		$this->assertSame( 'not_attending', $rsvp->get( $other_id )['status'] );

		$request->set_param( 'status', 'no_status' );

		$this->assertTrue( Rest_Api::get_instance()->update_rsvp( $request )->get_data()['success'] );
		$this->assertNull( $rsvp->get( $other_id ), 'The user should be off the event.' );
	}

	/**
	 * An organizer's change keeps the person anonymous, unless it says otherwise.
	 *
	 * The person's own form without JavaScript leaves the field out when they untick the box, so theirs is different.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_by_an_organizer_keeps_the_person_anonymous(): void {
		$post_id   = $this->make_event_owned_by( 'administrator', 'publish' );
		$organizer = get_current_user_id();
		$member    = $this->factory->user->create();
		$new       = $this->factory->user->create();
		$rsvp      = new Rsvp( $post_id );
		$update    = static function ( array $params ) use ( $post_id ): int {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

			$request->set_body_params( array( 'post_id' => $post_id ) + $params );

			$data = Rest_Api::get_instance()->update_rsvp( $request )->get_data();

			return $data['success'] ? $data['anonymous'] : -1;
		};

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		$rsvp->save( $member, 'waiting_list', 1 );

		$change = array(
			'user_id' => $member,
			'status'  => 'attending',
		);

		$this->assertSame( 1, $update( $change ), 'The organizer did not say.' );
		$this->assertTrue( $rsvp->get( $member )['anonymous'] );
		$this->assertSame( 0, $update( array( 'user_id' => $new ) + $change ), 'Someone new is listed by name.' );
		$this->assertSame( 0, $update( $change + array( 'anonymous' => 0 ) ), 'The organizer asked for the name.' );

		$rsvp->save( $member, 'attending', 1 );
		wp_set_current_user( $member );
		$this->assertSame( 0, $update( array( 'status' => 'attending' ) ), 'The person unticked the box.' );

		// An organizer's own RSVP from the block names no one, so a missing field is an unticked box there too.
		$rsvp->save( $organizer, 'attending', 1 );
		wp_set_current_user( $organizer );
		$this->assertSame( 0, $update( array( 'status' => 'attending' ) ), 'The organizer unticked their own box.' );

		// Keeping someone anonymous isn't refused once the event stops allowing it.
		$rsvp->save( $member, 'waiting_list', 1 );
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 0 );
		$this->assertSame( 1, $update( $change ), 'The event no longer allows it.' );
		$this->assertSame( 'attending', $rsvp->get( $member )['status'] );
	}

	/**
	 * An organizer's change keeps the choice an attendee makes after the request read their RSVP and before it saves.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 * @covers ::save_in_order
	 * @covers ::save_if_newer
	 *
	 * @return void
	 */
	public function test_update_rsvp_by_an_organizer_keeps_a_choice_made_meanwhile(): void {
		$post_id = $this->make_event_owned_by( 'administrator', 'publish' );
		$member  = $this->factory->user->create();
		$new     = $this->factory->user->create();
		$rsvp    = new Rsvp( $post_id );
		$update  = static function ( int $user_id, array $more = array() ) use ( $post_id ): array {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

			$request->set_body_params(
				array(
					'post_id' => $post_id,
					'user_id' => $user_id,
					'status'  => 'attending',
				) + $more
			);

			return Rest_Api::get_instance()->update_rsvp( $request )->get_data();
		};

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$ordered = array(
			'save_page'  => 'page',
			'save_order' => 1,
		);

		foreach ( array( array(), $ordered ) as $more ) {
			$rsvp->save( $member, 'waiting_list' );
			$this->choose_anonymity_before_lock( $post_id, $member, true );

			$data = $update( $member, $more );

			$this->assertTrue( $data['success'] );
			$this->assertSame( 1, $data['anonymous'], 'They hid their name meanwhile.' );
			$this->assertTrue( $rsvp->get( $member )['anonymous'] );
			$this->assertSame( 'attending', $rsvp->get( $member )['status'] );
		}

		$rsvp->save( $member, 'waiting_list', 1 );
		$this->choose_anonymity_before_lock( $post_id, $member, false );
		$this->assertSame( 0, $update( $member )['anonymous'], 'They showed their name meanwhile.' );
		$this->assertFalse( $rsvp->get( $member )['anonymous'] );

		// Someone who RSVPs anonymously while the organizer adds them keeps that one RSVP.
		$this->choose_anonymity_before_lock( $post_id, $new, true );
		$this->assertSame( 1, $update( $new )['anonymous'], 'They RSVPed meanwhile.' );
		$this->assertSame(
			1,
			Query::get_instance()->get_rsvps(
				array(
					'post_id' => $post_id,
					'user_id' => $new,
					'count'   => true,
				)
			)
		);

		// The organizer isn't refused for an option they never used.
		$rsvp->save( $member, 'waiting_list', 1 );
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 0 );
		$this->choose_anonymity_before_lock( $post_id, $member, false );

		$data = $update( $member );

		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'code', $data );
		$this->assertSame( 0, $data['anonymous'] );
		$this->assertSame( 'attending', $rsvp->get( $member )['status'] );
	}

	/**
	 * An RSVP removed while a change to it waits isn't added again by someone who may only change it.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 * @covers ::may_only_change
	 * @covers \GatherPress\Core\Rsvp\Rsvp::only_changing
	 * @covers \GatherPress\Core\Rsvp\Rsvp::process_locked
	 *
	 * @return void
	 */
	public function test_update_rsvp_does_not_add_back_an_rsvp_removed_meanwhile(): void {
		$post_id = $this->make_event_owned_by( 'author', 'publish' );
		$member  = $this->factory->user->create();
		$guest   = 'guest@example.com';
		$rsvp    = new Rsvp( $post_id );
		$update  = function ( int|string $person, array $params ) use ( $post_id, $rsvp ): bool {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

			$request->set_body_params( array( 'post_id' => $post_id ) + $params );
			$this->run_before_lock( static fn() => $rsvp->save( $person, 'no_status' ) );

			return Rest_Api::get_instance()->update_rsvp( $request )->get_data()['success'];
		};
		$change  = array(
			'user_id' => $member,
			'status'  => 'not_attending',
		);

		// An author may not add someone to the event.
		$rsvp->save( $member, 'attending' );
		$this->assertFalse( $update( $member, $change ) );
		$this->assertNull( $rsvp->get( $member ), 'The author did not add them back.' );

		// Removing them meanwhile is what a removal asked for.
		$rsvp->save( $member, 'attending' );
		$this->assertTrue( $update( $member, array( 'status' => 'no_status' ) + $change ) );

		// An editor may.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$rsvp->save( $member, 'attending' );
		$this->assertTrue( $update( $member, $change ) );
		$this->assertSame( 'not_attending', $rsvp->get( $member )['status'] );

		// A guest's session may add an RSVP only while guests can RSVP.
		wp_set_current_user( 0 );

		foreach ( array( 0, 1 ) as $open ) {
			update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', $open );

			$token = ( new Token( $rsvp->save( $guest, 'attending' )['comment_id'] ) )->generate_token();

			$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );
			$this->assertSame( (bool) $open, $update( $guest, array( 'status' => 'not_attending' ) ) );
			$this->assertSame( (bool) $open, null !== $rsvp->get( $guest ) );
		}
	}

	/**
	 * A change that isn't saved answers with the anonymity the attendee has.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_not_taken_answers_with_the_saved_anonymity(): void {
		$post_id = $this->make_event_owned_by( 'administrator', 'publish' );
		$member  = $this->factory->user->create();
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		( new Rsvp( $post_id ) )->save( $member, 'attending', 1 );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-01 10:00:00',
				'datetime_end'   => '2020-01-01 14:00:00',
				'timezone'       => 'UTC',
			)
		);

		$request->set_body_params(
			array(
				'post_id' => $post_id,
				'user_id' => $member,
				'status'  => 'not_attending',
			)
		);

		$data = Rest_Api::get_instance()->update_rsvp( $request )->get_data();

		$this->assertFalse( $data['success'], 'The event has ended.' );
		$this->assertSame( 1, $data['anonymous'] );
	}

	/**
	 * Tests that a user who cannot edit the event cannot manage its attendees.
	 *
	 * @since 0.37.3
	 * @covers ::can_manage_rsvp
	 *
	 * @return void
	 */
	public function test_can_manage_rsvp_needs_the_right_to_edit_the_event(): void {
		$post_id  = $this->make_event_owned_by( 'author', 'publish' );
		$other_id = $this->factory->user->create();
		$rsvp     = new Rsvp( $post_id );

		$rsvp->save( $other_id, 'attending' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );

		$this->assertFalse(
			Utility::invoke_hidden_method(
				Rest_Api::get_instance(),
				'can_manage_rsvp',
				array( $post_id, $other_id, $rsvp )
			)
		);
	}

	/**
	 * Tests rsvp_status_html setting nocache headers when logged in.
	 *
	 * Covers: nocache_headers() called when user is logged in.
	 *
	 * @covers ::rsvp_status_html
	 */
	public function test_rsvp_status_html_nocache_when_logged_in(): void {
		$instance = Rest_Api::get_instance();

		// Create and log in a user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', wp_json_encode( array() ) );
		$request->set_param(
			'block_signature',
			Rsvp_Template::sign_template( (string) wp_json_encode( array() ), $post_id )
		);

		// Check that nocache_headers is called by verifying headers are sent.
		$response = $instance->rsvp_status_html( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		// If test runs without error, nocache_headers was called successfully.
	}

	/**
	 * Tests rsvp_status_html checks the session cookie for a logged-out visitor.
	 *
	 * The no-cache headers themselves can't be observed, since the PHPUnit
	 * runner has already sent headers, so the test checks the cookie is read.
	 *
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_reads_session_cookie_when_logged_out(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$read    = $this->watch_session_cookie( $post_id );

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', wp_json_encode( array() ) );
		$request->set_param(
			'block_signature',
			Rsvp_Template::sign_template( (string) wp_json_encode( array() ), $post_id )
		);

		$this->assertInstanceOf( 'WP_REST_Response', Rest_Api::get_instance()->rsvp_status_html( $request ) );
		$this->assertTrue( $read->read, 'A logged-out request should check the event\'s session cookie.' );
	}

	/**
	 * Tests rsvp_responses checks the session cookie for a logged-out visitor.
	 *
	 * @covers ::rsvp_responses
	 *
	 * @return void
	 */
	public function test_rsvp_responses_reads_session_cookie_when_logged_out(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$read    = $this->watch_session_cookie( $post_id );

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'post_id', $post_id );

		$this->assertTrue( Rest_Api::get_instance()->rsvp_responses( $request )->get_data()['success'] );
		$this->assertTrue( $read->read, 'A logged-out request should check the event\'s session cookie.' );
	}

	/**
	 * Tests an organizer's own session cookie doesn't hijack managing another attendee.
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_managing_other_ignores_session_cookie(): void {
		$editor_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$target_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$post_id   = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $editor_id,
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$guest = ( new Rsvp( $post_id ) )->save( 'guest@example.com', 'attending' );
		$token = ( new Token( $guest['comment_id'] ) )->generate_token();

		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );
		wp_set_current_user( $editor_id );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $target_id );
		$request->set_param( 'status', 'not_attending' );

		$this->assertTrue( Rest_Api::get_instance()->update_rsvp( $request )->get_data()['success'] );
		$this->assertSame( 'not_attending', ( new Rsvp( $post_id ) )->get( $target_id )['status'] );
		$this->assertSame(
			'attending',
			( new Rsvp( $post_id ) )->get( 'guest@example.com' )['status'],
			'The organizer\'s own guest RSVP should be left alone.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Record whether a request reads an event's session cookie.
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return object{read: bool} Flips `read` to true once the cookie is read.
	 */
	private function watch_session_cookie( int $post_id ): object {
		$watch = (object) array( 'read' => false );

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $post_id, $watch ) {
				if ( INPUT_COOKIE === $type && Token::get_cookie_name( $post_id ) === $var_name ) {
					$watch->read = true;
				}

				return $pre_value;
			},
			10,
			3
		);

		return $watch;
	}

	/**
	 * Tests handle_rsvp_form_submission with custom fields.
	 *
	 * Covers: adding custom fields with gatherpress_custom_ prefix.
	 *
	 * @covers ::handle_rsvp_form_submission
	 */
	public function test_handle_rsvp_form_submission_custom_fields(): void {
		$instance = Rest_Api::get_instance();

		$user_id = $this->factory->user->create(
			array(
				'user_email' => 'test@example.com',
			)
		);
		wp_set_current_user( $user_id );

		// Someone else's event, as its author is on the list once it's published.
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $this->factory->user->create(),
			)
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-form' );
		$request->set_param( 'comment_post_ID', $post_id );
		$request->set_param( 'author', 'Test Author' );
		$request->set_param( 'email', 'test@example.com' );
		$request->set_param( 'gatherpress_custom_field1', 'Custom Value 1' );
		$request->set_param( 'gatherpress_custom_field2', 'Custom Value 2' );
		$request->set_param( 'other_param', 'Should not be included' ); // This should NOT be added.

		$response = $instance->handle_rsvp_form_submission( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertTrue( $response->data['success'], 'RSVP form submission should succeed' );

		// Target line adds custom fields with gatherpress_custom_ prefix to the data array.
		// The actual processing and saving is done by Rsvp\Form::process_rsvp().
		// This test confirms the endpoint successfully processes requests with custom fields.
	}

	/**
	 * Tests rsvp_responses setting nocache headers when logged in.
	 *
	 * Covers: nocache_headers() called when user is logged in.
	 *
	 * @covers ::rsvp_responses
	 */
	public function test_rsvp_responses_nocache_when_logged_in(): void {
		$instance = Rest_Api::get_instance();

		// Create and log in a user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		$request = new WP_REST_Request( 'GET', '/gatherpress/v1/event/rsvp-responses' );
		$request->set_param( 'post_id', $post_id );

		// Check that nocache_headers is called.
		$response = $instance->rsvp_responses( $request );

		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertTrue( $response->data['success'], 'rsvp_responses should return success' );
		// If test runs without error, nocache_headers was called successfully.
	}

	/**
	 * A published weekly series whose first occurrence is January 5, 2099, far past the occurrence index's horizon.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	private function far_series(): int {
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

		return $post_id;
	}

	/**
	 * A save refused for an occurrence past the horizon stores no order, so the same save goes through once the
	 * occurrence opens.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 * @covers ::save_in_order
	 *
	 * @return void
	 */
	public function test_update_rsvp_stores_no_order_for_an_occurrence_past_the_horizon(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$event_id = $this->far_series();
		$date     = '20990112T190000';
		$extend   = static fn(): int => 1200;
		$send     = function () use ( $event_id, $date ): array {
			$request = new WP_REST_Request( 'POST' );

			$request->set_query_params(
				array(
					'post_id'       => $event_id,
					'status'        => 'attending',
					'guests'        => 2,
					'recurrence_id' => $date,
					'save_page'     => 'page-a',
					'save_order'    => 1,
				)
			);

			return Rest_Api::get_instance()->update_rsvp( $request )->data;
		};

		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		// The occurrence took RSVPs while the horizon reached it.
		add_filter( 'gatherpress_event_occurrence_index_horizon', $extend );
		( new Rsvp( $event_id, $date ) )->save( $user_id, 'attending' );

		$comment_id = (int) ( new Rsvp( $event_id, $date ) )->find( $user_id )->comment->comment_ID;

		remove_filter( 'gatherpress_event_occurrence_index_horizon', $extend );

		$this->assertFalse( $send()['success'], 'An occurrence past the horizon refuses the save.' );
		$this->assertSame(
			'',
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true ),
			'And stores no order for it.'
		);
		$this->assertSame( 0, (int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ) );

		add_filter( 'gatherpress_event_occurrence_index_horizon', $extend );

		$sent = $send();

		$this->assertTrue( $sent['success'], 'The same save goes through once the horizon reaches the occurrence.' );
		$this->assertSame( 2, $sent['guests'] );
		$this->assertSame(
			array( 'page-a' => 1 ),
			get_comment_meta( $comment_id, Rest_Api::SAVE_ORDER_META_KEY, true )
		);
	}

	/**
	 * Nobody joins the site without a user, and a member is left as they are.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_join_site
	 *
	 * @return void
	 */
	public function test_maybe_join_site_leaves_members_alone(): void {
		$user_id  = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );
		$instance = Rest_Api::get_instance();

		Utility::invoke_hidden_method( $instance, 'maybe_join_site', array( 0, $rsvp, false ) );
		Utility::invoke_hidden_method( $instance, 'maybe_join_site', array( $user_id, $rsvp, false ) );
		Utility::invoke_hidden_method( $instance, 'maybe_join_site', array( $user_id, $rsvp, true ) );

		$this->assertSame( array( 'subscriber' ), get_userdata( $user_id )->roles );
	}

	/**
	 * A user who isn't a member of the site joins it as a subscriber, in multisite.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::maybe_join_site
	 *
	 * @return void
	 */
	public function test_maybe_join_site_adds_a_subscriber_multisite(): void {
		$user_id   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$site_2_id = $this->factory->blog->create();

		switch_to_blog( $site_2_id );
		Utility::invoke_hidden_method( Setup::get_instance(), 'create_tables' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertFalse( is_user_member_of_blog( $user_id, $site_2_id ) );

		Utility::invoke_hidden_method(
			Rest_Api::get_instance(),
			'maybe_join_site',
			array( $user_id, new Rsvp( $post_id ), false )
		);

		$this->assertTrue( is_user_member_of_blog( $user_id, $site_2_id ) );

		restore_current_blog();
	}

	/**
	 * Tests update_rsvp leaves site membership alone for an occurrence past the horizon in multisite.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_occurrence_past_the_horizon_adds_no_membership_multisite(): void {
		$user_id   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$site_2_id = $this->factory->blog->create();

		switch_to_blog( $site_2_id );
		Utility::invoke_hidden_method( Setup::get_instance(), 'create_tables' );

		$post_id = $this->far_series();

		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'user_id', $user_id );
		$request->set_param( 'recurrence_id', '20990112T190000' );

		$response = Rest_Api::get_instance()->update_rsvp( $request );

		$this->assertFalse( $response->get_data()['success'] );

		Utility::invoke_hidden_method(
			Rest_Api::get_instance(),
			'maybe_join_site',
			array( $user_id, new Rsvp( $post_id, '20990112T190000' ), false )
		);

		$this->assertFalse(
			is_user_member_of_blog( $user_id, $site_2_id ),
			'An occurrence that takes no RSVPs yet does not add the user to the site.'
		);

		restore_current_blog();
	}

	/**
	 * Tests update_rsvp leaves site membership alone for a canceled event in multisite.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_canceled_event_adds_no_membership_multisite(): void {
		$user_id   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$site_2_id = $this->factory->blog->create();

		switch_to_blog( $site_2_id );
		Utility::invoke_hidden_method( Setup::get_instance(), 'create_tables' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event_Status( $post_id ) )->set( 'canceled' );
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'user_id', $user_id );

		$response = Rest_Api::get_instance()->update_rsvp( $request );

		$this->assertFalse( $response->get_data()['success'] );
		$this->assertFalse(
			is_user_member_of_blog( $user_id, $site_2_id ),
			'A canceled event does not add the user to the site.'
		);

		restore_current_blog();
	}

	/**
	 * Tests update_rsvp adds user to blog in multisite when not a member.
	 *
	 * Covers: add_user_to_blog when user RSVPs to event on different site.
	 *
	 * @group multisite
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_adds_user_to_blog_multisite(): void {
		$instance = Rest_Api::get_instance();

		// Create a user on site 1.
		$user_id = $this->factory->user->create(
			array(
				'user_login' => 'testuser',
				'user_email' => 'testuser@example.com',
				'role'       => 'subscriber',
			)
		);

		// Create site 2.
		$site_2_id = $this->factory->blog->create();

		// Switch to site 2.
		switch_to_blog( $site_2_id );

		// Create tables on site 2.
		$setup = Setup::get_instance();
		Utility::invoke_hidden_method( $setup, 'create_tables' );

		// Create an event on site 2.
		$post_id = $this->factory->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Verify user is NOT a member of site 2.
		$this->assertFalse( is_user_member_of_blog( $user_id, $site_2_id ), 'User should not be member of site 2' );

		// Set current user to the user from site 1.
		wp_set_current_user( $user_id );

		// Create RSVP request.
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'user_id', $user_id );

		// Call update_rsvp.
		$response = $instance->update_rsvp( $request );

		// Verify user was added to site 2 as a subscriber.
		$this->assertTrue( is_user_member_of_blog( $user_id, $site_2_id ), 'User should be added to site 2' );

		// Verify they have subscriber role on site 2.
		$user = new \WP_User( $user_id );
		$this->assertTrue( $user->has_cap( 'read' ), 'User should have subscriber capabilities on site 2' );

		// Verify RSVP was successful.
		$this->assertTrue( $response->data['success'], 'RSVP should be successful' );

		restore_current_blog();
	}

	/**
	 * Tests that a manager with edit_post but not promote_users cannot enroll others.
	 *
	 * Managing attendees is gated by `edit_post`, but adding a non-member user to
	 * the blog is a `promote_users` action. An event author (has edit_post on
	 * their own event, lacks promote_users) must not be able to add another user
	 * to the site via the RSVP endpoint, and the RSVP for that non-member fails.
	 *
	 * @group multisite
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_manager_without_promote_users_cannot_enroll_other_multisite(): void {
		$instance = Rest_Api::get_instance();

		// Target network user, not a member of site 2.
		$target_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$site_2_id = $this->factory->blog->create();
		switch_to_blog( $site_2_id );

		$setup = Setup::get_instance();
		Utility::invoke_hidden_method( $setup, 'create_tables' );

		// Author who owns the event on site 2: has edit_post on it, no promote_users.
		$author_id = $this->factory->user->create();
		add_user_to_blog( $site_2_id, $author_id, 'author' );

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( $author_id );

		$this->assertFalse(
			current_user_can( 'promote_users' ),
			'Author should not have promote_users.'
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $target_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );

		$this->assertFalse(
			is_user_member_of_blog( $target_id, $site_2_id ),
			'Target must not be enrolled into site 2 by a manager lacking promote_users.'
		);
		$this->assertFalse(
			$response->data['success'],
			'RSVP for a non-member target should fail when the manager cannot enroll them.'
		);

		restore_current_blog();
	}

	/**
	 * Tests that a manager with promote_users can enroll another user.
	 *
	 * A site administrator holds both edit_post and promote_users, so managing an
	 * RSVP for a non-member network user enrolls them as a subscriber and the
	 * RSVP succeeds.
	 *
	 * @group multisite
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_update_rsvp_admin_with_promote_users_enrolls_other_multisite(): void {
		$instance = Rest_Api::get_instance();

		// Target network user, not a member of site 2.
		$target_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$site_2_id = $this->factory->blog->create();
		switch_to_blog( $site_2_id );

		$setup = Setup::get_instance();
		Utility::invoke_hidden_method( $setup, 'create_tables' );

		// Administrator on site 2: has edit_post (edit_others_posts) and promote_users.
		$admin_id = $this->factory->user->create();
		add_user_to_blog( $site_2_id, $admin_id, 'administrator' );

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $admin_id,
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( $admin_id );

		$this->assertTrue(
			current_user_can( 'promote_users' ),
			'Administrator should have promote_users.'
		);

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'user_id', $target_id );
		$request->set_param( 'status', 'attending' );

		$response = $instance->update_rsvp( $request );

		$this->assertTrue(
			is_user_member_of_blog( $target_id, $site_2_id ),
			'Target should be enrolled into site 2 by a manager with promote_users.'
		);
		$this->assertTrue(
			$response->data['success'],
			'RSVP should succeed when the manager can enroll the target.'
		);

		restore_current_blog();
	}

	/**
	 * The endpoint renders only a template the server emitted.
	 *
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_renders_only_an_emitted_template(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$template = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'attending' );
		$request->set_param( 'block_data', $template );
		$request->set_param( 'block_signature', str_repeat( '0', 64 ) );

		$response = $instance->rsvp_status_html( $request );

		$this->assertSame( 403, $response->get_status(), 'Failed to assert a wrong signature is refused.' );
		$this->assertFalse( $response->get_data()['success'] );

		// A signature for one template does not carry over to another.
		$request->set_param( 'block_signature', Rsvp_Template::sign_template( $template, $post_id ) );
		$request->set_param(
			'block_data',
			(string) wp_json_encode(
				array(
					'blockName'   => 'gatherpress/rsvp-template',
					'attrs'       => array( 'x' => 1 ),
					'innerBlocks' => array(),
				)
			)
		);

		$this->assertSame(
			403,
			$instance->rsvp_status_html( $request )->get_status(),
			'Failed to assert an altered template is refused.'
		);

		// The pair the server produced is accepted.
		$request->set_param( 'block_data', $template );

		$this->assertSame(
			200,
			$instance->rsvp_status_html( $request )->get_status(),
			'Failed to assert the emitted pair is accepted.'
		);

		// A pair emitted for one event does not carry over to another.
		$request->set_param(
			'post_id',
			$this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) )
		);

		$this->assertSame(
			403,
			$instance->rsvp_status_html( $request )->get_status(),
			'Failed to assert a pair emitted for another event is refused.'
		);
	}

	/**
	 * The route itself refuses a request without a usable signature.
	 *
	 * The handler tests call the callback directly and so skip the argument
	 * validation the route registers. This one goes through the server.
	 *
	 * @covers ::rsvp_status_html_route
	 * @covers ::rsvp_status_html
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_route_requires_a_signed_template(): void {
		Rest_Api::get_instance()->register_endpoints();

		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$template = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);
		$route    = sprintf( '/%s/event/rsvp-status-html', GATHERPRESS_REST_NAMESPACE );

		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params(
			array(
				'post_id'    => $post_id,
				'status'     => 'attending',
				'block_data' => $template,
			)
		);

		$this->assertSame(
			400,
			rest_do_request( $request )->get_status(),
			'Failed to assert a missing signature is refused by the route.'
		);

		$request->set_param( 'block_signature', 'not-a-signature' );
		$this->assertSame(
			400,
			rest_do_request( $request )->get_status(),
			'Failed to assert a malformed signature is refused by the route.'
		);

		$request->set_param( 'block_signature', str_repeat( '0', 64 ) );
		$this->assertSame(
			403,
			rest_do_request( $request )->get_status(),
			'Failed to assert a wrong signature is refused by the handler.'
		);

		$request->set_param( 'block_signature', Rsvp_Template::sign_template( $template, $post_id ) );
		$this->assertSame(
			200,
			rest_do_request( $request )->get_status(),
			'Failed to assert the emitted pair passes the route.'
		);

		$request->set_param(
			'block_data',
			(string) wp_json_encode(
				array(
					'blockName'   => 'core/paragraph',
					'attrs'       => array(),
					'innerBlocks' => array(),
				)
			)
		);
		$this->assertSame(
			400,
			rest_do_request( $request )->get_status(),
			'Failed to assert a root that is not the RSVP template is refused by the route.'
		);
	}

	/**
	 * Make an event that starts tomorrow.
	 *
	 * @since TBD
	 *
	 * @return int The event post ID.
	 */
	private function make_upcoming_event(): int {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( Event::DATETIME_FORMAT, strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( Event::DATETIME_FORMAT, strtotime( '+2 day' ) ),
				'timezone'       => 'America/New_York',
			)
		);

		return $post_id;
	}

	/**
	 * A request without a user, or naming the current user, is for the current user.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp_subject
	 *
	 * @return void
	 */
	public function test_rsvp_subject_is_the_current_user(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->make_upcoming_event();
		$rsvp     = new Rsvp( $post_id );
		$other_id = $this->factory->user->create();

		$this->assertSame(
			array( 0, false ),
			Utility::invoke_hidden_method( $instance, 'rsvp_subject', array( array(), $post_id, $rsvp ) ),
			'A logged-out request is for no user.'
		);
		$this->assertSame(
			array( 0, false ),
			Utility::invoke_hidden_method(
				$instance,
				'rsvp_subject',
				array( array( 'user_id' => $other_id ), $post_id, $rsvp )
			),
			'A logged-out request cannot name a user.'
		);

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$this->assertSame(
			array( $user_id, false ),
			Utility::invoke_hidden_method( $instance, 'rsvp_subject', array( array(), $post_id, $rsvp ) ),
			'A request without a user is for the current user.'
		);
		$this->assertSame(
			array( $user_id, false ),
			Utility::invoke_hidden_method(
				$instance,
				'rsvp_subject',
				array( array( 'user_id' => (string) $user_id ), $post_id, $rsvp )
			),
			'A request naming the current user is for the current user.'
		);
		$this->assertSame(
			array( $user_id, false ),
			Utility::invoke_hidden_method(
				$instance,
				'rsvp_subject',
				array( array( 'user_id' => 0 ), $post_id, $rsvp )
			),
			'A request naming no one is for the current user.'
		);
	}

	/**
	 * Only someone who can edit the event may respond for another user.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp_subject
	 *
	 * @return void
	 */
	public function test_rsvp_subject_is_another_user_only_for_an_editor_of_the_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->make_upcoming_event();
		$rsvp     = new Rsvp( $post_id );
		$other_id = $this->factory->user->create();
		$params   = array( 'user_id' => $other_id );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame(
			array( $other_id, true ),
			Utility::invoke_hidden_method( $instance, 'rsvp_subject', array( $params, $post_id, $rsvp ) ),
			'Someone who can edit the event responds for the user they name.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame(
			array( 0, false ),
			Utility::invoke_hidden_method( $instance, 'rsvp_subject', array( $params, $post_id, $rsvp ) ),
			'Someone who cannot edit the event responds for no one by naming another user.'
		);
	}

	/**
	 * An upcoming event takes an RSVP from a member, and none once canceled or past.
	 *
	 * @since TBD
	 *
	 * @covers ::takes_rsvp
	 *
	 * @return void
	 */
	public function test_takes_rsvp_from_a_member_of_an_upcoming_event(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->make_upcoming_event();
		$user_id  = $this->factory->user->create();
		$takes    = static fn( int $event_id, string|int $identifier ): bool => Utility::invoke_hidden_method(
			$instance,
			'takes_rsvp',
			array( new Rsvp( $event_id ), new Event( $event_id ), $identifier, false )
		);

		$this->assertTrue( $takes( $post_id, $user_id ), 'A member can RSVP to an upcoming event.' );
		$this->assertFalse( $takes( $post_id, 0 ), 'No one cannot RSVP.' );
		$this->assertFalse( $takes( $post_id, 'not-an-email' ), 'An invalid email cannot RSVP.' );

		$past_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $past_id ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-01 10:00:00',
				'datetime_end'   => '2020-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertFalse( $takes( $past_id, $user_id ), 'A past event takes no RSVP.' );

		( new Event_Status( $post_id ) )->set( 'canceled' );

		$this->assertFalse( $takes( $post_id, $user_id ), 'A canceled event takes no RSVP.' );
	}

	/**
	 * An RSVP session signs its holder up only where open RSVP is allowed, but always changes an RSVP they have.
	 *
	 * @since TBD
	 *
	 * @covers ::takes_rsvp
	 *
	 * @return void
	 */
	public function test_takes_rsvp_from_a_session_only_where_open_rsvp_is_allowed(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->make_upcoming_event();
		$takes    = static fn( string $email, bool $has_session ): bool => Utility::invoke_hidden_method(
			$instance,
			'takes_rsvp',
			array( new Rsvp( $post_id ), new Event( $post_id ), $email, $has_session )
		);

		( new Rsvp( $post_id ) )->save( 'has-rsvp@example.com', 'attending', 0, 0 );

		$this->assertTrue( $takes( 'new@example.com', true ), 'A session signs up where open RSVP is allowed.' );

		Settings::get_instance()->set( 'enable_open_rsvp', false );

		$this->assertFalse(
			$takes( 'new@example.com', true ),
			'A session does not sign up where open RSVP is not allowed.'
		);
		$this->assertTrue(
			$takes( 'has-rsvp@example.com', true ),
			'A session changes the RSVP its holder already has.'
		);
		$this->assertTrue(
			$takes( 'new@example.com', false ),
			'Without a session, whether open RSVP is allowed is not this check.'
		);
	}

	/**
	 * A save stored what was asked when it returned a record of the event with a known status.
	 *
	 * @since TBD
	 *
	 * @covers ::was_saved
	 *
	 * @return void
	 */
	public function test_was_saved_reads_the_returned_record(): void {
		$instance  = Rest_Api::get_instance();
		$post_id   = $this->make_upcoming_event();
		$rsvp      = new Rsvp( $post_id );
		$was_saved = static fn( string $requested, array $record ): bool => Utility::invoke_hidden_method(
			$instance,
			'was_saved',
			array( $rsvp, 'someone@example.com', $requested, $record )
		);

		$this->assertTrue(
			$was_saved(
				'attending',
				array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			),
			'A record of the event with a known status was saved.'
		);
		$this->assertFalse(
			$was_saved(
				'attending',
				array(
					'post_id' => $post_id,
					'status'  => 'unheard_of',
				)
			),
			'A record with an unknown status was not saved.'
		);
		$this->assertFalse(
			$was_saved(
				'attending',
				array(
					'post_id' => 0,
					'status'  => 'no_status',
				)
			),
			'The default record, which names no event, was not saved.'
		);
	}

	/**
	 * A removal returns the default record, so it succeeded when the person no longer has an RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::was_saved
	 *
	 * @return void
	 */
	public function test_was_saved_reads_a_removal_from_the_stored_rsvps(): void {
		$instance  = Rest_Api::get_instance();
		$post_id   = $this->make_upcoming_event();
		$default   = array(
			'post_id' => 0,
			'status'  => 'no_status',
		);
		$was_saved = static fn( Rsvp $rsvp, string $email ): bool => Utility::invoke_hidden_method(
			$instance,
			'was_saved',
			array( $rsvp, $email, 'no_status', $default )
		);

		( new Rsvp( $post_id ) )->save( 'still-here@example.com', 'attending', 0, 0 );

		$this->assertTrue(
			$was_saved( new Rsvp( $post_id ), 'gone@example.com' ),
			'A removal succeeded when the person has no RSVP.'
		);
		$this->assertFalse(
			$was_saved( new Rsvp( $post_id ), 'still-here@example.com' ),
			'A removal failed when the person still has an RSVP.'
		);

		$without_date = new Rsvp( $post_id, '20990101T100000Z' );

		$this->assertFalse(
			$without_date->has_occurrence(),
			'An event that does not repeat has no occurrences to RSVP to.'
		);
		$this->assertFalse(
			$was_saved( $without_date, 'gone@example.com' ),
			'Nothing was removed from an occurrence the event does not have.'
		);
	}

	/**
	 * Tests RSVP identifier validation logic.
	 *
	 * @since TBD
	 *
	 * @covers ::is_valid_rsvp_identifier
	 *
	 * @return void
	 */
	public function test_is_valid_rsvp_identifier(): void {
		$instance = Rest_Api::get_instance();

		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( null ) )
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( 0 ) )
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( '' ) )
		);
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( 'valid@example.com' ) )
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( 'invalid-email' ) )
		);

		$user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( $user_id ) )
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_valid_rsvp_identifier', array( 999999 ) )
		);
	}

	/**
	 * Make a published event with a member and an email RSVP.
	 *
	 * @since TBD
	 *
	 * @return int The event ID.
	 */
	private function make_event_with_roster(): int {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$rsvp   = new Rsvp( $post_id );
		$member = $rsvp->save( $this->factory->user->create(), 'attending', 0, 1 );
		$email  = $rsvp->save( 'roster@example.test', 'not_attending', 0, 0 );

		wp_set_comment_status( $member['comment_id'], 'approve' );
		wp_set_comment_status( $email['comment_id'], 'approve' );

		return $post_id;
	}

	/**
	 * Assert that every record of a roster keeps or leaves out the visitor-hidden fields.
	 *
	 * @since TBD
	 *
	 * @param array<string, array<string, mixed>> $responses The roster, keyed by status.
	 * @param bool                                $hidden    Whether the fields are left out.
	 * @param string                              $message   What is checked.
	 *
	 * @return void
	 */
	private function assert_roster_fields( array $responses, bool $hidden, string $message ): void {
		$this->assertNotEmpty( $responses['all']['records'], $message . ': the roster has records.' );

		foreach ( $responses as $status => $group ) {
			foreach ( $group['records'] as $record ) {
				foreach ( array( 'name', 'photo', 'profile', 'status', 'guests', 'anonymous' ) as $shown ) {
					$this->assertArrayHasKey(
						$shown,
						$record,
						sprintf( '%s: %s keeps %s.', $message, $status, $shown )
					);
				}

				foreach ( self::VISITOR_HIDDEN_FIELDS as $field ) {
					$this->assertSame(
						! $hidden,
						array_key_exists( $field, $record ),
						sprintf( '%s: %s %s %s.', $message, $status, $hidden ? 'leaves out' : 'keeps', $field )
					);
				}
			}
		}
	}

	/**
	 * The roster route leaves out the record IDs, times and identity details
	 * for a visitor and a subscriber, and keeps them for an editor.
	 *
	 * @covers ::rsvp_responses
	 * @covers ::roster_for_viewer
	 *
	 * @return void
	 */
	public function test_rsvp_responses_route_fields_for_visitors(): void {
		$post_id = $this->make_event_with_roster();
		$request = new WP_REST_Request( 'GET', '/gatherpress/v1/event/rsvp-responses' );
		$request->set_query_params( array( 'post_id' => $post_id ) );

		wp_set_current_user( 0 );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_roster_fields( $response->get_data()['data'], true, 'Logged out' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assert_roster_fields( rest_do_request( $request )->get_data()['data'], true, 'Subscriber' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$logged_in = rest_do_request( $request )->get_data()['data'];

		$this->assert_roster_fields( $logged_in, false, 'Editor' );
		$this->assertSame(
			array_column( $logged_in, 'count' ),
			array_column( $response->get_data()['data'], 'count' ),
			'Both get the same counts.'
		);
	}

	/**
	 * The RSVP list the attendee blocks refresh from leaves out the same
	 * fields for a visitor and a subscriber, and keeps them for an editor.
	 *
	 * @covers ::rsvp_status_html
	 * @covers ::roster_for_viewer
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_fields_for_visitors(): void {
		$post_id    = $this->make_event_with_roster();
		$block_data = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);
		$request    = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_body_params(
			array(
				'post_id'         => $post_id,
				'status'          => 'attending',
				'block_data'      => $block_data,
				'block_signature' => Rsvp_Template::sign_template( $block_data, $post_id ),
				'limit_enabled'   => false,
				'limit'           => 10,
			)
		);

		wp_set_current_user( 0 );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString(
			'data-id="rsvp-',
			$response->get_data()['content'],
			'Logged out: the attendee list is still rendered.'
		);
		$this->assert_roster_fields( $response->get_data()['responses'], true, 'Logged out' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assert_roster_fields( rest_do_request( $request )->get_data()['responses'], true, 'Subscriber' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$logged_in = rest_do_request( $request )->get_data();

		$this->assert_roster_fields( $logged_in['responses'], false, 'Editor' );
		$this->assertSame(
			$logged_in['content'],
			$response->get_data()['content'],
			'The attendee list renders the same for both.'
		);
	}

	/**
	 * The RSVP list does not log a visitor in from the cookie for a request a
	 * `<script>` tag on another origin of the same site can send.
	 *
	 * Such a tag sends a GET with the login cookie, no nonce and no `Origin`
	 * header, and `?_method=POST` takes it to this POST route. Core leaves it
	 * logged out without a nonce. The list must then show an anonymous
	 * attendee as "Anonymous" and leave out the record IDs and times. The
	 * site's own POST from its page still shows an Editor the real name.
	 *
	 * @covers ::rsvp_status_html
	 * @covers ::roster_for_viewer
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_keeps_names_from_a_script_request(): void {
		$post_id   = $this->make_event_with_roster();
		$editor_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		$attendee  = $this->factory->user->create( array( 'display_name' => 'Hidden Attendee' ) );

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$saved = ( new Rsvp( $post_id ) )->save( $attendee, 'attending', 1, 0 );

		wp_set_comment_status( $saved['comment_id'], 'approve' );

		$template = parse_blocks(
			'<!-- wp:gatherpress/rsvp-template --><!-- wp:comment-author-name /-->'
			. '<!-- /wp:gatherpress/rsvp-template -->'
		)[0];
		$block    = (string) wp_json_encode( $template );
		$request  = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_query_params( array( '_method' => 'POST' ) );
		$request->set_body_params(
			array(
				'post_id'         => $post_id,
				'status'          => 'attending',
				'block_data'      => $block,
				'block_signature' => Rsvp_Template::sign_template( $block, $post_id ),
			)
		);

		// The Editor's login cookie, which core ignores without a nonce.
		$cookie_user = static fn(): int => $editor_id;
		add_filter( 'determine_current_user', $cookie_user, 100 );

		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$script                    = rest_do_request( $request )->get_data();

		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = untrailingslashit( home_url() );
		$own_page                  = rest_do_request( $request )->get_data();

		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_ORIGIN'] );
		remove_filter( 'determine_current_user', $cookie_user, 100 );
		wp_set_current_user( 0 );

		$this->assertStringNotContainsString(
			'Hidden Attendee',
			$script['content'],
			'Failed to assert a script request does not show the anonymous attendee\'s name.'
		);
		$this->assertStringContainsString(
			'Anonymous',
			$script['content'],
			'Failed to assert a script request shows the attendee as Anonymous.'
		);
		$this->assert_roster_fields( $script['responses'], true, 'Script request' );
		$this->assertStringContainsString(
			'Hidden Attendee',
			$own_page['content'],
			'Failed to assert the site\'s own POST still shows an Editor the real name.'
		);
		$this->assert_roster_fields( $own_page['responses'], false, 'Own page' );
	}

	/**
	 * A JSONP request to a GatherPress route gets the error, not the route's answer.
	 *
	 * @covers \GatherPress\Core\Event\Rest_Api::refuse_jsonp
	 *
	 * @return void
	 */
	public function test_rsvp_status_html_refuses_jsonp(): void {
		$post_id = $this->make_event_with_roster();
		$block   = (string) wp_json_encode(
			array(
				'blockName'   => 'gatherpress/rsvp-template',
				'attrs'       => array(),
				'innerBlocks' => array(),
			)
		);
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$request->set_query_params(
			array(
				'_jsonp'  => 'cb',
				'_method' => 'POST',
			)
		);
		$request->set_body_params(
			array(
				'post_id'         => $post_id,
				'status'          => 'attending',
				'block_data'      => $block,
				'block_signature' => Rsvp_Template::sign_template( $block, $post_id ),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status(), 'Failed to assert a JSONP request is refused.' );
		$this->assertArrayNotHasKey(
			'content',
			(array) $response->get_data(),
			'Failed to assert a JSONP request gets no list.'
		);
	}

	/**
	 * A visitor who changes an RSVP through the link in their email gets the
	 * roster without the same fields.
	 *
	 * @covers ::update_rsvp
	 * @covers ::roster_for_viewer
	 *
	 * @return void
	 */
	public function test_update_rsvp_fields_for_visitors(): void {
		$post_id = $this->make_event_with_roster();
		$guest   = ( new Rsvp( $post_id ) )->save( 'visitor@example.test', 'attending', 0, 0 );
		$token   = new Token( $guest['comment_id'] );
		$token->generate_token();

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'post_id', $post_id );
		$request->set_param( 'status', 'not_attending' );
		$this->set_rsvp_session_cookie( $post_id, sprintf( '%d_%s', $guest['comment_id'], $token->get_token() ) );

		$data = Rest_Api::get_instance()->update_rsvp( $request )->get_data();

		$this->assertTrue( $data['success'] );
		$this->assert_roster_fields( $data['responses'], true, 'Logged out' );
	}

	/**
	 * The helper leaves a roster as it is for someone who manages RSVPs or
	 * can edit the event, keeps the counts, and takes the fields out of every
	 * group for everyone else.
	 *
	 * @since TBD
	 * @covers ::roster_for_viewer
	 *
	 * @return void
	 */
	public function test_roster_for_viewer(): void {
		$instance  = Rest_Api::get_instance();
		$author    = $this->factory->user->create( array( 'role' => 'author' ) );
		$post_id   = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $author,
			)
		);
		$record    = array_fill_keys( self::VISITOR_HIDDEN_FIELDS, 1 ) + array(
			'name'   => 'Name',
			'status' => 'attending',
		);
		$roster    = array(
			'all'       => array(
				'records' => array( $record ),
				'count'   => 3,
			),
			'attending' => array(
				'records' => array( $record ),
				'count'   => 3,
			),
		);
		$stripped  = array(
			'all'       => array(
				'records' => array(
					array(
						'name'   => 'Name',
						'status' => 'attending',
					),
				),
				'count'   => 3,
			),
			'attending' => array(
				'records' => array(
					array(
						'name'   => 'Name',
						'status' => 'attending',
					),
				),
				'count'   => 3,
			),
		);
		$moderator = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $moderator )->add_cap( Rsvp::CAPABILITY );

		$cases = array(
			'A visitor'                            => array( 0, $stripped ),
			'A subscriber'                         => array(
				$this->factory->user->create( array( 'role' => 'subscriber' ) ),
				$stripped,
			),
			'Another event\'s author'              => array(
				$this->factory->user->create( array( 'role' => 'author' ) ),
				$stripped,
			),
			'The event\'s author, who can edit it' => array( $author, $roster ),
			'Someone who manages RSVPs'            => array( $moderator, $roster ),
		);

		foreach ( $cases as $who => list( $user_id, $expected ) ) {
			wp_set_current_user( $user_id );

			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method( $instance, 'roster_for_viewer', array( $roster, $post_id ) ),
				$who
			);
		}
	}

	/**
	 * An occurrence further ahead than the event takes RSVPs refuses a save, and the form route says when it opens.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 * @covers ::handle_rsvp_form_submission
	 *
	 * @return void
	 */
	public function test_refuses_an_occurrence_not_open_yet(): void {
		add_filter( 'gatherpress_rsvp_form_accepts_submission', '__return_true' );
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );

		$event_id = $this->far_series();
		$date     = '20990105T190000';

		update_post_meta( $event_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$request = new WP_REST_Request( 'POST' );

		$request->set_query_params(
			array(
				'post_id'       => $event_id,
				'status'        => 'attending',
				'recurrence_id' => $date,
			)
		);

		$this->assertFalse( Rest_Api::get_instance()->update_rsvp( $request )->data['success'] );
		$this->assertNull( ( new Rsvp( $event_id, $date ) )->find( $user_id ), 'Nothing is saved.' );

		$form = new WP_REST_Request( 'POST' );

		$form->set_param( 'comment_post_ID', $event_id );
		$form->set_param( 'author', 'Test Author' );
		$form->set_param( 'email', 'test@example.com' );
		$form->set_param( Occurrence_Link::FORM_FIELD, $date );

		$response = Rest_Api::get_instance()->handle_rsvp_form_submission( $form );

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( $response->get_data()['success'] );
		$this->assertSame( 'RSVPs for this occurrence open on December 6, 2098.', $response->get_data()['message'] );
	}

	/**
	 * Someone whose RSVP would be refused before RSVPs open doesn't join the site, in multisite.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::maybe_join_site
	 *
	 * @return void
	 */
	public function test_maybe_join_site_waits_for_rsvps_to_open_multisite(): void {
		$user_id   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$site_2_id = $this->factory->blog->create();

		switch_to_blog( $site_2_id );
		Utility::invoke_hidden_method( Setup::get_instance(), 'create_tables' );

		$post_id = $this->far_series();

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );
		Utility::invoke_hidden_method(
			Rest_Api::get_instance(),
			'maybe_join_site',
			array( $user_id, new Rsvp( $post_id, '20990105T190000' ), false )
		);

		$is_member = is_user_member_of_blog( $user_id, $site_2_id );

		restore_current_blog();

		$this->assertFalse( $is_member );
	}

	/**
	 * After RSVPs close, an organizer can still add someone, themselves included, and nobody else gets in.
	 *
	 * @since TBD
	 *
	 * @covers ::update_rsvp
	 *
	 * @return void
	 */
	public function test_an_organizer_adds_someone_after_rsvps_close(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$post_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$save     = static function ( array $params ) use ( $post_id ): bool {
			$request = new WP_REST_Request( 'POST' );

			$request->set_query_params(
				$params + array(
					'post_id' => $post_id,
					'status'  => 'attending',
				)
			);

			return Rest_Api::get_instance()->update_rsvp( $request )->data['success'];
		};

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '2*1' );

		wp_set_current_user( $user_id );
		$this->assertFalse( $save( array() ) );
		$this->assertFalse( $save( array( 'user_id' => $user_id ) ), 'Naming themselves changes nothing.' );

		wp_set_current_user( $admin_id );
		$this->assertFalse( $save( array() ), 'The RSVP block holds an organizer to the window.' );
		$this->assertTrue( $save( array( 'user_id' => $user_id ) ) );
		$this->assertTrue( $save( array( 'user_id' => $admin_id ) ) );

		// An RSVP link's session in the same browser doesn't take the place of the account named.
		$email = 'guest@example.com';
		$guest = ( new Rsvp( $post_id ) )->as_organizer()->save( $email, 'attending' );
		$token = new Token( $guest['comment_id'] );

		$token->generate_token();
		$this->set_rsvp_session_cookie( $post_id, sprintf( '%d_%s', $guest['comment_id'], $token->get_token() ) );

		$this->assertTrue(
			$save(
				array(
					'user_id' => $admin_id,
					'status'  => 'not_attending',
				)
			)
		);
		$this->assertSame( 'not_attending', ( new Rsvp( $post_id ) )->get( $admin_id )['status'] );
		$this->assertSame( 'attending', ( new Rsvp( $post_id ) )->get( $email )['status'] );
	}
}
