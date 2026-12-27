<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Meta.
 *
 * @package GatherPress\Core\Event
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Event;

use DateTime;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Tests\Base;
use stdClass;
use WP_Block;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Meta.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Meta
 */
class Test_Meta extends Base {

	/**
	 * Coverage for `__construct` and `setup_hooks`.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Meta::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 10,
				'callback' => array( $instance, 'register' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'template_redirect',
				'priority' => 10,
				'callback' => array( Geo_Sync::get_instance(), 'maybe_refresh_on_view' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_after_insert_post',
				'priority' => 10,
				'callback' => array( Geo_Sync::get_instance(), 'on_event_saved' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'add_post_metadata',
				'priority' => 10,
				'callback' => array( Rules::class, 'guard_write' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'update_post_metadata',
				'priority' => 10,
				'callback' => array( Rules::class, 'guard_write' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'delete_post_metadata',
				'priority' => 10,
				'callback' => array( Rules::class, 'guard_delete' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_bindings_source_value',
				'priority' => 10,
				'callback' => array( $instance, 'guard_online_event_link_binding' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * `register()` on the built-in event post type registers the meta of
	 * all its supports and the REST filter.
	 *
	 * @covers ::register
	 * @covers ::register_event_date_meta
	 * @covers ::register_venue_geo_meta
	 * @covers ::register_rsvp_meta
	 * @covers ::get_rsvp_meta
	 * @covers ::register_online_event_meta
	 * @covers ::get_online_event_meta
	 *
	 * @return void
	 */
	public function test_register_on_event_post_type(): void {
		$instance = Meta::get_instance();

		// Wipe a representative key from each band so we can prove
		// re-registration restores them all.
		unregister_post_meta( Event::POST_TYPE, 'gatherpress_datetime' );
		unregister_post_meta( Event::POST_TYPE, 'geo_latitude' );
		unregister_post_meta( Event::POST_TYPE, 'gatherpress_online_event_link' );
		unregister_post_meta( Event::POST_TYPE, 'gatherpress_capacity' );

		$instance->register( Event::POST_TYPE );

		$meta = get_registered_meta_keys( 'post', Event::POST_TYPE );

		$this->assertArrayHasKey(
			'gatherpress_datetime',
			$meta,
			'Event-date meta should be registered for a post type with gatherpress-event-date support.'
		);
		$this->assertArrayHasKey(
			'geo_latitude',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_longitude',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_address',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_public',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'gatherpress_online_event_link',
			$meta,
			'The online event link should be registered for a post type with gatherpress-online-event support.'
		);
		$this->assertArrayHasKey(
			'gatherpress_capacity',
			$meta,
			'RSVP meta should be registered for a post type with gatherpress-rsvp support.'
		);
		$this->assertNotFalse(
			has_filter(
				sprintf( 'rest_pre_insert_%s', Event::POST_TYPE ),
				array( $instance, 'filter_readonly_meta' )
			),
			'REST readonly-strip filter should be wired for the event-date band.'
		);
	}

