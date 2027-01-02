<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Rest_Controller.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Controller as Occurrence_Rest_Controller;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Query;
use WP_REST_Request;

/**
 * Class Test_Rest_Controller.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Rest_Controller
 */
class Test_Rest_Controller extends Base {

	/**
	 * Unregister the test event post type, also when a test fails.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( post_type_exists( 'test_event' ) ) {
			unregister_post_type( 'test_event' );
		}

		parent::tear_down();
	}

	/**
	 * The post type uses this controller.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_post_type_uses_it(): void {
		$this->assertInstanceOf(
			Occurrence_Rest_Controller::class,
			get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller()
		);
	}

	/**
	 * A published date, password-protected event or not, is only read by someone who can edit its event.
	 *
	 * @since TBD
	 *
	 * @covers ::check_read_permission
	 *
	 * @return void
	 */
	public function test_check_read_permission(): void {
		$author  = $this->factory()->user->create( array( 'role' => 'author' ) );
		$other   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'draft',
				'post_author'   => $author,
				'post_password' => 'secret',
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

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' );

		$this->assertIsInt( $override_id );
		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_content' => 'Room 4, door code 1234.',
			)
		);

		$item = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', $item ) )->get_status(), 'Logged out.' );

		wp_set_current_user( $other );
		$this->assertSame(
			403,
			rest_do_request( new WP_REST_Request( 'GET', $item ) )->get_status(),
			"Someone who can't edit the event."
		);

		wp_set_current_user( $author );
		$response = rest_do_request( new WP_REST_Request( 'GET', $item ) );

		$this->assertSame( 200, $response->get_status(), "The event's author." );
		$this->assertStringContainsString( 'Room 4', $response->get_data()['content']['rendered'] );
	}

	/**
	 * A date's changes are published by whoever can publish its event's post type.
	 *
	 * The user has no rights on posts, and a user with rights on posts has none
	 * on the event.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_item_for_database
	 * @covers ::handle_status_param
	 * @covers ::get_available_actions
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::map_meta_cap
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Controller::map_type_caps
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Controller::event_type_caps
	 *
	 * @return void
	 */
	public function test_publishing_follows_the_event_post_type(): void {
		register_post_type(
			'test_event',
			array(
				'capability_type' => array( 'test_event', 'test_events' ),
				'map_meta_cap'    => true,
				'show_in_rest'    => true,
				'supports'        => array( 'title', 'editor', Event::SUPPORT ),
			)
		);

		$manager = $this->factory()->user->create_and_get( array( 'role' => 'subscriber' ) );

		foreach ( array( 'edit', 'edit_published', 'edit_others', 'publish' ) as $cap ) {
			$manager->add_cap( $cap . '_test_events' );
		}

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => 'test_event',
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

		$override_id = Occurrence_Overrides::get_instance()->save(
			$post_id,
			'20990105T190000',
			Occurrence_Overrides::DRAFT
		);
		$item        = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;
		$publish     = static function () use ( $item ): int {
			$request = new WP_REST_Request( 'PUT', $item );
			$request->set_param( 'status', 'publish' );

			return rest_do_request( $request )->get_status();
		};
		$links       = static function () use ( $item ): array {
			$request = new WP_REST_Request( 'GET', $item );
			$request->set_param( 'context', 'edit' );

			return array_keys( rest_do_request( $request )->get_links() );
		};
		$load_type   = static function (): int {
			$request = new WP_REST_Request( 'GET', '/wp/v2/types/' . Occurrence_Overrides::POST_TYPE );
			$request->set_param( 'context', 'edit' );

			return rest_do_request( $request )->get_status();
		};

		// Rights on posts give no say over this event.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $publish(), 'An editor of posts only is refused.' );

		// Publishing posts doesn't publish this event's dates.
		$publisher = $this->factory()->user->create_and_get( array( 'role' => 'editor' ) );

		foreach ( array( 'edit', 'edit_published', 'edit_others' ) as $cap ) {
			$publisher->add_cap( $cap . '_test_events' );
		}

		wp_set_current_user( $publisher->ID );

		$this->assertNotContains(
			'https://api.w.org/action-publish',
			$links(),
			"No publish link for posts' publisher."
		);
		$this->assertSame( 403, $publish(), "Publishing is refused to posts' publisher." );

		// Editing without publishing.
		$manager->remove_cap( 'publish_test_events' );
		wp_set_current_user( $manager->ID );

		$this->assertNotContains( 'https://api.w.org/action-publish', $links(), 'No publish link.' );
		$this->assertSame( 403, $publish(), 'Publishing is refused.' );

		$manager->add_cap( 'publish_test_events' );
		wp_set_current_user( 0 );
		wp_set_current_user( $manager->ID );

		$this->assertSame( 200, $load_type(), 'The block editor can load the type.' );
		$this->assertTrue(
			current_user_can( get_post_type_object( Occurrence_Overrides::POST_TYPE )->cap->publish_posts ),
			'The classic edit screen and XML-RPC can publish.'
		);
		$this->assertContains( 'https://api.w.org/action-publish', $links(), 'The publish link.' );
		$this->assertSame( 200, $publish(), 'Publishing is allowed.' );
		$this->assertSame( Occurrence_Overrides::STATUS, get_post_status( $override_id ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $load_type(), 'No event post type to edit.' );
		$this->assertFalse(
			current_user_can( get_post_type_object( Occurrence_Overrides::POST_TYPE )->cap->publish_posts ),
			'No event post type to publish.'
		);
	}

	/**
	 * A save notes the override's event, and a request without an ID notes none.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_item_for_database
	 *
	 * @return void
	 */
	public function test_prepare_item_for_database_notes_the_event(): void {
		$controller = get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller();
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$override   = $this->factory()->post->create(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_parent' => $post_id,
			)
		);

		// The override is the global post, which get_post( 0 ) returns for a request without an ID.
		$query = new WP_Query(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'p'           => $override,
				// Named, since a single post query drops a status that isn't public.
				'post_status' => 'inherit',
			)
		);
		$query->the_post();

		$this->assertSame( $override, get_the_ID(), 'The override is the global post.' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE );

		Utility::invoke_hidden_method( $controller, 'prepare_item_for_database', array( $request ) );
		wp_reset_postdata();

		$this->assertNull( Utility::get_hidden_property( $controller, 'series' ), 'No override, no event.' );

		$request->set_param( 'id', $override );
		Utility::invoke_hidden_method( $controller, 'prepare_item_for_database', array( $request ) );

		$this->assertSame( $post_id, Utility::get_hidden_property( $controller, 'series' )->ID );
	}

	/**
	 * Without an event, a status is checked against the override post type.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_status_param
	 *
	 * @return void
	 */
	public function test_handle_status_param_without_an_event(): void {
		$controller = get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller();
		$type       = get_post_type_object( Occurrence_Overrides::POST_TYPE );

		Utility::set_and_get_hidden_property( $controller, 'series', null );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertWPError(
			Utility::invoke_hidden_method( $controller, 'handle_status_param', array( 'publish', $type ) )
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame(
			'publish',
			Utility::invoke_hidden_method( $controller, 'handle_status_param', array( 'publish', $type ) )
		);
	}

	/**
	 * An override without an event offers no publishing, even to an administrator.
	 *
	 * @since TBD
	 *
	 * @covers ::get_available_actions
	 *
	 * @return void
	 */
	public function test_get_available_actions_without_an_event(): void {
		$controller = get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller();
		$override   = $this->factory()->post->create_and_get(
			array( 'post_type' => Occurrence_Overrides::POST_TYPE )
		);
		$request    = new WP_REST_Request( 'GET', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override->ID );

		$request->set_param( 'context', 'edit' );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertNotContains(
			'https://api.w.org/action-publish',
			Utility::invoke_hidden_method( $controller, 'get_available_actions', array( $override, $request ) )
		);
	}

	/**
	 * Without an event post type, a check naming no override keeps what core requires.
	 *
	 * @since TBD
	 *
	 * @covers ::event_type_caps
	 *
	 * @return void
	 */
	public function test_event_type_caps_without_event_post_types(): void {
		$supported = get_post_types_by_support( Event::SUPPORT );

		foreach ( $supported as $post_type ) {
			remove_post_type_support( $post_type, Event::SUPPORT );
		}

		$caps = Utility::invoke_hidden_static_method(
			Occurrence_Rest_Controller::class,
			'event_type_caps',
			array( 'edit_posts', 1, array( 'custom' ) )
		);

		foreach ( $supported as $post_type ) {
			add_post_type_support( $post_type, Event::SUPPORT );
		}

		$this->assertSame( array( 'custom' ), $caps );
	}

	/**
	 * A check naming no override takes the right to edit an event post type's posts.
	 *
	 * @since TBD
	 *
	 * @covers ::event_type_caps
	 *
	 * @return void
	 */
	public function test_event_type_caps(): void {
		$author     = $this->factory()->user->create( array( 'role' => 'author' ) );
		$subscriber = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( array( $author, $subscriber ) as $user_id ) {
			$this->assertSame(
				array( 'edit_posts' ),
				Utility::invoke_hidden_static_method(
					Occurrence_Rest_Controller::class,
					'event_type_caps',
					array( 'edit_posts', $user_id, array( 'custom' ) )
				)
			);
		}

		$type_caps = get_post_type_object( Occurrence_Overrides::POST_TYPE )->cap;

		$this->assertTrue( user_can( $author, $type_caps->edit_posts ) );
		$this->assertFalse( user_can( $subscriber, $type_caps->edit_posts ) );
		$this->assertFalse( user_can( $author, $type_caps->edit_others_posts ) );
	}

	/**
	 * A post type that declares event support but isn't registered is skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::event_type_caps
	 *
	 * @return void
	 */
	public function test_event_type_caps_skips_unregistered_post_types(): void {
		$subscriber = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		add_post_type_support( 'unregistered_event', Event::SUPPORT );

		$caps = Utility::invoke_hidden_static_method(
			Occurrence_Rest_Controller::class,
			'event_type_caps',
			array( 'edit_posts', $subscriber, array( 'custom' ) )
		);

		remove_post_type_support( 'unregistered_event', Event::SUPPORT );

		$this->assertSame( array( 'edit_posts' ), $caps );
	}
}
