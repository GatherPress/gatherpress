<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Calendar_Query.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Calendar_Query;
use GatherPress\Core\Calendar\Date_Range;
use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Calendar_Query.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Calendar_Query
 */
class Test_Calendar_Query extends Base {

	/**
	 * Clear the per-request state of the singleton.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'start_of_week', 1 );
		Utility::set_and_get_hidden_property( Calendar_Query::get_instance(), 'calendar_queries', array() );
	}

	/**
	 * Clear the per-request state of the singleton and the request parameters.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$instance = Calendar_Query::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'calendar_queries', array() );
		unset( $_SERVER['REQUEST_URI'] );
		parent::tearDown();
	}

	/**
	 * Get the queryIds recorded as calendar queries.
	 *
	 * @return int[]
	 */
	private function get_calendar_query_ids(): array {
		return array_keys( Utility::get_hidden_property( Calendar_Query::get_instance(), 'calendar_queries' ) );
	}

	/**
	 * Build a parsed Query block that contains a calendar inside a Group.
	 *
	 * @param array<string, mixed> $attrs Query block attributes.
	 *
	 * @return array<string, mixed>
	 */
	private function get_calendar_query_block( array $attrs ): array {
		return array(
			'blockName'   => 'core/query',
			'attrs'       => $attrs,
			'innerBlocks' => array(
				array(
					'blockName'   => 'core/group',
					'attrs'       => array(),
					'innerBlocks' => array(
						array(
							'blockName' => 'gatherpress/calendar',
							'attrs'     => array( 'selectedDate' => '2026-10-15' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Build a block inside a Query Loop context.
	 *
	 * @param string               $block_name Block name, for its uses_context.
	 * @param array<string, mixed> $context    Available context.
	 *
	 * @return WP_Block
	 */
	private function get_block( string $block_name, array $context ): WP_Block {
		return new WP_Block(
			array(
				'blockName' => $block_name,
				'attrs'     => array(),
			),
			$context
		);
	}

	/**
	 * Tests the setup_hooks method.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Calendar_Query::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_register_rest_hooks' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => PHP_INT_MAX,
				'callback' => array( $instance, 'register_existing_post_types' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_data',
				'priority' => 10,
				'callback' => array( $instance, 'allow_core_pagination' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/query',
				'priority' => 10,
				'callback' => array( $instance, 'forget_calendar_query' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/query-pagination-numbers',
				'priority' => 10,
				'callback' => array( $instance, 'hide_query_pagination_numbers' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block',
				'priority' => 9,
				'callback' => array( $instance, 'render_pagination_link' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'query_loop_block_query_vars',
				'priority' => 10,
				'callback' => array( $instance, 'query_loop_block_query_vars' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for get_calendar_post_types.
	 *
	 * @covers ::get_calendar_post_types
	 *
	 * @return void
	 */
	public function test_get_calendar_post_types(): void {
		$post_types = Utility::invoke_hidden_method( Calendar_Query::get_instance(), 'get_calendar_post_types' );

		$this->assertSame( 'post', $post_types[0] );
		$this->assertContains( Event::POST_TYPE, $post_types );
		$this->assertSame( array_values( array_unique( $post_types ) ), $post_types );
	}

	/**
	 * Coverage for register_existing_post_types and maybe_register_rest_hooks.
	 *
	 * @covers ::register_existing_post_types
	 * @covers ::maybe_register_rest_hooks
	 *
	 * @return void
	 */
	public function test_register_rest_hooks(): void {
		$instance = Calendar_Query::get_instance();

		remove_filter( 'rest_post_query', array( $instance, 'rest_post_type_query' ), 11 );
		remove_filter( 'rest_post_collection_params', array( $instance, 'filter_rest_collection_params' ) );

		$instance->register_existing_post_types();

		$this->assertSame( 11, has_filter( 'rest_post_query', array( $instance, 'rest_post_type_query' ) ) );
		$this->assertSame(
			10,
			has_filter( 'rest_post_collection_params', array( $instance, 'filter_rest_collection_params' ) )
		);
		$this->assertSame(
			11,
			has_filter( sprintf( 'rest_%s_query', Event::POST_TYPE ), array( $instance, 'rest_post_type_query' ) )
		);

		$this->assertSame(
			10,
			has_filter( sprintf( 'rest_prepare_%s', Event::POST_TYPE ), array( $instance, 'add_rest_occurrences' ) ),
			'Failed to assert events list their occurrences.'
		);
		$this->assertFalse( has_filter( 'rest_prepare_post', array( $instance, 'add_rest_occurrences' ) ) );

		$instance->maybe_register_rest_hooks( 'page' );

		$this->assertFalse( has_filter( 'rest_page_query', array( $instance, 'rest_post_type_query' ) ) );
	}

	/**
	 * Coverage for add_rest_occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 *
	 * @return void
	 */
	public function test_add_rest_occurrences(): void {
		$instance = Calendar_Query::get_instance();
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2026-11-30',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 90,
				),
			)
		);

		$post    = get_post( $post_id );
		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$dates   = static function () use ( $instance, $post, $request ): mixed {
			$response = new WP_REST_Response( array( 'id' => 1 ) );
			$data     = $instance->add_rest_occurrences( $response, $post, $request )->get_data();

			return $data['gatherpress_occurrences'] ?? null;
		};

		$request->set_param( 'start_date', '2026-12-01' );
		$request->set_param( 'end_date', '2026-12-31' );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertNull( $dates(), 'Failed to assert no occurrences outside a calendar request.' );

		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'end_date', 'not an occurrence' );
		$this->assertNull( $dates(), 'Failed to assert no occurrences for an unreadable range.' );

		$request->set_param( 'end_date', '2026-12-31' );
		$request->set_param( '_fields', 'id' );
		$this->assertNull( $dates(), 'Failed to assert no occurrences unless the request asks for them.' );

		$request->set_param( '_fields', 'id,gatherpress_occurrences' );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $dates(), 'Failed to assert no occurrences for a user who cannot edit posts.' );

		// Nov 30 at 19:00 UTC is within the furthest UTC offset of Dec 1, so an event in another timezone keeps it.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			array(
				array(
					'recurrence_id' => '20261130T190000',
					'start'         => '2026-11-30 19:00:00',
					'end'           => '2026-11-30 20:30:00',
					'is_all_day'    => false,
					'timezone'      => 'UTC',
				),
				array(
					'recurrence_id' => '20261204T190000',
					'start'         => '2026-12-04 19:00:00',
					'end'           => '2026-12-04 20:30:00',
					'is_all_day'    => false,
					'timezone'      => 'UTC',
				),
				array(
					'recurrence_id' => '20261214T190000',
					'start'         => '2026-12-14 19:00:00',
					'end'           => '2026-12-14 20:30:00',
					'is_all_day'    => false,
					'timezone'      => 'UTC',
				),
				array(
					'recurrence_id' => '20261218T190000',
					'start'         => '2026-12-18 19:00:00',
					'end'           => '2026-12-18 20:30:00',
					'is_all_day'    => false,
					'timezone'      => 'UTC',
				),
				array(
					'recurrence_id' => '20261228T190000',
					'start'         => '2026-12-28 19:00:00',
					'end'           => '2026-12-28 20:30:00',
					'is_all_day'    => false,
					'timezone'      => 'UTC',
				),
			),
			$dates(),
			'Failed to assert each occurrence in the range.'
		);

		$request->set_param( 'start_date', '2026-01-01' );
		$request->set_param( 'end_date', '2026-01-31' );
		$this->assertSame( array(), $dates(), 'Failed to assert no occurrences before the series.' );
	}

