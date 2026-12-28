<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Event_Query.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Blocks\Event_Query;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_Block;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Event_Query.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Event_Query
 */
class Test_Event_Query extends Base {

	/**
	 * Reset the per-request event-query type map between tests.
	 *
	 * The map is request-scoped singleton state in production, but the
	 * singleton persists across test methods, so clear it to keep the
	 * `query_loop_block_query_vars` tests isolated from each other.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		Utility::set_and_get_hidden_property( Event_Query::get_instance(), 'event_query_types', array() );
	}

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for Event_Query.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Event_Query::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'pre_render_block',
				'priority' => 10,
				'callback' => array( $instance, 'pre_render_block' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_register_event_date_rest_hooks' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => PHP_INT_MAX,
				'callback' => array( $instance, 'register_existing_event_date_post_types' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'aql_query_vars',
				'priority' => 10,
				'callback' => array( $instance, 'aql_query_vars' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for maybe_register_event_date_rest_hooks method.
	 *
	 * Verifies that REST filters are registered when a post type declares
	 * gatherpress-event-date support and skipped otherwise.
	 *
	 * @since 0.34.0
	 * @covers ::maybe_register_event_date_rest_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_event_date_rest_hooks(): void {
		$instance = Event_Query::get_instance();

		// Remove any existing filters first.
		remove_all_filters( sprintf( 'rest_%s_query', Event::POST_TYPE ) );
		remove_all_filters( sprintf( 'rest_%s_collection_params', Event::POST_TYPE ) );

		$instance->maybe_register_event_date_rest_hooks( Event::POST_TYPE );

		$this->assertSame(
			10,
			has_filter(
				sprintf( 'rest_%s_query', Event::POST_TYPE ),
				array( $instance, 'rest_query' )
			),
			'Failed to assert rest_query filter is registered for event post type.'
		);

		$this->assertSame(
			10,
			has_filter(
				sprintf( 'rest_%s_collection_params', Event::POST_TYPE ),
				array( $instance, 'rest_collection_params' )
			),
			'Failed to assert rest_collection_params filter is registered for event post type.'
		);

		$this->assertSame(
			10,
			has_filter(
				sprintf( 'rest_prepare_%s', Event::POST_TYPE ),
				array( $instance, 'rest_prepare_occurrence' )
			),
			'Failed to assert rest_prepare_occurrence filter is registered for event post type.'
		);
	}

	/**
	 * Coverage for rest_prepare_occurrence.
	 *
	 * @since TBD
	 * @covers ::rest_prepare_occurrence
	 *
	 * @return void
	 */
	public function test_rest_prepare_occurrence(): void {
		$instance = Event_Query::get_instance();
		$post     = get_post( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );
		$data     = static function ( WP_Post $post ) use ( $instance ): array {
			$response = new WP_REST_Response( array( 'id' => $post->ID ) );

			return (array) $instance->rest_prepare_occurrence( $response, $post )->get_data();
		};

		$this->assertArrayNotHasKey(
			'gatherpress_occurrence',
			$data( $post ),
			'Failed to assert a row without an occurrence is left as it is.'
		);

		$row    = clone $post;
		$values = array(
			'recurrence_id'      => '20261216T180000',
			'datetime_start'     => '2026-12-16 18:00:00',
			'datetime_start_gmt' => '2026-12-16 18:00:00',
			'datetime_end'       => '2026-12-16 19:00:00',
			'datetime_end_gmt'   => '2026-12-16 19:00:00',
			'timezone'           => 'UTC',
		);

		foreach ( $values as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		$this->assertSame(
			array(
				'recurrence_id' => '20261216T180000',
				'start'         => '2026-12-16 18:00:00',
				'end'           => '2026-12-16 19:00:00',
				'is_all_day'    => false,
				'timezone'      => 'UTC',
			),
			$data( $row )['gatherpress_occurrence'],
			'Failed to assert a dated row carries its occurrence.'
		);
	}

	/**
	 * A dated row whose occurrence has its own values carries them in `override`.
	 *
	 * @since TBD
	 * @covers ::rest_prepare_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::own_rest_fields
	 *
	 * @return void
	 */
	public function test_rest_prepare_occurrence_with_an_override(): void {
		$series = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Weekly Huddle',
			)
		);

