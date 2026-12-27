<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Rest_Api.
 *
 * @package GatherPress\Core\Event
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Change;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Event\Setup as Event_Setup;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Test_Rest_Api.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Rest_Api
 */
class Test_Rest_Api extends Base {

	/**
	 * Coverage for setup_hooks method.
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
				'type'     => 'action',
				'name'     => 'rest_api_init',
				'priority' => 10,
				'callback' => array( $instance, 'register_status_field' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_pre_dispatch',
				'priority' => 10,
				'callback' => array( $instance, 'refuse_jsonp' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for register_status_field method.
	 *
	 * @covers ::register_status_field
	 *
	 * @return void
	 */
	public function test_register_status_field(): void {
		// WordPress core's own registry for register_rest_field(); the prefix
		// sniff cannot tell a core global from a plugin one.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		global $wp_rest_additional_fields;
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

		$instance = Rest_Api::get_instance();

		$instance->register_status_field();

		$this->assertArrayHasKey(
			'gatherpress_status',
			$wp_rest_additional_fields[ Event::POST_TYPE ],
			'Failed to assert the status field is registered on the event post type.'
		);

		$field = $wp_rest_additional_fields[ Event::POST_TYPE ]['gatherpress_status'];
		$post  = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$event = new Event_Status( $post->ID );

		$this->assertSame(
			'scheduled',
			call_user_func( $field['get_callback'], array( 'id' => $post->ID ) ),
			'Failed to assert an untouched event reads as scheduled.'
		);

		// An editor of the event may set the status.
		$this->mock->user( 'admin' );

		call_user_func( $field['update_callback'], 'canceled', $post );

		$this->assertSame(
			'canceled',
			$event->get(),
			'Failed to assert the update callback stores the status.'
		);
		$this->assertSame(
			'canceled',
			call_user_func( $field['get_callback'], array( 'id' => $post->ID ) ),
			'Failed to assert the get callback reads the stored status.'
		);

		// A write that does not stick is reported rather than passed off as saved.
		unregister_taxonomy( Event::TAXONOMY_STATUS );

		$unsaved = call_user_func( $field['update_callback'], 'postponed', $post );

		Event_Setup::get_instance()->register_status_taxonomy();

		$this->assertWPError( $unsaved, 'Failed to assert a failed write is reported.' );
		$this->assertSame(
			'gatherpress_status_not_saved',
			$unsaved->get_error_code(),
			'Failed to assert the error names the failed save.'
		);

		// A visitor with no editing rights may not.
		$this->mock->user( 'subscriber' );

		$error = call_user_func( $field['update_callback'], 'postponed', $post );

		$this->assertWPError(
			$error,
			'Failed to assert a user who cannot edit the event is refused.'
		);
		$this->assertSame(
			'gatherpress_status_forbidden',
			$error->get_error_code(),
			'Failed to assert the refusal names the status permission.'
		);
		$this->assertSame(
			'canceled',
			$event->get(),
			'Failed to assert a refused update leaves the status alone.'
		);

		$this->assertSame(
			Event_Status::slugs(),
			$field['schema']['enum'],
			'Failed to assert the schema advertises the supported statuses.'
		);
	}

	/**
	 * Coverage for register_endpoints method.
	 *
	 * @covers ::register_endpoints
	 *
	 * @return void
	 */
	public function test_register_endpoints(): void {
		$instance = Rest_Api::get_instance();

		$instance->register_endpoints();

		$rest_server = rest_get_server();
		$namespace   = Utility::get_hidden_property(
			$rest_server,
			'namespaces'
		)[ sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ) ];