	/**
	 * `register()` registers the venue-geo band independently of the
	 * event-date band, on `gatherpress-venue` support alone.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::register
	 * @covers ::register_venue_geo_meta
	 *
	 * @return void
	 */
	public function test_register_on_venue_assignment_supporting_post_type(): void {
		$instance = Meta::get_instance();
		$test_pt  = 'test_venue_geo_meta';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Test Venue Geo Meta',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-venue' ),
			)
		);

		$instance->register( $test_pt );

		$meta = get_registered_meta_keys( 'post', $test_pt );

		$this->assertSame(
			10,
			has_filter( 'rest_prepare_' . $test_pt, array( Geo_Sync::get_instance(), 'maybe_refresh_on_rest' ) ),
			'The REST geo refresh should be wired for a post type with gatherpress-venue support.'
		);

		$this->assertArrayHasKey(
			'geo_latitude',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_longitude',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_address',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayHasKey(
			'geo_public',
			$meta,
			'Venue-geo meta should be registered for a post type with gatherpress-venue support.'
		);
		$this->assertArrayNotHasKey(
			'gatherpress_datetime',
			$meta,
			'Event-date meta must NOT register on a post type without gatherpress-event-date support.'
		);
		$this->assertNotFalse(
			has_filter( sprintf( 'rest_pre_insert_%s', $test_pt ), array( $instance, 'filter_readonly_meta' ) ),
			'REST readonly-strip filter should wire on venue-assignment-supporting post types.'
		);
		$this->assertTrue(
			post_type_supports( $test_pt, 'custom-fields' ),
			'custom-fields support should be auto-added so the REST controller exposes the meta field.'
		);

		unregister_post_type( $test_pt );
	}

	/**
	 * `register()` on a post type that declares `gatherpress-event-date`
	 * alone registers only the event-date meta.
	 *
	 * @covers ::register
	 * @covers ::register_event_date_meta
	 *
	 * @return void
	 */
	public function test_register_on_event_date_supporting_post_type(): void {
		$instance = Meta::get_instance();
		$test_pt  = 'test_event_date_meta';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Test Event Date Meta',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$instance->register( $test_pt );

		$meta = get_registered_meta_keys( 'post', $test_pt );

		$this->assertArrayHasKey(
			'gatherpress_datetime',
			$meta,
			'Event-date meta should be registered for a post type with gatherpress-event-date support.'
		);
		$this->assertArrayHasKey(
			'gatherpress_datetime_start',
			$meta,
			'Derived datetime meta should be registered.'
		);
		$this->assertArrayNotHasKey(
			'gatherpress_online_event_link',
			$meta,
			'The online event link must NOT register without gatherpress-online-event support.'
		);
		$this->assertArrayNotHasKey(
			'gatherpress_capacity',
			$meta,
			'RSVP meta must NOT register without gatherpress-rsvp support.'
		);
		$this->assertNotFalse(
			has_filter( sprintf( 'rest_pre_insert_%s', $test_pt ), array( $instance, 'filter_readonly_meta' ) ),
			'REST readonly-strip filter should wire on event-date-supporting post types.'
		);
		$this->assertSame(
			20,
			has_filter( sprintf( 'rest_prepare_%s', $test_pt ), array( $instance, 'hide_password_protected_meta' ) ),
			'The password-protected meta filter should wire after the geo refresh on event-date-supporting post types.'
		);
		$this->assertSame(
			10,
			has_filter( sprintf( 'rest_prepare_%s', $test_pt ), array( $instance, 'hide_rule_venues' ) ),
			'The filter for the venues of repeat rules should wire on event-date-supporting post types.'
		);
		$this->assertTrue(
			post_type_supports( $test_pt, 'custom-fields' ),
			'custom-fields support should be auto-added so the REST controller exposes the meta field.'
		);

		unregister_post_type( $test_pt );
	}

	/**
	 * `register()` on a post type that declares no event support is a no-op:
	 * no meta registers and no REST filter wires.
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register_skips_unsupported_post_type(): void {
		$instance = Meta::get_instance();

		$instance->register( 'post' );

		$this->assertFalse(
			has_filter( 'rest_pre_insert_post', array( $instance, 'filter_readonly_meta' ) ),
			'No filter should wire for a post type without event-date support.'
		);
	}

	/**
	 * `gatherpress-rsvp` support alone registers every RSVP setting, and no online event link.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 * @covers ::register_rsvp_meta
	 * @covers ::get_rsvp_meta
	 *
	 * @return void
	 */
	public function test_register_on_rsvp_supporting_post_type(): void {
		$post_type = 'test_rsvp_meta';

		register_post_type( $post_type, array( 'supports' => array( 'title', Rsvp::SUPPORT ) ) );

		$meta     = get_registered_meta_keys( 'post', $post_type );
		$supports = post_type_supports( $post_type, 'custom-fields' );
		$expected = array(
			'gatherpress_enable_rsvp',
			'gatherpress_guest_limit',
			'gatherpress_enable_anonymous_rsvp',
			'gatherpress_enable_open_rsvp',
			'gatherpress_capacity',
			Rsvp::OPENS_BEFORE_META,
			Rsvp::CLOSES_BEFORE_META,
		);

		unregister_post_type( $post_type );

		$this->assertEqualsCanonicalizing( $expected, array_keys( $meta ) );
		$this->assertTrue( $supports, 'The REST API leaves meta out without custom-fields support.' );
		$this->assertSame(
			(int) Settings::get_instance()->get( 'capacity' ),
			$meta['gatherpress_capacity']['default'],
			'An event without a capacity should use the default from the settings.'
		);
		$this->assertSame(
			'2*24',
			call_user_func( $meta[ Rsvp::OPENS_BEFORE_META ]['sanitize_callback'], '2*24' ),
			'A valid RSVP window should be kept.'
		);
	}

	/**
	 * `gatherpress-online-event` support alone registers the link, together with the filter that withholds it.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 * @covers ::register_online_event_meta
	 * @covers ::get_online_event_meta
	 *
	 * @return void
	 */
	public function test_register_on_online_event_supporting_post_type(): void {
		$post_type = 'test_online_meta';

		register_post_type( $post_type, array( 'supports' => array( 'title', Venue::ONLINE_SUPPORT ) ) );

		$meta     = get_registered_meta_keys( 'post', $post_type );
		$supports = post_type_supports( $post_type, 'custom-fields' );
		$priority = has_filter(
			sprintf( 'rest_prepare_%s', $post_type ),
			array( Rest_Api::get_instance(), 'prepare_event_data' )
		);

		unregister_post_type( $post_type );

		$this->assertSame( array( 'gatherpress_online_event_link' ), array_keys( $meta ) );
		$this->assertTrue( $supports, 'The REST API leaves meta out without custom-fields support.' );
		$this->assertSame( 10, $priority, 'The link must not register without the filter that withholds it.' );
	}

	/**
	 * A custom event post type saves its RSVP settings and online event link over REST, and keeps the link private.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 * @covers ::register_rsvp_meta
	 * @covers ::register_online_event_meta
	 *
	 * @return void
	 */
	public function test_custom_event_post_type_saves_its_settings_over_rest(): void {
		$post_type = 'test_talk';
		$link      = 'https://example.org/room';
		$settings  = array(
			'gatherpress_enable_rsvp'           => 0,
			'gatherpress_guest_limit'           => 3,
			'gatherpress_enable_anonymous_rsvp' => true,
			'gatherpress_enable_open_rsvp'      => 0,
			'gatherpress_capacity'              => 2,
			Rsvp::OPENS_BEFORE_META             => '30*24',
			Rsvp::CLOSES_BEFORE_META            => '2*1',
			'gatherpress_online_event_link'     => $link,
		);

		register_post_type(
			$post_type,
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array(
					'title',
					'editor',
					Event::SUPPORT,
					Rsvp::SUPPORT,
					Venue::ASSIGNMENT_SUPPORT,
					Venue::ONLINE_SUPPORT,
				),
			)
		);
		// Routes can only be registered once the REST server has started.
		rest_get_server();
		( new WP_REST_Posts_Controller( $post_type ) )->register_routes();
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', sprintf( '/wp/v2/%s', $post_type ) );
		$request->set_param( 'title', 'Talk' );
		$request->set_param( 'status', 'publish' );
		$request->set_param( 'meta', $settings );

		$created = rest_do_request( $request );
		$post_id = (int) ( $created->get_data()['id'] ?? 0 );
		$route   = sprintf( '/wp/v2/%s/%d', $post_type, $post_id );
		$editor  = rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data()['meta'];

		wp_set_current_user( 0 );

		$visitor = rest_do_request( new WP_REST_Request( 'GET', $route ) );

		unregister_post_type( $post_type );

		$this->assertSame( 201, $created->get_status() );

		foreach ( $settings as $meta_key => $value ) {
			$this->assertSame( $value, $editor[ $meta_key ], sprintf( '%s should be saved.', $meta_key ) );
		}

		$this->assertSame( 200, $visitor->get_status() );
		$this->assertStringNotContainsString(
			'example.org',
			(string) wp_json_encode( $visitor->get_data(), JSON_UNESCAPED_SLASHES ),
			'A visitor must not get the online event link.'
		);
	}

	/**
	 * An event without its RSVP setting reads the RSVP mode's default, as `Rsvp::is_enabled()` does.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_rsvp_meta
	 * @covers ::get_occurrence_meta
	 *
	 * @return void
	 */
	public function test_enable_rsvp_default_follows_the_rsvp_mode(): void {
		$meta    = Meta::get_instance();
		$default = static fn(): mixed => $meta->get_occurrence_meta()['gatherpress_enable_rsvp']['default'];

		$this->assertSame( 1, $default(), 'Failed to assert RSVP is on by default.' );

		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );
		$off = $default();
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );

		$this->assertSame( 0, $off, 'Failed to assert RSVP is off by default when each event turns it on.' );
	}

	/**
	 * Auth callbacks for both meta bands let an editor-capable user
	 * write the editor-writable keys via `update_post_meta()`.
	 *
	 * @covers ::register
	 * @covers ::register_event_date_meta
	 * @covers ::register_rsvp_meta
	 * @covers ::get_rsvp_meta
	 * @covers ::register_online_event_meta
	 * @covers ::get_online_event_meta
	 *
	 * @return void
	 */
	public function test_register_post_meta_auth_callbacks(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_datetime_start', '2024-01-01 10:00:00' ),
			'Should allow meta update with edit_posts capability.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-01-01 10:00:00' ),
			'Should allow meta update for datetime_start_gmt.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_datetime_end', '2024-01-01 12:00:00' ),
			'Should allow meta update for datetime_end.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_datetime_end_gmt', '2024-01-01 12:00:00' ),
			'Should allow meta update for datetime_end_gmt.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_timezone', 'America/New_York' ),
			'Should allow meta update for timezone.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_guest_limit', 5 ),
			'Should allow meta update for guest_limit.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', true ),
			'Should allow meta update for enable_anonymous_rsvp.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_online_event_link', 'https://example.com' ),
			'Should allow meta update for online_event_link.'
		);
		$this->assertNotFalse(
			update_post_meta( $post_id, 'gatherpress_capacity', 100 ),
			'Should allow meta update for capacity.'
		);
	}

	/**
	 * `filter_readonly_meta` strips the derived datetime keys (which have
	 * `auth_callback => __return_false`) from REST request meta so a
	 * co-submitted PATCH for the writable `gatherpress_datetime` doesn't
	 * fail the whole request.
	 *
	 * @covers ::filter_readonly_meta
	 *
	 * @return void
	 */
	public function test_filter_readonly_meta_removes_readonly_keys(): void {
		$instance = Meta::get_instance();

		$request = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_event' );
		$request->set_param(
			'meta',
			array(
				'gatherpress_datetime'           => '{"dateTimeStart":"2025-01-01 10:00:00"}',
				'gatherpress_datetime_start'     => '2025-01-01 10:00:00',
				'gatherpress_datetime_start_gmt' => '2025-01-01 15:00:00',
				'gatherpress_datetime_end'       => '2025-01-01 12:00:00',
				'gatherpress_datetime_end_gmt'   => '2025-01-01 17:00:00',
				'gatherpress_timezone'           => 'America/New_York',
				'geo_latitude'                   => '40.7128',
				'geo_longitude'                  => '-74.006',
				'geo_address'                    => '123 Main St',
				'geo_public'                     => 1,
				'gatherpress_online_event_link'  => 'https://example.com',
				Rules::META_KEY                  => array( array( 'starts_on' => '2025-01-01' ) ),
			)
		);

		$prepared_post     = new stdClass();
		$prepared_post->ID = 123;

		$result = $instance->filter_readonly_meta( $prepared_post, $request );

		$this->assertSame( $prepared_post, $result );
		$this->assertEquals( 123, $result->ID );

		$filtered_meta = $request->get_param( 'meta' );

		$this->assertArrayNotHasKey( 'gatherpress_datetime_start', $filtered_meta );
		$this->assertArrayNotHasKey( 'gatherpress_datetime_start_gmt', $filtered_meta );
		$this->assertArrayNotHasKey( 'gatherpress_datetime_end', $filtered_meta );
		$this->assertArrayNotHasKey( 'gatherpress_datetime_end_gmt', $filtered_meta );
		$this->assertArrayNotHasKey( 'gatherpress_timezone', $filtered_meta );
		$this->assertArrayNotHasKey( 'geo_latitude', $filtered_meta );
		$this->assertArrayNotHasKey( 'geo_longitude', $filtered_meta );
		$this->assertArrayNotHasKey( 'geo_address', $filtered_meta );
		$this->assertArrayNotHasKey( 'geo_public', $filtered_meta );
		$this->assertArrayNotHasKey( Rules::META_KEY, $filtered_meta, 'Rules are read-only through REST for now.' );
		$this->assertArrayHasKey( 'gatherpress_datetime', $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_online_event_link', $filtered_meta );
	}

	/**
	 * `filter_readonly_meta` returns the prepared post unchanged when
	 * the request has no `meta` param.
	 *
	 * @covers ::filter_readonly_meta
	 *
	 * @return void
	 */
	public function test_filter_readonly_meta_with_null_meta(): void {
		$instance = Meta::get_instance();
		$request  = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_event' );

		$prepared_post     = new stdClass();
		$prepared_post->ID = 456;

		$result = $instance->filter_readonly_meta( $prepared_post, $request );

		$this->assertSame( $prepared_post, $result );
		$this->assertNull( $request->get_param( 'meta' ) );
	}

	/**
	 * `filter_readonly_meta` leaves an empty meta array empty.
	 *
	 * @covers ::filter_readonly_meta
	 *
	 * @return void
	 */
	public function test_filter_readonly_meta_with_empty_meta(): void {
		$instance = Meta::get_instance();
		$request  = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_event' );
		$request->set_param( 'meta', array() );

		$prepared_post     = new stdClass();
		$prepared_post->ID = 789;

		$result = $instance->filter_readonly_meta( $prepared_post, $request );

		$this->assertSame( $prepared_post, $result );

		$filtered_meta = $request->get_param( 'meta' );
		$this->assertIsArray( $filtered_meta );
		$this->assertEmpty( $filtered_meta );
	}

	/**
	 * `filter_readonly_meta` leaves writable-only payloads untouched.
	 *
	 * @covers ::filter_readonly_meta
	 *
	 * @return void
	 */
	public function test_filter_readonly_meta_with_only_writable_keys(): void {
		$instance = Meta::get_instance();
		$request  = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_event' );
		$request->set_param(
			'meta',
			array(
				'gatherpress_datetime'              => '{"dateTimeStart":"2025-01-01 10:00:00"}',
				'gatherpress_online_event_link'     => 'https://example.com/meeting',
				'gatherpress_enable_anonymous_rsvp' => true,
				'gatherpress_guest_limit'           => 5,
				'gatherpress_capacity'              => 100,
			)
		);

		$prepared_post     = new stdClass();
		$prepared_post->ID = 101;

		$result = $instance->filter_readonly_meta( $prepared_post, $request );

		$this->assertSame( $prepared_post, $result );

		$filtered_meta = $request->get_param( 'meta' );

		$this->assertCount( 5, $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_datetime', $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_online_event_link', $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_enable_anonymous_rsvp', $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_guest_limit', $filtered_meta );
		$this->assertArrayHasKey( 'gatherpress_capacity', $filtered_meta );
	}

	/**
	 * `filter_readonly_meta` strips an all-readonly payload to empty.
	 *
	 * @covers ::filter_readonly_meta
	 *
	 * @return void
	 */
	public function test_filter_readonly_meta_with_only_readonly_keys(): void {
		$instance = Meta::get_instance();
		$request  = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_event' );
		$request->set_param(
			'meta',
			array(
				'gatherpress_datetime_start'     => '2025-01-01 10:00:00',
				'gatherpress_datetime_start_gmt' => '2025-01-01 15:00:00',
				'gatherpress_datetime_end'       => '2025-01-01 12:00:00',
				'gatherpress_datetime_end_gmt'   => '2025-01-01 17:00:00',
				'gatherpress_timezone'           => 'America/New_York',
				'geo_latitude'                   => '40.7128',
				'geo_longitude'                  => '-74.006',
				'geo_address'                    => '123 Main St',
				'geo_public'                     => 1,
			)
		);

		$prepared_post     = new stdClass();
		$prepared_post->ID = 202;

		$result = $instance->filter_readonly_meta( $prepared_post, $request );

		$this->assertSame( $prepared_post, $result );

		$filtered_meta = $request->get_param( 'meta' );

		$this->assertIsArray( $filtered_meta );
		$this->assertEmpty( $filtered_meta );
	}

	/**
	 * The all-day flag is registered with the rest of the event-date band.
	 *
	 * Every post type supporting `gatherpress-event-date` gets it, not only
	 * the canonical event post type.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::register_event_date_meta
	 *
	 * @return void
	 */
	public function test_registers_the_all_day_meta(): void {
		unregister_post_meta( Event::POST_TYPE, 'gatherpress_is_all_day' );
		unregister_post_meta( Event::POST_TYPE, 'gatherpress_show_timezone' );

		Meta::get_instance()->register( Event::POST_TYPE );

		$meta = get_registered_meta_keys( 'post', Event::POST_TYPE );

		$this->assertArrayHasKey(
			'gatherpress_is_all_day',
			$meta,
			'Failed to assert the all-day flag is registered.'
		);

		$this->assertFalse(
			$meta['gatherpress_is_all_day']['default'],
			'Failed to assert an event is timed by default.'
		);

		// Writable, unlike the datetime keys derived from gatherpress_datetime.
		$this->assertSame(
			'boolean',
			$meta['gatherpress_is_all_day']['type'],
			'Failed to assert the flag is a boolean.'
		);

		$this->assertArrayHasKey(
			'gatherpress_show_timezone',
			$meta,
			'Failed to assert the timezone preference is registered.'
		);

		$this->assertSame(
			'',
			$meta['gatherpress_show_timezone']['default'],
			'Failed to assert an event leaves the timezone to the block by default.'
		);
	}

	/**
	 * A password-protected event's date and place are blanked for viewers who
	 * can't see the event, and kept for those who can.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_hide_password_protected_meta(): void {
		$instance  = Meta::get_instance();
		$protected = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);
		$open      = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$meta      = array(
			'gatherpress_datetime_start' => '2026-11-20 18:00:00',
			'gatherpress_timezone'       => 'UTC',
			'geo_address'                => '1 Main St',
			'gatherpress_is_all_day'     => false,
		);
		$hide      = static function ( int $post_id, string $password = '' ) use ( $instance, $meta ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events/' . $post_id );

			if ( '' !== $password ) {
				$request->set_param( 'password', $password );
			}

			return $instance->hide_password_protected_meta(
				new WP_REST_Response( array( 'meta' => $meta ) ),
				get_post( $post_id ),
				$request
			)->data['meta'];
		};

		wp_set_current_user( 0 );

		$hidden = $hide( $protected );

		$this->assertSame( '', $hidden['gatherpress_datetime_start'], 'The date should be blank without a password.' );
		$this->assertSame( '', $hidden['gatherpress_timezone'], 'The timezone should be blank without a password.' );
		$this->assertSame( '', $hidden['geo_address'], 'The address should be blank without a password.' );
		$this->assertFalse( $hidden['gatherpress_is_all_day'], 'Other meta should be left alone.' );
		$this->assertSame( '', $hide( $protected, 'wrong' )['geo_address'], 'A wrong password hides the place.' );
		$this->assertSame(
			$meta['gatherpress_datetime_start'],
			$hide( $protected, 'secret' )['gatherpress_datetime_start'],
			'The REST password argument should reveal the date.'
		);
		$this->assertSame( $meta['geo_address'], $hide( $open )['geo_address'], 'An open event keeps its place.' );

		add_filter( 'post_password_required', '__return_false' );
		$with_cookie = $hide( $protected );
		remove_filter( 'post_password_required', '__return_false' );

		$this->assertSame(
			$meta['gatherpress_datetime_start'],
			$with_cookie['gatherpress_datetime_start'],
			'A viewer who entered the password should get the date.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			$meta['geo_address'],
			$hide( $protected )['geo_address'],
			'An Editor should keep the place, so the editor loads what it saves.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The REST API blanks a password-protected event's date on every post type
	 * with event-date support, not only the built-in event post type.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::register_event_date_meta
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_rest_response_hides_a_protected_events_date_on_any_event_post_type(): void {
		$test_pt = 'test_protected_event';

		register_post_type(
			$test_pt,
			array(
				'label'        => 'Test Protected Event',
				'public'       => true,
				'show_in_rest' => true,
				'rest_base'    => 'test-protected-events',
				'supports'     => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// Creating the server fires rest_api_init, so registering the post
		// type's routes afterwards is allowed.
		rest_get_server();
		( new WP_REST_Posts_Controller( $test_pt ) )->register_routes();

		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => $test_pt,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2026-11-20 18:00:00',
				'datetime_end'   => '2026-11-20 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		wp_set_current_user( 0 );

		$route   = sprintf( '/wp/v2/test-protected-events/%d', $post_id );
		$without = rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data();
		$request = new WP_REST_Request( 'GET', $route );

		$request->set_param( 'password', 'secret' );

		$with = rest_do_request( $request )->get_data();

		unregister_post_type( $test_pt );

		$this->assertSame( '', $without['meta']['gatherpress_datetime_start'], 'Anonymous viewers get no date.' );
		$this->assertSame(
			'2026-11-20 18:00:00',
			$with['meta']['gatherpress_datetime_start'],
			'The right password should return the date.'
		);
	}

	/**
	 * The place stays hidden on a read where the geo refresh writes fresh
	 * venue values into the response.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::register_event_date_meta
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_rest_response_hides_a_protected_events_refreshed_place(): void {
		// Another test in this class leaves the event meta unregistered, and the
		// point here is what the registered keys do in a response.
		Meta::get_instance()->register( Event::POST_TYPE );

		$venue = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_name'   => 'protected-event-venue',
				'post_status' => 'publish',
			)
		);

		update_post_meta( $venue, 'gatherpress_address', 'Tokyo, Japan' );
		update_post_meta( $venue, 'gatherpress_latitude', '35.6762' );
		update_post_meta( $venue, 'gatherpress_longitude', '139.6503' );

		$event_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 12:00:00',
				'timezone'       => 'UTC',
			)
		);
		wp_set_post_terms(
			$event_id,
			Venue_Setup::get_instance()->term_slug_from_post_name( 'protected-event-venue' ),
			Venue::TAXONOMY
		);

		wp_set_current_user( 0 );

		$route   = sprintf( '/wp/v2/gatherpress_events/%d', $event_id );
		$without = rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data();

		$this->assertSame(
			'Tokyo, Japan',
			get_post_meta( $event_id, 'geo_address', true ),
			'The read should have refreshed the stored place.'
		);
		$this->assertSame( '', $without['meta']['geo_address'], 'Anonymous viewers get no address.' );
		$this->assertSame( '', $without['meta']['geo_latitude'], 'Anonymous viewers get no latitude.' );

		$request = new WP_REST_Request( 'GET', $route );

		$request->set_param( 'password', 'secret' );

		$this->assertSame(
			'Tokyo, Japan',
			rest_do_request( $request )->get_data()['meta']['geo_address'],
			'The right password should return the address.'
		);
	}

	/**
	 * An open event at a password-protected venue keeps the location it copied
	 * from that venue out of REST, and keeps its date.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_hide_password_protected_meta_for_a_protected_venue(): void {
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$instance     = Meta::get_instance();
		$meta         = array(
			'gatherpress_datetime_start' => '2026-11-20 18:00:00',
			'geo_address'                => '1 Main St',
			'geo_latitude'               => '35.6762',
			'geo_public'                 => 1,
		);
		$at_venue     = function ( string $password ): int {
			$venue_id = $this->factory->post->create(
				array(
					'post_type'     => Venue::POST_TYPE,
					'post_status'   => 'publish',
					'post_password' => $password,
				)
			);
			$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

			wp_set_post_terms( $event_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );

			return $event_id;
		};
		$hide         = static function ( int $post_id ) use ( $instance, $meta ): array {
			return $instance->hide_password_protected_meta(
				new WP_REST_Response( array( 'meta' => $meta ) ),
				get_post( $post_id ),
				new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events/' . $post_id )
			)->data['meta'];
		};
		$at_protected = $at_venue( 'secret' );
		$at_open      = $at_venue( '' );

		wp_set_current_user( 0 );

		$hidden = $hide( $at_protected );

		$this->assertSame( '', $hidden['geo_address'], 'The copied address should be blank.' );
		$this->assertSame( '', $hidden['geo_latitude'], 'The copied latitude should be blank.' );
		$this->assertSame(
			$meta['gatherpress_datetime_start'],
			$hidden['gatherpress_datetime_start'],
			'The date stays.'
		);
		$this->assertSame( 1, $hidden['geo_public'], 'The public flag is left alone.' );
		$this->assertSame( $meta, $hide( $at_open ), 'An open venue\'s event keeps its location.' );

		// The event's own Author keeps the venue, but not the location copied
		// from a venue they can't see.
		$author = $this->factory->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $at_protected,
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );

		$this->assertSame( '', $hide( $at_protected )['geo_address'], 'The event\'s Author gets no copied address.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( $meta, $hide( $at_protected ), 'An Editor sees the location.' );

		wp_set_current_user( 0 );
	}

	/**
	 * An open event at a venue that is not published keeps a location copied
	 * from that venue out of REST for whoever can't open the venue.
	 *
	 * Geo_Sync clears the copies when the venue is saved, but a copy stored
	 * before that, such as a past event's, is still in the meta.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_hide_password_protected_meta_for_an_unpublished_venue(): void {
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$instance = Meta::get_instance();
		$meta     = array(
			'gatherpress_datetime_start' => '2026-11-20 18:00:00',
			'geo_address'                => '1 Main St',
			'geo_latitude'               => '35.6762',
			'geo_public'                 => 0,
		);
		$venue_id = $this->factory->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hide     = static function () use ( $instance, $meta, $event_id ): array {
			return $instance->hide_password_protected_meta(
				new WP_REST_Response( array( 'meta' => $meta ) ),
				get_post( $event_id ),
				new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events/' . $event_id )
			)->data['meta'];
		};

		wp_set_post_terms( $event_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );
		wp_update_post(
			array(
				'ID'          => $venue_id,
				'post_status' => 'private',
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( '', $hide()['geo_address'], 'A logged-out viewer gets no copied address.' );
		$this->assertSame( '', $hide()['geo_latitude'], 'A logged-out viewer gets no copied latitude.' );
		$this->assertSame( $meta['gatherpress_datetime_start'], $hide()['gatherpress_datetime_start'], 'Date stays.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', $hide()['geo_address'], 'A Subscriber gets no copied address.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( $meta, $hide(), 'An Editor, who can open the venue, sees the location.' );

		wp_set_current_user( 0 );
	}

	/**
	 * The repeat rule meta registers as read-only rows, hidden on protected events.
	 *
	 * @since TBD
	 *
	 * @covers ::register_event_date_meta
	 *
	 * @return void
	 */
	public function test_registers_the_rule_meta(): void {
		unregister_post_meta( Event::POST_TYPE, Rules::META_KEY );

		Meta::get_instance()->register( Event::POST_TYPE );

		$meta = get_registered_meta_keys( 'post', Event::POST_TYPE );

		$this->assertArrayHasKey( Rules::META_KEY, $meta );
		$this->assertFalse( $meta[ Rules::META_KEY ]['single'], 'One meta row per rule.' );
		$this->assertSame( 'object', $meta[ Rules::META_KEY ]['type'] );
		$this->assertSame( '__return_false', $meta[ Rules::META_KEY ]['auth_callback'], 'Read-only for now.' );
		$this->assertSame(
			array( 'change_id', 'starts_on', 'ends_on', 'rrule', 'is_all_day', 'times', 'timezone', 'duration' ),
			array_keys( $meta[ Rules::META_KEY ]['show_in_rest']['schema']['properties'] )
		);
		$this->assertContains( Rules::META_KEY, Meta::PASSWORD_PROTECTED_META, 'Rules reveal occurrences.' );
	}

	/**
	 * A password-protected event's rules read as an empty list without the password, and in full with it.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_password_protected_meta
	 *
	 * @return void
	 */
	public function test_rest_hides_the_rule_meta_behind_a_password(): void {
		unregister_post_meta( Event::POST_TYPE, Rules::META_KEY );
		Meta::get_instance()->register( Event::POST_TYPE );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			array(
				'starts_on' => '2026-12-11',
				'rrule'     => 'FREQ=MONTHLY;BYDAY=2FR',
				'times'     => array( '20:00' ),
				'timezone'  => 'America/New_York',
				'duration'  => 120,
			)
		);
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) );

		$this->assertSame( array(), rest_do_request( $request )->get_data()['meta'][ Rules::META_KEY ] );

		$request->set_param( 'password', 'secret' );

		$rules = rest_do_request( $request )->get_data()['meta'][ Rules::META_KEY ];

		$this->assertCount( 1, $rules );
		$this->assertSame( 'FREQ=MONTHLY;BYDAY=2FR', $rules[0]['rrule'] );
	}

	/**
	 * The REST API reads every rule row, including ones with keys added later.
	 *
	 * @since TBD
	 *
	 * @covers ::register_event_date_meta
	 * @covers ::prepare_rule
	 *
	 * @return void
	 */
	public function test_rest_reads_the_rule_meta(): void {
		// Another test can leave the key unregistered, and registrations persist between tests.
		unregister_post_meta( Event::POST_TYPE, Rules::META_KEY );
		Meta::get_instance()->register( Event::POST_TYPE );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$row     = array(
			'starts_on' => '2026-12-11',
			'rrule'     => 'FREQ=MONTHLY;BYDAY=2FR',
			'times'     => array( '20:00' ),
			'timezone'  => 'America/New_York',
			'duration'  => 120,
		);

		// Raw rows, so one can carry a key the write methods would drop.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $row );
		add_post_meta( $post_id, Rules::META_KEY, array_merge( $row, array( 'later' => 9 ) ) );
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			array_merge(
				$row,
				array(
					'change_id' => 5,
					'duration'  => '90',
				)
			)
		);

		$request  = new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) );
		$response = rest_do_request( $request );
		$rules    = $response->get_data()['meta'][ Rules::META_KEY ];

		$this->assertCount( 3, $rules );
		$this->assertSame( 'FREQ=MONTHLY;BYDAY=2FR', $rules[0]['rrule'] );
		$this->assertSame( 9, $rules[1]['later'] ?? null, 'A row with a key the schema does not list still reads.' );
		$this->assertSame( '', $rules[2]['change_id'] ?? null, 'A row the rule accepts reads in canonical form.' );
		$this->assertSame( 90, $rules[2]['duration'] ?? null );
	}

	/**
	 * The venues of an event's repeat rules, which can be drafts, are only for whoever can edit the event.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_rule_venues
	 *
	 * @return void
	 */
	public function test_rest_hides_the_venues_of_rules(): void {
		// Another test can leave the key unregistered, and registrations persist between tests.
		unregister_post_meta( Event::POST_TYPE, Rules::META_KEY );
		Meta::get_instance()->register( Event::POST_TYPE );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
				'venue'     => '_secret-place',
			)
		);

		$rule = static fn(): array => rest_do_request(
			new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) )
		)->get_data()['meta'][ Rules::META_KEY ][0];

		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'venue', $rule() );
		$this->assertSame( 'FREQ=WEEKLY;BYDAY=MO', $rule()['rrule'], 'The rest of the rule stays.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '_secret-place', $rule()['venue'] );

		wp_set_current_user( 0 );

		$bare = new WP_REST_Response( array( 'id' => $post_id ) );
		$this->assertSame(
			array( 'id' => $post_id ),
			Meta::get_instance()->hide_rule_venues( $bare, get_post( $post_id ) )->get_data(),
			'A response without the meta is left alone.'
		);
	}

	/**
	 * Makes a published event with an online link.
	 *
	 * @since 0.37.3
	 *
	 * @param string $link  The online link.
	 * @param string $start When the event starts, as a date string.
	 *
	 * @return int The event's ID.
	 */
	private function make_online_event( string $link, string $start = '+1 day' ): int {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$begin    = new DateTime( $start );
		$end      = ( clone $begin )->modify( '+2 hours' );

		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => $begin->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $end->format( Event::DATETIME_FORMAT ),
			)
		);
		update_post_meta( $event_id, 'gatherpress_online_event_link', $link );

		return $event_id;
	}

	/**
	 * A block bound to the online link gets the link on the event's terms.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::guard_online_event_link_binding
	 *
	 * @return void
	 */
	public function test_guard_online_event_link_binding(): void {
		$instance = Meta::get_instance();
		$link     = 'https://example.org/meet/';
		$event_id = $this->make_online_event( $link );
		$args     = array( 'key' => 'gatherpress_online_event_link' );
		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );

		$block->context = array( 'postId' => $event_id );

		wp_set_current_user( 0 );

		$this->assertNull(
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'A logged-out viewer does not get the link.'
		);

		$user_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $user_id );

		$this->assertNull(
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'A user who is not attending does not get the link.'
		);

		( new Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->assertSame(
			$link,
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'A user who is attending gets the link.'
		);

		$past_id = $this->make_online_event( $link, '-1 day' );

		( new Rsvp( $past_id ) )->save( $user_id, 'attending' );

		$this->assertSame(
			'attending',
			( new Rsvp( $past_id ) )->get( $user_id )['status'] ?? null,
			'Failed to assert the user is attending the past event.'
		);

		$block->context = array( 'postId' => $past_id );

		$this->assertNull(
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'Nobody who is attending gets the link once the event has passed.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			$link,
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'A user who can edit the event gets the link.'
		);
	}

	/**
	 * Values the guard is not for pass through unchanged.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::guard_online_event_link_binding
	 *
	 * @return void
	 */
	public function test_guard_online_event_link_binding_leaves_other_values(): void {
		$instance = Meta::get_instance();
		$link     = 'https://example.org/meet/';
		$event_id = $this->make_online_event( $link );
		$args     = array( 'key' => 'gatherpress_online_event_link' );
		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );

		$block->context = array( 'postId' => $event_id );

		wp_set_current_user( 0 );

		$this->assertSame(
			$link,
			$instance->guard_online_event_link_binding( $link, 'core/pattern-overrides', $args, $block ),
			'Another source is left alone.'
		);
		$this->assertSame(
			'value',
			$instance->guard_online_event_link_binding(
				'value',
				'core/post-meta',
				array( 'key' => 'gatherpress_max_guest_limit' ),
				$block
			),
			'Another key is left alone.'
		);
		$this->assertSame(
			'value',
			$instance->guard_online_event_link_binding( 'value', 'core/post-meta', array(), $block ),
			'A binding without a key is left alone.'
		);
		$this->assertNull(
			$instance->guard_online_event_link_binding( null, 'core/post-meta', $args, $block ),
			'A value core withheld stays withheld.'
		);
		$this->assertNull(
			$instance->guard_online_event_link_binding( '', 'core/post-meta', $args, $block ),
			'An empty link is withheld, so the block keeps its content.'
		);

		$this->assertNull(
			$instance->guard_online_event_link_binding( array( $link ), 'core/post-meta', $args, $block ),
			'A value that is not a string is judged by the event too.'
		);
	}

	/**
	 * A block without a post gets no link, even on the event's own page.
	 *
	 * With a post ID of 0, the capability check and the event would both fall
	 * back to the global post.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::guard_online_event_link_binding
	 *
	 * @return void
	 */
	public function test_guard_online_event_link_binding_without_a_post(): void {
		$instance = Meta::get_instance();
		$link     = 'https://example.org/meet/';
		$event_id = $this->make_online_event( $link );
		$args     = array( 'key' => 'gatherpress_online_event_link' );
		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );

		$this->go_to( get_permalink( $event_id ) );
		the_post();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertNull(
			$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
			'Failed to assert a block without a post does not get the link.'
		);
	}

	/**
	 * In admin, only someone who can edit the event gets the link.
	 *
	 * The event skips its attendance check in admin, and admin-ajax requests
	 * from people without an account run there too.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::guard_online_event_link_binding
	 *
	 * @return void
	 */
	public function test_guard_online_event_link_binding_in_admin(): void {
		$instance = Meta::get_instance();
		$link     = 'https://example.org/meet/';
		$event_id = $this->make_online_event( $link );
		$args     = array( 'key' => 'gatherpress_online_event_link' );
		$block    = new WP_Block( array( 'blockName' => 'core/paragraph' ) );

		$block->context = array( 'postId' => $event_id );

		set_current_screen( 'dashboard' );

		try {
			wp_set_current_user( 0 );

			$this->assertNull(
				$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
				'Failed to assert a logged-out viewer gets no link in admin.'
			);

			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

			$this->assertSame(
				$link,
				$instance->guard_online_event_link_binding( $link, 'core/post-meta', $args, $block ),
				'Failed to assert a user who can edit the event gets the link in admin.'
			);
		} finally {
			set_current_screen( 'front' );
		}
	}

	/**
	 * A bound paragraph shows the link only to someone who is attending.
	 *
	 * GatherPress protects its meta keys, so core withholds the value today. The
	 * key is unprotected here to show the guard holds without that.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::guard_online_event_link_binding
	 *
	 * @return void
	 */
	public function test_bound_paragraph_shows_the_online_link_on_the_events_terms(): void {
		$link     = 'https://example.org/meet/';
		$event_id = $this->make_online_event( $link );
		$markup   = '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta",'
			. '"args":{"key":"gatherpress_online_event_link"}}}}} --><p>fallback</p><!-- /wp:paragraph -->';
		$render   = function () use ( $event_id, $markup ): string {
			$this->go_to( get_permalink( $event_id ) );
			the_post();

			return do_blocks( $markup );
		};

		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( $link, $render(), 'The protected key is withheld by core.' );

		// After GatherPress protects its keys at the default priority.
		add_filter(
			'is_protected_meta',
			static fn( bool $is_protected, string $key ): bool =>
				'gatherpress_online_event_link' === $key ? false : $is_protected,
			11,
			2
		);

		$html = $render();

		$this->assertStringNotContainsString( $link, $html, 'A logged-out viewer does not see the link.' );
		$this->assertStringContainsString( 'fallback', $html, 'A logged-out viewer sees the block\'s own text.' );

		$user_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $user_id );
		( new Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->assertStringContainsString( $link, $render(), 'A user who is attending sees the link.' );
	}
}