	/**
	 * An occurrence with its own values carries them, so the calendar editor shows them.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 * @covers ::occurrence_row
	 *
	 * @return void
	 */
	public function test_add_rest_occurrences_with_an_occurrence_override(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2026-12-07',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20261214T190000' );

		wp_update_post(
			array(
				'ID'         => $override_id,
				'post_title' => 'Holiday huddle',
			)
		);
		Occurrence_Status::set( get_post( $override_id ), 'canceled' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );

		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2026-12-10' );
		$request->set_param( 'end_date', '2026-12-21' );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );

		$response = Calendar_Query::get_instance()->add_rest_occurrences(
			new WP_REST_Response( array( 'id' => $post_id ) ),
			get_post( $post_id ),
			$request
		);
		$dates    = array_column( $response->get_data()['gatherpress_occurrences'], null, 'recurrence_id' );

		$this->assertSame( array( '20261214T190000', '20261221T190000' ), array_keys( $dates ) );
		$this->assertArrayNotHasKey(
			'override',
			$dates['20261221T190000'],
			"Failed to assert the next occurrence doesn't carry the one before's values."
		);
		$this->assertSame(
			array( '20261214T190000' ),
			array_keys( array_filter( $dates, static fn( array $date ): bool => isset( $date['override'] ) ) ),
			'Failed to assert only the occurrence with its own values carries an override.'
		);
		$this->assertSame(
			'Holiday huddle',
			$dates['20261214T190000']['override']['title'],
			'Failed to assert the occurrence carries its own title.'
		);
		$this->assertSame( 'canceled', $dates['20261214T190000']['status'] );
		$this->assertArrayNotHasKey( 'status', $dates['20261221T190000'] );
	}

	/**
	 * An event that stopped repeating carries nothing its first occurrence had set.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 *
	 * @return void
	 */
	public function test_add_rest_occurrences_of_an_event_that_stopped_repeating(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20990105T190000' );

		wp_update_post(
			array(
				'ID'         => $override_id,
				'post_title' => 'Kickoff night',
			)
		);
		Occurrence_Status::set( get_post( $override_id ), 'canceled' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );

		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2099-01-01' );
		$request->set_param( 'end_date', '2099-01-31' );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );

		$first = static fn(): array => Calendar_Query::get_instance()->add_rest_occurrences(
			new WP_REST_Response( array( 'id' => $post_id ) ),
			get_post( $post_id ),
			$request
		)->get_data()['gatherpress_occurrences'][0];

		$this->assertSame( 'canceled', $first()['status'], 'While it repeats.' );
		$this->assertSame( 'Kickoff night', $first()['override']['title'], 'While it repeats.' );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array() ) );

		$this->assertSame( '20990105T190000', $first()['recurrence_id'], 'The occurrence it keeps.' );
		$this->assertArrayNotHasKey( 'status', $first(), 'Once it stopped.' );
		$this->assertArrayNotHasKey( 'override', $first(), 'Once it stopped.' );
	}

	/**
	 * An occurrence's own venue is left out while its password hides it, as the event's own venue is.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 * @covers ::occurrence_row
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 *
	 * @return void
	 */
	public function test_add_rest_occurrences_hides_an_occurrences_protected_venue(): void {
		// Someone who can make posts, but can't edit this event, so a venue's password applies to them.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );
		Occurrence_Overrides::get_instance()->register_taxonomies();

		$owner    = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => $owner,
			)
		);
		$venue_id = $this->factory()->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => 'Hidden Hall',
				'post_password' => 'secret',
				'post_author'   => $owner,
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2026-12-07',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, '20261214T190000' );
		$topic       = wp_insert_term( 'Book club', Topic::TAXONOMY );

		wp_set_post_terms( $override_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( $topic['term_id'] ), Topic::TAXONOMY );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );

		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2026-12-14' );
		$request->set_param( 'end_date', '2026-12-14' );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );

		// Through the calendar's REST route, as the calendar block asks for it.
		$route = static function () use ( $post_id, $request ): array {
			$response = rest_do_request( $request );
			$event    = array_column( $response->get_data(), null, 'id' )[ $post_id ] ?? array();

			return $event['gatherpress_occurrences'][0]['override']['terms'] ?? array();
		};
		// And called directly, without the context the route sets.
		$direct = static function () use ( $post_id, $request ): array {
			$response = Calendar_Query::get_instance()->add_rest_occurrences(
				new WP_REST_Response( array( 'id' => $post_id ) ),
				get_post( $post_id ),
				$request
			);

			return $response->get_data()['gatherpress_occurrences'][0]['override']['terms'] ?? array();
		};

		// Directly first, so nothing the route sets carries over.
		$locked = array_reverse( array( $direct(), $route() ) );

		wp_update_post(
			array(
				'ID'            => $venue_id,
				'post_password' => '',
			)
		);

		foreach ( array_reverse( array( $direct(), $route() ) ) as $i => $open ) {
			$hidden = $locked[ $i ];

			$this->assertArrayNotHasKey(
				Venue::TAXONOMY,
				$hidden,
				"Failed to assert the occurrence's venue is hidden."
			);
			$this->assertSame( array( $topic['term_id'] ), $hidden[ Topic::TAXONOMY ] ?? array(), 'Other terms stay.' );
			$this->assertCount( 1, $open[ Venue::TAXONOMY ] ?? array(), 'Failed to assert an open venue is given.' );
			$this->assertSame( array( $topic['term_id'] ), $open[ Topic::TAXONOMY ] ?? array() );
		}
	}

	/**
	 * An event far behind the site's timezone keeps a late occurrence on its own day.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 *
	 * @return void
	 */
	public function test_add_rest_occurrences_in_another_timezone(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		// A site 22 hours ahead of the event, more than the furthest UTC offset.
		update_option( 'timezone_string', 'Pacific/Kiritimati' );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2026-12-02',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '23:00' ),
					'timezone'  => 'America/Los_Angeles',
					'duration'  => 60,
				),
			)
		);

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2026-12-16' );
		$request->set_param( 'end_date', '2026-12-16' );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );

		$response = new WP_REST_Response( array() );
		$response = Calendar_Query::get_instance()->add_rest_occurrences( $response, get_post( $post_id ), $request );
		$starts   = wp_list_pluck( $response->get_data()['gatherpress_occurrences'], 'start' );

		$this->assertContains(
			'2026-12-16 23:00:00',
			$starts,
			'Failed to assert a late occurrence far behind the site.'
		);
	}

	/**
	 * Coverage for filter_rest_collection_params.
	 *
	 * @covers ::filter_rest_collection_params
	 *
	 * @return void
	 */
	public function test_filter_rest_collection_params(): void {
		$instance = Calendar_Query::get_instance();
		$params   = array( 'per_page' => array( 'maximum' => 100 ) );

		$this->assertSame(
			$params,
			$instance->filter_rest_collection_params( $params ),
			'Failed to assert no change without the marker.'
		);

		add_filter(
			'gatherpress_pre_get_http_input',
			static fn( $pre_value, int $type, string $var_name ) => INPUT_GET === $type
				&& Query_Builder::CALENDAR_QUERY_PARAM === $var_name ? '1' : $pre_value,
			10,
			3
		);

		wp_set_current_user( 0 );
		$this->assertSame(
			$params,
			$instance->filter_rest_collection_params( $params ),
			'Failed to assert a visitor keeps the core maximum.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			$params,
			$instance->filter_rest_collection_params( $params ),
			'Failed to assert a user who cannot edit posts keeps the core maximum.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 500, $instance->filter_rest_collection_params( $params )['per_page']['maximum'] );
		$this->assertSame( array(), $instance->filter_rest_collection_params( array() ) );

		wp_set_current_user( 0 );
	}

	/**
	 * Coverage for rest_post_type_query.
	 *
	 * @covers ::rest_post_type_query
	 * @covers ::build_rest_date_clause
	 * @covers ::resolve_rest_date_param
	 *
	 * @return void
	 */
	public function test_rest_post_type_query(): void {
		$instance = Calendar_Query::get_instance();
		$args     = array(
			'post_type'              => Event::POST_TYPE,
			Query::EVENT_QUERY_PARAM => 'upcoming',
			'date_query'             => array( 'old', 'kept' ),
		);
		$request  = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_event' );

		$this->assertSame(
			$args,
			$instance->rest_post_type_query( $args, $request ),
			'Failed to assert no change without the marker.'
		);

		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2026-10-01' );
		$request->set_param( 'end_date', '2026-10-31' );
		$result = $instance->rest_post_type_query( $args, $request );

		$this->assertArrayNotHasKey(
			Query::EVENT_QUERY_PARAM,
			$result,
			'Failed to assert past events are allowed.'
		);
		$this->assertSame(
			array(
				array(
					'after'     => '2026-10-01 00:00:00',
					'before'    => '2026-10-31 23:59:59',
					'inclusive' => true,
					'column'    => 'datetime_start',
				),
				'kept',
			),
			$result['date_query']
		);

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'after', '2026-10-01' );
		$request->set_param( 'before', '2026-10-31' );
		$result = $instance->rest_post_type_query( array( 'post_type' => 'post' ), $request );

		$this->assertSame(
			array(
				array(
					'after'     => '2026-10-01 00:00:00',
					'before'    => '2026-10-31 23:59:59',
					'inclusive' => true,
				),
			),
			$result['date_query'],
			'Failed to assert the after and before parameters for posts.'
		);

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', '2026-10-01' );
		$request->set_param( 'end_date', array( 'not', 'a', 'date' ) );

		$this->assertArrayNotHasKey(
			'date_query',
			$instance->rest_post_type_query( array(), $request ),
			'Failed to assert no date query without an end date.'
		);
	}

	/**
	 * Get the date clause that a calendar REST request for a range of events gets.
	 *
	 * @since TBD
	 *
	 * @param string $start_date The `start_date` parameter.
	 * @param string $end_date   The `end_date` parameter.
	 *
	 * @return array<string, mixed>|null The date clause, or null without one.
	 */
	private function get_rest_date_clause( string $start_date, string $end_date ): ?array {
		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', $start_date );
		$request->set_param( 'end_date', $end_date );

		$args = Calendar_Query::get_instance()->rest_post_type_query(
			array( 'post_type' => Event::POST_TYPE ),
			$request
		);

		return $args['date_query'][0] ?? null;
	}

	/**
	 * Get the starts of a weekly event's occurrences that a calendar REST request for a range lists.
	 *
	 * @since TBD
	 *
	 * @param string $start_date The `start_date` parameter.
	 * @param string $end_date   The `end_date` parameter.
	 *
	 * @return string[]|null The starts, or null without `gatherpress_occurrences`.
	 */
	private function get_rest_occurrence_starts( string $start_date, string $end_date ): ?array {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2027-01-06',
					'ends_on'   => null,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 90,
				),
			)
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'contributor' ) ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( '_fields', 'gatherpress_occurrences' );
		$request->set_param( 'start_date', $start_date );
		$request->set_param( 'end_date', $end_date );

		$data = Calendar_Query::get_instance()
			->add_rest_occurrences( new WP_REST_Response( array() ), get_post( $post_id ), $request )
			->get_data();

		return isset( $data['gatherpress_occurrences'] )
			? array_column( $data['gatherpress_occurrences'], 'start' )
			: null;
	}

	/**
	 * Ranges that a calendar REST request ignores.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string, 1: string}> Start and end dates.
	 */
	public function data_ignored_rest_ranges(): array {
		return array(
			'relative start'  => array( '-100 years', '2027-12-31' ),
			'relative end'    => array( '2027-01-01', '+100 years' ),
			'impossible date' => array( '2027-01-01', '2027-13-45' ),
			'month only'      => array( '2027-02', '2027-12-31' ),
			'reversed range'  => array( '2027-02-28', '2027-02-01' ),
		);
	}

	/**
	 * Dates that aren't Y-m-d, or that are in reverse, give no date clause and no occurrences.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_ignored_rest_ranges
	 * @covers ::add_rest_occurrences
	 * @covers ::build_rest_date_clause
	 * @covers ::resolve_rest_date_param
	 *
	 * @param string $start_date The `start_date` parameter.
	 * @param string $end_date   The `end_date` parameter.
	 *
	 * @return void
	 */
	public function test_rest_range_ignores_invalid_dates( string $start_date, string $end_date ): void {
		$this->assertNull(
			$this->get_rest_date_clause( $start_date, $end_date ),
			'Failed to assert no date clause.'
		);
		$this->assertNull(
			$this->get_rest_occurrence_starts( $start_date, $end_date ),
			'Failed to assert no occurrences.'
		);
	}

	/**
	 * A range of centuries ends after the 12 months that the longest calendar view shows.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_occurrences
	 * @covers ::build_rest_date_clause
	 *
	 * @return void
	 */
	public function test_rest_range_is_capped_at_the_longest_view(): void {
		$clause = $this->get_rest_date_clause( '1000-01-01', '9999-12-31' );

		$this->assertSame( '1000-01-01 00:00:00', $clause['after'] );
		$this->assertSame( '1000-12-31 23:59:59', $clause['before'] );

		$starts = $this->get_rest_occurrence_starts( '2027-01-01', '9999-12-31' );

		$this->assertCount( 52, $starts, 'Failed to assert the occurrences of 12 months.' );
		$this->assertSame( '2027-12-29 19:00:00', end( $starts ) );

		// Year 10000 sorts before 9999 as a string, so the cap must compare dates.
		$clause = $this->get_rest_date_clause( '9999-12-01', '9999-12-31' );

		$this->assertSame( '9999-12-31 23:59:59', $clause['before'] );
	}

	/**
	 * Every view and number of units that a calendar offers keeps its whole range.
	 *
	 * @since TBD
	 *
	 * @covers ::build_rest_date_clause
	 *
	 * @return void
	 */
	public function test_rest_range_keeps_every_calendar_view(): void {
		foreach ( Date_Range::MAX_UNITS as $view_type => $max_units ) {
			for ( $unit_count = 1; $unit_count <= $max_units; $unit_count++ ) {
				// From this month, 12 months include February 29.
				$range  = Date_Range::from_attributes(
					array(
						'viewType'     => $view_type,
						'unitCount'    => $unit_count,
						'selectedDate' => '2027-03-31',
					)
				);
				$clause = $this->get_rest_date_clause( $range->start_date, $range->end_date );

				$this->assertSame(
					array( $range->start_date . ' 00:00:00', $range->end_date . ' 23:59:59' ),
					array( $clause['after'], $clause['before'] ),
					"Failed to assert the range of {$unit_count} units of the {$view_type} view."
				);
			}
		}
	}

	/**
	 * Coverage for allow_core_pagination with Query blocks.
	 *
	 * @covers ::allow_core_pagination
	 * @covers ::paginate_query_block
	 * @covers ::remember_query_block
	 *
	 * @return void
	 */
	public function test_allow_core_pagination_for_query_blocks(): void {
		$instance = Calendar_Query::get_instance();
		$plain    = array(
			'blockName'   => 'core/query',
			'attrs'       => array( 'query' => array( 'perPage' => 1 ) ),
			'innerBlocks' => array(),
		);

		$this->assertSame(
			$plain,
			$instance->allow_core_pagination( $plain, $plain ),
			'Failed to assert a plain Query Loop is unchanged.'
		);

		$no_query = $this->get_calendar_query_block( array( 'queryId' => 5 ) );
		$this->assertSame( $no_query, $instance->allow_core_pagination( $no_query, $no_query ) );
		$this->assertSame(
			array( 5 => array( null ) ),
			Utility::get_hidden_property( $instance, 'calendar_queries' ),
			'Failed to assert a Query block without a query records null.'
		);

		Utility::set_and_get_hidden_property( $instance, 'calendar_queries', array() );

		$this->set_url_params( array( 'query-5-page' => '2' ) );
		$block = $this->get_calendar_query_block(
			array(
				'queryId' => 5,
				'query'   => array( 'perPage' => 1 ),
			)
		);
		$query = $instance->allow_core_pagination( $block, $block )['attrs']['query'];

		$this->assertTrue( $query[ Query_Builder::CALENDAR_QUERY_PARAM ] );
		$this->assertSame( 'month', $query[ Query_Builder::CALENDAR_QUERY_VIEW_TYPE ] );
		$this->assertSame(
			'2026-11-01',
			$query[ Query_Builder::CALENDAR_QUERY_START_DATE ],
			'Failed to assert page 2 is the next month.'
		);
		$this->assertSame( '2026-11-30', $query[ Query_Builder::CALENDAR_QUERY_END_DATE ] );
		$this->assertSame( 'November 2026', $query[ Query_Builder::CALENDAR_QUERY_HEADING ] );
		$this->assertSame( '2026-10', $query[ Query_Builder::CALENDAR_QUERY_PREVIOUS ] );
		$this->assertSame( '2026-12', $query[ Query_Builder::CALENDAR_QUERY_NEXT ] );
		$this->assertSame( array( 5 ), $this->get_calendar_query_ids() );
		$this->assertSame(
			array( $query ),
			Utility::get_hidden_property( $instance, 'calendar_queries' )[5],
			'Failed to assert the query is recorded with its date range.'
		);

		$nested = array(
			'blockName' => 'core/query',
			'attrs'     => array(
				'queryId' => 5,
				'query'   => array( 'perPage' => 1 ),
			),
		);
		$instance->allow_core_pagination( $nested, $nested );

		$this->assertSame(
			array( $query, null ),
			Utility::get_hidden_property( $instance, 'calendar_queries' )[5],
			'Failed to assert a Query block without a calendar records null.'
		);

		$this->set_url_params(
			array(
				'query-5-page' => '2',
				'query-5-date' => '2026-03',
			)
		);
		$query = $instance->allow_core_pagination( $block, $block )['attrs']['query'];

		$this->assertSame(
			'2026-03-01',
			$query[ Query_Builder::CALENDAR_QUERY_START_DATE ],
			'Failed to assert the requested date wins over the page.'
		);
		$this->assertSame( '2026-02', $query[ Query_Builder::CALENDAR_QUERY_PREVIOUS ] );
		$this->assertSame( '2026-04', $query[ Query_Builder::CALENDAR_QUERY_NEXT ] );

		$events = $this->get_calendar_query_block(
			array(
				'queryId' => 5,
				'query'   => array( 'postType' => Event::POST_TYPE ),
			)
		);

		$this->set_url_params( array( 'query-5-date' => gmdate( 'Y-m', strtotime( 'first day of +2 months' ) ) ) );
		$query = $instance->allow_core_pagination( $events, $events )['attrs']['query'];

		$this->assertSame(
			gmdate( 'Y-m', strtotime( 'first day of +3 months' ) ),
			$query[ Query_Builder::CALENDAR_QUERY_NEXT ],
			'Failed to assert a calendar of events has a Next link within the limit.'
		);

		$this->set_url_params( array( 'query-5-date' => gmdate( 'Y-m', strtotime( 'first day of +10 years' ) ) ) );
		$query = $instance->allow_core_pagination( $events, $events )['attrs']['query'];

		$this->assertNull(
			$query[ Query_Builder::CALENDAR_QUERY_NEXT ],
			'Failed to assert the Next link stops past the limit, with no later event.'
		);
		$this->assertIsString( $query[ Query_Builder::CALENDAR_QUERY_PREVIOUS ] );

		$this->set_url_params(
			array(
				'query-5-page' => '2',
				'query-5-date' => '2026-03',
			)
		);
		$block = $this->get_calendar_query_block( array( 'query' => array() ) );
		$query = $instance->allow_core_pagination( $block, $block )['attrs']['query'];

		$this->assertSame( '2026-10-01', $query[ Query_Builder::CALENDAR_QUERY_START_DATE ] );
		$this->assertSame(
			array( 5 ),
			$this->get_calendar_query_ids(),
			'Failed to assert a Query block without a queryId is not recorded.'
		);
	}

	/**
	 * Coverage for allow_core_pagination with calendar blocks.
	 *
	 * @covers ::allow_core_pagination
	 * @covers ::paginate_calendar_block
	 *
	 * @return void
	 */
	public function test_allow_core_pagination_for_calendar_blocks(): void {
		$instance = Calendar_Query::get_instance();
		$calendar = array(
			'blockName' => 'gatherpress/calendar',
			'attrs'     => array( 'viewType' => 'day' ),
		);

		$this->assertSame(
			$calendar,
			$instance->allow_core_pagination( $calendar, $calendar ),
			'Failed to assert no change without a parent.'
		);

		$plain_parent = new WP_Block(
			array(
				'blockName' => 'core/query',
				'attrs'     => array( 'query' => array( 'perPage' => 1 ) ),
			)
		);
		$this->assertSame( $calendar, $instance->allow_core_pagination( $calendar, $calendar, $plain_parent ) );

		$parent = new WP_Block(
			array(
				'blockName' => 'core/query',
				'attrs'     => array(
					'query' => array(
						Query_Builder::CALENDAR_QUERY_START_DATE => '2026-11-01',
						Query_Builder::CALENDAR_QUERY_VIEW_TYPE  => 'week',
					),
				),
			)
		);
		$attrs  = $instance->allow_core_pagination( $calendar, $calendar, $parent )['attrs'];

		$this->assertSame( '2026-11-01', $attrs['selectedDate'] );
		$this->assertSame( 'week', $attrs['viewType'] );

		$parent = new WP_Block(
			array(
				'blockName' => 'core/query',
				'attrs'     => array(
					'query' => array( Query_Builder::CALENDAR_QUERY_START_DATE => '2026-11-01' ),
				),
			)
		);

		$this->assertSame(
			'day',
			$instance->allow_core_pagination( $calendar, $calendar, $parent )['attrs']['viewType'],
			'Failed to assert the view type of the block is kept.'
		);

		$no_attrs = array( 'blockName' => 'gatherpress/calendar' );
		$attrs    = $instance->allow_core_pagination( $no_attrs, $no_attrs, $parent )['attrs'];

		$this->assertSame( 'month', $attrs['viewType'] );

		$parent = new WP_Block(
			array(
				'blockName' => 'core/query',
				'attrs'     => array(
					'query' => array(
						Query_Builder::CALENDAR_QUERY_START_DATE => '2026-11-01',
						Query_Builder::CALENDAR_QUERY_VIEW_TYPE  => 5,
					),
				),
			)
		);

		$this->assertSame(
			'month',
			$instance->allow_core_pagination( $calendar, $calendar, $parent )['attrs']['viewType'],
			'Failed to assert a view type that is not a string becomes month.'
		);
	}

	/**
	 * Coverage for render_pagination_link.
	 *
	 * @covers ::render_pagination_link
	 * @covers ::get_calendar_query
	 * @covers ::pagination_label
	 * @covers ::enhance_pagination_link
	 *
	 * @return void
	 */
	public function test_render_pagination_link(): void {
		$instance = Calendar_Query::get_instance();
		$core     = '<a href="?query-5-page=2" class="wp-block-query-pagination-next">Next Page</a>';
		$dates    = array(
			Query_Builder::CALENDAR_QUERY_PARAM    => true,
			Query_Builder::CALENDAR_QUERY_PREVIOUS => '2026-09',
			Query_Builder::CALENDAR_QUERY_NEXT     => '2026-11',
		);
		$plain    = array(
			'queryId' => 5,
			'query'   => array( 'perPage' => 1 ),
		);
		$next     = new WP_Block( array( 'blockName' => 'core/query-pagination-next' ), $plain );
		$other    = new WP_Block( array( 'blockName' => 'core/paragraph' ), array( 'query' => $dates ) );

		$this->assertSame(
			'<p>Text</p>',
			$instance->render_pagination_link( '<p>Text</p>', array(), $other ),
			'Failed to assert another block is unchanged.'
		);

		$this->assertSame(
			$core,
			$instance->render_pagination_link( $core, array(), $next ),
			'Failed to assert a plain Query Loop keeps core\'s link.'
		);

		$_SERVER['REQUEST_URI'] = '/calendar/?query-5-page=3&other=1';
		Utility::set_and_get_hidden_property( $instance, 'calendar_queries', array( 5 => array( $dates, null ) ) );

		$this->assertSame(
			$core,
			$instance->render_pagination_link( $core, array(), $next ),
			'Failed to assert a plain Query Loop inside a calendar\'s Query block keeps core\'s link.'
		);

		Utility::set_and_get_hidden_property( $instance, 'calendar_queries', array( 5 => array( $dates ) ) );

		$link = $instance->render_pagination_link( $core, array(), $next );

		$this->assertStringContainsString( 'href="/calendar/?other=1&#038;query-5-date=2026-11"', $link );
		$this->assertStringContainsString( 'class="wp-block-query-pagination-next"', $link );
		$this->assertStringContainsString( '>Next Page</a>', $link, 'Failed to assert core\'s default label.' );
		$this->assertStringNotContainsString( 'data-wp-on--click', $link );

		$previous = new WP_Block(
			array(
				'blockName' => 'core/query-pagination-previous',
				'attrs'     => array( 'label' => 'Previous <b>Month</b>' ),
			),
			array(
				'queryId'            => 5,
				'query'              => $dates,
				'paginationArrow'    => 'chevron',
				'showLabel'          => false,
				'enhancedPagination' => true,
			)
		);
		$link     = $instance->render_pagination_link( '', array(), $previous );

		$this->assertStringContainsString( 'query-5-date=2026-09', $link, 'Failed to assert a first page link.' );
		$this->assertStringContainsString( 'aria-label="Previous &lt;b&gt;Month&lt;/b&gt;"', $link );
		$this->assertStringContainsString( '>«</span></a>', $link, 'Failed to assert only the arrow shows.' );
		$this->assertStringContainsString( 'data-wp-key="query-pagination-previous"', $link );
		$this->assertStringContainsString( 'data-wp-on--click="core/query::actions.navigate"', $link );
		$this->assertStringContainsString( 'data-wp-on--mouseenter="core/query::actions.prefetch"', $link );
		$this->assertStringContainsString( 'data-wp-watch="core/query::callbacks.prefetch"', $link );

		$shown = new WP_Block(
			array(
				'blockName' => 'core/query-pagination-next',
				'attrs'     => array( 'label' => 'Next Month' ),
			),
			array(
				'query'           => $dates,
				'paginationArrow' => 'arrow',
			)
		);
		$link  = $instance->render_pagination_link( '', array(), $shown );
		$zero  = new WP_Block(
			array(
				'blockName' => 'core/query-pagination-next',
				'attrs'     => array( 'label' => '0' ),
			),
			array( 'query' => $dates )
		);

		$this->assertStringContainsString(
			'>Next Page</a>',
			$instance->render_pagination_link( '', array(), $zero ),
			'Failed to assert a label of 0 shows core\'s default label, as core does.'
		);

		$this->assertStringContainsString( 'query-date=2026-11', $link, 'Failed to assert the key without a queryId.' );
		$this->assertStringContainsString( 'Next Month<span', $link, 'Failed to assert the arrow follows the label.' );
		$this->assertStringContainsString( 'query-5-page=3', $link, 'Failed to assert another Query\'s page stays.' );
		$this->assertStringNotContainsString( 'aria-label', $link );

		$undated = new WP_Block(
			array( 'blockName' => 'core/query-pagination-next' ),
			array( 'query' => array( Query_Builder::CALENDAR_QUERY_PARAM => true ) )
		);

		$this->assertSame(
			$core,
			$instance->render_pagination_link( $core, array(), $undated ),
			'Failed to assert a calendar query without dates keeps core\'s link.'
		);

		$last = new WP_Block(
			array( 'blockName' => 'core/query-pagination-next' ),
			array(
				'query' => array(
					Query_Builder::CALENDAR_QUERY_PARAM => true,
					Query_Builder::CALENDAR_QUERY_NEXT  => null,
				),
			)
		);

		$this->assertSame(
			'',
			$instance->render_pagination_link( $core, array(), $last ),
			'Failed to assert no link after year 9999.'
		);
	}

	/**
	 * Coverage for forget_calendar_query.
	 *
	 * @covers ::forget_calendar_query
	 *
	 * @return void
	 */
	public function test_forget_calendar_query(): void {
		$instance = Calendar_Query::get_instance();
		$calendar = array( Query_Builder::CALENDAR_QUERY_PARAM => true );
		$block    = array(
			'blockName' => 'core/query',
			'attrs'     => array( 'queryId' => 5 ),
		);

		Utility::set_and_get_hidden_property( $instance, 'calendar_queries', array( 5 => array( $calendar, null ) ) );

		$this->assertSame( '<div>plain</div>', $instance->forget_calendar_query( '<div>plain</div>', $block ) );
		$this->assertSame(
			array( $calendar ),
			Utility::get_hidden_property( $instance, 'calendar_queries' )[5],
			'Failed to assert the Query block around it is found again.'
		);
		$this->assertSame( '', $instance->forget_calendar_query( '', array( 'blockName' => 'core/query' ) ) );
		$this->assertSame(
			'',
			$instance->forget_calendar_query(
				'',
				array(
					'blockName' => 'core/query',
					'attrs'     => array( 'queryId' => 6 ),
				)
			),
			'Failed to assert a queryId that was not recorded changes nothing.'
		);
		$this->assertSame( array( 5 ), $this->get_calendar_query_ids() );

		$this->assertSame( '<div>cal</div>', $instance->forget_calendar_query( '<div>cal</div>', $block ) );
		$this->assertSame(
			array(),
			$this->get_calendar_query_ids(),
			'Failed to assert the calendar query is forgotten.'
		);
	}

	/**
	 * Coverage for hide_query_pagination_numbers.
	 *
	 * @covers ::hide_query_pagination_numbers
	 *
	 * @return void
	 */
	public function test_hide_query_pagination_numbers(): void {
		$instance = Calendar_Query::get_instance();
		$numbers  = '<div class="wp-block-query-pagination-numbers">1 2</div>';
		$marked   = $this->get_block(
			'core/query-pagination-numbers',
			array( 'query' => array( Query_Builder::CALENDAR_QUERY_PARAM => true ) )
		);
		$plain    = $this->get_block(
			'core/query-pagination-numbers',
			array(
				'queryId' => 5,
				'query'   => array( 'perPage' => 3 ),
			)
		);

		$this->assertSame( '', $instance->hide_query_pagination_numbers( $numbers, array(), $marked ) );
		$this->assertSame(
			$numbers,
			$instance->hide_query_pagination_numbers( $numbers, array(), $plain ),
			'Failed to assert a plain Query Loop keeps its numbers.'
		);

		Utility::set_and_get_hidden_property(
			$instance,
			'calendar_queries',
			array( 5 => array( array( Query_Builder::CALENDAR_QUERY_PARAM => true ) ) )
		);

		$this->assertSame( '', $instance->hide_query_pagination_numbers( $numbers, array(), $plain ) );
	}

	/**
	 * A calendar query renders no Page Numbers, and a plain Query Loop keeps them.
	 *
	 * @covers ::hide_query_pagination_numbers
	 *
	 * @return void
	 */
	public function test_rendered_page_numbers(): void {
		$this->mock->post( array( 'post_title' => 'Zyxcalendarnumbers one' ) )->get();
		$this->mock->post( array( 'post_title' => 'Zyxcalendarnumbers two' ) )->get();

		$query      = '"query":{"perPage":1,"postType":"post","search":"Zyxcalendarnumbers","inherit":false}';
		$pagination = '<!-- wp:query-pagination --><!-- wp:query-pagination-numbers /--><!-- /wp:query-pagination -->';
		$calendar   = do_blocks(
			'<!-- wp:query {"queryId":8,' . $query . '} --><div class="wp-block-query">'
				. '<!-- wp:gatherpress/calendar {"selectedDate":"2026-10-15"} /-->' . $pagination
				. '</div><!-- /wp:query -->'
		);
		$plain      = do_blocks(
			'<!-- wp:query {"queryId":7,' . $query . '} --><div class="wp-block-query">' . $pagination
				. '</div><!-- /wp:query -->'
		);

		$this->assertStringNotContainsString(
			'page-numbers',
			$calendar,
			'Failed to assert the calendar has no page numbers.'
		);
		$this->assertStringContainsString(
			'page-numbers',
			$plain,
			'Failed to assert the plain Query Loop keeps them.'
		);
	}

	/**
	 * Coverage for query_loop_block_query_vars.
	 *
	 * @covers ::query_loop_block_query_vars
	 * @covers ::is_calendar_query_context
	 *
	 * @return void
	 */
	public function test_query_loop_block_query_vars(): void {
		$instance = Calendar_Query::get_instance();
		$query    = array( 'post_type' => 'post' );
		$block    = $this->get_block(
			'core/post-template',
			array(
				'queryId' => 5,
				'query'   => array( 'perPage' => 3 ),
			)
		);

		$this->assertSame(
			$query,
			$instance->query_loop_block_query_vars( $query, $block ),
			'Failed to assert a plain Query Loop is unchanged.'
		);

		Utility::set_and_get_hidden_property(
			$instance,
			'calendar_queries',
			array( 5 => array( array( Query_Builder::CALENDAR_QUERY_PARAM => true ) ) )
		);

		$received = null;
		$callback = static function ( $query_args, $block_query ) use ( &$received ) {
			$received = $block_query;

			return array_merge( $query_args, array( 'extra' => 'value' ) );
		};
		add_filter( 'gatherpress_query_loop_vars', $callback, 99, 2 );

		$result = $instance->query_loop_block_query_vars( $query, $block );

		remove_filter( 'gatherpress_query_loop_vars', $callback, 99 );

		$this->assertSame( 'post', $result['post_type'] );
		$this->assertTrue( $result[ Query_Builder::CALENDAR_QUERY_PARAM ] );
		$this->assertSame( 'value', $result['extra'] );
		$this->assertSame( array( 'perPage' => 3 ), $received, 'Failed to assert the filter gets the block query.' );

		$broken = static function () {
			return 'not an array';
		};
		add_filter( 'gatherpress_query_loop_vars', $broken, 99 );

		$no_query_block = $this->get_block( 'core/post-template', array( 'queryId' => 5 ) );
		$result         = $instance->query_loop_block_query_vars( $query, $no_query_block );

		remove_filter( 'gatherpress_query_loop_vars', $broken, 99 );

		$this->assertSame(
			array(
				'post_type'                         => 'post',
				Query_Builder::CALENDAR_QUERY_PARAM => true,
			),
			$result
		);
	}

	/**
	 * Coverage for allow_core_pagination with other blocks.
	 *
	 * @covers ::allow_core_pagination
	 *
	 * @return void
	 */
	public function test_allow_core_pagination_leaves_other_blocks(): void {
		$next   = array(
			'blockName' => 'core/query-pagination-next',
			'attrs'     => array(),
		);
		$parent = $this->get_block(
			'core/query-pagination',
			array( 'query' => array( Query_Builder::CALENDAR_QUERY_PARAM => true ) )
		);

		$this->assertSame( $next, Calendar_Query::get_instance()->allow_core_pagination( $next, $next, $parent ) );
	}

	/**
	 * A plain Query Loop inside or after a calendar keeps its own pagination.
	 *
	 * The calendar's Query block is inside a Group, so its pagination blocks get their
	 * `query` context from attributes that WordPress read before `render_block_data` ran.
	 * The plain Query Loop inside it and the last one have the same queryId as the calendar,
	 * as in an archive that shows the content of several posts.
	 *
	 * @covers ::allow_core_pagination
	 * @covers ::forget_calendar_query
	 * @covers ::query_loop_block_query_vars
	 * @covers ::render_pagination_link
	 * @covers ::get_calendar_query
	 *
	 * @return void
	 */
	public function test_rendered_pagination(): void {
		// Both Query Loops search for this one post, so a plain Query Loop has 1 page.
		$this->mock->post( array( 'post_title' => 'Zyxcalendarpagination' ) )->get();

		$query      = '"query":{"perPage":1,"postType":"post","search":"Zyxcalendarpagination","inherit":false}';
		$pagination = '<!-- wp:query-pagination --><!-- wp:query-pagination-previous /-->'
			. '<!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->';
		$content    = '<!-- wp:group --><div class="wp-block-group">'
			. '<!-- wp:query {"queryId":8,' . $query . '} -->'
			. '<div class="wp-block-query"><!-- wp:gatherpress/calendar {"selectedDate":"2026-10-15"} /-->'
			. '<!-- wp:query {"queryId":8,' . $query . '} -->'
			. '<div class="wp-block-query">' . $pagination . '</div><!-- /wp:query -->'
			. $pagination . '</div><!-- /wp:query --></div><!-- /wp:group -->'
			. '<!-- wp:query {"queryId":7,' . $query . '} -->'
			. '<div class="wp-block-query">' . $pagination . '</div><!-- /wp:query -->'
			. '<!-- wp:query {"queryId":8,' . $query . '} -->'
			. '<div class="wp-block-query">' . $pagination . '</div><!-- /wp:query -->';
		$output     = do_blocks( $content );

		$this->assertSame(
			1,
			substr_count( $output, 'query-8-date=2026-11' ),
			'Failed to assert only the calendar with queryId 8 links to the next month.'
		);
		$this->assertSame(
			1,
			substr_count( $output, 'query-8-date=2026-09' ),
			'Failed to assert the calendar links to the month before on its first page.'
		);
		$this->assertStringNotContainsString( 'query-7-', $output, 'Failed to assert a plain Query Loop is unlinked.' );
		$this->assertStringNotContainsString( 'query-8-page', $output );
		$this->assertSame(
			array(),
			$this->get_calendar_query_ids(),
			'Failed to assert no queryId is left after rendering.'
		);
	}

	/**
	 * A calendar moves from the date its links ask for, and an older page link still works.
	 *
	 * @covers ::paginate_query_block
	 * @covers ::render_pagination_link
	 *
	 * @return void
	 */
	public function test_rendered_requested_date(): void {
		$query    = '"query":{"perPage":1,"postType":"post","inherit":false}';
		$calendar = '<!-- wp:query {"queryId":5,' . $query . '} --><div class="wp-block-query">'
			. '<!-- wp:gatherpress/calendar {"selectedDate":"2026-10-15","dateModifier":4} /-->'
			. '<!-- wp:query-pagination --><!-- wp:query-pagination-previous /-->'
			. '<!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->'
			. '</div><!-- /wp:query -->';

		$this->set_url_params( array( 'query-5-page' => '3' ) );
		$output = do_blocks( $calendar );

		$this->assertStringContainsString( 'query-5-date=2027-03', $output, 'Failed to assert page 3 links back.' );
		$this->assertStringContainsString( 'query-5-date=2027-05', $output );

		$this->set_url_params( array( 'query-5-date' => '2025-12' ) );
		$output = do_blocks( $calendar );

		$this->assertStringContainsString( 'December 2025', $output, 'Failed to assert the requested month shows.' );
		$this->assertStringContainsString( 'query-5-date=2025-11', $output );
		$this->assertStringContainsString( 'query-5-date=2026-01', $output );
	}

	/**
	 * A hidden Previous Page or Next Page block of a calendar stays hidden.
	 *
	 * @covers ::render_pagination_link
	 *
	 * @return void
	 */
	public function test_rendered_hidden_pagination(): void {
		$output = do_blocks(
			'<!-- wp:query {"queryId":5,"query":{"perPage":1,"postType":"post","inherit":false}} -->'
			. '<div class="wp-block-query"><!-- wp:gatherpress/calendar {"selectedDate":"2026-10-15"} /-->'
			. '<!-- wp:query-pagination --><!-- wp:query-pagination-previous '
			. '{"metadata":{"blockVisibility":false}} /--><!-- wp:query-pagination-next /-->'
			. '<!-- /wp:query-pagination --></div><!-- /wp:query -->'
		);

		$this->assertStringNotContainsString(
			'query-5-date=2026-09',
			$output,
			'Failed to assert Previous stays hidden.'
		);
		$this->assertStringContainsString( 'query-5-date=2026-11', $output );
	}
}