		( new Event( $series ) )->rules()->replace(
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
				'ID'          => $series,
				'post_status' => 'publish',
			)
		);

		$override_id = Occurrence_Overrides::get_instance()->save( $series, '20990112T190000' );

		wp_update_post(
			array(
				'ID'         => $override_id,
				'post_title' => 'Huddle with Nilo',
			)
		);

		$row        = clone get_post( $series );
		$occurrence = ( new Event( $series ) )->occurrences()->find( '20990112T190000' );

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		$data = (array) Event_Query::get_instance()
			->rest_prepare_occurrence( new WP_REST_Response( array( 'id' => $series ) ), $row )
			->get_data();

		$this->assertSame( '20990112T190000', $data['gatherpress_occurrence']['recurrence_id'] );
		$this->assertSame(
			array( 'title' => 'Huddle with Nilo' ),
			$data['gatherpress_occurrence']['override'],
			'Failed to assert the row carries its occurrence\'s own title.'
		);
		// Only rendered for a request whose fields ask for it.
		$fields = static function ( string $fields, string $context = 'view' ) use ( $series, $row ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
			$request->set_param( '_fields', $fields );
			$request->set_param( 'context', $context );

			return (array) Event_Query::get_instance()
				->rest_prepare_occurrence( new WP_REST_Response( array( 'id' => $series ) ), $row, $request )
				->get_data();
		};

		$this->assertArrayNotHasKey(
			'override',
			$fields( 'id,gatherpress_occurrence.start' )['gatherpress_occurrence'],
			"Failed to assert a request that doesn't ask for the occurrence's values doesn't get them."
		);
		$this->assertArrayHasKey( 'override', $fields( 'id,gatherpress_occurrence' )['gatherpress_occurrence'] );
		$nested = $fields( 'gatherpress_occurrence.override.title' );

		$this->assertArrayHasKey( 'override', $nested['gatherpress_occurrence'] );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame(
			'Weekly Huddle',
			$fields( 'id,title', 'edit' )['title']['raw'] ?? null,
			"Failed to assert an edit response's own fields stay the event's without the occurrence's values."
		);
	}

	/**
	 * The REST API lists a repeating event once for each occurrence, each row with its occurrence.
	 *
	 * @since TBD
	 * @covers ::rest_query
	 * @covers ::rest_prepare_occurrence
	 *
	 * @return void
	 */
	public function test_rest_lists_each_occurrence(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$first   = new DateTimeImmutable( 'next wednesday', new DateTimeZone( 'UTC' ) );
		$dates   = array_map(
			static fn( int $week ): string => $first->modify( "+{$week} weeks" )->format( 'Y-m-d' ),
			range( 0, 3 )
		);
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $dates[0],
					'ends_on'   => $dates[3],
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '18:00' ),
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

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( 'gatherpress_event_query', 'upcoming' );
		$request->set_param( 'orderby', 'datetime' );
		$request->set_param( 'order', 'asc' );
		$request->set_param( Query::PER_OCCURRENCE_PARAM, 1 );

		$rows = wp_list_pluck( rest_do_request( $request )->get_data(), 'gatherpress_occurrence' );

		$this->assertSame(
			array_map( static fn( string $date ): string => $date . ' 18:00:00', $dates ),
			wp_list_pluck( $rows, 'start' )
		);
	}

	/**
	 * In an edit response, a row's own fields are its event's, and its occurrence's values come in `override`.
	 *
	 * @since TBD
	 * @covers ::rest_prepare_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::own_rest_fields
	 *
	 * @return void
	 */
	public function test_rest_edit_response_keeps_the_event_fields(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$first   = new DateTimeImmutable( 'next wednesday', new DateTimeZone( 'UTC' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => 'Weekly Huddle',
				'post_excerpt' => 'Every Wednesday.',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
					'ends_on'   => $first->modify( '+1 week' )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '18:00' ),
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

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $first->format( 'Ymd' ) . 'T180000' );

		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_title'   => 'Holiday Huddle',
				'post_excerpt' => 'Holiday party.',
			)
		);

		$rows = array();

		foreach ( array( 'view', 'edit' ) as $context ) {
			$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
			$request->set_param( 'context', $context );
			$request->set_param( Query::PER_OCCURRENCE_PARAM, 1 );
			$request->set_param( 'gatherpress_event_query', 'upcoming' );
			$request->set_param( 'orderby', 'datetime' );
			$request->set_param( 'order', 'asc' );

			$rows[ $context ] = rest_do_request( $request )->get_data()[0];
		}

		$this->assertSame(
			'Holiday Huddle',
			$rows['view']['title']['rendered'],
			'Failed to assert a view response shows the occurrence\'s own title.'
		);
		$this->assertSame(
			'Weekly Huddle',
			$rows['edit']['title']['rendered'],
			'Failed to assert an edit response keeps the event\'s own title.'
		);
		$this->assertSame(
			"<p>Every Wednesday.</p>\n",
			$rows['edit']['excerpt']['rendered'],
			'Failed to assert an edit response keeps the event\'s own excerpt.'
		);
		$this->assertSame(
			array(
				'title'   => 'Holiday Huddle',
				'excerpt' => 'Holiday party.',
			),
			$rows['edit']['gatherpress_occurrence']['override'],
			'Failed to assert the occurrence\'s own values still come in its override.'
		);
	}

	/**
	 * Through the REST route, an occurrence's edit-only meta is given only to an edit request.
	 *
	 * @since TBD
	 * @covers ::rest_prepare_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_meta
	 *
	 * @return void
	 */
	public function test_rest_override_keeps_edit_only_meta_to_edit_requests(): void {
		$first   = new DateTimeImmutable( 'next wednesday', new DateTimeZone( 'UTC' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
					'ends_on'   => $first->modify( '+1 week' )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '18:00' ),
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
		register_post_meta(
			Event::POST_TYPE,
			'meetup_secret',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => array( 'schema' => array( 'context' => array( 'edit' ) ) ),
			)
		);

		$date        = $first->format( 'Ymd' ) . 'T180000';
		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $date );

		$this->assertIsInt( $override_id );
		update_post_meta( $override_id, 'meetup_secret', 'Door code 1234.' );

		$meta = static function ( string $context ) use ( $date ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
			$request->set_param( 'context', $context );
			$request->set_param( 'gatherpress_event_query', 'upcoming' );
			$request->set_param( Query::PER_OCCURRENCE_PARAM, 1 );

			$rows = array_column(
				wp_list_pluck( rest_do_request( $request )->get_data(), 'gatherpress_occurrence' ),
				null,
				'recurrence_id'
			);

			return $rows[ $date ]['override']['meta'] ?? array();
		};

		wp_set_current_user( 0 );
		$public = $meta( 'view' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$edit = $meta( 'edit' );

		unregister_post_meta( Event::POST_TYPE, 'meetup_secret' );

		$this->assertArrayNotHasKey( 'meetup_secret', $public, 'Failed to assert a public view request hides it.' );
		$this->assertSame( 'Door code 1234.', $edit['meetup_secret'] ?? null, 'Given to an edit request.' );
	}

	/**
	 * Through the REST route, an occurrence's own values hide what its event's response hides.
	 *
	 * @since TBD
	 * @covers ::rest_prepare_occurrence
	 *
	 * @return void
	 */
	public function test_rest_override_hides_what_the_event_hides(): void {
		$first   = new DateTimeImmutable( 'next wednesday', new DateTimeZone( 'UTC' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$hall    = $this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Secret Hall',
				'post_name'   => 'secret-hall',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
					'ends_on'   => $first->modify( '+1 week' )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '18:00' ),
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
		Occurrence_Overrides::get_instance()->register_taxonomies();

		$date        = $first->format( 'Ymd' ) . 'T180000';
		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $date );
		$topic       = wp_insert_term( 'Jazz', Topic::TAXONOMY );

		$this->assertIsInt( $override_id );
		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_title'   => 'Huddle with Nilo',
				'post_excerpt' => 'Room 4.',
			)
		);
		wp_set_object_terms( $override_id, '_secret-hall', Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( $topic['term_id'] ), Topic::TAXONOMY );

		$override = static function ( string $password = '' ) use ( $date ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
			$request->set_param( 'gatherpress_event_query', 'upcoming' );
			$request->set_param( Query::PER_OCCURRENCE_PARAM, 1 );

			if ( '' !== $password ) {
				$request->set_param( 'password', $password );
			}

			$rows = array_column(
				wp_list_pluck( rest_do_request( $request )->get_data(), 'gatherpress_occurrence' ),
				null,
				'recurrence_id'
			);

			return $rows[ $date ]['override'] ?? array();
		};

		wp_set_current_user( 0 );
		$public = $override();

		wp_update_post(
			array(
				'ID'            => $hall,
				'post_password' => 'venue-secret',
			)
		);
		$venue_locked = $override();

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'venue-secret' );

		try {
			$venue_unlocked = $override();
		} finally {
			unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );
		}

		wp_update_post(
			array(
				'ID'            => $hall,
				'post_password' => '',
			)
		);
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);
		$event_locked = $override();
		$unlocked     = $override( 'secret' );

		$this->assertSame( 'Huddle with Nilo', $public['title'] );
		$this->assertSame( 'Room 4.', $public['excerpt'] );
		$this->assertArrayHasKey( Venue::TAXONOMY, $public['terms'] );
		$this->assertArrayNotHasKey(
			Venue::TAXONOMY,
			$venue_locked['terms'],
			"The occurrence's own venue's password hides it."
		);
		$this->assertSame( array( $topic['term_id'] ), $venue_locked['terms'][ Topic::TAXONOMY ], 'Other terms stay.' );
		$this->assertSame(
			$public['terms'][ Venue::TAXONOMY ],
			$venue_unlocked['terms'][ Venue::TAXONOMY ],
			"The venue's password unlocks it."
		);
		$this->assertArrayNotHasKey( 'title', $event_locked, "The event's password hides the title." );
		$this->assertSame( 'Huddle with Nilo', $unlocked['title'], 'The password unlocks the title.' );
		$this->assertArrayNotHasKey( 'excerpt', $event_locked, "The event's password hides the excerpt." );
		$this->assertSame( 'Room 4.', $unlocked['excerpt'], 'The password unlocks it.' );
	}

	/**
	 * Lists each occurrence when the request asks to.
	 *
	 * @since TBD
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_passes_occurrences(): void {
		$instance = Event_Query::get_instance();
		$request  = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$args     = array( 'post_type' => Event::POST_TYPE );

		$this->assertArrayNotHasKey(
			Query::PER_OCCURRENCE_PARAM,
			$instance->rest_query( $args, $request ),
			'Failed to assert nothing is added when the request does not say.'
		);

		$request->set_param( Query::PER_OCCURRENCE_PARAM, 1 );

		$this->assertTrue( $instance->rest_query( $args, $request )[ Query::PER_OCCURRENCE_PARAM ] );

		$request->set_param( Query::PER_OCCURRENCE_PARAM, 0 );

		$this->assertFalse( $instance->rest_query( $args, $request )[ Query::PER_OCCURRENCE_PARAM ] );
	}

	/**
	 * Bails when the post type does not declare event-date support.
	 *
	 * @since 0.34.0
	 * @covers ::maybe_register_event_date_rest_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_event_date_rest_hooks_skips_unsupported_post_type(): void {
		$instance = Event_Query::get_instance();

		$instance->maybe_register_event_date_rest_hooks( 'post' );

		$this->assertFalse(
			has_filter( 'rest_post_query', array( $instance, 'rest_query' ) ),
			'Failed to assert that no REST filters are registered for a post type without event-date support.'
		);
	}

	/**
	 * Sweep registers REST filters for every event-supporting post type
	 * already in the registry.
	 *
	 * Reproduces #1608: post types registered by other plugins before
	 * `Event_Query` boots (e.g. `gatherpress-productions`) miss the
	 * `registered_post_type` listener, so without this sweep their REST
	 * endpoints lack `orderby=datetime`, `gatherpress_event_query`, and
	 * `include_unfinished` and the editor 400s when the Query Loop block
	 * tries to fetch them.
	 *
	 * @since 0.34.0
	 * @covers ::register_existing_event_date_post_types
	 *
	 * @return void
	 */
	public function test_register_existing_event_date_post_types_sweeps_registry(): void {
		$instance  = Event_Query::get_instance();
		$post_type = 'shindig';

		register_post_type(
			$post_type,
			array(
				'label'    => 'Test Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// Strip any filters so we observe the sweep installing them, not
		// a pre-existing registration from the `registered_post_type`
		// listener that fired during `register_post_type()`.
		remove_all_filters( sprintf( 'rest_%s_query', $post_type ) );
		remove_all_filters( sprintf( 'rest_%s_collection_params', $post_type ) );

		try {
			$instance->register_existing_event_date_post_types();

			$this->assertSame(
				10,
				has_filter(
					sprintf( 'rest_%s_query', $post_type ),
					array( $instance, 'rest_query' )
				),
				'Sweep should install rest_query filter for every event-supporting post type.'
			);
			$this->assertSame(
				10,
				has_filter(
					sprintf( 'rest_%s_collection_params', $post_type ),
					array( $instance, 'rest_collection_params' )
				),
				'Sweep should install rest_collection_params filter for every event-supporting post type.'
			);
		} finally {
			unregister_post_type( $post_type );
		}
	}

	/**
	 * Test that array_filter preserves integer 0 values in REST API.
	 *
	 * This test specifically prevents regression of the array_filter bug that
	 * removed integer 0 values from filtered query args.
	 *
	 * @since 0.33.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_preserves_zero_values(): void {
		$instance = Event_Query::get_instance();

		// Create mock WP_REST_Request.
		$request = $this->createMock( WP_REST_Request::class );

		// Event post type reads seven event-only params plus the two
		// shadow-source context params, which the REST branch forwards for
		// event post types too (the editor preview needs them there).
		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', 'past' ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', 0 ), // Integer 0 - the critical test case.
			array( 'gatherpress_event_per_occurrence', 0 ), // An explicit off, as the editor sends it.
			array( 'orderby', 'datetime' ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query' => 'past',
					'include_unfinished'      => 0,
					'orderby'                 => 'datetime',
				)
			);

		// Mock the apply_filters call.
		add_filter(
			'gatherpress_query_loop_vars',
			function ( $custom_args ) {
				// Ensure the integer 0 value is preserved through the filter.
				$this->assertArrayHasKey( 'include_unfinished', $custom_args );
				$this->assertSame( 0, $custom_args['include_unfinished'] );
				return $custom_args;
			},
			10,
			1
		);

		$initial_args = array(
			'post_type'      => Event::POST_TYPE,
			'posts_per_page' => 10,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertFalse( $result['gatherpress_event_per_occurrence'], 'An explicit 0 turns each occurrence off.' );

		// Verify that integer 0 value survives array_filter and is in final result.
		$this->assertArrayHasKey( 'include_unfinished', $result );
		$this->assertSame( 0, $result['include_unfinished'] );

		// Verify other expected values.
		$this->assertSame( 'past', $result['gatherpress_event_query'] );
		$this->assertSame( 'datetime', $result['orderby'] );

		// Clean up filter.
		remove_all_filters( 'gatherpress_query_loop_vars' );
	}

	/**
	 * Collection params for an event-date post type include the event-only
	 * params and exclude the shadow-source-only activity params.
	 *
	 * @since 0.33.0
	 * @covers ::rest_collection_params
	 *
	 * @return void
	 */
	public function test_rest_collection_params_includes_gatherpress_parameters(): void {
		$instance = Event_Query::get_instance();

		$base_params = array(
			'orderby' => array(
				'enum' => array( 'date', 'title' ),
			),
		);

		$result = $instance->rest_collection_params( $base_params );

		// Verify include_unfinished parameter is registered.
		$this->assertArrayHasKey( 'include_unfinished', $result );
		$this->assertSame( 'integer', $result['include_unfinished']['type'] );
		$this->assertSame( array( 0, 1 ), $result['include_unfinished']['enum'] );
		$this->assertSame( 'integer', $result['gatherpress_event_per_occurrence']['type'] );
		$this->assertSame( array( 0, 1 ), $result['gatherpress_event_per_occurrence']['enum'] );

		// The calendar's list of occurrence rows has this name, so the flag must not.
		$this->assertArrayNotHasKey( 'gatherpress_occurrences', $result );

		// Verify gatherpress_event_query parameter is registered.
		$this->assertArrayHasKey( 'gatherpress_event_query', $result );
		$this->assertSame( 'string', $result['gatherpress_event_query']['type'] );
		$this->assertSame( array( 'upcoming', 'past', 'all' ), $result['gatherpress_event_query']['enum'] );

		// Verify exclude_current parameter is registered.
		$this->assertArrayHasKey( 'exclude_current', $result );
		$this->assertSame( 'integer', $result['exclude_current']['type'] );

		// Shadow-source activity params must not leak into an event schema
		// because the matching REST query would 400 on them.
		$this->assertArrayNotHasKey( 'gatherpress_has_events_filter', $result );
		$this->assertArrayNotHasKey( 'gatherpress_upcoming_events_only', $result );

		// Verify original orderby enum is preserved and extended.
		$this->assertContains( 'date', $result['orderby']['enum'] );
		$this->assertContains( 'title', $result['orderby']['enum'] );
		$this->assertContains( 'rand', $result['orderby']['enum'] );
		$this->assertContains( 'datetime', $result['orderby']['enum'] );

		// Regression for #1753: the post-ID params must coerce a non-numeric
		// value to 0 rather than rejecting it. Inside a block template the
		// editor preview sends the template identifier (e.g.
		// "twentytwentyfive//single-gatherpress_event") for these, and a strict
		// integer rejection 400s the request and leaves the Query Loop spinning.
		$template_id = 'twentytwentyfive//single-gatherpress_event';
		foreach ( array( 'exclude_current', 'gatherpress_shadow_source_post_id' ) as $param ) {
			$this->assertSame(
				'absint',
				$result[ $param ]['sanitize_callback'],
				sprintf( '%s should sanitize to a non-negative int.', $param )
			);
			$this->assertTrue(
				call_user_func( $result[ $param ]['validate_callback'], $template_id ),
				sprintf( '%s should accept a non-numeric template identifier (no 400).', $param )
			);
			$this->assertSame(
				0,
				call_user_func( $result[ $param ]['sanitize_callback'], $template_id ),
				sprintf( '%s should coerce a non-numeric template identifier to 0 (no context).', $param )
			);
		}
	}

	/**
	 * Test pre_render_block returns null for non-event-query blocks.
	 *
	 * @since 0.33.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_non_event_query(): void {
		$instance = Event_Query::get_instance();

		$parsed_block = array(
			'attrs' => array(
				'namespace' => 'some-other-block',
			),
		);

		$result = $instance->pre_render_block( null, $parsed_block );

		$this->assertNull( $result, 'Should return null for non-event-query blocks.' );
	}

	/**
	 * Test pre_render_block returns null for blocks without namespace.
	 *
	 * @since 0.33.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_no_namespace(): void {
		$instance = Event_Query::get_instance();

		$parsed_block = array(
			'attrs' => array(),
		);

		$result = $instance->pre_render_block( null, $parsed_block );

		$this->assertNull( $result, 'Should return null for blocks without namespace.' );
	}

	/**
	 * Test pre_render_block with inherit query modifies global wp_query.
	 *
	 * @since 0.33.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_with_inherit_query(): void {
		global $wp_query;

		$instance = Event_Query::get_instance();

		// Store original wp_query.
		$original_query = $wp_query;

		$parsed_block = array(
			'attrs' => array(
				'namespace' => Event_Query::BLOCK_NAME,
				'query'     => array(
					'inherit' => true,
					'perPage' => 5,
					'order'   => 'DESC',
					'orderBy' => 'date',
				),
			),
		);

		$result = $instance->pre_render_block( null, $parsed_block );

		// Should return null.
		$this->assertNull( $result );

		// Verify wp_query was modified.
		$this->assertNotSame( $original_query, $wp_query, 'Global wp_query should be modified.' );
		$this->assertSame( 5, $wp_query->query_vars['posts_per_page'] );
		$this->assertSame( 'DESC', $wp_query->query_vars['order'] );
		$this->assertSame( 'date', $wp_query->query_vars['orderby'] );

		// Restore original wp_query.
		$wp_query = $original_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Test pre_render_block keeps the main query's values a block leaves out.
	 *
	 * An inherited event query saved without `perPage`, `order` or `orderBy`
	 * (hand-written template markup, say) used to warn on the missing keys
	 * and pass null for them.
	 *
	 * @since 0.37.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_with_inherit_query_keeps_omitted_vars(): void {
		global $wp_query;

		$instance       = Event_Query::get_instance();
		$original_query = $wp_query;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_query = new WP_Query(
			array(
				'posts_per_page' => 7,
				'order'          => 'ASC',
				'orderby'        => 'title',
			)
		);

		$parsed_block = array(
			'attrs' => array(
				'namespace' => Event_Query::BLOCK_NAME,
				'query'     => array(
					'inherit' => true,
				),
			),
		);

		$this->assertNull( $instance->pre_render_block( null, $parsed_block ) );
		$this->assertSame( 7, $wp_query->query_vars['posts_per_page'] );
		$this->assertSame( 'ASC', $wp_query->query_vars['order'] );
		$this->assertSame( 'title', $wp_query->query_vars['orderby'] );

		// Restore original wp_query.
		$wp_query = $original_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Test pre_render_block without inherit query adds filter.
	 *
	 * @since 0.33.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_without_inherit_query(): void {
		$instance = Event_Query::get_instance();

		// Remove existing filter first to get clean state.
		remove_all_filters( 'query_loop_block_query_vars' );

		$parsed_block = array(
			'attrs' => array(
				'namespace' => Event_Query::BLOCK_NAME,
				'query'     => array(
					'inherit' => false,
					'perPage' => 10,
				),
			),
		);

		$result = $instance->pre_render_block( null, $parsed_block );

		// Should return null.
		$this->assertNull( $result );

		// Verify filter was added.
		$this->assertTrue(
			has_filter( 'query_loop_block_query_vars', array( $instance, 'query_loop_block_query_vars' ) ) !== false,
			'Filter should be added when inherit is false.'
		);

		// Clean up.
		remove_filter( 'query_loop_block_query_vars', array( $instance, 'query_loop_block_query_vars' ) );
	}

	/**
	 * Test query_loop_block_query_vars returns unchanged query for non-array block query.
	 *
	 * @since 0.33.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_non_array_context(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => 'not-an-array',
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( $query, $result, 'Should return unchanged query for non-array context.' );
	}

	/**
	 * Test query_loop_block_query_vars returns unchanged query without gatherpress_event_query.
	 *
	 * @since 0.33.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_no_event_query(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'perPage' => 5,
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( $query, $result, 'Should return unchanged query without gatherpress_event_query.' );
	}

	/**
	 * Test pre_render_block records the default 'upcoming' type for a block
	 * whose saved query omits gatherpress_event_query.
	 *
	 * Regression coverage for #1806: such a block rendered every event on the
	 * front end because no event type reached the query. The recorded default
	 * is what lets the front-end filter scope it to upcoming events.
	 *
	 * @since 0.34.0
	 * @covers ::pre_render_block
	 *
	 * @return void
	 */
	public function test_pre_render_block_records_default_event_query_type(): void {
		$instance = Event_Query::get_instance();

		remove_all_filters( 'query_loop_block_query_vars' );

		$parsed_block = array(
			'attrs' => array(
				'namespace' => Event_Query::BLOCK_NAME,
				'queryId'   => 6,
				'query'     => array(
					'inherit'  => false,
					'postType' => Event::POST_TYPE,
					'order'    => 'desc',
					'orderBy'  => 'date',
				),
			),
		);

		$instance->pre_render_block( null, $parsed_block );

		$types = Utility::get_hidden_property( $instance, 'event_query_types' );

		$this->assertSame(
			'upcoming',
			$types[6] ?? null,
			'A block whose saved query omits gatherpress_event_query should default to upcoming.'
		);

		remove_filter( 'query_loop_block_query_vars', array( $instance, 'query_loop_block_query_vars' ) );
	}

	/**
	 * Test query_loop_block_query_vars applies the recorded 'upcoming' default
	 * when the block context omits gatherpress_event_query.
	 *
	 * Mirrors the #1806 front-end path: pre_render_block records the default
	 * keyed by queryId, then the descendant post-template context (which lacks
	 * gatherpress_event_query) resolves to that default instead of leaving the
	 * query unfiltered.
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_applies_registered_default(): void {
		$instance = Event_Query::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'event_query_types', array( 6 => 'upcoming' ) );

		$query = array( 'posts_per_page' => 5 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'queryId' => 6,
			'query'   => array(
				'postType' => Event::POST_TYPE,
				'order'    => 'desc',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame(
			'upcoming',
			$result['gatherpress_event_query'],
			'A registered query without an explicit type should default to upcoming.'
		);
		$this->assertSame( Event::POST_TYPE, $result['post_type'] );
	}

	/**
	 * Test query_loop_block_query_vars leaves an unregistered sibling query
	 * untouched.
	 *
	 * A plain Query Loop rendered after an event-query block can hit this
	 * still-attached filter. Without a recorded type and without an explicit
	 * gatherpress_event_query, its query must pass through unmodified so it is
	 * not accidentally turned into an event query (#1806).
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_skips_unregistered_query(): void {
		$instance = Event_Query::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'event_query_types', array( 6 => 'upcoming' ) );

		$query = array( 'posts_per_page' => 5 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'queryId' => 99,
			'query'   => array(
				'postType' => 'post',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame(
			$query,
			$result,
			'A sibling query with a different queryId and no explicit type should be untouched.'
		);
	}

	/**
	 * Test query_loop_block_query_vars builds proper query args.
	 *
	 * @since 0.33.0
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_with_event_query(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'exclude_current'         => 123,
				'include_unfinished'      => 1,
				'orderBy'                 => 'datetime',
				'order'                   => 'asc',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertContains( Event::POST_TYPE, $result['post_type'] );
		$this->assertSame( 'upcoming', $result['gatherpress_event_query'] );
		$this->assertContains( 123, $result['post__not_in'] );
		$this->assertSame( 1, $result['include_unfinished'] );
		$this->assertSame( array( 'datetime' ), $result['orderby'] );
		$this->assertSame( 'ASC', $result['order'] );
		$this->assertArrayNotHasKey(
			'gatherpress_event_per_occurrence',
			$result,
			'Unset, so the list shows each occurrence where it does by default.'
		);

		$block->context['query']['gatherpress_event_per_occurrence'] = 0;

		$this->assertFalse(
			$instance->query_loop_block_query_vars( $query, $block )['gatherpress_event_per_occurrence'],
			'Each event once, when the block shows repeating events once.'
		);
	}

	/**
	 * An event loop's args carry the show-once setting only when the block has it.
	 *
	 * @since TBD
	 * @covers ::get_event_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_event_loop_query_args_show_once(): void {
		$args = static fn( array $block_query ): array => Utility::invoke_hidden_method(
			Event_Query::get_instance(),
			'get_event_loop_query_args',
			array( $block_query, '', 'upcoming' )
		);

		$this->assertArrayNotHasKey(
			Query::PER_OCCURRENCE_PARAM,
			$args( array() ),
			'Unset, so the list shows each occurrence where it does by default.'
		);
		$this->assertFalse(
			$args( array( Query::PER_OCCURRENCE_PARAM => 0 ) )[ Query::PER_OCCURRENCE_PARAM ],
			'Each event once, when the block shows repeating events once.'
		);
		$this->assertTrue( $args( array( Query::PER_OCCURRENCE_PARAM => 1 ) )[ Query::PER_OCCURRENCE_PARAM ] );
	}

	/**
	 * The block's selected `postType` is honored as the `post_type` query
	 * arg when present. Without this, a Query Loop pinned to a specific
	 * event-supporting post type (e.g. `production`) would leak posts
	 * from every event-supporting post type on the site (#1609).
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_honors_block_post_type(): void {
		$instance  = Event_Query::get_instance();
		$post_type = 'production';
		$block     = $this->createMock( WP_Block::class );

		register_post_type(
			$post_type,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		try {
			$block->context = array(
				'query' => array(
					'gatherpress_event_query' => 'upcoming',
					'postType'                => 'production',
				),
			);

			$result = $instance->query_loop_block_query_vars( array(), $block );

			$this->assertSame(
				$post_type,
				$result['post_type'],
				'Should pass the block-selected post type through verbatim, not the union of every type.'
			);
		} finally {
			unregister_post_type( $post_type );
		}
	}

	/**
	 * Test query_loop_block_query_vars with DESC order.
	 *
	 * @since 0.33.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_desc_order(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'past',
				'orderBy'                 => 'date',
				'order'                   => 'desc',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( 'DESC', $result['order'] );
	}

	/**
	 * Test query_loop_block_query_vars without exclude_current.
	 *
	 * @since 0.33.0
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_no_exclusions(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'orderBy'                 => 'datetime',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertArrayNotHasKey( 'post__not_in', $result, 'Should not have post__not_in when no exclusions.' );
	}

	/**
	 * Inside a block template `exclude_current` holds the template identifier
	 * (non-numeric), which casts to 0. On a singular event the "current" post
	 * is the queried object, so it must be excluded by the queried event id
	 * rather than the unusable template slug (#1753).
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_get_exclude_ids_resolves_current_event_in_template_context(): void {
		$instance = Event_Query::get_instance();

		$event_id = $this->factory->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);
		$this->go_to( get_permalink( $event_id ) );

		$block          = $this->createMock( WP_Block::class );
		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'exclude_current'         => 'twentytwentyfive//single-gatherpress_event',
			),
		);

		$result = $instance->query_loop_block_query_vars( array(), $block );

		$this->assertContains(
			$event_id,
			$result['post__not_in'],
			'A non-numeric template identifier should resolve to the queried event id on a singular page.'
		);
		$this->assertNotContains(
			'twentytwentyfive//single-gatherpress_event',
			$result['post__not_in'],
			'The raw template identifier must not be pushed into post__not_in.'
		);

		wp_delete_post( $event_id, true );
	}

	/**
	 * An event's page excludes that event, whichever event the block was copied from.
	 *
	 * @since TBD
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_get_exclude_ids_excludes_the_viewed_event_in_a_copied_block(): void {
		$original_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$copy_id     = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page_id     = $this->factory->post->create( array( 'post_type' => 'page' ) );

		$block          = $this->createMock( WP_Block::class );
		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'exclude_current'         => $original_id,
			),
		);

		$this->go_to( get_permalink( $copy_id ) );
		$result = Event_Query::get_instance()->query_loop_block_query_vars( array(), $block );
		$this->assertSame( array( $copy_id ), $result['post__not_in'], 'The copy leaves out itself.' );

		$this->go_to( get_permalink( $page_id ) );
		$result = Event_Query::get_instance()->query_loop_block_query_vars( array(), $block );
		$this->assertSame(
			array( $original_id ),
			$result['post__not_in'],
			'A page that is not an event keeps the saved event.'
		);
	}

	/**
	 * A baked template identifier in `exclude_current` is dropped (not
	 * excluded) when there is no singular post to resolve it against — e.g. an
	 * archive or the REST editor preview. This keeps the editor best-effort
	 * unfiltered rather than excluding a bogus id (#1753).
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_get_exclude_ids_drops_template_identifier_without_singular(): void {
		$instance = Event_Query::get_instance();

		$this->go_to( '/' );

		$block          = $this->createMock( WP_Block::class );
		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'exclude_current'         => 'twentytwentyfive//single-gatherpress_event',
			),
		);

		$result = $instance->query_loop_block_query_vars( array(), $block );

		$this->assertArrayNotHasKey(
			'post__not_in',
			$result,
			'A non-numeric template identifier with no singular context should not produce an exclusion.'
		);
	}

	/**
	 * On the page of one date of a repeating event, "Exclude Current Event" hides all of that event's dates (#3238).
	 *
	 * Every date of a repeating event is listed under the event's own post ID,
	 * so excluding the event leaves none of them in the list, while other
	 * events stay.
	 *
	 * @since TBD
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_get_exclude_ids_excludes_every_date_of_a_repeating_event(): void {
		$first  = new DateTimeImmutable( 'next tuesday', new DateTimeZone( 'UTC' ) );
		$series = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Book club',
			)
		);

		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
					'ends_on'   => $first->modify( '+3 weeks' )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=TU',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'publish',
			)
		);

		$other = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $other ) )->save_datetimes(
			array(
				'datetime_start' => $first->modify( '+1 day' )->format( 'Y-m-d 18:00:00' ),
				'datetime_end'   => $first->modify( '+1 day' )->format( 'Y-m-d 20:00:00' ),
				'timezone'       => 'UTC',
			)
		);

		$block          = $this->createMock( WP_Block::class );
		$block->context = array(
			'query' => array(
				'gatherpress_event_query'          => 'upcoming',
				'gatherpress_event_per_occurrence' => 1,
			),
		);
		$listed         = static fn(): array => array_map(
			'intval',
			wp_list_pluck(
				( new WP_Query( Event_Query::get_instance()->query_loop_block_query_vars( array(), $block ) ) )->posts,
				'ID'
			)
		);

		// The page of the second date, so the first and the later ones are other dates of the same event.
		$this->go_to(
			add_query_arg(
				Occurrence_Pages::QUERY_VAR,
				$first->modify( '+1 week' )->format( 'Ymd\THis' ),
				get_permalink( $series )
			)
		);
		Occurrence_Pages::get_instance()->resolve();

		$this->assertSame(
			$series,
			get_queried_object_id(),
			'Failed to assert the page is one of the event\'s dates.'
		);
		$this->assertCount(
			4,
			array_keys( $listed(), $series, true ),
			'Failed to assert the list has each date of the event without the toggle.'
		);

		$block->context['query']['exclude_current'] = $series;

		$this->assertSame(
			array( $series ),
			Event_Query::get_instance()->query_loop_block_query_vars( array(), $block )['post__not_in'],
			'Failed to assert the event itself is excluded, not one of its dates.'
		);
		$this->assertSame(
			array( $other ),
			$listed(),
			'Failed to assert none of the event\'s dates are listed, and the other event still is.'
		);
	}

	/**
	 * Test rest_query with exclude_current parameter.
	 *
	 * @since 0.33.0
	 * @covers ::rest_query
	 * @covers ::get_exclude_ids
	 *
	 * @return void
	 */
	public function test_rest_query_with_exclude_current(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', 'upcoming' ),
			array( 'exclude_current', 456 ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', 'datetime' ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query' => 'upcoming',
					'exclude_current'         => 456,
					'orderby'                 => 'datetime',
				)
			);

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertContains( 456, $result['post__not_in'] );
		$this->assertSame( 'upcoming', $result['gatherpress_event_query'] );
	}

	/**
	 * Test rest_query without exclude_current parameter.
	 *
	 * @since 0.33.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_without_exclude_current(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', 'past' ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', 1 ),
			array( 'gatherpress_event_per_occurrence', 1 ),
			array( 'orderby', 'date' ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query' => 'past',
					'include_unfinished'      => 1,
					'orderby'                 => 'date',
				)
			);

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertArrayNotHasKey(
			'post__not_in',
			$result,
			'Should not have post__not_in when exclude_current is null.'
		);
		$this->assertSame( 1, $result['include_unfinished'] );
		$this->assertTrue(
			$result['gatherpress_event_per_occurrence'],
			'The preview lists each occurrence when the block asks.'
		);
	}

	/**
	 * Test rest_query filters out null and empty values.
	 *
	 * @since 0.33.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_filters_null_values(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', null ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', null ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn( array() );

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		// Should only contain initial args since all params are null.
		$this->assertSame( Event::POST_TYPE, $result['post_type'] );
		$this->assertArrayNotHasKey( 'gatherpress_event_query', $result );
		$this->assertArrayNotHasKey( 'include_unfinished', $result );
		$this->assertArrayNotHasKey(
			'gatherpress_event_per_occurrence',
			$result,
			'Unset, the REST default of once each.'
		);
		$this->assertArrayNotHasKey( 'orderby', $result );
	}

	/**
	 * Test aql_query_vars returns unchanged query for non-event post types.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_non_event_post_type(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array( 'postType' => 'post' );

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertSame( $query_args, $result, 'Should return unchanged query for non-event post types.' );
	}

	/**
	 * Test aql_query_vars returns unchanged query when postType is missing.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_missing_post_type(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array();

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertSame( $query_args, $result, 'Should return unchanged query when postType is missing.' );
	}

	/**
	 * Test aql_query_vars passes through all GatherPress event params.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_with_all_params(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array(
			'postType'                => 'gatherpress_event',
			'gatherpress_event_query' => 'upcoming',
			'include_unfinished'      => 1,
			'orderBy'                 => 'datetime',
			'order'                   => 'asc',
		);

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertSame( 'upcoming', $result['gatherpress_event_query'], 'Should pass through event query type.' );
		$this->assertSame( 1, $result['include_unfinished'], 'Should pass through include_unfinished.' );
		$this->assertArrayNotHasKey(
			'gatherpress_event_per_occurrence',
			$result,
			'Each occurrence by default, so left unset.'
		);
		$this->assertSame( array( 'datetime' ), $result['orderby'], 'Should pass through orderBy as array.' );
		$this->assertSame( 'ASC', $result['order'], 'Should uppercase the order direction.' );
		$this->assertSame( 10, $result['posts_per_page'], 'Should preserve original query args.' );
	}

	/**
	 * Test aql_query_vars with past events and descending order.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_past_events(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 5 );
		$block_query = array(
			'postType'                         => 'gatherpress_event',
			'gatherpress_event_query'          => 'past',
			'include_unfinished'               => 0,
			'gatherpress_event_per_occurrence' => 0,
			'orderBy'                          => 'datetime',
			'order'                            => 'desc',
		);

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertFalse( $result['gatherpress_event_per_occurrence'], 'Should pass through the show-once choice.' );

		$this->assertSame( 'past', $result['gatherpress_event_query'], 'Should pass through past event query type.' );
		$this->assertSame( 0, $result['include_unfinished'], 'Should preserve integer 0 value.' );
		$this->assertSame( 'DESC', $result['order'], 'Should uppercase DESC.' );
	}

	/**
	 * Test aql_query_vars with minimal params only passes set values.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_minimal_params(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array(
			'postType' => 'gatherpress_event',
		);

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertArrayNotHasKey( 'gatherpress_event_query', $result, 'Should not set empty event query type.' );
		$this->assertArrayNotHasKey( 'include_unfinished', $result, 'Should not set unset include_unfinished.' );
		$this->assertArrayNotHasKey( 'orderby', $result, 'Should not set empty orderBy.' );
		$this->assertArrayNotHasKey( 'order', $result, 'Should not set empty order.' );
	}

	/**
	 * Test aql_query_vars with inherited query parameter.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_inherited(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array(
			'postType'                => 'gatherpress_event',
			'gatherpress_event_query' => 'upcoming',
		);

		// The $inherited parameter is accepted but not used.
		$result = $instance->aql_query_vars( $query_args, $block_query, true );

		$this->assertSame( 'upcoming', $result['gatherpress_event_query'], 'Should work with inherited flag true.' );
	}

	/**
	 * Test rest_query filters out empty string values.
	 *
	 * @since 0.33.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_filters_empty_strings(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', '' ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', '' ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn( array() );

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		// Empty strings should be filtered out.
		$this->assertArrayNotHasKey( 'gatherpress_event_query', $result );
		$this->assertArrayNotHasKey( 'orderby', $result );
	}

	/**
	 * Test query_loop_block_query_vars passes shadow_filter through to query args.
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_with_shadow_filter(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'upcoming',
				'postType'                => Event::POST_TYPE,
				'shadow_filter'           => 1,
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( 1, $result['shadow_filter'], 'Should pass shadow_filter through to query args.' );
	}

	/**
	 * Test rest_query passes shadow_filter through to custom args.
	 *
	 * @since 0.34.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_with_shadow_filter(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', 'upcoming' ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', null ),
			array( 'shadow_filter', 1 ),
			array( 'gatherpress_shadow_source_post_id', null ),
			array( 'gatherpress_shadow_source_post_type', null ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query' => 'upcoming',
					'shadow_filter'           => 1,
				)
			);

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertSame( 1, $result['shadow_filter'], 'Should pass shadow_filter through to custom args.' );
	}

	/**
	 * Forwards the shadow-source context params on an event post-type query.
	 *
	 * An event listing with the contextual shadow filter on needs the context
	 * post in REST, where `is_singular()` is false and the query would
	 * otherwise stay unscoped. `rest_collection_params()` declares both
	 * context params for event post types.
	 *
	 * @since 0.37.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_forwards_shadow_context_on_event_query(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', 'upcoming' ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', null ),
			array( 'shadow_filter', 1 ),
			array( 'gatherpress_shadow_source_post_id', 42 ),
			array( 'gatherpress_shadow_source_post_type', 'production' ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query'             => 'upcoming',
					'shadow_filter'                       => 1,
					'gatherpress_shadow_source_post_id'   => 42,
					'gatherpress_shadow_source_post_type' => 'production',
				)
			);

		$initial_args = array(
			'post_type' => Event::POST_TYPE,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertSame(
			42,
			$result['gatherpress_shadow_source_post_id'],
			'Should forward the shadow-source post id on an event query.'
		);
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should forward the shadow-source post type on an event query.'
		);
	}

	/**
	 * Test query_loop_block_query_vars passes shadow-source context attrs through to query args.
	 *
	 * Covers the editor-preview parity path — when the block's contextual toggle is on
	 * the editor writes the current post id + post type into the block's query attribute
	 * and we thread them onto the WP_Query so `Shadow_Source::resolve_post_from_query_context()`
	 * can scope by them.
	 *
	 * @since 0.34.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_with_shadow_source_context(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query'             => 'upcoming',
				'postType'                            => 'gatherpress_venue',
				'shadow_filter'                       => 1,
				'gatherpress_shadow_source_post_id'   => 42,
				'gatherpress_shadow_source_post_type' => 'production',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame(
			42,
			$result['gatherpress_shadow_source_post_id'],
			'Should pass the shadow-source post id through to query args.'
		);
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass the shadow-source post type through to query args.'
		);
	}

	/**
	 * Test query_loop_block_query_vars forwards shadow-source context on an event query.
	 *
	 * The event branch carries the editor-preview context params so a REST
	 * preview can scope an event loop to the shadow-source post it sits on.
	 * A venue-only fixture exercises the shadow branch instead, so this pins
	 * the event-side copy with an event-supporting post type.
	 *
	 * @since 0.37.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_forwards_shadow_context_on_event_query(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 10 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'postType'                            => Event::POST_TYPE,
				'gatherpress_event_query'             => 'upcoming',
				'shadow_filter'                       => 1,
				'gatherpress_shadow_source_post_id'   => 42,
				'gatherpress_shadow_source_post_type' => 'production',
			),
		);

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame(
			42,
			$result['gatherpress_shadow_source_post_id'],
			'Should cast the shadow-source post id to int on an event query.'
		);
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass the shadow-source post type through on an event query.'
		);
	}

	/**
	 * Test get_event_loop_query_args builds every event query var.
	 *
	 * Invoked directly on purpose, not as a substitute for the public-method
	 * tests. xdebug does not reliably trace a same-class helper reached only
	 * through short delegation from `query_loop_block_query_vars`, so with
	 * these helpers exercised solely through the public method the coverage
	 * gate reports 93.26% for this file (18 uncovered lines) even though the
	 * code runs. Each helper therefore gets a direct invoke per return path.
	 *
	 * @since 0.37.0
	 * @covers ::get_event_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_event_loop_query_args_builds_all_vars(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_event_loop_query_args',
			array(
				array(
					'postType'                            => 'production',
					'include_unfinished'                  => 1,
					'orderBy'                             => 'datetime',
					'order'                               => 'desc',
					'shadow_filter'                       => 1,
					'gatherpress_shadow_source_post_id'   => '42',
					'gatherpress_shadow_source_post_type' => 'season',
				),
				'production',
				'past',
			)
		);

		$this->assertSame( 'production', $result['post_type'], 'Should honor the block post type.' );
		$this->assertSame( 'past', $result['gatherpress_event_query'], 'Should pass the event query type.' );
		$this->assertSame( 1, $result['include_unfinished'], 'Should pass include_unfinished through.' );
		$this->assertSame( array( 'datetime' ), $result['orderby'], 'Should wrap orderby in an array.' );
		$this->assertSame( 'DESC', $result['order'], 'Should upper-case the order direction.' );
		$this->assertSame( 1, $result['shadow_filter'], 'Should pass shadow_filter through.' );
		$this->assertSame(
			42,
			$result['gatherpress_shadow_source_post_id'],
			'Should cast the context post id to int.'
		);
		$this->assertSame(
			'season',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass the context post type through.'
		);
	}

	/**
	 * Test get_event_loop_query_args falls back and omits unset optionals.
	 *
	 * @since 0.37.0
	 * @covers ::get_event_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_event_loop_query_args_falls_back_without_optionals(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_event_loop_query_args',
			array( array(), '', 'upcoming' )
		);

		$this->assertSame(
			get_post_types_by_support( Event::SUPPORT ),
			$result['post_type'],
			'Should fall back to all event-supporting post types.'
		);
		$this->assertSame( 'upcoming', $result['gatherpress_event_query'], 'Should pass the query type.' );
		$this->assertSame( 'ASC', $result['order'], 'Should default the order to ASC.' );
		$this->assertArrayNotHasKey( 'post__not_in', $result, 'Should omit post__not_in without exclusions.' );
		$this->assertArrayNotHasKey( 'include_unfinished', $result, 'Should omit unset include_unfinished.' );
		$this->assertArrayNotHasKey( 'orderby', $result, 'Should omit unset orderby.' );
		$this->assertArrayNotHasKey( 'shadow_filter', $result, 'Should omit unset shadow_filter.' );
		$this->assertArrayNotHasKey(
			'gatherpress_shadow_source_post_id',
			$result,
			'Should omit unset shadow-source context.'
		);
	}

	/**
	 * Test get_event_loop_query_args collects excluded post IDs.
	 *
	 * @since 0.37.0
	 * @covers ::get_event_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_event_loop_query_args_includes_excluded_ids(): void {
		$post_id  = self::factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_event_loop_query_args',
			array( array( 'exclude_current' => $post_id ), Event::POST_TYPE, 'all' )
		);

		$this->assertSame(
			array( $post_id ),
			$result['post__not_in'],
			'Should collect the excluded post id.'
		);
	}

	/**
	 * Test get_shadow_loop_query_args builds activity vars plus context.
	 *
	 * @since 0.37.0
	 * @covers ::get_shadow_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_shadow_loop_query_args_builds_activity_vars(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_shadow_loop_query_args',
			array(
				array(
					'gatherpress_has_events_filter'       => 1,
					'gatherpress_upcoming_events_only'    => 0,
					'gatherpress_shadow_source_post_id'   => 7,
					'gatherpress_shadow_source_post_type' => 'production',
				),
			)
		);

		$this->assertSame( 1, $result['gatherpress_has_events_filter'], 'Should pass the events filter through.' );
		$this->assertSame( 0, $result['gatherpress_upcoming_events_only'], 'Should preserve an explicit 0.' );
		$this->assertSame( 7, $result['gatherpress_shadow_source_post_id'], 'Should cast the context post id.' );
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass the context post type.'
		);
	}

	/**
	 * Test get_shadow_loop_query_args omits unset activity vars.
	 *
	 * @since 0.37.0
	 * @covers ::get_shadow_loop_query_args
	 *
	 * @return void
	 */
	public function test_get_shadow_loop_query_args_omits_unset_vars(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_shadow_loop_query_args',
			array( array() )
		);

		$this->assertSame( array(), $result, 'Should return an empty set when nothing is set.' );
	}

	/**
	 * Test get_shadow_source_context_args casts and passes set values.
	 *
	 * @since 0.37.0
	 * @covers ::get_shadow_source_context_args
	 *
	 * @return void
	 */
	public function test_get_shadow_source_context_args_casts_set_values(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_shadow_source_context_args',
			array(
				array(
					'gatherpress_shadow_source_post_id'   => '7',
					'gatherpress_shadow_source_post_type' => 'production',
				),
			)
		);

		$this->assertSame(
			7,
			$result['gatherpress_shadow_source_post_id'],
			'Should cast the context post id to int.'
		);
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass the context post type through.'
		);
	}

	/**
	 * Test get_shadow_source_context_args omits unset context values.
	 *
	 * @since 0.37.0
	 * @covers ::get_shadow_source_context_args
	 *
	 * @return void
	 */
	public function test_get_shadow_source_context_args_omits_unset_values(): void {
		$instance = Event_Query::get_instance();

		$result = Utility::invoke_hidden_method(
			$instance,
			'get_shadow_source_context_args',
			array( array() )
		);

		$this->assertSame( array(), $result, 'Should return an empty set when no context is set.' );
	}

	/**
	 * Test rest_query passes shadow-source context params through to custom args.
	 *
	 * @since 0.34.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_with_shadow_source_context(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		$param_map = array(
			array( 'include', null ),
			array( 'gatherpress_event_query', null ),
			array( 'exclude_current', null ),
			array( 'include_unfinished', null ),
			array( 'gatherpress_event_per_occurrence', null ),
			array( 'orderby', null ),
			array( 'shadow_filter', null ),
			array( 'gatherpress_shadow_source_post_id', 42 ),
			array( 'gatherpress_shadow_source_post_type', 'production' ),
		);

		$request->expects( $this->exactly( 9 ) )
			->method( 'get_param' )
			->willReturnMap( $param_map );

		$request->expects( $this->once() )
			->method( 'get_params' )
			->willReturn(
				array(
					'gatherpress_event_query'             => 'upcoming',
					'shadow_filter'                       => 1,
					'gatherpress_shadow_source_post_id'   => 42,
					'gatherpress_shadow_source_post_type' => 'production',
				)
			);

		$initial_args = array(
			'post_type' => 'gatherpress_venue',
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertSame(
			42,
			$result['gatherpress_shadow_source_post_id'],
			'Should pass shadow-source post id through to custom args.'
		);
		$this->assertSame(
			'production',
			$result['gatherpress_shadow_source_post_type'],
			'Should pass shadow-source post type through to custom args.'
		);
	}

	/**
	 * Test rest_query short-circuits when `include` is in the request.
	 *
	 * ID-based REST lookups should bypass the upcoming/past date filter so
	 * they can resolve past events too — without this, blocks that look up
	 * an override target via the collection endpoint silently get an empty
	 * array for past events and stay dimmed.
	 *
	 * @since 0.34.0
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_bypasses_filter_when_include_param_is_set(): void {
		$instance = Event_Query::get_instance();

		$request = $this->createMock( WP_REST_Request::class );

		// Only `include` should be read — none of the date/orderby params
		// because the bypass returns before reaching them.
		$request->expects( $this->once() )
			->method( 'get_param' )
			->with( 'include' )
			->willReturn( array( 42 ) );

		$request->expects( $this->never() )
			->method( 'get_params' );

		$initial_args = array(
			'post_type'      => Event::POST_TYPE,
			'posts_per_page' => 1,
		);

		$result = $instance->rest_query( $initial_args, $request );

		$this->assertSame(
			$initial_args,
			$result,
			'Args should be returned unchanged when `include` is present.'
		);
	}

	/**
	 * Test aql_query_vars passes shadow_filter through to query args.
	 *
	 * @since 0.34.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_with_shadow_filter(): void {
		$instance = Event_Query::get_instance();

		$query_args  = array( 'posts_per_page' => 10 );
		$block_query = array(
			'postType'      => 'gatherpress_event',
			'shadow_filter' => 1,
		);

		$result = $instance->aql_query_vars( $query_args, $block_query, false );

		$this->assertSame( 1, $result['shadow_filter'], 'Should pass shadow_filter through to query args.' );
	}

	/**
	 * Each date range preset resolves against the current date in the site timezone.
	 *
	 * @since TBD
	 * @covers ::get_date_query
	 *
	 * @return void
	 */
	public function test_get_date_query_resolves_presets(): void {
		$instance = Event_Query::get_instance();
		$timezone = wp_timezone();
		$cases    = array(
			'mid-year'               => array(
				new DateTimeImmutable( '2026-06-15 14:30:00', $timezone ),
				array(
					'this_month' => array(
						'year'     => 2026,
						'monthnum' => 6,
					),
					'next_month' => array(
						'year'     => 2026,
						'monthnum' => 7,
					),
					'this_year'  => array( 'year' => 2026 ),
					'last_year'  => array( 'year' => 2025 ),
				),
			),
			'december into new year' => array(
				new DateTimeImmutable( '2026-12-31 23:59:59', $timezone ),
				array(
					'this_month' => array(
						'year'     => 2026,
						'monthnum' => 12,
					),
					'next_month' => array(
						'year'     => 2027,
						'monthnum' => 1,
					),
					'this_year'  => array( 'year' => 2026 ),
					'last_year'  => array( 'year' => 2025 ),
				),
			),
			'january 31st'           => array(
				new DateTimeImmutable( '2027-01-31 08:00:00', $timezone ),
				array(
					'next_month' => array(
						'year'     => 2027,
						'monthnum' => 2,
					),
				),
			),
		);

		foreach ( $cases as $label => list( $now, $expected ) ) {
			foreach ( $expected as $range => $date_query ) {
				$this->assertSame(
					$date_query,
					Utility::invoke_hidden_method(
						$instance,
						'get_date_query',
						array( array( 'gatherpress_date_range' => $range ), $now )
					),
					sprintf( 'The %s preset should resolve from %s.', $range, $label )
				);
			}
		}
	}

	/**
	 * No range, an empty range and an unknown range all leave the query unfiltered.
	 *
	 * @since TBD
	 * @covers ::get_date_query
	 *
	 * @return void
	 */
	public function test_get_date_query_without_a_range(): void {
		$instance = Event_Query::get_instance();
		$cases    = array(
			array(),
			array( 'gatherpress_date_range' => '' ),
			array( 'gatherpress_date_range' => 'bogus' ),
		);

		foreach ( $cases as $params ) {
			$this->assertSame(
				array(),
				Utility::invoke_hidden_method( $instance, 'get_date_query', array( $params ) )
			);
		}
	}

	/**
	 * The custom range is passed to the custom date helper.
	 *
	 * @since TBD
	 * @covers ::get_date_query
	 * @covers ::get_custom_date_query
	 *
	 * @return void
	 */
	public function test_get_date_query_custom_range(): void {
		$this->assertSame(
			array(
				'after'     => '2026-01-01',
				'before'    => '2026-01-31',
				'inclusive' => true,
			),
			Utility::invoke_hidden_method(
				Event_Query::get_instance(),
				'get_date_query',
				array(
					array(
						'gatherpress_date_range'  => 'custom',
						'gatherpress_date_after'  => '2026-01-01',
						'gatherpress_date_before' => '2026-01-31',
					),
				)
			)
		);
	}

	/**
	 * A custom range keeps each valid date and drops anything else.
	 *
	 * @since TBD
	 * @covers ::get_custom_date_query
	 *
	 * @return void
	 */
	public function test_get_custom_date_query(): void {
		$instance = Event_Query::get_instance();
		$cases    = array(
			'start only'      => array(
				array( 'gatherpress_date_after' => '2026-03-01' ),
				array(
					'after'     => '2026-03-01',
					'inclusive' => true,
				),
			),
			'end only'        => array(
				array( 'gatherpress_date_before' => '2026-03-31' ),
				array(
					'before'    => '2026-03-31',
					'inclusive' => true,
				),
			),
			'invalid end'     => array(
				array(
					'gatherpress_date_after'  => '2026-03-01',
					'gatherpress_date_before' => '2026-02-31',
				),
				array(
					'after'     => '2026-03-01',
					'inclusive' => true,
				),
			),
			'reversed'        => array(
				array(
					'gatherpress_date_after'  => '2026-03-31',
					'gatherpress_date_before' => '2026-03-01',
				),
				array(
					'after'     => '2026-03-01',
					'before'    => '2026-03-31',
					'inclusive' => true,
				),
			),
			'no occurrences'  => array( array(), array() ),
			'wrong format'    => array( array( 'gatherpress_date_after' => '03/01/2026' ), array() ),
			'relative string' => array( array( 'gatherpress_date_after' => 'next month' ), array() ),
			'not a string'    => array( array( 'gatherpress_date_after' => array( '2026-03-01' ) ), array() ),
			'null byte'       => array(
				array(
					'gatherpress_date_after'  => "2026-03-01\0",
					'gatherpress_date_before' => '2026-03-31',
				),
				array(
					'before'    => '2026-03-31',
					'inclusive' => true,
				),
			),
		);

		foreach ( $cases as $label => list( $params, $expected ) ) {
			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method( $instance, 'get_custom_date_query', array( $params ) ),
				sprintf( 'Unexpected date query for case: %s.', $label )
			);
		}
	}

	/**
	 * The front-end query gets a date query only when the block sets a range.
	 *
	 * @since TBD
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_event_loop_query_args
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_adds_date_query(): void {
		$instance = Event_Query::get_instance();
		$block    = $this->createMock( WP_Block::class );

		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'past',
				'gatherpress_date_range'  => 'last_year',
			),
		);

		$year_before = (int) current_datetime()->format( 'Y' ) - 1;
		$result      = $instance->query_loop_block_query_vars( array(), $block );
		$year_after  = (int) current_datetime()->format( 'Y' ) - 1;

		// Either year is right if the call straddles midnight on New Year's Eve.
		$this->assertContains(
			$result['date_query'],
			array( array( 'year' => $year_before ), array( 'year' => $year_after ) )
		);

		$block->context = array(
			'query' => array( 'gatherpress_event_query' => 'past' ),
		);

		$result = $instance->query_loop_block_query_vars( array(), $block );

		$this->assertArrayNotHasKey( 'date_query', $result, 'No range should add no date query.' );

		$block->context = array(
			'query' => array(
				'postType'                => 'post',
				'gatherpress_event_query' => 'past',
				'gatherpress_date_range'  => 'last_year',
			),
		);

		$result = $instance->query_loop_block_query_vars( array(), $block );

		$this->assertArrayNotHasKey(
			'date_query',
			$result,
			'A plain post type should not get a range, which would filter by publish date.'
		);
	}

	/**
	 * The editor preview gets the same date query from the REST params.
	 *
	 * @since TBD
	 * @covers ::rest_query
	 *
	 * @return void
	 */
	public function test_rest_query_adds_date_query(): void {
		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( 'gatherpress_date_range', 'custom' );
		$request->set_param( 'gatherpress_date_after', '2026-05-01' );

		$result = Event_Query::get_instance()->rest_query( array(), $request );

		$this->assertSame(
			array(
				'after'     => '2026-05-01',
				'inclusive' => true,
			),
			$result['date_query']
		);

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$result  = Event_Query::get_instance()->rest_query( array(), $request );

		$this->assertArrayNotHasKey( 'date_query', $result, 'No range should add no date query.' );
	}

	/**
	 * The date range REST params accept valid and empty values and reject the rest.
	 *
	 * @since TBD
	 * @covers ::rest_collection_params
	 *
	 * @return void
	 */
	public function test_rest_collection_params_date_range(): void {
		$result = Event_Query::get_instance()->rest_collection_params( array() );

		$this->assertTrue( rest_validate_value_from_schema( 'next_month', $result['gatherpress_date_range'] ) );
		$this->assertTrue( rest_validate_value_from_schema( '', $result['gatherpress_date_range'] ) );
		$this->assertWPError( rest_validate_value_from_schema( 'tomorrow', $result['gatherpress_date_range'] ) );

		foreach ( array( 'gatherpress_date_after', 'gatherpress_date_before' ) as $param ) {
			$this->assertTrue( rest_validate_value_from_schema( '2026-01-31', $result[ $param ] ) );
			$this->assertTrue( rest_validate_value_from_schema( '', $result[ $param ] ) );
			$this->assertWPError( rest_validate_value_from_schema( 'next month', $result[ $param ] ) );
		}
	}

	/**
	 * A date range limits the events the block actually returns.
	 *
	 * @since TBD
	 * @covers ::query_loop_block_query_vars
	 * @covers ::get_event_loop_query_args
	 * @covers ::get_date_query
	 *
	 * @return void
	 */
	public function test_date_range_limits_query_results(): void {
		$block          = $this->createMock( WP_Block::class );
		$block->context = array(
			'query' => array(
				'gatherpress_event_query' => 'past',
				'gatherpress_date_range'  => 'last_year',
			),
		);

		// Build the query first and occurrence the events from the year it resolved,
		// so the test never depends on the clock between the two steps.
		$args      = Event_Query::get_instance()->query_loop_block_query_vars( array( 'fields' => 'ids' ), $block );
		$year      = (int) $args['date_query']['year'];
		$last_year = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$older     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		( new Event( $last_year->ID ) )->save_datetimes(
			array(
				'datetime_start' => sprintf( '%d-06-15 10:00:00', $year ),
				'datetime_end'   => sprintf( '%d-06-15 12:00:00', $year ),
				'timezone'       => 'UTC',
			)
		);
		( new Event( $older->ID ) )->save_datetimes(
			array(
				'datetime_start' => sprintf( '%d-06-15 10:00:00', $year - 1 ),
				'datetime_end'   => sprintf( '%d-06-15 12:00:00', $year - 1 ),
				'timezone'       => 'UTC',
			)
		);

		$posts = ( new WP_Query( $args ) )->posts;

		$this->assertContains( $last_year->ID, $posts );
		$this->assertNotContains( $older->ID, $posts, 'An event from two years ago is not in last year.' );
	}

	/**
	 * An event-only AQL loop should not receive shadow-source activity vars,
	 * and a shadow-source AQL loop should not receive event vars — the two
	 * support groups own disjoint param sets.
	 *
	 * @since 0.37.0
	 * @covers ::aql_query_vars
	 *
	 * @return void
	 */
	public function test_aql_query_vars_does_not_cross_param_groups(): void {
		$instance = Event_Query::get_instance();

		// Event-only loop: activity params must not leak in.
		$event_args = $instance->aql_query_vars(
			array( 'posts_per_page' => 10 ),
			array(
				'postType'                         => Event::POST_TYPE,
				'gatherpress_event_query'          => 'past',
				'gatherpress_has_events_filter'    => 1,
				'gatherpress_upcoming_events_only' => 0,
			),
			false
		);

		$this->assertSame( 'past', $event_args['gatherpress_event_query'], 'Event query type should pass through.' );
		$this->assertArrayNotHasKey(
			'gatherpress_has_events_filter',
			$event_args,
			'Activity params should not leak into an event-only AQL loop.'
		);
		$this->assertArrayNotHasKey(
			'gatherpress_upcoming_events_only',
			$event_args,
			'Activity params should not leak into an event-only AQL loop.'
		);

		// Shadow-source-only loop: event params must not leak in.
		$shadow_args = $instance->aql_query_vars(
			array( 'posts_per_page' => 10 ),
			array(
				'postType'                         => 'gatherpress_venue',
				'gatherpress_has_events_filter'    => 1,
				'gatherpress_upcoming_events_only' => 0,
				'gatherpress_event_query'          => 'past',
				'shadow_filter'                    => 1,
			),
			false
		);

		$this->assertSame( 1, $shadow_args['gatherpress_has_events_filter'], 'Activity filter should pass through.' );
		$this->assertSame( 0, $shadow_args['gatherpress_upcoming_events_only'], 'Upcoming-only should pass through.' );
		$this->assertArrayNotHasKey(
			'gatherpress_event_query',
			$shadow_args,
			'Event params should not leak into a shadow-source AQL loop.'
		);
		$this->assertArrayNotHasKey(
			'shadow_filter',
			$shadow_args,
			'Event params should not leak into a shadow-source AQL loop.'
		);
	}

	/**
	 * Shadow-source-only Query Loop context should propagate activity
	 * params without pulling in event-only vars.
	 *
	 * @since 0.37.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_shadow_only_path(): void {
		$instance = Event_Query::get_instance();

		$query = array( 'posts_per_page' => 5 );
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'queryId' => 99,
			'query'   => array(
				'postType'                         => 'gatherpress_venue',
				'gatherpress_has_events_filter'    => 1,
				'gatherpress_upcoming_events_only' => 0,
			),
		);

		// Clear any pre-recorded types so the block's own query is honored.
		Utility::set_and_get_hidden_property( $instance, 'event_query_types', array() );

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( 1, $result['gatherpress_has_events_filter'], 'Activity filter should pass through.' );
		$this->assertSame( 0, $result['gatherpress_upcoming_events_only'], 'Upcoming-only should pass through.' );
		$this->assertArrayNotHasKey(
			'gatherpress_event_query',
			$result,
			'Event-only vars should not leak into shadow-only loops.'
		);
		$this->assertArrayNotHasKey(
			'shadow_filter',
			$result,
			'Event-only shadow_filter should not appear in shadow-source-only loops.'
		);
	}

	/**
	 * A plain Query Loop on an unrelated post type should pass through
	 * untouched (regression for #1806 / Playground "plain venue loop
	 * returns zero results" report).
	 *
	 * @since 0.37.0
	 * @covers ::query_loop_block_query_vars
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars_unrelated_post_type_passthrough(): void {
		$instance = Event_Query::get_instance();

		$query = array(
			'posts_per_page' => 10,
			'post_type'      => 'post',
		);
		$block = $this->createMock( WP_Block::class );

		$block->context = array(
			'queryId' => 77,
			'query'   => array(
				'postType' => 'post',
			),
		);

		Utility::set_and_get_hidden_property( $instance, 'event_query_types', array() );

		$result = $instance->query_loop_block_query_vars( $query, $block );

		$this->assertSame( $query, $result, 'Unrelated post type should pass through unchanged.' );
	}
}