		$this->assertEquals(
			1,
			$namespace[ sprintf( '/%s/event', GATHERPRESS_REST_NAMESPACE ) ],
			'Failed to assert general event endpoint is registered'
		);
		$this->assertEquals(
			1,
			$namespace[ sprintf( '/%s/event/email', GATHERPRESS_REST_NAMESPACE ) ],
			'Failed to assert email endpoint is registered'
		);
		$this->assertEquals(
			1,
			$namespace[ sprintf( '/%s/event/nonce', GATHERPRESS_REST_NAMESPACE ) ],
			'Failed to assert nonce endpoint is registered'
		);
	}

	/**
	 * Coverage for get_event_routes method.
	 *
	 * @covers ::get_event_routes
	 * @covers ::email_recurrence_id_arg
	 * @covers ::email_occurrences_route
	 * @covers ::occurrences_route
	 * @covers ::email_route
	 * @covers ::nonce_route
	 *
	 * @return void
	 */
	public function test_get_event_routes(): void {
		$instance = Rest_Api::get_instance();
		$routes   = Utility::invoke_hidden_method( $instance, 'get_event_routes' );

		$this->assertSame( 'email', $routes[0]['route'], 'Failed to assert route is email.' );
		$this->assertSame(
			WP_REST_Server::EDITABLE,
			$routes[0]['args']['methods'],
			'Failed to assert methods is POST, PUT, PATCH.'
		);
		$this->assertSame( 'nonce', $routes[1]['route'], 'Failed to assert route is nonce.' );
		$this->assertSame(
			WP_REST_Server::CREATABLE,
			$routes[1]['args']['methods'],
			'Failed to assert methods is POST.'
		);
		$this->assertSame( 'email-occurrences', $routes[2]['route'], 'Failed to assert route is email-occurrences.' );
		$this->assertSame( WP_REST_Server::READABLE, $routes[2]['args']['methods'] );
		$this->assertSame( 'occurrences', $routes[3]['route'], 'Failed to assert route is occurrences.' );
		$this->assertSame( WP_REST_Server::READABLE, $routes[3]['args']['methods'] );
		$this->assertSame( array( Occurrence_Editor::get_instance(), 'occurrences' ), $routes[3]['args']['callback'] );
		$this->assertSame( 'row-occurrences', $routes[4]['route'], 'Failed to assert route is row-occurrences.' );
		$this->assertSame( 'row', $routes[5]['route'], 'Failed to assert route is row.' );
		$this->assertSame( 'nearby-occurrences', $routes[6]['route'], 'Failed to assert route is nearby-occurrences.' );
		$this->assertSame( 'rename-past-occurrences', $routes[7]['route'] );
		$this->assertCount( 8, $routes, 'The RSVP routes belong to Rsvp\\Rest_Api.' );
	}

	/**
	 * Coverage for email method.
	 *
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email(): void {
		add_filter( 'pre_wp_mail', '__return_false' );

		$instance = Rest_Api::get_instance();
		$request  = new WP_REST_Request( 'POST' );
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$request->set_query_params(
			array(
				'post_id' => $event_id,
				'message' => 'Unit test',
				'subject' => 'Custom subject',
				'send'    => array(
					'all'           => false,
					'attending'     => false,
					'waiting_list'  => false,
					'not_attending' => true,
				),
			)
		);

		$response = $instance->email( $request );

		$this->assertEquals( 1, $response->data['success'], 'Failed to assert that success was true.' );
	}

	/**
	 * A change message without a stored change fails closed with a 409.
	 *
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email_change_without_a_change(): void {
		$instance = Rest_Api::get_instance();
		$request  = new WP_REST_Request( 'POST' );
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$request->set_query_params(
			array(
				'post_id' => $event_id,
				'message' => 'The time moved.',
				'change'  => true,
				'send'    => array(
					'all'           => false,
					'attending'     => true,
					'waiting_list'  => true,
					'not_attending' => false,
				),
			)
		);

		$response = $instance->email( $request );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 409, $response->get_error_data()['status'] );
	}

	/**
	 * A change message written about an earlier change is refused, so the newer one isn't used up unsent.
	 *
	 * @since TBD
	 *
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email_change_with_a_stale_token(): void {
		$instance = Rest_Api::get_instance();
		$request  = new WP_REST_Request( 'POST' );
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		update_post_meta( $event_id, 'gatherpress_datetime_start', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		update_post_meta(
			$event_id,
			Change::META_KEY,
			array(
				'keys'        => array( 'venue' ),
				'before'      => array(),
				'after'       => array(),
				'show_notice' => true,
			)
		);

		$request->set_query_params(
			array(
				'post_id'      => $event_id,
				'change'       => true,
				'change_token' => 'written-about-an-earlier-change',
				'send'         => array( 'attending' => true ),
			)
		);

		$response = $instance->email( $request );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'gatherpress_logistics_change_updated', $response->get_error_code() );
		$this->assertNotEmpty( get_post_meta( $event_id, Change::META_KEY, true ) );
	}

	/**
	 * A change message with a stored change is queued through Event\Change.
	 *
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email_change_with_a_change(): void {
		$instance = Rest_Api::get_instance();
		$request  = new WP_REST_Request( 'POST' );
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		update_post_meta( $event_id, 'gatherpress_datetime_start', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		update_post_meta(
			$event_id,
			Change::META_KEY,
			array(
				'keys'        => array( 'venue' ),
				'before'      => array(),
				'after'       => array(),
				'show_notice' => true,
			)
		);

		$request->set_query_params(
			array(
				'post_id' => $event_id,
				'change'  => true,
				'subject' => 'Book Club: The venue changed.',
				'send'    => array(
					'all'           => false,
					'attending'     => true,
					'waiting_list'  => true,
					'not_attending' => false,
				),
			)
		);

		$captured = array();
		$capture  = static function ( $event ) use ( &$captured ) {
			if ( $event && Mailer::JOB_HOOK === $event->hook ) {
				$captured = $event->args;
			}

			return $event;
		};

		add_filter( 'schedule_event', $capture );
		$response = $instance->email( $request );
		remove_filter( 'schedule_event', $capture );

		$this->assertTrue( $response->data['success'] );
		$this->assertSame( '', get_post_meta( $event_id, Change::META_KEY, true ), 'The change is used up.' );
		$this->assertSame(
			'Book Club: The venue changed.',
			$captured[1]['subject'],
			'Failed to assert the change message keeps the subject it was sent with.'
		);
	}

	/**
	 * Coverage for email_route argument handling.
	 *
	 * A sanitizer in the validate_callback slot never sanitizes: the REST server
	 * only treats an exact `false` return as invalid, so the raw value is used.
	 *
	 * @covers ::email_route
	 *
	 * @return void
	 */
	public function test_email_route_sanitizes_text_params(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'email_route' );
		$args     = $route['args']['args'];

		$this->assertArrayNotHasKey(
			'validate_callback',
			$args['message'],
			'Failed to assert message does not use a sanitizer as a validator.'
		);
		$this->assertSame(
			'sanitize_textarea_field',
			$args['message']['sanitize_callback'],
			'Failed to assert message is sanitized with newlines preserved.'
		);
		$this->assertArrayNotHasKey(
			'validate_callback',
			$args['subject'],
			'Failed to assert subject does not use a sanitizer as a validator.'
		);
		$this->assertSame(
			'sanitize_text_field',
			$args['subject']['sanitize_callback'],
			'Failed to assert subject is sanitized.'
		);
	}

	/**
	 * Coverage for text params sanitized through a dispatched request.
	 *
	 * Sanitization only runs on dispatch, so this exercises the registered route
	 * rather than calling the callback directly, and reads the values back off
	 * the Mailer job the callback hands to cron.
	 *
	 * @covers ::email
	 *
	 * @return void
	 */
	public function test_email_route_sanitizes_on_dispatch(): void {
		$captured = array();

		add_filter(
			'schedule_event',
			static function ( $event ) use ( &$captured ) {
				if ( $event && Mailer::JOB_HOOK === $event->hook ) {
					$captured = $event->args;
				}

				return $event;
			}
		);

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $admin_id,
			)
		)->get()->ID;

		wp_set_current_user( $admin_id );

		Rest_Api::get_instance()->register_endpoints();

		$request = new WP_REST_Request(
			'POST',
			sprintf( '/%s/event/email', GATHERPRESS_REST_NAMESPACE )
		);

		$request->set_body_params(
			array(
				'post_id' => $event_id,
				'message' => "First line.\nSecond line.",
				'subject' => '  Subject <b>with</b> markup  ',
				'send'    => array(
					'all'           => false,
					'attending'     => true,
					'waiting_list'  => false,
					'not_attending' => false,
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame(
			200,
			$response->get_status(),
			'Failed to assert the email request was accepted.'
		);
		$this->assertSame(
			"First line.\nSecond line.",
			$captured[1]['message'],
			'Failed to assert the newline survived sanitization of the message.'
		);
		$this->assertSame(
			'Subject with markup',
			$captured[1]['subject'],
			'Failed to assert the subject was sanitized.'
		);
	}

	/**
	 * Helper to get all email addresses from recipients array.
	 *
	 * @param array $recipients Array of recipient objects.
	 *
	 * @return array
	 */
	protected function get_recipient_emails( array $recipients ): array {
		return array_map(
			static function ( $recipient ): string {
				return $recipient['email'];
			},
			$recipients
		);
	}

	/**
	 * Coverage for prepare_event_data method.
	 *
	 * @covers ::prepare_event_data
	 *
	 * @return void
	 */
	public function test_prepare_event_data(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
			)
		);

		// Set online event link.
		update_post_meta( $post_id, 'gatherpress_online_event_link', 'https://example.com/meeting' );

		$response_data = array(
			'id'   => $post_id,
			'meta' => array(),
		);

		$response = new WP_REST_Response( $response_data );

		$result = $instance->prepare_event_data( $response );

		$this->assertArrayHasKey( 'online_event_link', $result->data['meta'] );
	}

	/**
	 * The online event link's own meta key is carried only for a viewer who
	 * could edit the event.
	 *
	 * @covers ::prepare_event_data
	 *
	 * @return void
	 */
	public function test_prepare_event_data_hides_the_link_meta_from_viewers(): void {
		$instance = Rest_Api::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$link     = 'https://example.com/meeting';
		$response = static function () use ( $post_id, $link ): WP_REST_Response {
			return new WP_REST_Response(
				array(
					'id'   => $post_id,
					'meta' => array( 'gatherpress_online_event_link' => $link ),
				)
			);
		};

		update_post_meta( $post_id, 'gatherpress_online_event_link', $link );

		wp_set_current_user( 0 );
		$anonymous = $instance->prepare_event_data( $response() )->data['meta'];

		// Another plugin can filter `id` out of the body, so the post the filter
		// is handed is the only way to know which event this is (#1765).
		$without_id = $instance->prepare_event_data(
			new WP_REST_Response( array( 'meta' => array( 'gatherpress_online_event_link' => $link ) ) ),
			get_post( $post_id )
		)->data['meta'];

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$subscriber = $instance->prepare_event_data( $response() )->data['meta'];

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$editor = $instance->prepare_event_data( $response(), get_post( $post_id ) )->data['meta'];

		wp_set_current_user( 0 );

		$this->assertSame(
			'',
			$anonymous['gatherpress_online_event_link'],
			'Failed to assert an anonymous viewer gets no link from the meta key.'
		);
		$this->assertSame(
			'',
			$without_id['gatherpress_online_event_link'],
			'Failed to assert the link is withheld when the response body has no ID.'
		);
		$this->assertSame(
			'',
			$subscriber['gatherpress_online_event_link'],
			'Failed to assert a viewer who cannot edit the event gets no link from the meta key.'
		);
		$this->assertSame(
			$link,
			$editor['gatherpress_online_event_link'],
			'Failed to assert a viewer who can edit the event still gets the link.'
		);
	}

	/**
	 * The route itself no longer hands the link to an anonymous viewer, on a
	 * single event or a collection.
	 *
	 * @covers ::prepare_event_data
	 *
	 * @return void
	 */
	public function test_rest_route_hides_the_link_meta_from_viewers(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$link    = 'https://example.com/meeting';

		// Another test in this class leaves the event meta unregistered, and the
		// point here is what the registered key does in a response.
		Meta::get_instance()->register( Event::POST_TYPE );

		update_post_meta( $post_id, 'gatherpress_online_event_link', $link );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day 2 hours' ) ),
				'timezone'       => 'America/New_York',
			)
		);
		wp_set_current_user( 0 );

		$rest_base  = get_post_type_object( Event::POST_TYPE )->rest_base;
		$single     = rest_do_request( new WP_REST_Request( 'GET', sprintf( '/wp/v2/%s/%d', $rest_base, $post_id ) ) );
		$collection = rest_do_request( new WP_REST_Request( 'GET', sprintf( '/wp/v2/%s', $rest_base ) ) );
		$listed     = wp_list_filter( (array) $collection->get_data(), array( 'id' => $post_id ) );

		$this->assertSame( 200, $single->get_status(), 'Expected the published event to be readable.' );
		$this->assertSame(
			'',
			$single->get_data()['meta']['gatherpress_online_event_link'] ?? null,
			'Failed to assert a single event response carries no link for an anonymous viewer.'
		);
		$this->assertNotEmpty( $listed, 'Expected the published event in the collection response.' );
		$this->assertSame(
			'',
			reset( $listed )['meta']['gatherpress_online_event_link'] ?? null,
			'Failed to assert a collection response carries no link for an anonymous viewer.'
		);
	}

	/**
	 * Names another plugin can give the link's meta key in the REST API.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<int, string>> The names.
	 */
	public function data_link_names(): array {
		return array(
			'a name of its own'                    => array( 'join_link' ),
			'the name of the link the event gives' => array( 'online_event_link' ),
		);
	}

	/**
	 * The link is withheld under the name another plugin gives its meta key in the REST API.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_event_data
	 *
	 * @dataProvider data_link_names
	 *
	 * @param string $name The name.
	 *
	 * @return void
	 */
	public function test_rest_route_hides_a_renamed_link_from_viewers( string $name ): void {
		$link    = 'https://example.com/meeting';
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$rename  = static function (
			array $args,
			array $defaults,
			string $object_type,
			string $meta_key
		) use ( $name ): array {
			if ( 'gatherpress_online_event_link' === $meta_key ) {
				$args['show_in_rest'] = array( 'name' => $name );
			}

			return $args;
		};

		add_filter( 'register_meta_args', $rename, 10, 4 );
		Meta::get_instance()->register( Event::POST_TYPE );
		remove_filter( 'register_meta_args', $rename );
		update_post_meta( $post_id, 'gatherpress_online_event_link', $link );

		$request = new WP_REST_Request(
			'GET',
			sprintf( '/wp/v2/%s/%d', get_post_type_object( Event::POST_TYPE )->rest_base, $post_id )
		);

		try {
			wp_set_current_user( 0 );
			$visitor = rest_do_request( $request )->get_data()['meta'];

			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
			$editor = rest_do_request( $request )->get_data()['meta'];
		} finally {
			// Registered meta outlasts the test, so the key gets its own name back.
			Meta::get_instance()->register( Event::POST_TYPE );
		}

		$this->assertSame( '', $visitor[ $name ], 'A visitor must not get the link under its other name.' );
		$this->assertSame( $link, $editor[ $name ], 'Someone who can edit the event still gets the link.' );
	}

	/**
	 * Coverage for prepare_event_data when the response has no id.
	 *
	 * Regression for #1765: a `_fields=` request (or another plugin filtering
	 * the response) can produce data without an `id` key. The method should
	 * bail instead of emitting an undefined-key notice and constructing
	 * Event( 0 ).
	 *
	 * @covers ::prepare_event_data
	 *
	 * @return void
	 */
	public function test_prepare_event_data_without_id_returns_response_unchanged(): void {
		$instance = Rest_Api::get_instance();

		// Mimic a `_fields=title` response: no `id`, no `meta`.
		$response = new WP_REST_Response( array( 'title' => 'Filtered Event' ) );

		$result = $instance->prepare_event_data( $response );

		$this->assertSame(
			array( 'title' => 'Filtered Event' ),
			$result->data,
			'Response data should be returned untouched when id is absent.'
		);
		$this->assertArrayNotHasKey(
			'meta',
			$result->data,
			'No meta should be injected when id is absent.'
		);
	}

	/**
	 * Tests nonce_route protected method.
	 *
	 * Covers target.
	 *
	 * @covers ::nonce_route
	 */
	public function test_nonce_route(): void {
		$instance = Rest_Api::get_instance();

		$route = Utility::invoke_hidden_method( $instance, 'nonce_route' );

		$this->assertIsArray( $route );
		$this->assertArrayHasKey( 'route', $route );
		$this->assertArrayHasKey( 'args', $route );
		$this->assertEquals( 'nonce', $route['route'] );
		$this->assertArrayHasKey( 'methods', $route['args'] );
		$this->assertArrayHasKey( 'callback', $route['args'] );
		$this->assertSame(
			array( Rest_Api::class, 'can_read_nonce' ),
			$route['args']['permission_callback'],
			'Failed to assert the nonce route only answers the site\'s own origin.'
		);
		$this->assertSame(
			WP_REST_Server::CREATABLE,
			$route['args']['methods'],
			'Failed to assert the nonce route answers POST.'
		);
	}

	/**
	 * The nonce route answers POST and no other method, so no cache stores a nonce.
	 *
	 * @covers ::nonce_route
	 *
	 * @return void
	 */
	public function test_nonce_route_answers_post_only(): void {
		Rest_Api::get_instance()->register_endpoints();

		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$path = sprintf( '/%s/event/nonce', GATHERPRESS_REST_NAMESPACE );
		$get  = rest_do_request( new WP_REST_Request( 'GET', $path ) );
		$post = rest_do_request( new WP_REST_Request( 'POST', $path ) );

		$this->assertSame( 404, $get->get_status(), 'Failed to assert GET is not a route.' );
		$this->assertArrayNotHasKey( 'nonce', (array) $get->get_data(), 'Failed to assert GET gets no nonce.' );
		$this->assertSame( 200, $post->get_status(), 'Failed to assert POST is answered.' );
		$this->assertArrayHasKey( 'nonce', (array) $post->get_data(), 'Failed to assert POST gets a nonce.' );
	}

	/**
	 * Tests nonce_route callback to generate nonce.
	 *
	 * Covers: nonce generation callback with cache headers.
	 *
	 * @covers ::nonce_route
	 */
	public function test_nonce_route_callback(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'nonce_route' );

		// Create a logged-in user.
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		add_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );

		// Call the callback.
		$callback = $route['args']['callback'];
		$response = call_user_func( $callback );

		$this->assertFalse(
			has_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' ),
			'Failed to assert the nonce response is served without CORS headers.'
		);
		$this->assertInstanceOf( WP_REST_Response::class, $response, 'Callback should return WP_REST_Response' );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'nonce', $data, 'Response should contain nonce key' );
		$this->assertNotEmpty( $data['nonce'], 'Nonce should not be empty' );

		// Verify the nonce is valid.
		$this->assertIsString( $data['nonce'], 'Nonce should be a string' );
		$this->assertGreaterThan( 0, wp_verify_nonce( $data['nonce'], 'wp_rest' ), 'Nonce should be valid' );
	}

	/**
	 * The nonce route answers the site's own origin and refuses any other.
	 *
	 * @covers ::nonce_route
	 *
	 * @return void
	 */
	public function test_nonce_route_refuses_other_origins(): void {
		Rest_Api::get_instance()->register_endpoints();

		$request = new WP_REST_Request( 'POST', sprintf( '/%s/event/nonce', GATHERPRESS_REST_NAMESPACE ) );

		$without_origin = rest_do_request( $request )->get_status();

		$_SERVER['HTTP_ORIGIN'] = untrailingslashit( home_url() );
		$own_origin             = rest_do_request( $request )->get_status();

		$_SERVER['HTTP_ORIGIN'] = 'https://elsewhere.example';
		$other_origin           = rest_do_request( $request );

		unset( $_SERVER['HTTP_ORIGIN'] );

		$this->assertSame( 200, $without_origin, 'Failed to assert a request without an origin is answered.' );
		$this->assertSame( 200, $own_origin, 'Failed to assert a request from the site\'s origin is answered.' );
		$this->assertContains(
			$other_origin->get_status(),
			array( 401, 403 ),
			'Failed to assert a request from another origin is refused.'
		);
		$this->assertArrayNotHasKey(
			'nonce',
			(array) $other_origin->get_data(),
			'Failed to assert a request from another origin gets no nonce.'
		);
	}

	/**
	 * No GatherPress route answers as JSONP. Routes of other namespaces, and
	 * a result an earlier filter already gave, are left alone.
	 *
	 * @covers ::refuse_jsonp
	 *
	 * @return void
	 */
	public function test_refuse_jsonp(): void {
		$instance = Rest_Api::get_instance();
		$server   = rest_get_server();
		$ours     = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );
		$ours->set_query_params( array( '_jsonp' => 'cb' ) );

		$refused = $instance->refuse_jsonp( null, $server, $ours );

		$this->assertInstanceOf(
			WP_Error::class,
			$refused,
			'Failed to assert a JSONP request to a GatherPress route is refused.'
		);
		$this->assertSame( 'gatherpress_rest_jsonp_disabled', $refused->get_error_code() );
		$this->assertSame( 400, $refused->get_error_data()['status'] );

		$earlier = new WP_REST_Response( array( 'kept' => true ) );

		$this->assertSame(
			$earlier,
			$instance->refuse_jsonp( $earlier, $server, $ours ),
			'Failed to assert a result from an earlier filter is kept.'
		);

		$core = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$core->set_query_params( array( '_jsonp' => 'cb' ) );

		$this->assertNull(
			$instance->refuse_jsonp( null, $server, $core ),
			'Failed to assert a route of another namespace is left alone.'
		);

		$lookalike = new WP_REST_Request( 'GET', '/gatherpress/v10/thing' );
		$lookalike->set_query_params( array( '_jsonp' => 'cb' ) );

		$this->assertNull(
			$instance->refuse_jsonp( null, $server, $lookalike ),
			'Failed to assert a namespace that only starts with the same text is left alone.'
		);

		$plain = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rsvp-status-html' );

		$this->assertNull(
			$instance->refuse_jsonp( null, $server, $plain ),
			'Failed to assert a request without _jsonp is left alone.'
		);
	}

	/**
	 * The nonce route never answers as JSONP, even to a GET that overrides its method to POST.
	 *
	 * @covers ::can_read_nonce
	 * @covers ::nonce_route
	 *
	 * @return void
	 */
	public function test_nonce_route_refuses_jsonp(): void {
		Rest_Api::get_instance()->register_endpoints();

		// Prove the route's own check, without the namespace-wide refusal.
		remove_filter( 'rest_pre_dispatch', array( Rest_Api::get_instance(), 'refuse_jsonp' ) );

		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		// A `<script>` tag sends GET; core turns `?_method=POST` into a POST.
		$request = new WP_REST_Request( 'POST', sprintf( '/%s/event/nonce', GATHERPRESS_REST_NAMESPACE ) );
		$request->set_query_params(
			array(
				'_jsonp'  => 'cb',
				'_method' => 'POST',
			)
		);

		$response = rest_do_request( $request );

		$this->assertContains(
			$response->get_status(),
			array( 401, 403 ),
			'Failed to assert a JSONP request is refused.'
		);
		$this->assertArrayNotHasKey(
			'nonce',
			(array) $response->get_data(),
			'Failed to assert a JSONP request gets no nonce.'
		);
	}

	/**
	 * Only a same-origin request without `_jsonp` may read the nonce.
	 *
	 * @covers ::can_read_nonce
	 *
	 * @return void
	 */
	public function test_can_read_nonce(): void {
		$request = new WP_REST_Request( 'POST', sprintf( '/%s/event/nonce', GATHERPRESS_REST_NAMESPACE ) );

		$this->assertTrue(
			Rest_Api::can_read_nonce( $request ),
			'Failed to assert a same-origin request may read the nonce.'
		);

		$request->set_query_params( array( '_jsonp' => 'cb' ) );

		$this->assertFalse( Rest_Api::can_read_nonce( $request ), 'Failed to assert a JSONP request may not.' );

		$request->set_query_params( array() );
		$_SERVER['HTTP_ORIGIN'] = 'https://elsewhere.example';

		$other_origin = Rest_Api::can_read_nonce( $request );

		unset( $_SERVER['HTTP_ORIGIN'] );

		$this->assertFalse( $other_origin, 'Failed to assert a request from another origin may not.' );
	}

	/**
	 * Tests email_route permission callback enforces a per-post edit check.
	 *
	 * Routes through `current_user_can( 'edit_post', $post_id )` so the
	 * permission model matches what WP applies to the event itself: Editors
	 * can email about anyone's event, Authors can email only about their own,
	 * and Subscribers / non-owner Authors are denied.
	 *
	 * @covers ::email_route
	 */
	public function test_email_route_permission_callback_per_post(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'email_route' );
		$callback = $route['args']['permission_callback'];

		$author_one_id = $this->factory->user->create( array( 'role' => 'author' ) );
		$author_two_id = $this->factory->user->create( array( 'role' => 'author' ) );
		$editor_id     = $this->factory->user->create( array( 'role' => 'editor' ) );
		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $author_one_id,
				'post_status' => 'publish',
			)
		);

		$request = new \WP_REST_Request();
		$request->set_param( 'post_id', $event_id );

		wp_set_current_user( $author_one_id );
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'The event author should be allowed to email about their own event.'
		);

		wp_set_current_user( $author_two_id );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'A different author should not be allowed to email about an event they do not own.'
		);

		wp_set_current_user( $editor_id );
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'An editor should be allowed to email about any event via edit_others_posts.'
		);

		wp_set_current_user( $subscriber_id );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'A subscriber should not be allowed to email about any event.'
		);

		wp_set_current_user( 0 );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'A logged-out user should not be allowed to email about any event.'
		);
	}

	/**
	 * Tests emailing every user takes edit_others_posts, not just edit_post.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::email_route
	 */
	public function test_email_route_permission_callback_send_all(): void {
		$instance = Rest_Api::get_instance();
		$route    = Utility::invoke_hidden_method( $instance, 'email_route' );
		$callback = $route['args']['permission_callback'];

		$contributor_id = $this->factory->user->create( array( 'role' => 'contributor' ) );
		$author_id      = $this->factory->user->create( array( 'role' => 'author' ) );
		$editor_id      = $this->factory->user->create( array( 'role' => 'editor' ) );

		$draft_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $contributor_id,
				'post_status' => 'draft',
			)
		);
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);

		$send_all = array(
			'all'           => true,
			'attending'     => false,
			'waiting_list'  => false,
			'not_attending' => false,
		);

		$request = new WP_REST_Request();
		$request->set_param( 'send', $send_all );

		wp_set_current_user( $contributor_id );
		$request->set_param( 'post_id', $draft_id );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'Emailing all users should take more than the right to edit the event.'
		);

		wp_set_current_user( $author_id );
		$request->set_param( 'post_id', $event_id );
		$this->assertFalse(
			call_user_func( $callback, $request ),
			'An author should not be allowed to email every user from their own event.'
		);

		$request->set_param(
			'send',
			array_merge(
				$send_all,
				array(
					'all'       => false,
					'attending' => true,
				)
			)
		);
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'An author should still be allowed to email the attendees of their own event.'
		);

		wp_set_current_user( $editor_id );
		$request->set_param( 'send', $send_all );
		$this->assertTrue(
			call_user_func( $callback, $request ),
			'An editor should be allowed to email every user.'
		);
	}

	/**
	 * Tests who can email every user about an event.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::can_email_all_users
	 */
	public function test_can_email_all_users(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse(
			Rest_Api::can_email_all_users( Event::POST_TYPE ),
			'An author should not be allowed to email every user.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue(
			Rest_Api::can_email_all_users( Event::POST_TYPE ),
			'An editor should be allowed to email every user.'
		);
		$this->assertFalse(
			Rest_Api::can_email_all_users( 'unregistered_post_type' ),
			'An unregistered post type should never allow emailing every user.'
		);
	}

	/**
	 * The status travels over the real endpoint, not just its callbacks.
	 *
	 * Registering a field is only half of it: the route has to accept the
	 * value, return it, and refuse anything outside the vocabulary. Calling
	 * the callbacks by hand skips all of that.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::register_status_field
	 *
	 * @return void
	 */
	public function test_status_reads_and_writes_over_the_rest_route(): void {
		// rest_do_request() builds the server, which fires rest_api_init and
		// registers the routes, so the field only needs to be in place first.
		Rest_Api::get_instance()->register_status_field();

		$post  = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$event = new Event_Status( $post->ID );
		// The post type publishes itself under a plural rest_base.
		$route = sprintf(
			'/wp/v2/%s/%d',
			get_post_type_object( Event::POST_TYPE )->rest_base,
			$post->ID
		);

		$this->mock->user( 'admin' );

		$read = rest_do_request( new WP_REST_Request( 'GET', $route ) );

		$this->assertSame(
			'scheduled',
			$read->get_data()['gatherpress_status'],
			'Failed to assert the route reports an untouched event as scheduled.'
		);

		$update = new WP_REST_Request( 'POST', $route );
		$update->set_param( 'gatherpress_status', 'canceled' );

		$written = rest_do_request( $update );

		$this->assertSame(
			200,
			$written->get_status(),
			'Failed to assert the route accepts a known status.'
		);
		$this->assertSame(
			'canceled',
			$event->get(),
			'Failed to assert the route stored the status.'
		);

		// The schema advertises an enum, so the request is turned away before
		// it can reach the event.
		$invalid = new WP_REST_Request( 'POST', $route );
		$invalid->set_param( 'gatherpress_status', 'not-a-status' );

		$refused = rest_do_request( $invalid );

		$this->assertSame(
			400,
			$refused->get_status(),
			'Failed to assert an unknown status is refused.'
		);
		$this->assertSame(
			'canceled',
			$event->get(),
			'Failed to assert a refused request leaves the stored status alone.'
		);
	}
}
