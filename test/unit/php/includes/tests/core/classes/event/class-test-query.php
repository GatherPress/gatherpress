<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Query.
 *
 * @package GatherPress\Core\Event
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Event;

use DateTime;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Query as Occurrence_Query;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use stdClass;
use WP_Query;
use WP_User;

/**
 * Class Test_Query.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Query
 */
class Test_Query extends Base {

	/**
	 * Coverage for setup_hooks method.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Query::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'pre_get_posts',
				'priority' => 10,
				'callback' => array( $instance, 'prepare_event_query_before_execution' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'posts_clauses',
				'priority' => 9,
				'callback' => array( $instance, 'adjust_admin_event_sorting' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'posts_clauses',
				'priority' => 10,
				'callback' => array( $instance, 'adjust_event_date_window_sql' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'posts_clauses',
				'priority' => 11,
				'callback' => array( $instance, 'join_occurrence_index' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_previous_post_join',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_join' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_next_post_join',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_join' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_previous_post_where',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_where' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_next_post_where',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_where' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_previous_post_sort',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_sort' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_next_post_sort',
				'priority' => 10,
				'callback' => array( $instance, 'get_adjacent_post_sort' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for get_upcoming_events method.
	 *
	 * @covers ::get_upcoming_events
	 * @covers ::adjust_sorting_for_upcoming_events
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_upcoming_events(): void {
		$instance = Query::get_instance();
		$response = $instance->get_upcoming_events();

		$this->assertEmpty( $response->posts, 'Failed to assert that posts array is empty.' );
		$this->assertSame( 5, $response->query['posts_per_page'], 'Failed to assert post per page limit.' );

		$post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$event = new Event( $post->ID );
		$date  = new \DateTime( 'tomorrow' );

		$params = array(
			'datetime_start' => $date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->modify( '+1 day' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$event->save_datetimes( $params );

		$response = $instance->get_upcoming_events( 1 );

		$this->assertSame( $response->posts[0], $post->ID, 'Failed to assert that event ID is in array.' );
		$this->assertSame( 1, $response->query['posts_per_page'], 'Failed to assert post per page limit.' );
		$this->assertSame(
			'upcoming',
			$response->query['gatherpress_event_query'],
			'Failed to assert query is upcoming.'
		);
		$this->assertContains(
			'gatherpress_event',
			(array) $response->query['post_type'],
			'Failed to assert post type includes gatherpress_event.'
		);
	}

	/**
	 * Coverage for get_past_events method.
	 *
	 * @covers ::get_past_events
	 * @covers ::adjust_sorting_for_past_events
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_past_events(): void {
		$instance = Query::get_instance();
		$response = $instance->get_past_events();

		$this->assertEmpty( $response->posts, 'Failed to assert that posts array is empty.' );
		$this->assertSame( 5, $response->query['posts_per_page'], 'Failed to assert post per page limit.' );

		$post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$event = new Event( $post->ID );
		$date  = new DateTime( 'yesterday' );

		$params = array(
			'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$event->save_datetimes( $params );

		$response = $instance->get_past_events( 1 );

		$this->assertSame( $response->posts[0], $post->ID, 'Failed to assert that event ID is in array.' );
		$this->assertSame( 1, $response->query['posts_per_page'], 'Failed to assert post per page limit.' );
		$this->assertSame(
			'past',
			$response->query['gatherpress_event_query'],
			'Failed to assert query is past.'
		);
		$this->assertContains(
			'gatherpress_event',
			(array) $response->query['post_type'],
			'Failed to assert post type includes gatherpress_event.'
		);
	}

	/**
	 * Coverage for get_events_list method.
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list(): void {
		$instance = Query::get_instance();
		$post_1   = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$post_2   = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$event_1  = new Event( $post_1->ID );
		$event_2  = new Event( $post_2->ID );
		$date     = new DateTime( 'yesterday' );
		$params   = array(
			'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$event_1->save_datetimes( $params );
		$event_2->save_datetimes( $params );

		wp_insert_term(
			'Unit Test Venue',
			Venue::TAXONOMY,
			array(
				'slug' => '_unit-test-venue',
			)
		);
		$topic = wp_insert_term(
			'Unit Test Topic',
			Topic::TAXONOMY,
			array(
				'slug' => 'unit-test-topic',
			)
		);

		wp_set_post_terms( $post_1->ID, $topic['term_id'], Topic::TAXONOMY );
		wp_set_post_terms( $post_1->ID, '_unit-test-venue', Venue::TAXONOMY );

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'past',
				'number'          => 2,
				'topics'          => array( 'unit-test-topic' ),
				'venues'          => array( '_unit-test-venue' ),
			)
		);

		$this->assertContains( $post_1->ID, $results->posts, 'Failed to assert that post ID was in array.' );
		$this->assertNotContains( $post_2->ID, $results->posts, 'Failed to assert that post ID was not in array.' );

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'past',
				'number'          => 2,
				'topics'          => array( 'unit-test-topic' ),
			)
		);

		$this->assertContains( $post_1->ID, $results->posts, 'Failed to assert that post ID was in array.' );
		$this->assertNotContains( $post_2->ID, $results->posts, 'Failed to assert that post ID was not in array.' );

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'past',
				'number'          => 2,
				'venues'          => array( '_unit-test-venue' ),
			)
		);

		$this->assertContains( $post_1->ID, $results->posts, 'Failed to assert that post ID was in array.' );
		$this->assertNotContains( $post_2->ID, $results->posts, 'Failed to assert that post ID was not in array.' );
	}

	/**
	 * Coverage for the args array signature of get_events_list.
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_defaults_to_array_args(): void {
		$instance = Query::get_instance();

		$results = $instance->get_events_list( array( 'event_list_type' => 'past' ) );

		$this->assertSame( 'past', $results->query[ Query::EVENT_QUERY_PARAM ] );
		$this->assertSame( 5, $results->query['posts_per_page'] );
		$this->assertSame( 'DESC', $results->query['order'] );
	}

	/**
	 * Coverage for an empty args array falling back to every default.
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_empty_args_array(): void {
		$instance = Query::get_instance();

		$results = $instance->get_events_list( array() );

		$this->assertSame( '', $results->query[ Query::EVENT_QUERY_PARAM ] );
		$this->assertSame( 5, $results->query['posts_per_page'] );
		$this->assertSame( 'ASC', $results->query['order'] );
		$this->assertSame( array(), $results->query['tax_query'] );
	}

	/**
	 * Coverage for args of the wrong type falling back to defaults.
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_invalid_arg_types(): void {
		$instance = Query::get_instance();

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 123,
				'number'          => 'not-a-number',
				'topics'          => 'not-an-array',
				'venues'          => 42,
			)
		);

		$this->assertSame( '', $results->query[ Query::EVENT_QUERY_PARAM ] );
		$this->assertSame( 5, $results->query['posts_per_page'] );
		$this->assertSame( 'ASC', $results->query['order'] );
		$this->assertSame( array(), $results->query['tax_query'] );
	}

	/**
	 * Coverage for topic and venue slugs being cast to strings.
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_casts_slugs_to_strings(): void {
		$instance = Query::get_instance();

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'topics'          => array( 123 ),
			)
		);

		$this->assertSame( '123', $results->query['tax_query'][0]['terms'][0] );
	}

	/**
	 * Coverage for non-scalar slugs being dropped from the list.
	 *
	 * @covers ::get_events_list
	 * @covers ::normalize_slug_list
	 *
	 * @return void
	 */
	public function test_get_events_list_drops_non_scalar_slugs(): void {
		$instance = Query::get_instance();

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'topics'          => array( 'kept', array( 'nested' ), new stdClass() ),
			)
		);

		$this->assertSame( array( 'kept' ), $results->query['tax_query'][0]['terms'] );
	}

	/**
	 * Coverage for tax_query clauses of other taxonomies: they join the topic
	 * clause, and members that are not arrays are left out.
	 *
	 * @since TBD
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_tax_query(): void {
		$instance = Query::get_instance();
		$clause   = array(
			'taxonomy' => 'gp_test_language',
			'field'    => 'slug',
			'terms'    => array( 'japanese' ),
		);

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'topics'          => array( 'wordcamps' ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'tax_query'       => array( $clause, 'not-a-clause', 3 ),
			)
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => Topic::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array( 'wordcamps' ),
				),
				$clause,
			),
			$results->query['tax_query'],
			'Failed to assert the clause joins the topic clause and other members are left out.'
		);

		$results = $instance->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'tax_query'       => 'not-an-array', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			)
		);

		$this->assertSame(
			array(),
			$results->query['tax_query'],
			'Failed to assert a tax_query that is not an array adds no clause.'
		);
	}

	/**
	 * Coverage for normalize_slug_list rejecting a non-array value.
	 *
	 * @covers ::normalize_slug_list
	 *
	 * @return void
	 */
	public function test_normalize_slug_list_returns_empty_for_non_array(): void {
		$instance = Query::get_instance();

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'normalize_slug_list', array( 'not-an-array' ) )
		);
	}

	/**
	 * The query vars filter gets every upcoming or past event list, with its type and query.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_event_query_vars_filter(): void {
		$captured = array();
		$query    = new WP_Query();

		add_filter(
			'gatherpress_event_query_vars',
			static function ( array $query_vars, string $type, WP_Query $filtered ) use ( &$captured ): array {
				$captured              = array( $type, $filtered );
				$query_vars['orderby'] = 'title';

				return $query_vars;
			},
			10,
			3
		);

		$query->set( 'post_type', 'gatherpress_event' );
		$query->set( 'gatherpress_event_query', 'past' );
		Query::get_instance()->prepare_event_query_before_execution( $query );

		$this->assertSame( 'title', $query->get( 'orderby' ), 'The filtered vars should be the query\'s vars.' );
		$this->assertSame( 'past', $captured[0] );
		$this->assertSame( $query, $captured[1] );
	}

	/**
	 * A filter callback that returns nothing leaves the query as it was.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_event_query_vars_filter_ignores_a_missing_return(): void {
		$query = new WP_Query();

		add_filter( 'gatherpress_event_query_vars', '__return_null' );

		$query->set( 'post_type', 'gatherpress_event' );
		$query->set( 'gatherpress_event_query', 'upcoming' );
		Query::get_instance()->prepare_event_query_before_execution( $query );

		$this->assertSame( 'gatherpress_event', $query->get( 'post_type' ) );
		$this->assertSame( 'upcoming', $query->get( 'gatherpress_event_query' ) );
	}

	/**
	 * The query vars filter leaves queries that don't list events alone.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_event_query_vars_filter_skips_other_queries(): void {
		$called = false;
		$query  = new WP_Query();

		add_filter(
			'gatherpress_event_query_vars',
			static function ( array $query_vars ) use ( &$called ): array {
				$called = true;

				return $query_vars;
			}
		);

		$query->set( 'post_type', 'post' );
		Query::get_instance()->prepare_event_query_before_execution( $query );

		$this->assertFalse( $called );
	}

	/**
	 * A list reordered through the filter still only holds events in its date range.
	 *
	 * @covers ::get_events_list
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_event_query_vars_filter_keeps_the_date_range(): void {
		$upcoming = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$past     = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();

		( new Event( $upcoming->ID ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-01 10:00:00',
				'datetime_end'   => '2099-01-01 12:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		( new Event( $past->ID ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-01 10:00:00',
				'datetime_end'   => '2020-01-01 12:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		add_filter(
			'gatherpress_event_query_vars',
			static function ( array $query_vars ): array {
				$query_vars['orderby'] = 'title';

				return $query_vars;
			}
		);

		$results = Query::get_instance()->get_events_list( array( 'event_list_type' => 'upcoming' ) );

		$this->assertSame( 'title', $results->get( 'orderby' ) );
		$this->assertContains( $upcoming->ID, $results->posts );
		$this->assertNotContains( $past->ID, $results->posts, 'The upcoming date range should still apply.' );
	}

	/**
	 * Test query adjusted for upcoming events.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_for_upcoming_events(): void {
		$instance = Query::get_instance();
		$query    = new WP_Query();

		$query->set( 'post_type', 'gatherpress_event' );
		$query->set( 'gatherpress_event_query', 'upcoming' );
		$instance->prepare_event_query_before_execution( $query );

		$this->assertEquals(
			10,
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_upcoming_events' ) ),
			'Should add filter for upcoming events sorting'
		);

		$this->assertFalse(
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_past_events' ) ),
			'Should remove filter for past events sorting'
		);
	}

	/**
	 * Test query adjusted for past events.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_for_past_events(): void {
		$instance = Query::get_instance();
		$query    = new WP_Query();

		$query->set( 'post_type', 'gatherpress_event' );
		$query->set( 'gatherpress_event_query', 'past' );
		$instance->prepare_event_query_before_execution( $query );

		$this->assertEquals(
			10,
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_past_events' ) ),
			'Should add filter for past events sorting'
		);

		$this->assertFalse(
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_upcoming_events' ) ),
			'Should remove filter for upcoming events sorting'
		);
	}

	/**
	 * Test query adjusted for archive page.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_for_archive_page(): void {
		$instance = Query::get_instance();

		// Mock WP_Query with necessary properties.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->is_main_query     = true;
		$query->queried_object_id = 123;

		// Mock main query check.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'page_id' === $key ) {
						return 123;
					}
					return 'gatherpress_event_query' === $key ? 'past' : null;
				}
			);

		$page_data = array(
			'past_events' => wp_json_encode(
				array(
					(object) array( 'id' => 123 ),
				)
			),
		);

		add_option( 'gatherpress_settings', $page_data );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertTrue(
			$query->is_archive,
			'Should set is_archive to true'
		);

		$this->assertTrue(
			$query->is_post_type_archive,
			'Should set is_post_type_archive to true'
		);

		$this->assertFalse(
			$query->is_page,
			'Should set is_page to false'
		);

		$this->assertFalse(
			$query->is_singular,
			'Should set is_singular to false'
		);

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * When the "filter by event activity" toggle is on, the query is
	 * restricted to shadow-source posts whose shadow terms sit on an
	 * upcoming event.
	 *
	 * The resolved source post IDs are merged into `post__in`, so they
	 * still compose with the query loop's post_type and tax_query.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_restricts_to_upcoming_source_posts(): void {
		$instance = Query::get_instance();

		// Two shadow-source posts (venues) with shadow terms.
		$active_venue   = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'active-venue',
			)
		)->get();
		$inactive_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'inactive-venue',
			)
		)->get();

		// An upcoming event at the active venue.
		$upcoming_event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $upcoming_event->ID, '_active-venue', Venue::TAXONOMY );
		$event          = new Event( $upcoming_event->ID );
		$upcoming_start = new \DateTime( 'tomorrow' );
		$event->save_datetimes(
			array(
				'datetime_start' => $upcoming_start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $upcoming_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		// A past event at the inactive venue.
		$past_event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $past_event->ID, '_inactive-venue', Venue::TAXONOMY );
		$event      = new Event( $past_event->ID );
		$past_start = new \DateTime( 'yesterday' );
		$event->save_datetimes(
			array(
				'datetime_start' => $past_start->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $past_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertContains(
			$active_venue->ID,
			$query->get( 'post__in' ),
			'A source post with an upcoming event should be kept for the upcoming filter.'
		);
		$this->assertNotContains(
			$inactive_venue->ID,
			$query->get( 'post__in' ),
			'A source post with only past events should be dropped for the upcoming filter.'
		);
	}

	/**
	 * AQL passes the upcoming-only flag as the string literal `'upcoming'`.
	 * The pre_get_posts branch must coerce it the same way the integer 1 does
	 * — only the upcoming branch of the source-ID resolver is reachable from
	 * a non-coerced string.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_coerces_string_upcoming(): void {
		$instance = Query::get_instance();

		$active_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'string-upcoming-venue',
			)
		)->get();
		$past_venue   = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'string-past-venue',
			)
		)->get();

		$upcoming_event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $upcoming_event->ID, '_string-upcoming-venue', Venue::TAXONOMY );
		$event          = new Event( $upcoming_event->ID );
		$upcoming_start = new \DateTime( 'tomorrow' );
		$event->save_datetimes(
			array(
				'datetime_start' => $upcoming_start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $upcoming_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$past_event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $past_event->ID, '_string-past-venue', Venue::TAXONOMY );
		$event      = new Event( $past_event->ID );
		$past_start = new \DateTime( 'yesterday' );
		$event->save_datetimes(
			array(
				'datetime_start' => $past_start->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $past_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 'upcoming' );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertContains(
			$active_venue->ID,
			$query->get( 'post__in' ),
			'The string "upcoming" should coerce to the upcoming branch.'
		);
		$this->assertNotContains(
			$past_venue->ID,
			$query->get( 'post__in' ),
			'A source post with only past events should be dropped for the upcoming branch.'
		);
	}

	/**
	 * Defaults to upcoming events when the upcoming-only flag is absent.
	 *
	 * The REST layer injects a default of 1 via the `gatherpress_upcoming_events_only`
	 * schema entry, but the `pre_get_posts` branch reads the WP_Query var
	 * directly and must fall back the same way when no value has been set.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_defaults_to_upcoming_source_posts(): void {
		$instance = Query::get_instance();

		$active_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'default-upcoming-venue',
			)
		)->get();

		$event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $event->ID, '_default-upcoming-venue', Venue::TAXONOMY );
		$event          = new Event( $event->ID );
		$upcoming_start = new \DateTime( 'tomorrow' );
		$event->save_datetimes(
			array(
				'datetime_start' => $upcoming_start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $upcoming_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertContains(
			$active_venue->ID,
			$query->get( 'post__in' ),
			'An absent upcoming-only value should default to upcoming events.'
		);
	}

	/**
	 * Turning the "upcoming events only" toggle off keeps source posts whose
	 * events are all past, i.e. the archive view.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_keeps_past_source_posts_when_filter_applied(): void {
		$instance = Query::get_instance();

		$archived_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'archived-venue',
			)
		)->get();

		$past_event = $this->mock->post(
			array( 'post_type' => 'gatherpress_event' )
		)->get();
		wp_set_post_terms( $past_event->ID, '_archived-venue', Venue::TAXONOMY );
		$event      = new Event( $past_event->ID );
		$past_start = new \DateTime( 'yesterday' );
		$event->save_datetimes(
			array(
				'datetime_start' => $past_start->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $past_start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		// The string form covers the AQL path, which writes 'upcoming' as a
		// literal; both gate forms must coerce to the same result.
		$query->set( 'gatherpress_upcoming_events_only', 'past' );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertContains(
			$archived_venue->ID,
			$query->get( 'post__in' ),
			'A source post with only past events should be kept when the upcoming-only toggle is off.'
		);
	}

	/**
	 * A shadow-source post with no events attached is not a match for either
	 * activity state, so the query pins to an impossible ID and returns empty.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_pins_to_impossible_id_when_no_source_matches(): void {
		$instance = Query::get_instance();

		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'empty-venue',
			)
		);

		// No events reference _empty-venue.

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertSame(
			array( 0 ),
			$query->get( 'post__in' ),
			'No matching shadow-source posts should pin the query to an impossible ID.'
		);
	}

	/**
	 * When the queried shadow-source type does not wire its shadow taxonomy
	 * onto any event post type, the filter is inapplicable: the query keeps
	 * its own scope instead of pinning to an impossible ID.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_skips_pin_when_taxonomy_not_wired_to_events(): void {
		$instance = Query::get_instance();

		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'unwired-venue',
			)
		);

		unregister_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );

		try {
			$this->assertFalse(
				is_object_in_taxonomy( 'gatherpress_event', Venue::TAXONOMY ),
				'Precondition: the venue taxonomy should not tag events for this test.'
			);

			$query = new WP_Query();
			$query->set( 'post_type', Venue::POST_TYPE );
			$query->set( 'gatherpress_has_events_filter', 1 );
			$query->set( 'gatherpress_upcoming_events_only', 1 );

			$instance->prepare_event_query_before_execution( $query );

			$this->assertSame(
				'',
				$query->get( 'post__in' ),
				'An inapplicable activity filter should leave post__in untouched rather '
					. 'than pinning to an impossible ID.'
			);
		} finally {
			// Restore the wiring so the setUp baseline does not leak into later tests.
			register_taxonomy_for_object_type( Venue::TAXONOMY, 'gatherpress_event' );
		}
	}

	/**
	 * The activity filter only applies to shadow-source post types; an event
	 * query with the flag accidentally set is left untouched.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_ignores_filter_for_non_shadow_source_type(): void {
		$instance = Query::get_instance();

		$query = new WP_Query();
		$query->set( 'post_type', 'gatherpress_event' );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertSame(
			'',
			$query->get( 'post__in' ),
			'The activity filter should be ignored for a non-shadow-source post type.'
		);
	}

	/**
	 * With the filter toggle off the query keeps whatever it already had — no
	 * resolution work happens.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_leaves_query_untouched_when_filter_off(): void {
		$instance = Query::get_instance();

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 0 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertSame(
			'',
			$query->get( 'post__in' ),
			'The query should be untouched when the activity filter is off.'
		);
	}

	/**
	 * Test that prepare_event_query_before_execution resolves pages by pagename.
	 *
	 * Covers the get_page_by_path code path when page_id is not set
	 * but pagename query var is present.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_resolves_page_by_pagename(): void {
		$instance = Query::get_instance();

		// Create a real page with a known slug.
		$page_id = $this->factory->post->create(
			array(
				'post_type'  => 'page',
				'post_name'  => 'test-archive',
				'post_title' => 'Test Archive',
			)
		);

		$page_data = array(
			'past_events' => wp_json_encode(
				array(
					(object) array( 'id' => $page_id ),
				)
			),
		);

		add_option( 'gatherpress_settings', $page_data );

		// Mock WP_Query with pagename instead of page_id.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->is_main_query     = true;
		$query->queried_object_id = $page_id;

		// Mock main query check.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		// Return 0 for page_id to trigger pagename fallback.
		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'page_id' === $key ) {
						return 0;
					}
					if ( 'pagename' === $key ) {
						return 'test-archive';
					}
					return 'gatherpress_event_query' === $key ? 'past' : null;
				}
			);

		$instance->prepare_event_query_before_execution( $query );

		$this->assertTrue(
			$query->is_archive,
			'Should set is_archive to true when resolved via pagename.'
		);

		$this->assertTrue(
			$query->is_post_type_archive,
			'Should set is_post_type_archive to true when resolved via pagename.'
		);

		$this->assertFalse(
			$query->is_page,
			'Should set is_page to false when resolved via pagename.'
		);

		$this->assertFalse(
			$query->is_singular,
			'Should set is_singular to false when resolved via pagename.'
		);

		delete_option( 'gatherpress_settings' );
		wp_delete_post( $page_id, true );
	}

	/**
	 * Test query with invalid general options.
	 *
	 * Early return when $general is not an array.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_with_invalid_general_options(): void {
		$instance = Query::get_instance();

		// Mock WP_Query with necessary properties.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		// Mock is_main_query to return true.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		// Set invalid general option (not an array).
		add_option( 'gatherpress_settings', 'invalid' );

		$instance->prepare_event_query_before_execution( $query );

		// Query should not have been modified due to early return.
		$this->assertTrue(
			true,
			'Method should return early when general option is not an array.'
		);

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Test query with empty pages configuration.
	 *
	 * Early return when $pages is empty or not an array.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_with_empty_pages(): void {
		$instance = Query::get_instance();

		// Mock WP_Query with necessary properties.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		// Mock is_main_query to return true.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		// Test with empty pages.
		add_option( 'gatherpress_settings', '' );

		$instance->prepare_event_query_before_execution( $query );

		// Query should not have been modified due to early return.
		$this->assertTrue(
			true,
			'Method should return early when pages is empty'
		);

		delete_option( 'gatherpress_settings' );

		// Test with pages not being an array.
		add_option( 'gatherpress_settings', 'not-an-array' );

		$instance->prepare_event_query_before_execution( $query );

		// Query should not have been modified due to early return.
		$this->assertTrue(
			true,
			'Method should return early when pages is not an array'
		);

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Test pre_option filter callbacks for archive pages.
	 *
	 * Covers pre_option filter for page_for_posts and show_on_front.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_pre_option_filters(): void {
		$instance = Query::get_instance();

		// Create a page to use as the archive page.
		$page_id = $this->factory->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Upcoming Events Page',
			)
		);

		// Mock WP_Query with necessary properties.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->is_main_query     = true;
		$query->queried_object_id = $page_id;

		// Mock main query check.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $page_id ) {
					if ( 'page_id' === $key ) {
						return $page_id;
					}
					return 'gatherpress_event_query' === $key ? '' : null;
				}
			);

		$page_data = array(
			'upcoming_events' => wp_json_encode(
				array(
					(object) array( 'id' => $page_id ),
				)
			),
		);

		add_option( 'gatherpress_settings', $page_data );

		$instance->prepare_event_query_before_execution( $query );

		// Verify the pre_option filters are working for specific options.
		$this->assertEquals( -1, get_option( 'page_for_posts' ), 'page_for_posts should be -1' );
		$this->assertEquals( 'page', get_option( 'show_on_front' ), 'show_on_front should be page' );

		// Verify default return for other options.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Testing WordPress core hook.
		$other_option = apply_filters( 'pre_option', 'original_value', 'some_other_option' );
		$this->assertEquals( 'original_value', $other_option, 'Other options should return original pre value' );

		delete_option( 'gatherpress_settings' );
		wp_delete_post( $page_id, true );
	}

	/**
	 * Test get_the_archive_title filter callback.
	 *
	 * Covers get_the_archive_title filter callback.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_archive_title_filter(): void {
		$instance = Query::get_instance();

		// Create a page to use as the archive page.
		$page_id = $this->factory->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Custom Archive Title',
			)
		);

		// Mock WP_Query with necessary properties.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->is_main_query     = true;
		$query->queried_object_id = $page_id;

		// Mock main query check.
		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $page_id ) {
					if ( 'page_id' === $key ) {
						return $page_id;
					}
					return 'gatherpress_event_query' === $key ? '' : null;
				}
			);

		$page_data = array(
			'past_events' => wp_json_encode(
				array(
					(object) array( 'id' => $page_id ),
				)
			),
		);

		add_option( 'gatherpress_settings', $page_data );

		$instance->prepare_event_query_before_execution( $query );

		// Verify the get_the_archive_title filter returns the page title.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Testing WordPress core hook.
		$archive_title = apply_filters( 'get_the_archive_title', 'Default Title' );
		$this->assertEquals( 'Custom Archive Title', $archive_title, 'Archive title should be the page title' );

		delete_option( 'gatherpress_settings' );
		wp_delete_post( $page_id, true );
	}

	/**
	 * Test query with no event type.
	 *
	 * @since  0.34.0
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_with_no_event_type(): void {
		$instance = Query::get_instance();
		$query    = new WP_Query();

		$instance->prepare_event_query_before_execution( $query );

		$this->assertFalse(
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_past_events' ) ),
			'Should remove past events filter'
		);

		$this->assertFalse(
			has_filter( 'posts_clauses', array( $instance, 'adjust_sorting_for_upcoming_events' ) ),
			'Should remove upcoming events filter'
		);
	}

	/**
	 * Coverage for adjust_admin_event_sorting method.
	 *
	 * @covers ::adjust_admin_event_sorting
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting(): void {
		$instance = Query::get_instance();
		$wp_query = new WP_Query();

		$this->mock->user( false, 'admin' );
		$response = $instance->adjust_admin_event_sorting( array(), $wp_query );
		$this->assertEmpty( $response, 'Failed to assert the array, containing pieces of the SQL query, is empty' );

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		// Set 'post_type' to match the current screen (the function bails if
		// they differ, to avoid altering secondary queries fired from the
		// same admin page).
		$wp_query->set( 'post_type', Event::POST_TYPE );

		// Set 'orderby' admin query to 'datetime'.
		$wp_query->set( 'orderby', 'datetime' );

		// Run function with empty array passed as 'pieces' argument.
		$response = $instance->adjust_admin_event_sorting( array(), $wp_query );

		// Assert that an array was generated from the adjustsql argument. todo: make this test more meaningful.
		$this->assertNotEmpty(
			$response,
			'Failed to assert the array, containing pieces of the SQL query, is not empty'
		);

		$wp_query = new WP_Query();
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$wp_query->set( 'gatherpress_event_query', 'upcoming' );
		$response = $instance->adjust_admin_event_sorting( array(), $wp_query );
		$this->assertNotEmpty(
			$response,
			'Failed to assert the array, containing pieces of the SQL query, is not empty'
		);

		$wp_query->set( 'gatherpress_event_query', 'past' );
		$response = $instance->adjust_admin_event_sorting( array(), $wp_query );
		$this->assertNotEmpty(
			$response,
			'Failed to assert the array, containing pieces of the SQL query, is not empty'
		);
	}

	/**
	 * Test adjust_admin_event_sorting with wrong screen.
	 *
	 * Covers Early return when current_screen is not 'edit-gatherpress_event'.
	 *
	 * @covers ::adjust_admin_event_sorting
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting_wrong_screen(): void {
		$instance     = Query::get_instance();
		$wp_query     = new WP_Query();
		$query_pieces = array( 'orderby' => 'post_date' );

		$this->mock->user( true, 'admin' );

		// Set a different screen (not edit-gatherpress_event).
		set_current_screen( 'edit-post' );

		// Set 'orderby' admin query to 'datetime'.
		$wp_query->set( 'orderby', 'datetime' );

		// Should return query_pieces unchanged.
		$response = $instance->adjust_admin_event_sorting( $query_pieces, $wp_query );

		$this->assertSame(
			$query_pieces,
			$response,
			'Should return query_pieces unchanged when screen is not edit-gatherpress_event'
		);
	}

	/**
	 * Reproduces #1610: clicking the "Event date & time" column header on
	 * the admin list of a custom event-supporting post type (e.g.
	 * `production`) must apply the datetime sort. Before the fix the
	 * function bailed early because the screen check was hardcoded to
	 * `edit-gatherpress_event`, leaving the click a no-op on every other
	 * post type that declares `gatherpress-event-date` support.
	 *
	 * @covers ::adjust_admin_event_sorting
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting_runs_for_event_supporting_post_type(): void {
		$instance = Query::get_instance();
		$test_pt  = 'production';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-' . $test_pt );

		$wp_query = new WP_Query();
		$wp_query->set( 'post_type', $test_pt );
		$wp_query->set( 'orderby', 'datetime' );
		$wp_query->set( 'order', 'asc' );

		$response = $instance->adjust_admin_event_sorting( array(), $wp_query );

		set_current_screen( 'front' );
		unregister_post_type( $test_pt );

		$this->assertNotEmpty(
			$response,
			'Should produce a non-empty pieces array for an event-supporting custom post type.'
		);
		$this->assertStringContainsString(
			'datetime_start_gmt ASC',
			$response['orderby'] ?? '',
			'Should sort by the events table datetime_start_gmt column.'
		);
	}

	/**
	 * Guards against secondary queries on the admin list table — a
	 * `WP_Query` whose `post_type` does not match the screen's post
	 * type (for example, a sidebar widget or related-content lookup
	 * fired from the admin list page) must not get the datetime sort
	 * grafted onto its SQL.
	 *
	 * @covers ::adjust_admin_event_sorting
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting_skips_when_post_type_mismatches_screen(): void {
		$instance     = Query::get_instance();
		$query_pieces = array( 'orderby' => 'post_date' );

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-' . Event::POST_TYPE );

		$wp_query = new WP_Query();
		// Different post type than the screen — a secondary query.
		$wp_query->set( 'post_type', 'post' );
		$wp_query->set( 'orderby', 'datetime' );

		$response = $instance->adjust_admin_event_sorting( $query_pieces, $wp_query );

		set_current_screen( 'front' );

		$this->assertSame(
			$query_pieces,
			$response,
			'Secondary queries with a different post_type than the screen should pass through untouched.'
		);
	}

	/**
	 * Coverage for adjust_event_sql method.
	 *
	 * @covers ::adjust_event_sql
	 *
	 * @return void
	 */
	public function test_adjust_event_sql(): void {
		$instance = Query::get_instance();

		$table  = Event::table();
		$retval = $instance->adjust_event_sql( array(), 'all', 'DESC' );

		$this->assertStringContainsString( '.datetime_start_gmt DESC', $retval['orderby'] );
		$this->assertEmpty( $retval['where'] );

		$retval = $instance->adjust_event_sql( array(), 'past', 'desc' ); // inclusive will be TRUE by default.

		$this->assertStringContainsString( '.datetime_start_gmt DESC', $retval['orderby'] );
		$this->assertStringContainsString( "AND `{$table}`.`datetime_start_gmt` <", $retval['where'] );

		$retval = $instance->adjust_event_sql( array(), 'past', 'desc', 'datetime', false );

		$this->assertStringContainsString( '.datetime_start_gmt DESC', $retval['orderby'] );
		$this->assertStringContainsString( "AND `{$table}`.`datetime_end_gmt` <", $retval['where'] );

		$retval = $instance->adjust_event_sql( array(), 'upcoming', 'ASC' );

		$this->assertStringContainsString( '.datetime_start_gmt ASC', $retval['orderby'] );
		$this->assertStringContainsString( "AND `{$table}`.`datetime_end_gmt` >=", $retval['where'] );

		$retval = $instance->adjust_event_sql( array(), 'past', 'desc', 'id', false );

		$this->assertStringContainsString( '.ID DESC', $retval['orderby'] );

		$retval = $instance->adjust_event_sql( array(), 'past', 'desc', 'title', false );

		$this->assertStringContainsString( '.post_name DESC', $retval['orderby'] );

		$retval = $instance->adjust_event_sql( array(), 'past', 'desc', 'modified', false );

		$this->assertStringContainsString( '.post_modified_gmt DESC', $retval['orderby'] );

		$retval = $instance->adjust_event_sql( array(), 'upcoming', 'desc', 'rand', false );

		$this->assertStringContainsString( 'RAND()', $retval['orderby'] );

		// Test default case: unrecognized orderby should not override the orderby clause.
		$retval = $instance->adjust_event_sql( array(), 'all', 'ASC', 'rsvps' );

		$this->assertEmpty( $retval['orderby'], 'Unrecognized orderby should not set orderby clause.' );
	}

	/**
	 * Coverage for build_venue_tax_query method.
	 *
	 * @covers ::build_venue_tax_query
	 *
	 * @return void
	 */
	public function test_build_venue_tax_query(): void {
		$instance = Query::get_instance();
		$venues   = array( '_unit-test-venue', '_another-venue' );

		$tax_query = Utility::invoke_hidden_method( $instance, 'build_venue_tax_query', array( $venues ) );

		$this->assertIsArray(
			$tax_query,
			'Failed to assert that tax query is an array.'
		);
		$this->assertSame(
			'OR',
			$tax_query['relation'],
			'Failed to assert OR relation in venue tax query.'
		);

		// Expect one entry per registered venue post type (plus the relation key).
		$venue_post_types = get_post_types_by_support( 'gatherpress-venue-information' );
		$expected_count   = count( $venue_post_types ) + 1;
		$this->assertCount(
			$expected_count,
			$tax_query,
			'Failed to assert the correct count of entries in the venue tax query.'
		);

		// Verify the first condition uses the correct taxonomy, field, and terms.
		$first_condition = $tax_query[0];
		$this->assertSame(
			'slug',
			$first_condition['field'],
			'Failed to assert that the field is slug.'
		);
		$this->assertSame(
			$venues,
			$first_condition['terms'],
			'Failed to assert that terms match the provided venues.'
		);
		$this->assertSame(
			Setup::get_instance()->get_taxonomy( Venue::POST_TYPE ),
			$first_condition['taxonomy'],
			'Failed to assert the taxonomy matches the built-in venue taxonomy.'
		);
	}

	/**
	 * Coverage for get_datetime_comparison_column method.
	 *
	 * @covers ::get_datetime_comparison_column
	 *
	 * @return void
	 */
	public function test_get_datetime_comparison_column(): void {
		$instance = Query::get_instance();

		$this->assertSame(
			'datetime_end_gmt',
			Utility::invoke_hidden_method( $instance, 'get_datetime_comparison_column', array( 'upcoming', true ) ),
			'Failed to assert, that inclusive, upcoming events should be ordered by datetime_end_gmt.'
		);
		$this->assertSame(
			'datetime_start_gmt',
			Utility::invoke_hidden_method( $instance, 'get_datetime_comparison_column', array( 'upcoming', false ) ),
			'Failed to assert, that non-inclusive, upcoming events should be ordered by datetime_start_gmt.'
		);

		$this->assertSame(
			'datetime_start_gmt',
			Utility::invoke_hidden_method( $instance, 'get_datetime_comparison_column', array( 'past', true ) ),
			'Failed to assert, that inclusive, past events should be ordered by datetime_start_gmt.'
		);
		$this->assertSame(
			'datetime_end_gmt',
			Utility::invoke_hidden_method( $instance, 'get_datetime_comparison_column', array( 'past', false ) ),
			'Failed to assert, that non-inclusive, past events should be ordered by datetime_end_gmt.'
		);
	}

	/**
	 * Test that past events are ordered correctly (most recent first).
	 *
	 * @covers ::get_past_events
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_past_events_order(): void {
		$instance = Query::get_instance();

		// Create multiple past events with different dates.
		$oldest_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$oldest_event = new Event( $oldest_post->ID );
		$oldest_date  = new DateTime( '-10 days' );

		$params = array(
			'datetime_start' => $oldest_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $oldest_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$oldest_event->save_datetimes( $params );

		$middle_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$middle_event = new Event( $middle_post->ID );
		$middle_date  = new DateTime( '-5 days' );

		$params = array(
			'datetime_start' => $middle_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $middle_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$middle_event->save_datetimes( $params );

		$recent_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$recent_event = new Event( $recent_post->ID );
		$recent_date  = new DateTime( '-2 days' );

		$params = array(
			'datetime_start' => $recent_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $recent_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$recent_event->save_datetimes( $params );

		// Get past events.
		$past_events = $instance->get_past_events( 10 );

		// Verify the order is DESC (most recent first).
		$this->assertSame( 'DESC', $past_events->query['order'], 'Past events should be ordered DESC' );

		// The posts should be in order: recent, middle, oldest.
		$posts = $past_events->posts;
		$this->assertSame(
			$recent_post->ID,
			$posts[0],
			'Most recent past event should be first'
		);
		$this->assertSame(
			$middle_post->ID,
			$posts[1],
			'Middle past event should be second'
		);
		$this->assertSame(
			$oldest_post->ID,
			$posts[2],
			'Oldest past event should be last'
		);
	}

	/**
	 * Test that upcoming events are ordered correctly (soonest first).
	 *
	 * @covers ::get_upcoming_events
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_upcoming_events_order(): void {
		$instance = Query::get_instance();

		// Create multiple upcoming events with different dates.
		$soon_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$soon_event = new Event( $soon_post->ID );
		$soon_date  = new DateTime( '+2 days' );

		$params = array(
			'datetime_start' => $soon_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $soon_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$soon_event->save_datetimes( $params );

		$middle_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$middle_event = new Event( $middle_post->ID );
		$middle_date  = new DateTime( '+5 days' );

		$params = array(
			'datetime_start' => $middle_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $middle_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$middle_event->save_datetimes( $params );

		$far_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$far_event = new Event( $far_post->ID );
		$far_date  = new DateTime( '+10 days' );

		$params = array(
			'datetime_start' => $far_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $far_date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);
		$far_event->save_datetimes( $params );

		// Get upcoming events.
		$upcoming_events = $instance->get_upcoming_events( 10 );

		// Verify the order is ASC (soonest first).
		$this->assertSame( 'ASC', $upcoming_events->query['order'], 'Upcoming events should be ordered ASC' );

		// The posts should be in order: soon, middle, far.
		$posts = $upcoming_events->posts;
		$this->assertSame(
			$soon_post->ID,
			$posts[0],
			'Soonest upcoming event should be first'
		);
		$this->assertSame(
			$middle_post->ID,
			$posts[1],
			'Middle upcoming event should be second'
		);
		$this->assertSame(
			$far_post->ID,
			$posts[2],
			'Farthest upcoming event should be last'
		);
	}

	/**
	 * Test that include_unfinished parameter works correctly for past events.
	 *
	 * @covers ::adjust_sorting_for_past_events
	 *
	 * @return void
	 */
	public function test_include_unfinished_parameter_for_past_events(): void {
		$instance = Query::get_instance();

		// Create a currently running event.
		$running_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$running_event = new Event( $running_post->ID );
		$date          = new DateTime( 'now' );

		$params = array(
			'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->modify( '+2 days' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$running_event->save_datetimes( $params );

		// Default behavior: currently running events should NOT appear in past events.
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertNotContains(
			$running_post->ID,
			$query->posts,
			'Currently running event should NOT appear in past events by default'
		);

		// With include_unfinished=true: currently running events SHOULD appear.
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
				'include_unfinished'     => true,
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertContains(
			$running_post->ID,
			$query->posts,
			'Currently running event SHOULD appear in past events when include_unfinished=true'
		);
	}

	/**
	 * Test that include_unfinished parameter handles integer values correctly.
	 *
	 * This test specifically prevents regression of the array_filter bug that
	 * removed integer 0 values from query parameters.
	 *
	 * @covers ::adjust_sorting_for_upcoming_events
	 * @covers ::adjust_sorting_for_past_events
	 *
	 * @return void
	 */
	public function test_include_unfinished_integer_values(): void {
		$instance = Query::get_instance();

		// Create a currently running event (using exact same pattern as working test).
		$running_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$running_event = new Event( $running_post->ID );
		$date          = new DateTime( 'now' );

		$params = array(
			'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->modify( '+2 days' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$running_event->save_datetimes( $params );

		// First verify that boolean true works (like the original test).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
				'include_unfinished'     => true, // Boolean true.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertContains(
			$running_post->ID,
			$query->posts,
			'Boolean true should include currently running events in past events (baseline test)'
		);

		// Now test integer 1 (should work the same as boolean true).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
				'include_unfinished'     => 1, // Integer 1.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertContains(
			$running_post->ID,
			$query->posts,
			sprintf(
				'Integer 1 should include currently running events in past events. Found posts: %s, Looking for: %d',
				implode( ', ', $query->posts ),
				$running_post->ID
			)
		);

		// Test integer 0 value (exclude unfinished).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
				'include_unfinished'     => 0, // Integer 0.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertNotContains(
			$running_post->ID,
			$query->posts,
			'Integer 0 should exclude currently running events from past events'
		);

		// Test for upcoming events with integer 0 (should exclude).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'include_unfinished'     => 0, // Integer 0.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertNotContains(
			$running_post->ID,
			$query->posts,
			'Integer 0 should exclude currently running events from upcoming events'
		);

		// Test for upcoming events with integer 1 (should include).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'include_unfinished'     => 1, // Integer 1.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertContains(
			$running_post->ID,
			$query->posts,
			'Integer 1 should include currently running events in upcoming events'
		);
	}

	/**
	 * Test default behavior for include_unfinished parameter.
	 *
	 * Upcoming events should include currently running events by default.
	 * Past events should exclude currently running events by default.
	 *
	 * @covers ::adjust_sorting_for_upcoming_events
	 * @covers ::adjust_sorting_for_past_events
	 *
	 * @return void
	 */
	public function test_include_unfinished_defaults(): void {
		$instance = Query::get_instance();

		// Create a currently running event.
		$running_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$running_event = new Event( $running_post->ID );

		// Set event to be currently running (started 2 hours ago, ends 2 hours from now).
		$params = array(
			'datetime_start' => gmdate( 'Y-m-d H:i:s', time() - ( 2 * HOUR_IN_SECONDS ) ), // Started 2 hours ago.
			'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + ( 2 * HOUR_IN_SECONDS ) ), // Ends 2 hours from now.
			'timezone'       => 'America/New_York',
		);
		$running_event->save_datetimes( $params );

		// Test upcoming events default behavior (should include currently running).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'upcoming',
				// No include_unfinished parameter - test default.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertContains(
			$running_post->ID,
			$query->posts,
			'Upcoming events should include currently running events by default'
		);

		// Test past events default behavior (should exclude currently running).
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				Query::EVENT_QUERY_PARAM => 'past',
				// No include_unfinished parameter - test default.
			)
		);
		$instance->prepare_event_query_before_execution( $query );
		$query->query( $query->query_vars );

		$this->assertNotContains(
			$running_post->ID,
			$query->posts,
			'Past events should exclude currently running events by default'
		);
	}

	/**
	 * Events with no row in the events table fall out of upcoming/past
	 * (they only show under the admin All view).
	 *
	 * Previously the admin variant of `adjust_event_sql` accepted an
	 * `include_no_date` flag that wove `OR post_id IS NULL` into the
	 * upcoming WHERE clause. That clause has been removed — the LEFT
	 * JOIN's NULL row naturally fails the `datetime_end_gmt >= NOW()`
	 * comparison, so no-date events are excluded from both buckets.
	 *
	 * @covers ::adjust_event_sql
	 *
	 * @return void
	 */
	public function test_no_date_events_excluded_from_upcoming_and_past(): void {
		$instance = Query::get_instance();

		$retval = $instance->adjust_event_sql(
			array(),
			'upcoming',
			'ASC',
			'datetime',
			true
		);
		$this->assertStringNotContainsString(
			'IS NULL',
			$retval['where'],
			'Upcoming query should not have an IS NULL escape hatch for no-date events.'
		);

		$retval = $instance->adjust_event_sql(
			array(),
			'past',
			'DESC',
			'datetime',
			true
		);
		$this->assertStringNotContainsString(
			'IS NOT NULL',
			$retval['where'],
			'Past query should not have an IS NOT NULL guard — no-date events are already excluded by the join.'
		);
	}

	/**
	 * Test that currently running events appear in upcoming query by default.
	 *
	 * @covers ::adjust_sorting_for_upcoming_events
	 * @covers ::adjust_sorting_for_past_events
	 * @covers ::get_upcoming_events
	 * @covers ::get_past_events
	 *
	 * @return void
	 */
	public function test_currently_running_events_in_upcoming_query(): void {
		$instance = Query::get_instance();

		// Create an event that started yesterday and ends tomorrow (currently running).
		$running_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$running_event = new Event( $running_post->ID );
		$date          = new DateTime( 'now' );

		$params = array(
			'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $date->modify( '+2 days' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$running_event->save_datetimes( $params );

		// Create a truly future event.
		$future_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$future_event = new Event( $future_post->ID );
		$future_date  = new DateTime( 'tomorrow' );

		$params = array(
			'datetime_start' => $future_date->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $future_date->modify( '+1 day' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$future_event->save_datetimes( $params );

		// Create a truly past event.
		$past_post  = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$past_event = new Event( $past_post->ID );
		$past_date  = new DateTime( 'yesterday' );

		$params = array(
			'datetime_start' => $past_date->modify( '-2 days' )->format( 'Y-m-d H:i:s' ),
			'datetime_end'   => $past_date->modify( '+1 day' )->format( 'Y-m-d H:i:s' ),
			'timezone'       => 'America/New_York',
		);

		$past_event->save_datetimes( $params );

		// The currently running event should appear in upcoming events.
		$upcoming = $instance->get_upcoming_events( 10 );
		$this->assertContains(
			$running_post->ID,
			$upcoming->posts,
			'Currently running event should appear in upcoming events query'
		);
		$this->assertContains(
			$future_post->ID,
			$upcoming->posts,
			'Future event should appear in upcoming events query'
		);
		$this->assertNotContains(
			$past_post->ID,
			$upcoming->posts,
			'Completely past event should not appear in upcoming events query'
		);

		// With the default inclusive=false for past events, currently running
		// events should NOT appear in past queries - only truly finished events.
		$past = $instance->get_past_events( 10 );
		$this->assertNotContains(
			$running_post->ID,
			$past->posts,
			'Currently running event should NOT appear in past events query by default'
		);
		$this->assertContains(
			$past_post->ID,
			$past->posts,
			'Completely past event should appear in past events query'
		);
		$this->assertNotContains(
			$future_post->ID,
			$past->posts,
			'Future event should not appear in past events query'
		);
	}

	/**
	 * Test venue filter sets tax_query when on a venue singular page.
	 *
	 * Covers the shadow_filter block when shadow_filter is non-empty,
	 * is_singular returns true for a venue post type, the queried object
	 * is a WP_Post, and no existing tax_query is present.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_shadow_filter_sets_tax_query(): void {
		$instance = Query::get_instance();

		// Create a venue post to establish proper singular context.
		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'test-venue',
			)
		);

		// Navigate to the venue page so is_singular() and get_queried_object() work correctly.
		$this->go_to( get_permalink( $venue_post_id ) );

		// Build a mock query with shadow_filter set and no existing tax_query.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$captured_tax_query = null;

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) {
					if ( 'shadow_filter' === $key ) {
						return true;
					}
					// Return null for tax_query so existing_tax_query is initialized as an empty array.
					return null;
				}
			);

		$query->expects( $this->any() )
			->method( 'set' )
			->willReturnCallback(
				static function ( $key, $value ) use ( &$captured_tax_query ) {
					if ( 'tax_query' === $key ) {
						$captured_tax_query = $value;
					}
				}
			);

		$instance->prepare_event_query_before_execution( $query );

		// Assert that set() was called with tax_query containing the venue term.
		$this->assertIsArray( $captured_tax_query, 'tax_query should have been set as an array.' );
		$this->assertCount( 1, $captured_tax_query, 'tax_query should contain exactly one entry.' );
		$this->assertSame(
			Venue::TAXONOMY,
			$captured_tax_query[0]['taxonomy'],
			'tax_query taxonomy should be the venue taxonomy.'
		);
		$this->assertSame( 'slug', $captured_tax_query[0]['field'], 'tax_query field should be slug.' );
		$this->assertContains(
			'_test-venue',
			$captured_tax_query[0]['terms'],
			'tax_query terms should contain the venue term slug.'
		);

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Test venue filter merges with an existing tax_query on a venue singular page.
	 *
	 * Covers the branch where $existing_tax_query is already an array so that the
	 * venue entry is appended rather than replacing it.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_shadow_filter_merges_with_existing_tax_query(): void {
		$instance = Query::get_instance();

		// Create a venue post to establish proper singular context.
		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'merge-venue',
			)
		);

		// Navigate to the venue page so is_singular() and get_queried_object() work correctly.
		$this->go_to( get_permalink( $venue_post_id ) );

		// Pre-existing tax_query entry to verify merging behavior.
		$pre_existing_entry = array(
			'taxonomy' => 'category',
			'field'    => 'slug',
			'terms'    => array( 'existing-term' ),
		);

		// Build a mock query with shadow_filter set and a pre-existing tax_query.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$captured_tax_query = null;

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturnCallback(
				static function ( $key ) use ( $pre_existing_entry ) {
					if ( 'shadow_filter' === $key ) {
						return true;
					}
					if ( 'tax_query' === $key ) {
						// Return an existing tax_query array to trigger the merge path.
						return array( $pre_existing_entry );
					}
					return null;
				}
			);

		$query->expects( $this->any() )
			->method( 'set' )
			->willReturnCallback(
				static function ( $key, $value ) use ( &$captured_tax_query ) {
					if ( 'tax_query' === $key ) {
						$captured_tax_query = $value;
					}
				}
			);

		$instance->prepare_event_query_before_execution( $query );

		// Assert that both the pre-existing entry and the new venue entry are present.
		$this->assertIsArray( $captured_tax_query, 'tax_query should have been set as an array.' );
		$this->assertCount(
			2,
			$captured_tax_query,
			'tax_query should contain the pre-existing entry plus the venue entry.'
		);
		$this->assertSame(
			'category',
			$captured_tax_query[0]['taxonomy'],
			'First tax_query entry should be the pre-existing one.'
		);
		$this->assertSame(
			Venue::TAXONOMY,
			$captured_tax_query[1]['taxonomy'],
			'Second tax_query entry should be the venue taxonomy.'
		);
		$this->assertSame( 'slug', $captured_tax_query[1]['field'], 'Venue tax_query field should be slug.' );
		$this->assertContains(
			'_merge-venue',
			$captured_tax_query[1]['terms'],
			'Venue tax_query terms should contain the expected term slug.'
		);

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Test venue filter is skipped when shadow_filter query var is empty.
	 *
	 * Covers the early-exit branch of the venue filter block when shadow_filter
	 * is not set so that tax_query is never modified.
	 *
	 * @covers ::prepare_event_query_before_execution
	 *
	 * @return void
	 */
	public function test_prepare_query_shadow_filter_skipped_when_empty(): void {
		$instance = Query::get_instance();

		// Create a venue post to establish proper singular context.
		$venue_post_id = $this->factory->post->create(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'skip-venue',
			)
		);

		// Navigate to the venue page so the singular context is active.
		$this->go_to( get_permalink( $venue_post_id ) );

		// Build a mock query with shadow_filter intentionally absent.
		$query = $this->getMockBuilder( 'WP_Query' )
			->setMethods( array( 'is_main_query', 'get', 'set' ) )
			->getMock();

		$query->expects( $this->any() )
			->method( 'is_main_query' )
			->willReturn( true );

		$query->expects( $this->any() )
			->method( 'get' )
			->willReturn( null );

		$set_called_with_tax_query = false;

		$query->expects( $this->any() )
			->method( 'set' )
			->willReturnCallback(
				static function ( $key, $value ) use ( &$set_called_with_tax_query ) {
					unset( $value );
					if ( 'tax_query' === $key ) {
						$set_called_with_tax_query = true;
					}
				}
			);

		$instance->prepare_event_query_before_execution( $query );

		// Assert that tax_query was never touched because the shadow_filter is empty.
		$this->assertFalse( $set_called_with_tax_query, 'tax_query should not be set when shadow_filter is empty.' );

		wp_delete_post( $venue_post_id, true );
	}

	/**
	 * Resolves the shadow term slug of a source post that carries an upcoming
	 * event.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_matches_upcoming(): void {
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-upcoming-venue',
			)
		)->get();

		$this->create_activity_event( '_slugs-upcoming-venue', 'upcoming' );

		$slugs = Query::get_instance()->get_active_shadow_term_slugs( Venue::TAXONOMY, true );

		$this->assertContains(
			'_slugs-upcoming-venue',
			$slugs,
			'A shadow term on an upcoming event should resolve for the upcoming branch.'
		);
	}

	/**
	 * Resolves the shadow term slug of a source post whose events are past, and
	 * keeps upcoming-only slugs out of that result.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_matches_past(): void {
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-past-venue',
			)
		)->get();
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-future-venue',
			)
		)->get();

		$this->create_activity_event( '_slugs-past-venue', 'past' );
		$this->create_activity_event( '_slugs-future-venue', 'upcoming' );

		$slugs = Query::get_instance()->get_active_shadow_term_slugs( Venue::TAXONOMY, false );

		$this->assertContains(
			'_slugs-past-venue',
			$slugs,
			'A shadow term on a past event should resolve for the past branch.'
		);
		$this->assertNotContains(
			'_slugs-future-venue',
			$slugs,
			'A shadow term on an upcoming event should not resolve for the past branch.'
		);
	}

	/**
	 * Sentinel terms carry no leading underscore, so they are kept out of the
	 * resolved slugs.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_excludes_sentinel_terms(): void {
		$this->create_activity_event( 'online-event', 'upcoming' );

		$slugs = Query::get_instance()->get_active_shadow_term_slugs( Venue::TAXONOMY, true );

		$this->assertNotContains(
			'online-event',
			$slugs,
			'A sentinel term should never resolve as a shadow term slug.'
		);
	}

	/**
	 * A password-protected event does not count, so it does not reveal its venue.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_excludes_password_protected_events(): void {
		$event_id = $this->create_activity_event( '_slugs-protected-venue', 'upcoming' );

		wp_update_post(
			array(
				'ID'            => $event_id,
				'post_password' => 'secret',
			)
		);

		$this->assertNotContains(
			'_slugs-protected-venue',
			Query::get_instance()->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
			'A password-protected event should not mark its venue as active.'
		);
	}

	/**
	 * An event that is private resolves only for a user who can read private
	 * posts.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_includes_private_events_for_privileged_user(): void {
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-private-venue',
			)
		)->get();

		$this->create_activity_event( '_slugs-private-venue', 'upcoming', 'private' );

		$instance = Query::get_instance();

		wp_set_current_user( 0 );

		$this->assertNotContains(
			'_slugs-private-venue',
			$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
			'A private event should not resolve for a user without read_private_posts.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertContains(
			'_slugs-private-venue',
			$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
			'A private event should resolve for a user with read_private_posts.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Custom event post types may declare their own `capability_type`, which
	 * shifts `read_private_posts` to a post-type-specific cap. The query must
	 * ask for each event post type's private cap rather than the core generic
	 * one so a private custom event only resolves for users who can read
	 * private custom events.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_uses_post_type_specific_private_caps(): void {
		$custom_pt = 'production';

		register_post_type(
			$custom_pt,
			array(
				'label'           => 'Productions',
				'public'          => true,
				'capability_type' => array( 'production', 'productions' ),
				'map_meta_cap'    => false,
				'supports'        => array( 'title', 'gatherpress-event-date' ),
				'taxonomies'      => array( Venue::TAXONOMY ),
			)
		);
		register_taxonomy_for_object_type( Venue::TAXONOMY, $custom_pt );

		$venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-custom-cap-venue',
			)
		)->get();

		$event_post = $this->mock->post(
			array(
				'post_type'   => $custom_pt,
				'post_status' => 'private',
			)
		)->get();

		wp_set_object_terms( $event_post->ID, '_slugs-custom-cap-venue', Venue::TAXONOMY );

		$event = new Event( $event_post->ID );
		$date  = new DateTime( 'tomorrow' );
		$event->save_datetimes(
			array(
				'datetime_start' => $date->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);
		$this->assertSame( 'private', get_post_status( $event_post->ID ) );
		$this->assertSame( $custom_pt, get_post_type( $event_post->ID ) );

		$instance = Query::get_instance();

		try {
			$this->assertContains( $custom_pt, get_post_types_by_support( 'gatherpress-event-date' ) );

			// An administrator doesn't have the custom cap by default, so the
			// private production event must NOT be picked up yet.
			$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
			wp_set_current_user( $admin_id );

			$this->assertNotContains(
				'_slugs-custom-cap-venue',
				$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
				'A private custom-cap event should not resolve without the post-type read_private_posts cap.'
			);

			// Grant the post-type-specific cap and re-check.
			$cap_name = get_post_type_object( $custom_pt )->cap->read_private_posts;
			$user     = new WP_User( $admin_id );
			$user->add_cap( $cap_name );
			wp_set_current_user( $admin_id );
			// add_cap() writes to user_meta, but WP_User caches caps in the instance
			// map. Re-add on the freshly-loaded current user so current_user_can()
			// sees the cap this same request.
			wp_get_current_user()->add_cap( $cap_name );
			$this->assertTrue( current_user_can( $cap_name ), $cap_name );

			$this->assertContains(
				'_slugs-custom-cap-venue',
				$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
				'A private custom-cap event should resolve after its private cap is granted.'
			);
		} finally {
			unregister_post_type( $custom_pt );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * With no post type declaring event-date support there are no events to
	 * read, so the method returns early.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_bails_without_event_post_types(): void {
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-unsupported-venue',
			)
		)->get();

		$this->create_activity_event( '_slugs-unsupported-venue', 'upcoming' );

		$event_post_types = get_post_types_by_support( 'gatherpress-event-date' );

		foreach ( $event_post_types as $event_post_type ) {
			remove_post_type_support( $event_post_type, 'gatherpress-event-date' );
		}

		$slugs = Query::get_instance()->get_active_shadow_term_slugs( Venue::TAXONOMY, true );

		// Restore the support before asserting so a failure does not leak into
		// the rest of the suite.
		foreach ( $event_post_types as $event_post_type ) {
			add_post_type_support( $event_post_type, 'gatherpress-event-date' );
		}

		$this->assertSame(
			array(),
			$slugs,
			'No event post type should short-circuit to an empty slug list.'
		);
	}

	/**
	 * A post__in the query already carries is a narrower scope, so the activity
	 * filter intersects with it rather than widening the result set.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_intersects_existing_post_in(): void {
		$instance = Query::get_instance();

		$active_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'intersect-active-venue',
			)
		)->get();
		$other_venue  = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'intersect-other-venue',
			)
		)->get();

		$this->create_activity_event( '_intersect-active-venue', 'upcoming' );

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );
		$query->set( 'post__in', array( $active_venue->ID, $other_venue->ID ) );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertSame(
			array( $active_venue->ID ),
			$query->get( 'post__in' ),
			'The activity filter should narrow an existing post__in, not widen it.'
		);
	}

	/**
	 * Test that join query remains unchanged when the post type does not support 'gatherpress-event-date'.
	 *
	 * @covers ::get_adjacent_post_join
	 *
	 * @return void
	 */
	public function test_returns_original_join_when_post_type_not_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'post',
			)
		);
		$post    = get_post( $post_id );

		$initial_join = ' INNER JOIN wp_term_relationships ON (wp_posts.ID = wp_term_relationships.object_id)';

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_join(
			$initial_join,
			false,
			array(),
			'category',
			$post
		);

		$this->assertSame( $initial_join, $result );
	}

	/**
	 * Test that join query is properly appended when the post type supports 'gatherpress-event-date'.
	 *
	 * @covers ::get_adjacent_post_join
	 *
	 * @return void
	 */
	public function test_appends_event_table_join_when_post_type_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		// The filters only switch to the events table once a start exists.
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-06-15 10:00:00' );

		$expected_table = Event::table();
		$initial_join   = '';
		$expected_join  = " INNER JOIN `{$expected_table}` AS gpe ON p.ID = gpe.post_id";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_join(
			$initial_join,
			false,
			'',
			'',
			$post
		);

		$this->assertSame( $expected_join, $result );
	}

	/**
	 * Test that the join clause appends correctly to an existing non-empty join string.
	 *
	 * @covers ::get_adjacent_post_join
	 *
	 * @return void
	 */
	public function test_appends_to_existing_join_string(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		// The filters only switch to the events table once a start exists.
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-06-15 10:00:00' );

		$expected_table = Event::table();
		$initial_join   = ' INNER JOIN other_table AS otta ON p.ID = otta.post_id';
		$expected_join  = $initial_join . " INNER JOIN `{$expected_table}` AS gpe ON p.ID = gpe.post_id";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_join(
			$initial_join,
			true,
			array( 1, 2, 3 ),
			'event_category',
			$post
		);

		$this->assertSame( $expected_join, $result );
	}

	/**
	 * Test that WHERE clause remains unchanged when the post type does not support 'gatherpress-event-date'.
	 *
	 * @covers ::get_adjacent_post_where
	 *
	 * @return void
	 */
	public function test_returns_original_where_when_post_type_not_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'post',
			)
		);
		$post    = get_post( $post_id );

		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-06-15 10:00:00' );

		$initial_where = "WHERE p.post_date < '2024-06-15 10:00:00' AND p.post_type = 'post'";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_where(
			$initial_where,
			false,
			array(),
			'',
			$post
		);

		$this->assertSame( $initial_where, $result );
	}


	/**
	 * Test that WHERE clause replaces post_date comparison with '<' for previous post query.
	 *
	 * @covers ::get_adjacent_post_where
	 *
	 * @return void
	 */
	public function test_replaces_post_date_with_datetime_start_gmt_for_previous_post(): void {
		global $wp_current_filter;

		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		$datetime = '2024-06-15 10:00:00';
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', $datetime );

		// Simulate get_previous_post_where filter.
		// Temporarily replace the global wp_current_filter.
		$wp_current_filter[] = 'get_previous_post_where'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Files.LineLength.TooLong -- Testing requires global manipulation.

		// phpcs:ignore Generic.Files.LineLength.TooLong
		$initial_where = "WHERE (p.post_date < '2024-01-01 00:00:00' OR (p.post_date = '2024-01-01 00:00:00' AND p.ID < {$post_id})) AND p.post_type = 'gatherpress_event' AND p.post_status = 'publish'";
		// phpcs:ignore Generic.Files.LineLength.TooLong
		$expected_where = "WHERE (gpe.datetime_start_gmt < '{$datetime}' OR (gpe.datetime_start_gmt = '{$datetime}' AND p.ID < {$post_id})) AND p.post_type = 'gatherpress_event' AND p.post_status = 'publish'";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_where(
			$initial_where,
			false,
			'',
			'',
			$post
		);

		// Clean up simulated filter.
		array_pop( $wp_current_filter );

		$this->assertSame( $expected_where, $result );
	}

	/**
	 * Test that WHERE clause replaces post_date comparison with '>' for next post query.
	 *
	 * @covers ::get_adjacent_post_where
	 *
	 * @return void
	 */
	public function test_replaces_post_date_with_datetime_start_gmt_for_next_post(): void {
		global $wp_current_filter;

		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		$datetime = '2024-06-15 10:00:00';
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', $datetime );

		// Simulate get_next_post_where filter.
		// Temporarily replace the global wp_current_filter.
		$wp_current_filter[] = 'get_next_post_where'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Files.LineLength.TooLong -- Testing requires global manipulation.

		// phpcs:ignore Generic.Files.LineLength.TooLong
		$initial_where = "WHERE (p.post_date > '2024-01-01 00:00:00' OR (p.post_date = '2024-01-01 00:00:00' AND p.ID > {$post_id})) AND p.post_type = 'gatherpress_event' AND p.post_status = 'publish'";
		// phpcs:ignore Generic.Files.LineLength.TooLong
		$expected_where = "WHERE (gpe.datetime_start_gmt > '{$datetime}' OR (gpe.datetime_start_gmt = '{$datetime}' AND p.ID > {$post_id})) AND p.post_type = 'gatherpress_event' AND p.post_status = 'publish'";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_where(
			$initial_where,
			false,
			'',
			'',
			$post
		);

		// Clean up simulated filter.
		array_pop( $wp_current_filter );

		$this->assertSame( $expected_where, $result );
	}

	/**
	 * Test that WHERE clause handles spacing differences around the comparison operator.
	 *
	 * @covers ::get_adjacent_post_where
	 *
	 * @return void
	 */
	public function test_replaces_post_date_with_varied_spacing(): void {
		global $wp_current_filter;

		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		$datetime = '2024-06-15 10:00:00';
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', $datetime );

		// Simulate get_next_post_where filter.
		// Temporarily replace the global wp_current_filter.
		$wp_current_filter[] = 'get_previous_post_where'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, Generic.Files.LineLength.TooLong -- Testing requires global manipulation.

		// phpcs:ignore Generic.Files.LineLength.TooLong
		$initial_where = "WHERE (p.post_date<'2024-01-01 00:00:00' OR (p.post_date='2024-01-01 00:00:00' AND p.ID<{$post_id})) AND p.post_type = 'gatherpress_event'";
		// phpcs:ignore Generic.Files.LineLength.TooLong
		$expected_where = "WHERE (gpe.datetime_start_gmt < '{$datetime}' OR (gpe.datetime_start_gmt = '{$datetime}' AND p.ID < {$post_id})) AND p.post_type = 'gatherpress_event'";

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_where(
			$initial_where,
			false,
			'',
			'',
			$post
		);

		array_pop( $wp_current_filter );

		$this->assertSame( $expected_where, $result );
	}

	/**
	 * Test that sort clause remains unchanged when the post type does not support 'gatherpress-event-date'.
	 *
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_returns_original_sort_when_post_type_not_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'post',
			)
		);
		$post    = get_post( $post_id );

		$initial_sort = 'ORDER BY p.post_date DESC LIMIT 1';

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_sort(
			$initial_sort,
			$post,
			'DESC'
		);

		$this->assertSame( $initial_sort, $result );
	}

	/**
	 * Test that sort clause orders by event datetime DESC for previous post query.
	 *
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_returns_event_datetime_sort_desc_when_post_type_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		// The filters only switch to the events table once a start exists.
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-06-15 10:00:00' );

		$initial_sort  = 'ORDER BY p.post_date DESC LIMIT 1';
		$expected_sort = 'ORDER BY gpe.datetime_start_gmt DESC, p.ID DESC LIMIT 1';

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_sort(
			$initial_sort,
			$post,
			'DESC'
		);

		$this->assertSame( $expected_sort, $result );
	}

	/**
	 * Test that sort clause orders by event datetime ASC for next post query.
	 *
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_returns_event_datetime_sort_asc_when_post_type_supported(): void {
		$post_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
			)
		);
		$post    = get_post( $post_id );

		// The filters only switch to the events table once a start exists.
		update_post_meta( $post_id, 'gatherpress_datetime_start_gmt', '2024-06-15 10:00:00' );

		$initial_sort  = 'ORDER BY p.post_date ASC LIMIT 1';
		$expected_sort = 'ORDER BY gpe.datetime_start_gmt ASC, p.ID ASC LIMIT 1';

		$instance = Query::get_instance();
		$result   = $instance->get_adjacent_post_sort(
			$initial_sort,
			$post,
			'ASC'
		);

		$this->assertSame( $expected_sort, $result );
	}

	/**
	 * Create a published event that starts at the given UTC datetime.
	 *
	 * @param string $start      Event start, `Y-m-d H:i:s` in UTC.
	 * @param string $post_date  Publish date, in the past so the post publishes, and
	 *                           deliberately unrelated to the start.
	 *
	 * @return int The event ID.
	 */
	private function make_dated_event( string $start, string $post_date ): int {
		$event_id = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
				'post_date' => $post_date,
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => $start,
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $start ) + HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * Previous and next follow the event start, not the publish date.
	 *
	 * The publish order is the reverse of the event order, so a navigation
	 * that still followed `post_date` would point the other way.
	 *
	 * @covers ::get_adjacent_post_join
	 * @covers ::get_adjacent_post_where
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_adjacent_events_follow_the_event_start(): void {
		$earliest = $this->make_dated_event( '2030-01-10 18:00:00', '2020-03-03 00:00:00' );
		$middle   = $this->make_dated_event( '2030-02-10 18:00:00', '2020-02-02 00:00:00' );
		$latest   = $this->make_dated_event( '2030-03-10 18:00:00', '2020-01-01 00:00:00' );

		$this->go_to( get_permalink( $middle ) );

		$this->assertSame(
			$earliest,
			get_previous_post()->ID,
			'Failed to assert the previous event is the one that starts before this one.'
		);
		$this->assertSame(
			$latest,
			get_next_post()->ID,
			'Failed to assert the next event is the one that starts after this one.'
		);
	}

	/**
	 * When the existing post__in shares no IDs with the resolved source posts
	 * the query pins to an impossible ID rather than falling open.
	 *
	 * @since 0.37.0
	 * @covers ::prepare_event_query_before_execution
	 * @covers ::apply_event_activity_filter
	 *
	 * @return void
	 */
	public function test_prepare_query_pins_empty_intersection_to_impossible_id(): void {
		$instance = Query::get_instance();

		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'disjoint-active-venue',
			)
		)->get();
		$unrelated_venue = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'disjoint-unrelated-venue',
			)
		)->get();

		$this->create_activity_event( '_disjoint-active-venue', 'upcoming' );

		$query = new WP_Query();
		$query->set( 'post_type', Venue::POST_TYPE );
		$query->set( 'gatherpress_has_events_filter', 1 );
		$query->set( 'gatherpress_upcoming_events_only', 1 );
		$query->set( 'post__in', array( $unrelated_venue->ID ) );

		$instance->prepare_event_query_before_execution( $query );

		$this->assertSame(
			array( 0 ),
			$query->get( 'post__in' ),
			'An empty intersection should pin post__in to an impossible ID.'
		);
	}

	/**
	 * A source post carrying both a past and an upcoming event resolves for
	 * both branches. The past branch matches any source post with at least one
	 * past event, not only those whose events are all past.
	 *
	 * @since 0.37.0
	 * @covers ::get_active_shadow_term_slugs
	 *
	 * @return void
	 */
	public function test_get_active_shadow_term_slugs_matches_mixed_activity_both_ways(): void {
		$this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'slugs-mixed-venue',
			)
		)->get();

		$this->create_activity_event( '_slugs-mixed-venue', 'upcoming' );
		$this->create_activity_event( '_slugs-mixed-venue', 'past' );

		$instance = Query::get_instance();

		$this->assertContains(
			'_slugs-mixed-venue',
			$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, true ),
			'A source post with an upcoming event should resolve for the upcoming branch.'
		);
		$this->assertContains(
			'_slugs-mixed-venue',
			$instance->get_active_shadow_term_slugs( Venue::TAXONOMY, false ),
			'The past branch should match a source post with at least one past event.'
		);
	}

	/**
	 * Matches a term only when it sits on an event of the requested kind.
	 *
	 * @since 0.37.0
	 * @covers ::has_event_with_term
	 *
	 * @return void
	 */
	public function test_has_event_with_term(): void {
		$this->create_activity_event( '_term-check-venue', 'upcoming' );

		$instance    = Query::get_instance();
		$event_types = array( Event::POST_TYPE );

		$this->assertTrue(
			Utility::invoke_hidden_method(
				$instance,
				'has_event_with_term',
				array( Venue::TAXONOMY, '_term-check-venue', true, $event_types )
			),
			'Should find the upcoming event on the term.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method(
				$instance,
				'has_event_with_term',
				array( Venue::TAXONOMY, '_term-check-venue', false, $event_types )
			),
			'Should not find a past event on a term that only has an upcoming one.'
		);
	}

	/**
	 * Events that start at the same moment can still reach each other.
	 *
	 * New events default to 6:00 PM the next day, so identical starts are
	 * common. A strict comparison alone would leave each of them with no
	 * neighbors; the ID tiebreak core uses for publish dates applies here.
	 *
	 * @covers ::get_adjacent_post_where
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_adjacent_events_break_a_tie_on_id(): void {
		$first  = $this->make_dated_event( '2030-06-01 18:00:00', '2020-01-01 00:00:00' );
		$second = $this->make_dated_event( '2030-06-01 18:00:00', '2020-01-01 00:00:00' );
		$third  = $this->make_dated_event( '2030-06-01 18:00:00', '2020-01-01 00:00:00' );

		$this->go_to( get_permalink( $second ) );

		$this->assertSame(
			$first,
			get_previous_post()->ID,
			'Failed to assert the earlier ID is the previous event on a tied start.'
		);
		$this->assertSame(
			$third,
			get_next_post()->ID,
			'Failed to assert the later ID is the next event on a tied start.'
		);
	}


	/**
	 * A post without an event start keeps core's navigation, in all three clauses.
	 *
	 * From an undated event the neighbors are found by publish date, as core
	 * would. Switching the join and sort to the events table while the WHERE
	 * still compared the publish date would answer with the wrong post.
	 *
	 * @covers ::get_adjacent_post_join
	 * @covers ::get_adjacent_post_where
	 * @covers ::get_adjacent_post_sort
	 * @covers ::follows_event_datetime
	 *
	 * @return void
	 */
	public function test_undated_event_keeps_core_navigation(): void {
		$older_by_publish = $this->make_dated_event( '2030-03-10 18:00:00', '2020-01-01 00:00:00' );
		$undated          = $this->factory->post->create(
			array(
				'post_type' => 'gatherpress_event',
				'post_date' => '2020-02-02 00:00:00',
			)
		);
		$newer_by_publish = $this->make_dated_event( '2030-01-10 18:00:00', '2020-03-03 00:00:00' );

		$this->go_to( get_permalink( $undated ) );

		$this->assertSame(
			$older_by_publish,
			get_previous_post()->ID,
			'Failed to assert core publish-date order is kept.'
		);
		$this->assertSame(
			$newer_by_publish,
			get_next_post()->ID,
			'Failed to assert core publish-date order is kept.'
		);
	}

	/**
	 * Creates an event tagged with the given venue taxonomy term slug and an
	 * upcoming or past datetime.
	 *
	 * @since 0.37.0
	 *
	 * @param string $term_slug   Venue taxonomy term slug to tag the event with.
	 * @param string $state       'upcoming' or 'past'.
	 * @param string $post_status Post status for the event.
	 *
	 * @return int Event post ID.
	 */
	protected function create_activity_event(
		string $term_slug,
		string $state,
		string $post_status = 'publish'
	): int {
		$event_post = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $post_status,
			)
		)->get();

		wp_set_post_terms( $event_post->ID, $term_slug, Venue::TAXONOMY );

		$event = new Event( $event_post->ID );

		if ( 'upcoming' === $state ) {
			$date   = new DateTime( 'tomorrow' );
			$params = array(
				'datetime_start' => $date->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			);
		} else {
			$date   = new DateTime( 'yesterday' );
			$params = array(
				'datetime_start' => $date->modify( '-1 day' )->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $date->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			);
		}

		$event->save_datetimes( $params );

		return $event_post->ID;
	}

	/**
	 * The sort order is allowed through by name, never interpolated raw.
	 *
	 * @covers ::get_adjacent_post_sort
	 *
	 * @return void
	 */
	public function test_adjacent_sort_only_accepts_a_known_order(): void {
		$post = get_post( $this->make_dated_event( '2030-06-01 18:00:00', '2020-01-01 00:00:00' ) );

		$this->assertSame(
			'ORDER BY gpe.datetime_start_gmt ASC, p.ID ASC LIMIT 1',
			Query::get_instance()->get_adjacent_post_sort( '', $post, 'asc' ),
			'Failed to assert a lower-case order is normalized.'
		);
		$this->assertSame(
			'ORDER BY gpe.datetime_start_gmt DESC, p.ID DESC LIMIT 1',
			Query::get_instance()->get_adjacent_post_sort( '', $post, 'DESC; DROP TABLE wp_posts' ),
			'Failed to assert anything that is not ASC falls back to DESC.'
		);
	}

	/**
	 * Coverage for adjust_event_month_sql method.
	 *
	 * @covers ::adjust_event_month_sql
	 *
	 * @return void
	 */
	public function test_adjust_event_month_sql(): void {
		$instance = Query::get_instance();
		$table    = Event::table();

		$pieces = Utility::invoke_hidden_method(
			$instance,
			'adjust_event_month_sql',
			array( array( 'where' => '' ), '202609' )
		);

		$this->assertSame(
			sprintf(
				" AND `%1\$s`.`datetime_start` <= '2026-09-30 23:59:59'"
				. " AND `%1\$s`.`datetime_end` >= '2026-09-01 00:00:00'",
				$table
			),
			$pieces['where'],
			'Should narrow the list to events overlapping the requested month.'
		);
	}

	/**
	 * Coverage for adjust_event_month_sql method with a month it cannot use.
	 *
	 * @dataProvider data_adjust_event_month_sql_unusable_month
	 *
	 * @covers ::adjust_event_month_sql
	 *
	 * @param string $month Month value to pass through.
	 *
	 * @return void
	 */
	public function test_adjust_event_month_sql_leaves_unusable_month_alone( string $month ): void {
		$instance = Query::get_instance();
		$pieces   = array( 'where' => ' AND 1 = 1' );

		$this->assertSame(
			$pieces,
			Utility::invoke_hidden_method( $instance, 'adjust_event_month_sql', array( $pieces, $month ) ),
			'A month that is not YYYYMM should leave the query pieces untouched.'
		);
	}

	/**
	 * Data provider for unusable month values.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function data_adjust_event_month_sql_unusable_month(): array {
		return array(
			'empty'          => array( '' ),
			'no month'       => array( '2026' ),
			'month zero'     => array( '202600' ),
			'month thirteen' => array( '202613' ),
			'too short'      => array( '20269' ),
			'too long'       => array( '2026091' ),
			'separated'      => array( '2026-09' ),
			'not a number'   => array( 'september' ),
		);
	}

	/**
	 * Coverage for adjust_admin_event_sorting method filtering by event month.
	 *
	 * @covers ::adjust_admin_event_sorting
	 * @covers ::adjust_event_month_sql
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting_filters_by_event_month(): void {
		$instance = Query::get_instance();
		$wp_query = new WP_Query();
		$table    = Event::table();

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$wp_query->set( 'post_type', Event::POST_TYPE );
		$wp_query->set( 'gatherpress_event_date', '202609' );

		// Before the occurrence index is built, the events table's saved dates.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$pieces = $instance->adjust_admin_event_sorting( array( 'where' => '' ), $wp_query );

		$this->assertStringContainsString(
			sprintf( "`%s`.`datetime_start` <= '2026-09-30 23:59:59'", $table ),
			$pieces['where'],
			'The event month filter should reach the admin list query.'
		);

		// Once it is, any occurrence of a repeating event in the month.
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		$pieces = $instance->adjust_admin_event_sorting( array( 'where' => '' ), $wp_query );

		$this->assertStringContainsString(
			sprintf( "`%s`.`datetime_start` <= '2026-09-30 23:59:59'", Occurrence_Index::ALIAS ),
			$pieces['where'],
			'The occurrence index, once built.'
		);
	}

	/**
	 * Coverage for adjust_admin_event_sorting method with array shaped parameters.
	 *
	 * @covers ::adjust_admin_event_sorting
	 * @covers ::adjust_event_month_sql
	 *
	 * @return void
	 */
	public function test_adjust_admin_event_sorting_ignores_array_parameters(): void {
		$instance = Query::get_instance();
		$pieces   = array( 'where' => '' );

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$month_query = new WP_Query();
		$month_query->set( 'post_type', Event::POST_TYPE );
		$month_query->set( 'gatherpress_event_date', array( '202609' ) );

		$this->assertSame(
			'',
			$instance->adjust_admin_event_sorting( $pieces, $month_query )['where'],
			'An array shaped month should filter nothing rather than casting to "Array".'
		);

		$view_query = new WP_Query();
		$view_query->set( 'post_type', Event::POST_TYPE );
		$view_query->set( 'gatherpress_event_query', array( 'upcoming' ) );

		$this->assertSame(
			'',
			$instance->adjust_admin_event_sorting( $pieces, $view_query )['where'],
			'An array shaped view should fall back to all events rather than throwing.'
		);
	}

	/**
	 * Coverage for the month filter matching events that overlap the month.
	 *
	 * @covers ::adjust_admin_event_sorting
	 * @covers ::adjust_event_month_sql
	 *
	 * @return void
	 */
	public function test_event_month_filter_matches_overlapping_events(): void {
		$spanning = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$before   = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$within   = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		// Starts in May, still running into June.
		( new Event( $spanning ) )->save_datetimes(
			array(
				'datetime_start' => '2026-05-30 10:00:00',
				'datetime_end'   => '2026-06-02 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Starts and ends before June opens.
		( new Event( $before ) )->save_datetimes(
			array(
				'datetime_start' => '2026-05-30 10:00:00',
				'datetime_end'   => '2026-05-30 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		( new Event( $within ) )->save_datetimes(
			array(
				'datetime_start' => '2026-06-15 10:00:00',
				'datetime_end'   => '2026-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Creating posts clears the current screen, so the admin list context
		// only holds once the fixtures are in place.
		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'gatherpress_event_date' => '202606',
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
			)
		);

		$this->assertContains(
			$spanning,
			$query->posts,
			'An event running into the month should answer to it.'
		);
		$this->assertContains(
			$within,
			$query->posts,
			'An event held entirely within the month should answer to it.'
		);
		$this->assertNotContains(
			$before,
			$query->posts,
			'An event finished before the month opened should not.'
		);
	}

	/**
	 * Coverage for the month filter matching an event that spans the whole month.
	 *
	 * @covers ::adjust_admin_event_sorting
	 * @covers ::adjust_event_month_sql
	 *
	 * @return void
	 */
	public function test_event_month_filter_matches_an_event_spanning_the_month(): void {
		$straddling = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		// Opens in September, closes in November, so October passes underneath
		// it without the event either starting or ending inside the month.
		( new Event( $straddling ) )->save_datetimes(
			array(
				'datetime_start' => '2026-09-15 10:00:00',
				'datetime_end'   => '2026-11-10 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Creating posts clears the current screen, so the admin list context
		// only holds once the fixtures are in place.
		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		foreach ( array( '202609', '202610', '202611' ) as $month ) {
			$query = new WP_Query(
				array(
					'post_type'              => Event::POST_TYPE,
					'gatherpress_event_date' => $month,
					'fields'                 => 'ids',
					'posts_per_page'         => -1,
				)
			);

			$this->assertContains(
				$straddling,
				$query->posts,
				sprintf( 'An event running from September to November should answer to %s.', $month )
			);
		}

		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'gatherpress_event_date' => '202612',
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
			)
		);

		$this->assertNotContains(
			$straddling,
			$query->posts,
			'A month the event never reaches should not list it.'
		);
	}

	/**
	 * Build three events around June 2026, as the site's clock reckons it.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, int> Post IDs keyed by the part they play.
	 */
	protected function create_june_events(): array {
		$events = array(
			'within'   => array( '2026-06-15 10:00:00', '2026-06-15 14:00:00', 'America/New_York' ),
			'before'   => array( '2026-05-15 10:00:00', '2026-05-15 14:00:00', 'America/New_York' ),
			'spanning' => array( '2026-05-30 10:00:00', '2026-06-02 14:00:00', 'America/New_York' ),
		);
		$ids    = array();

		foreach ( $events as $part => $datetimes ) {
			// An explicit publish date, so the test that filters on `post_date`
			// keeps asserting the same thing after 2026 has passed.
			$ids[ $part ] = $this->mock->post(
				array(
					'post_type' => Event::POST_TYPE,
					'post_date' => '2026-02-01 09:00:00',
				)
			)->get()->ID;

			( new Event( $ids[ $part ] ) )->save_datetimes(
				array(
					'datetime_start' => $datetimes[0],
					'datetime_end'   => $datetimes[1],
					'timezone'       => $datetimes[2],
				)
			);
		}

		return $ids;
	}

	/**
	 * Coverage for a date query narrowing an event query to a window.
	 *
	 * @covers ::intercept_date_query
	 * @covers ::queries_event_post_types_only
	 * @covers ::adjust_event_date_window_sql
	 * @covers ::ensure_events_join
	 *
	 * @return void
	 */
	public function test_date_query_narrows_an_event_query_to_the_window(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$ids   = $this->create_june_events();
		$query = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
					),
				),
			)
		);

		$this->assertContains(
			$ids['within'],
			$query->posts,
			'An event held inside the window should answer to it.'
		);
		$this->assertContains(
			$ids['spanning'],
			$query->posts,
			'An event running into the window should answer to it.'
		);
		$this->assertNotContains(
			$ids['before'],
			$query->posts,
			'An event finished before the window opened should not.'
		);
	}

	/**
	 * Coverage for a date query composing with the upcoming and past views.
	 *
	 * @covers ::intercept_date_query
	 * @covers ::adjust_event_date_window_sql
	 * @covers ::ensure_events_join
	 *
	 * @return void
	 */
	public function test_date_query_composes_with_the_past_view(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$ids   = $this->create_june_events();
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
				Query::EVENT_QUERY_PARAM => 'past',
				'date_query'             => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
					),
				),
			)
		);

		$this->assertContains(
			$ids['within'],
			$query->posts,
			'A past event inside the window should survive both filters.'
		);
		$this->assertNotContains(
			$ids['before'],
			$query->posts,
			'The window should still exclude an event outside it.'
		);
	}

	/**
	 * Coverage for the two clocks disagreeing on a foreign timezone event.
	 *
	 * @covers ::intercept_date_query
	 * @covers ::adjust_event_date_window_sql
	 *
	 * @return void
	 */
	public function test_date_query_reckons_the_window_in_the_chosen_clock(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		// June 1 in Tokyo is still May 31 in New York, so the two clocks
		// disagree about whether this event belongs to June at all.
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2026-06-01 10:00:00',
				'datetime_end'   => '2026-06-01 12:00:00',
				'timezone'       => 'Asia/Tokyo',
			)
		);

		$absolute = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
					),
				),
			)
		);

		$bucketed = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
						'column'   => 'datetime_start',
					),
				),
			)
		);

		$this->assertNotContains(
			$post_id,
			$absolute->posts,
			'By the site\'s clock the event happens in May, so June should not list it.'
		);
		$this->assertContains(
			$post_id,
			$bucketed->posts,
			'By its own clock the event happens in June, which is what the local column buckets by.'
		);
	}

	/**
	 * Coverage for date queries left alone.
	 *
	 * @covers ::intercept_date_query
	 * @covers ::queries_event_post_types_only
	 *
	 * @return void
	 */
	public function test_date_query_is_left_alone_when_it_is_not_ours(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$ids = $this->create_june_events();

		// Naming a core column is how an event query keeps filtering by the
		// day its posts were written, which the admin list relies on.
		$by_publish_date = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'   => 2026,
						'column' => 'post_date',
					),
				),
			)
		);

		$mixed = new WP_Query(
			array(
				'post_type'      => array( Event::POST_TYPE, 'post' ),
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
					),
				),
			)
		);

		$this->assertContains(
			$ids['before'],
			$by_publish_date->posts,
			'A core column should filter on the 2026 publish date every fixture was given.'
		);
		$this->assertContains(
			$ids['within'],
			$by_publish_date->posts,
			'Publish-date filtering should ignore when the events themselves happen.'
		);
		// A query naming no post type at all is core's business, not ours.
		$untyped = new WP_Query(
			array(
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => 2026,
						'monthnum' => 6,
					),
				),
			)
		);

		$this->assertEmpty(
			$mixed->posts,
			'A query mixing post types should fall through to core, which finds nothing published in June 2026.'
		);
		$this->assertEmpty(
			$untyped->posts,
			'A query with no post type should fall through to core as well.'
		);
	}

	/**
	 * Password-protected events are left out or kept alone on request, and
	 * included alongside the others by default.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_has_password(): void {
		$instance  = Query::get_instance();
		$open      = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$protected = $this->mock->post(
			array(
				'post_type'     => 'gatherpress_event',
				'post_password' => 'secret',
			)
		)->get();
		$params    = array(
			'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week' ) ),
			'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week 2 hours' ) ),
			'timezone'       => 'UTC',
		);

		( new Event( $open->ID ) )->save_datetimes( $params );
		( new Event( $protected->ID ) )->save_datetimes( $params );

		$events_for = static function ( array $extra ) use ( $instance ): array {
			return $instance->get_events_list(
				array_merge(
					array(
						'event_list_type' => 'upcoming',
						'number'          => -1,
					),
					$extra
				)
			)->posts;
		};

		$without = $events_for( array( 'has_password' => false ) );
		$only    = $events_for( array( 'has_password' => true ) );
		$both    = $events_for( array() );

		$this->assertContains( $open->ID, $without, 'An open event should be kept when leaving out protected ones.' );
		$this->assertNotContains( $protected->ID, $without, 'A protected event should be left out.' );
		$this->assertSame( array( $protected->ID ), $only, 'Only the protected event should be returned.' );
		$this->assertContains( $open->ID, $both, 'The open event should be listed by default.' );
		$this->assertContains( $protected->ID, $both, 'The protected event should be listed by default.' );
	}

	/**
	 * Events are listed by their date, not by when they were published.
	 *
	 * Each event here was published in the opposite order to when it takes
	 * place, and a list cut to one event shows which one the limit keeps:
	 * the soonest upcoming event and the most recent past one.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_events_list
	 *
	 * @return void
	 */
	public function test_get_events_list_orders_by_event_date(): void {
		$instance        = Query::get_instance();
		$later_upcoming  = $this->create_dated_event( '2026-01-01 00:00:00', '+5 days' );
		$sooner_upcoming = $this->create_dated_event( '2026-01-02 00:00:00', '+1 day' );
		$recent_past     = $this->create_dated_event( '2026-01-03 00:00:00', '-3 days' );
		$older_past      = $this->create_dated_event( '2026-01-04 00:00:00', '-10 days' );

		$this->assertSame(
			array( $sooner_upcoming, $later_upcoming ),
			$instance->get_events_list(
				array(
					'event_list_type' => 'upcoming',
					'number'          => 2,
				)
			)->posts,
			'Failed to assert upcoming events are listed soonest first.'
		);
		$this->assertSame(
			array( $sooner_upcoming ),
			$instance->get_events_list(
				array(
					'event_list_type' => 'upcoming',
					'number'          => 1,
				)
			)->posts,
			'Failed to assert the limit keeps the soonest upcoming event.'
		);
		$this->assertSame(
			array( $recent_past, $older_past ),
			$instance->get_events_list(
				array(
					'event_list_type' => 'past',
					'number'          => 2,
				)
			)->posts,
			'Failed to assert past events are listed most recent first.'
		);
		$this->assertSame(
			array( $recent_past ),
			$instance->get_events_list(
				array(
					'event_list_type' => 'past',
					'number'          => 1,
				)
			)->posts,
			'Failed to assert the limit keeps the most recent past event.'
		);
	}

	/**
	 * Creates a published event with a given publish date, lasting two hours from a relative start.
	 *
	 * @since 0.36.1
	 *
	 * @param string $published The publish date, MySQL format.
	 * @param string $start     The start, relative to now (e.g. `+1 day`).
	 *
	 * @return int The event's post ID.
	 */
	private function create_dated_event( string $published, string $start ): int {
		$post_id    = $this->mock->post(
			array(
				'post_type' => 'gatherpress_event',
				'post_date' => $published,
			)
		)->get()->ID;
		$start_date = new DateTime( $start );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start_date->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start_date->modify( '+2 hours' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * A published weekly event starting tomorrow, indexed.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function weekly_event(): int {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$tomorrow = new \DateTimeImmutable( 'tomorrow', new \DateTimeZone( 'America/New_York' ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $tomorrow->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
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
	 * An upcoming list returns a repeating event once per occurrence, each row with its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 * @covers ::uses_occurrence_index
	 *
	 * @return void
	 */
	public function test_upcoming_list_has_a_row_per_occurrence(): void {
		$post_id = $this->weekly_event();
		$query   = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'orderby'                => 'datetime',
				'order'                  => 'ASC',
				'posts_per_page'         => 3,
				'post__in'               => array( $post_id ),
			)
		);
		$starts  = array_map(
			static fn( \WP_Post $post ): string => Current_Occurrence::from_post( $post )['datetime_start'],
			$query->posts
		);
		$first   = new \DateTimeImmutable( 'tomorrow', new \DateTimeZone( 'America/New_York' ) );

		$this->assertSame( array( $post_id, $post_id, $post_id ), wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertSame(
			array(
				$first->format( 'Y-m-d' ) . ' 19:00:00',
				$first->modify( '+7 days' )->format( 'Y-m-d' ) . ' 19:00:00',
				$first->modify( '+14 days' )->format( 'Y-m-d' ) . ' 19:00:00',
			),
			$starts
		);
		$this->assertGreaterThan( 50, $query->found_posts, 'Pagination counts occurrences.' );

		$parents = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => true,
				'fields'                 => 'id=>parent',
				'post__in'               => array( $post_id ),
			)
		);

		$this->assertCount(
			1,
			$parents->posts,
			'IDs with parents list the event once, even asked for each occurrence.'
		);
	}

	/**
	 * Filtering by several terms groups by occurrence too, so a series isn't folded into one row.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 *
	 * @return void
	 */
	public function test_grouped_query_keeps_occurrences(): void {
		$post_id = $this->weekly_event();
		$terms   = array(
			$this->factory()->term->create( array( 'taxonomy' => Topic::TAXONOMY ) ),
			$this->factory()->term->create( array( 'taxonomy' => Topic::TAXONOMY ) ),
		);

		wp_set_object_terms( $post_id, $terms, Topic::TAXONOMY );

		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'posts_per_page'         => 5,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'tax_query'              => array(
					array(
						'taxonomy' => Topic::TAXONOMY,
						'terms'    => $terms,
					),
				),
			)
		);

		$keys = array_map(
			static fn( \WP_Post $post ): string => (string) $post->gatherpress_occurrence_recurrence_id,
			$query->posts
		);

		$this->assertStringContainsString( 'GROUP BY', $query->request );
		$this->assertCount( 5, array_unique( $keys ), 'Each occurrence is a row of its own, though the query groups.' );
	}

	/**
	 * The join leaves a query alone when it has no events join or doesn't use the index.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 *
	 * @return void
	 */
	public function test_join_occurrence_index_leaves_other_queries(): void {
		$instance = Query::get_instance();
		$pieces   = array(
			'join'    => '',
			'where'   => '',
			'fields'  => 'wp_posts.*',
			'groupby' => '',
		);

		$this->assertSame( $pieces, $instance->join_occurrence_index( $pieces, new WP_Query() ), 'No events join.' );

		$joined = array_merge( $pieces, array( 'join' => ' LEFT JOIN ' . Event::table() . ' ON 1=1' ) );
		$query  = new WP_Query();

		$query->set( Query::OCCURRENCES_PARAM, false );

		$this->assertSame( $joined, $instance->join_occurrence_index( $joined, $query ), 'Turned off.' );

		$ids = new WP_Query();

		$ids->set( 'post_type', Event::POST_TYPE );
		$ids->set( 'fields', 'ids' );
		$ids->set( Query::OCCURRENCES_PARAM, true );

		$this->assertSame(
			$pieces,
			$instance->join_occurrence_index( $pieces, $ids ),
			'IDs asking for each occurrence.'
		);
	}

	/**
	 * Which queries list repeating events once per occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::uses_occurrence_index
	 *
	 * @return void
	 */
	public function test_uses_occurrence_index(): void {
		$instance = Query::get_instance();
		$uses     = static function ( array $vars ) use ( $instance ): bool {
			$query = new WP_Query();

			foreach ( $vars as $key => $value ) {
				$query->set( $key, $value );
			}

			return Utility::invoke_hidden_method( $instance, 'uses_occurrence_index', array( $query ) );
		};

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$this->assertTrue( $uses( array() ), 'A front-end list uses it.' );
		$this->assertFalse( $uses( array( 'fields' => 'ids' ) ), 'Duplicate IDs carry no occurrences.' );
		$this->assertFalse(
			$uses(
				array(
					'fields'                 => 'id=>parent',
					Query::OCCURRENCES_PARAM => true,
				)
			),
			'Nor IDs with parents, even when each occurrence is asked for.'
		);
		$this->assertFalse( $uses( array( Query::OCCURRENCES_PARAM => false ) ), 'Turned off.' );
		$this->assertFalse( $uses( array( 'posts_per_page' => -1 ) ), 'Every event at once lists each event once.' );
		$this->assertFalse( $uses( array( 'nopaging' => true ) ), 'Without paging too.' );
		$this->assertTrue(
			$uses(
				array(
					'posts_per_page'         => -1,
					Query::OCCURRENCES_PARAM => true,
				)
			),
			'Unless each occurrence is asked for.'
		);
		$this->assertTrue(
			$uses(
				array(
					'posts_per_page'         => -1,
					Query::OCCURRENCES_PARAM => '1',
				)
			),
			"Or '1'."
		);
		$this->assertFalse( $uses( array( Query::OCCURRENCES_PARAM => '0' ) ), "'0' turns it off." );
		$this->assertTrue( $uses( array( Query::OCCURRENCES_PARAM => 'maybe' ) ), 'Anything else leaves it on.' );

		// Every query while a feed is served, not just the feed's own.
		$this->go_to( get_feed_link() );
		$this->assertTrue( is_feed() );
		$this->assertFalse( $uses( array() ), 'A query during a feed request lists each event once.' );
		$this->go_to( home_url( '/' ) );

		$single = new WP_Query();

		$single->is_singular = true;
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'uses_occurrence_index', array( $single ) ) );

		set_current_screen( 'edit.php' );
		$this->assertFalse( $uses( array() ), 'The admin lists events once.' );
		$this->assertTrue( $uses( array( Query::OCCURRENCES_PARAM => true ) ), 'Unless asked to.' );
		set_current_screen( 'front' );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->assertFalse( $uses( array( Query::OCCURRENCES_PARAM => true ) ), 'Not before the index is built.' );
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
	}

	/**
	 * What a query's occurrences var asks for.
	 *
	 * @since TBD
	 *
	 * @covers ::requested_occurrences
	 *
	 * @return void
	 */
	public function test_requested_occurrences(): void {
		$instance  = Query::get_instance();
		$requested = static function ( $value ) use ( $instance ): ?bool {
			$query = new WP_Query();

			$query->set( Query::OCCURRENCES_PARAM, $value );

			return Utility::invoke_hidden_method( $instance, 'requested_occurrences', array( $query ) );
		};

		$this->assertTrue( $requested( true ) );
		$this->assertTrue( $requested( '1' ) );
		$this->assertFalse( $requested( 0 ) );
		$this->assertNull( $requested( '' ), 'Unset.' );
		$this->assertNull( $requested( 'maybe' ), 'Not a boolean.' );
		$this->assertNull( $requested( array( true ) ), 'Not a scalar.' );
	}

	/**
	 * An occurrence's columns are selected under the names `Current_Occurrence` reads.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Current::select_columns
	 *
	 * @return void
	 */
	public function test_occurrence_columns(): void {
		$columns = Current_Occurrence::select_columns( 'gatherpress_shown' );

		$this->assertStringStartsWith(
			'gatherpress_shown.recurrence_id AS gatherpress_occurrence_recurrence_id, ',
			$columns
		);
		$this->assertCount( count( Current_Occurrence::FIELDS ), explode( ', ', $columns ) );
	}

	/**
	 * A published weekly event that started some days ago, indexed.
	 *
	 * @since TBD
	 *
	 * @param int $days_ago Days since its first occurrence.
	 *
	 * @return int The post ID.
	 */
	protected function running_event( int $days_ago ): int {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$start   = new \DateTimeImmutable(
			sprintf( 'today -%d days', $days_ago ),
			new \DateTimeZone( 'America/New_York' )
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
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
	 * A one-row list finds a running series through the index, orders by its next or latest occurrence, and shows it.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_event_sql
	 * @covers ::lists_once_by_index
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_one_row_lists_read_the_index(): void {
		$older = $this->running_event( 20 );
		$newer = $this->running_event( 3 );
		$list  = static function ( string $type ) use ( $older, $newer ): array {
			return ( new WP_Query(
				array(
					'post_type'              => Event::POST_TYPE,
					Query::EVENT_QUERY_PARAM => $type,
					'fields'                 => 'ids',
					'orderby'                => 'datetime',
					'order'                  => 'upcoming' === $type ? 'ASC' : 'DESC',
					'post__in'               => array( $older, $newer ),
				)
			) )->posts;
		};

		// The newer series' next occurrence is 4 days out; the older one's, 1 day out.
		$this->assertSame( array( $older, $newer ), $list( 'upcoming' ), 'Both upcoming, soonest next first.' );
		// The newer series' latest past occurrence is 3 days ago; the older one's, 6 days ago.
		$this->assertSame(
			array( $newer, $older ),
			$list( 'past' ),
			'Both are past too, latest past occurrence first.'
		);

		// Listed once, each row carries the occurrence it shows: the next one, or the latest past one.
		$shown = static function ( string $type ) use ( $newer ): string {
			$rows = ( new WP_Query(
				array(
					'post_type'              => Event::POST_TYPE,
					Query::EVENT_QUERY_PARAM => $type,
					Query::OCCURRENCES_PARAM => false,
					'post__in'               => array( $newer ),
				)
			) )->posts;

			return Current_Occurrence::from_post( $rows[0] )['datetime_start'] ?? '';
		};
		$first = new \DateTimeImmutable( 'today -3 days', new \DateTimeZone( 'America/New_York' ) );

		$this->assertSame( $first->modify( '+7 days' )->format( 'Y-m-d 19:00:00' ), $shown( 'upcoming' ) );
		$this->assertSame( $first->format( 'Y-m-d 19:00:00' ), $shown( 'past' ) );
	}

	/**
	 * A list type other than upcoming or past adds no occurrence condition, with or without the index.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_event_sql
	 *
	 * @return void
	 */
	public function test_unsupported_list_type_adds_no_occurrence_condition(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$pieces = array(
			'join'    => '',
			'where'   => ' AND 1=1',
			'orderby' => '',
			'fields'  => 'wp_posts.ID',
			'groupby' => '',
		);
		$query  = new WP_Query();

		// A query for IDs lists each event once, so the index would filter it.
		$query->set( 'fields', 'ids' );

		$result = Query::get_instance()->adjust_event_sql( $pieces, 'invalid', 'DESC', 'datetime', true, $query );

		$this->assertSame( ' AND 1=1', $result['where'] );
	}

	/**
	 * Asking for each occurrence lists a repeating event once per occurrence even without an occurrence filter.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 *
	 * @return void
	 */
	public function test_explicit_occurrences_without_a_date_filter(): void {
		$series = $this->running_event( 14 );
		$list   = static fn( bool $per_date ): array => ( new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $series ),
				'posts_per_page'         => -1,
				Query::OCCURRENCES_PARAM => $per_date,
			)
		) )->posts;

		$dates = array_map(
			static fn( \WP_Post $post ): string => (string) $post->gatherpress_occurrence_recurrence_id,
			$list( true )
		);

		$this->assertGreaterThan( 50, count( $dates ), 'A row per occurrence, past and ahead.' );
		$this->assertSame( count( $dates ), count( array_unique( $dates ) ), 'Each occurrence once.' );
		$this->assertCount( 1, $list( false ), 'Once per event when turned off.' );

		$page = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertCount(
			1,
			( new WP_Query(
				array(
					'post_type'              => 'page',
					'post__in'               => array( $page ),
					Query::OCCURRENCES_PARAM => true,
				)
			) )->posts,
			'Other post types are left alone.'
		);
	}

	/**
	 * A per-occurrence list breaks ties on the event and key, and a grouped one groups by the whole key.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 *
	 * @return void
	 */
	public function test_join_occurrence_index_tiebreak_and_grouping(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$index  = Occurrence_Index::table();
		$events = Event::table();
		$clause = array(
			'join'    => " LEFT JOIN {$events} ON 1=1",
			'where'   => '',
			'fields'  => 'wp_posts.*',
			'groupby' => 'wp_posts.ID',
			'orderby' => "{$events}.datetime_start_gmt ASC",
		);
		$pieces = Query::get_instance()->join_occurrence_index( $clause, new WP_Query() );

		$this->assertSame( " LEFT JOIN {$index} AS {$events} ON 1=1", $pieces['join'], 'The index takes the name.' );
		$this->assertSame(
			"{$events}.datetime_start_gmt ASC, {$events}.post_id ASC, {$events}.recurrence_id ASC,"
				. " {$events}.datetime_start_gmt ASC",
			$pieces['orderby']
		);
		$this->assertSame(
			"wp_posts.ID, {$events}.post_id, {$events}.recurrence_id, {$events}.datetime_start_gmt",
			$pieces['groupby']
		);

		$clause['orderby'] = "{$events}.datetime_start_gmt DESC, wp_posts.ID ASC";
		$pieces            = Query::get_instance()->join_occurrence_index( $clause, new WP_Query() );

		$this->assertSame(
			"{$events}.datetime_start_gmt DESC, wp_posts.ID ASC, {$events}.post_id DESC, {$events}.recurrence_id DESC,"
				. " {$events}.datetime_start_gmt DESC",
			$pieces['orderby'],
			'The tiebreak follows the first order.'
		);

		$clause['join'] = " INNER JOIN {$events} AS e ON 1=1";

		$this->assertSame(
			$clause,
			Query::get_instance()->join_occurrence_index( $clause, new WP_Query() ),
			'An events table joined under another name is left alone.'
		);
	}

	/**
	 * A condition a plugin adds on the events table after the index is joined reads each occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::join_occurrence_index
	 *
	 * @return void
	 */
	public function test_late_events_table_sql_reads_each_occurrence(): void {
		$post_id = $this->weekly_event();
		$events  = Event::table();
		$late    = static function ( array $pieces ) use ( $events ): array {
			$pieces['where'] .= " AND {$events}.recurrence_id <> ''";

			return $pieces;
		};

		add_filter( 'posts_clauses', $late, 20 );
		$query = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'posts_per_page'         => 3,
				'post__in'               => array( $post_id ),
			)
		);
		remove_filter( 'posts_clauses', $late, 20 );

		$this->assertSame( array( $post_id, $post_id, $post_id ), wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * A list of every event at once lists each event once.
	 *
	 * @since TBD
	 *
	 * @covers ::uses_occurrence_index
	 *
	 * @return void
	 */
	public function test_unpaged_list_lists_each_event_once(): void {
		$post_id = $this->weekly_event();
		$list    = static fn( array $paging ): array => ( new WP_Query(
			array_merge(
				array(
					'post_type'              => Event::POST_TYPE,
					Query::EVENT_QUERY_PARAM => 'upcoming',
					'post__in'               => array( $post_id ),
				),
				$paging
			)
		) )->posts;

		$this->assertCount( 1, $list( array( 'posts_per_page' => -1 ) ) );
		$this->assertCount( 1, $list( array( 'nopaging' => true ) ) );
		$this->assertCount( 2, $list( array( 'posts_per_page' => 2 ) ), 'A page of occurrences.' );
	}

	/**
	 * The admin month filter and a date window find a series by any of its occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_event_month_sql
	 * @covers ::adjust_event_date_window_sql
	 *
	 * @return void
	 */
	public function test_month_and_window_find_a_series_by_any_occurrence(): void {
		$post_id = $this->weekly_event();
		$later   = new \DateTimeImmutable( 'first day of +2 months', new \DateTimeZone( 'America/New_York' ) );
		$window  = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'date_query'     => array(
					array(
						'year'     => (int) $later->format( 'Y' ),
						'monthnum' => (int) $later->format( 'n' ),
					),
				),
			)
		);

		$this->assertContains( $post_id, $window->posts, 'A window after the first occurrence.' );

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$month = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'gatherpress_event_date' => $later->format( 'Ym' ),
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
			)
		);

		set_current_screen( 'front' );

		$this->assertSame( array( $post_id ), $month->posts, 'A month after the first occurrence.' );
	}

	/**
	 * A one-row list filtered by a date window or month shows each event's date within it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers ::adjust_admin_event_sorting
	 * @covers \GatherPress\Core\Event\Date_Query::window_condition
	 * @covers \GatherPress\Core\Event\Date_Query::month_bounds
	 *
	 * @return void
	 */
	public function test_one_row_list_shows_an_occurrence_within_its_window(): void {
		// A date window is read in site time and matches an occurrence that overlaps it. In UTC,
		// a 7pm New York occurrence can start before the month and end in it, so the site uses
		// the events' timezone, where no occurrence crosses midnight.
		update_option( 'timezone_string', 'America/New_York' );

		$post_id = $this->weekly_event();
		$later   = new \DateTimeImmutable( 'first day of +2 months', new \DateTimeZone( 'America/New_York' ) );
		$shown   = static fn( WP_Query $query ): string => substr(
			(string) Current_Occurrence::from_post( $query->posts[0] )['datetime_start'],
			0,
			7
		);
		// The month the occurrence starts in, in site time.
		$in_site_time = static fn( WP_Query $query ): string => get_date_from_gmt(
			(string) Current_Occurrence::from_post( $query->posts[0] )['datetime_start_gmt'],
			'Y-m'
		);
		$window       = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => false,
				'date_query'             => array(
					array(
						'year'     => (int) $later->format( 'Y' ),
						'monthnum' => (int) $later->format( 'n' ),
					),
				),
			)
		);

		$this->assertCount( 1, $window->posts );
		$this->assertSame(
			$later->format( 'Y-m' ),
			$in_site_time( $window ),
			'The occurrence in the window, not the next one.'
		);

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$month = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'upcoming',
				'gatherpress_event_date' => $later->format( 'Ym' ),
			)
		);

		set_current_screen( 'front' );

		$this->assertCount( 1, $month->posts );
		$this->assertSame( $later->format( 'Y-m' ), $shown( $month ), 'The occurrence in the filtered month.' );
	}

	/**
	 * Two occurrences of one event that share a key, as imported rules in two timezones can, don't list it twice.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_one_row_list_joins_the_whole_occurrence(): void {
		global $wpdb;

		$post_id = $this->weekly_event();
		$next    = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => false,
			)
		);
		$date    = Current_Occurrence::from_post( $next->posts[0] );

		// The same key in another timezone, long past.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- An imported row, written as an import would.
		$wpdb->insert(
			Occurrence_Index::table(),
			array(
				'post_id'            => $post_id,
				'recurrence_id'      => $date['recurrence_id'],
				'datetime_start'     => '2000-01-01 19:00:00',
				'datetime_start_gmt' => '2000-01-01 19:00:00',
				'datetime_end'       => '2000-01-01 20:00:00',
				'datetime_end_gmt'   => '2000-01-01 20:00:00',
				'timezone'           => 'Europe/London',
			)
		);

		$again = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => false,
			)
		);

		$this->assertCount( 1, $again->posts, 'Listed once.' );
		$this->assertSame(
			$date['datetime_start_gmt'],
			Current_Occurrence::from_post( $again->posts[0] )['datetime_start_gmt'],
			'With its upcoming occurrence.'
		);
	}

	/**
	 * Events a one-row list shows at the same moment are ordered by ID, so pages neither repeat nor skip one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_one_row_list_breaks_ties_by_id(): void {
		global $wpdb;

		$first  = $this->weekly_event();
		$second = $this->weekly_event();
		$page   = static fn( int $paged ): WP_Query => new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $first, $second ),
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => false,
				'orderby'                => 'datetime',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'paged'                  => $paged,
			)
		);
		$one    = $page( 1 );

		$this->assertStringContainsString(
			Occurrence_Index::SHOWN_ALIAS . '.datetime_start_gmt ASC, ' . $wpdb->posts . '.ID ASC',
			$one->request
		);
		$this->assertSame( array( $first, $second ), array_merge( $one->posts, $page( 2 )->posts ) );
	}

	/**
	 * A one-row list of every event shows each event's date within its window, and without one its first occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_event_date_window_sql
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_one_row_list_of_every_event_shows_an_occurrence_within_its_window(): void {
		// A date window is read in site time and matches an occurrence that overlaps it. In UTC,
		// a 7pm New York occurrence can start before the month and end in it, so the site uses
		// the events' timezone, where no occurrence crosses midnight.
		update_option( 'timezone_string', 'America/New_York' );

		$post_id = $this->weekly_event();
		$later   = new \DateTimeImmutable( 'first day of +2 months', new \DateTimeZone( 'America/New_York' ) );
		$list    = static fn( array $args ): WP_Query => new WP_Query(
			array_merge(
				array(
					'post_type'              => Event::POST_TYPE,
					'post__in'               => array( $post_id ),
					Query::EVENT_QUERY_PARAM => 'all',
					Query::OCCURRENCES_PARAM => false,
				),
				$args
			)
		);
		$window  = $list(
			array(
				'date_query' => array(
					array(
						'year'     => (int) $later->format( 'Y' ),
						'monthnum' => (int) $later->format( 'n' ),
					),
				),
			)
		);

		$this->assertCount( 1, $window->posts );
		// The month the occurrence starts in, in site time.
		$this->assertSame(
			$later->format( 'Y-m' ),
			get_date_from_gmt(
				(string) Current_Occurrence::from_post( $window->posts[0] )['datetime_start_gmt'],
				'Y-m'
			),
			'The occurrence in the window, not the first one.'
		);

		$this->assertStringNotContainsString(
			Occurrence_Index::SHOWN_ALIAS,
			$list( array() )->request,
			'Without a window, each event shows its first occurrence.'
		);
	}

	/**
	 * The admin's list of every event filtered by month shows each event's date in that month.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_event_sql
	 * @covers ::adjust_admin_event_sorting
	 * @covers ::adjust_event_date_window_sql
	 *
	 * @return void
	 */
	public function test_admin_list_of_every_event_shows_an_occurrence_in_its_month(): void {
		$post_id = $this->weekly_event();
		$later   = new \DateTimeImmutable( 'first day of +2 months', new \DateTimeZone( 'America/New_York' ) );

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$month = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'all',
				'gatherpress_event_date' => $later->format( 'Ym' ),
			)
		);
		$all   = new WP_Query(
			array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => array( $post_id ),
				Query::EVENT_QUERY_PARAM => 'all',
			)
		);

		set_current_screen( 'front' );

		$this->assertCount( 1, $month->posts );
		$this->assertSame(
			$later->format( 'Y-m' ),
			substr( (string) Current_Occurrence::from_post( $month->posts[0] )['datetime_start'], 0, 7 ),
			'The occurrence in the filtered month.'
		);
		$this->assertSame(
			1,
			substr_count( $month->request, 'AS `' . Occurrence_Index::SHOWN_ALIAS . '`' ),
			'Joined once, not again for the window.'
		);
		$this->assertSame(
			1,
			substr_count( $all->request, 'AS `' . Occurrence_Index::SHOWN_ALIAS . '`' ),
			'No month: the primary occurrence, joined once.'
		);
		$this->assertStringContainsString( ' LEFT JOIN `' . Occurrence_Index::table() . '`', $all->request );
	}

	/**
	 * A weekly series that started three weeks ago.
	 *
	 * @since TBD
	 *
	 * @param string|null $ends_on The last day it repeats, if it stops.
	 *
	 * @return int The event post ID.
	 */
	protected function series_started_weeks_ago( ?string $ends_on = null ): int {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$start   = new \DateTimeImmutable( '-3 weeks', new \DateTimeZone( 'UTC' ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'ends_on'   => $ends_on,
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '12:00' ),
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
	 * Run an admin list query of every event, as the events screen does.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args The query args.
	 *
	 * @return WP_Query The query.
	 */
	protected function admin_list_of_every_event( array $args ): WP_Query {
		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$query = new WP_Query(
			$args + array(
				'post_type'              => Event::POST_TYPE,
				Query::EVENT_QUERY_PARAM => 'all',
			)
		);

		set_current_screen( 'front' );

		return $query;
	}

	/**
	 * The admin list of every event shows a running series' next occurrence, not its first.
	 *
	 * An event without an occurrence keeps its row, without an occurrence joined.
	 *
	 * @since TBD
	 *
	 * @covers ::adjust_admin_event_sorting
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_primary_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_admin_list_of_every_event_shows_the_primary_occurrence(): void {
		$series   = $this->series_started_weeks_ago();
		$dateless = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$primary  = ( new Event( $series ) )->occurrences()->primary();

		$query = $this->admin_list_of_every_event( array( 'post__in' => array( $series, $dateless ) ) );
		$rows  = array_column(
			array_map(
				static fn( \WP_Post $post ): array => array( $post->ID, Current_Occurrence::from_post( $post ) ),
				$query->posts
			),
			1,
			0
		);

		$this->assertCount( 2, $query->posts, 'Both events listed.' );
		$this->assertNotNull( $primary );
		$this->assertSame( $primary->recurrence_id, $rows[ $series ]['recurrence_id'] ?? null, 'The next occurrence.' );
		$this->assertGreaterThan(
			gmdate( Event::DATETIME_FORMAT ),
			$rows[ $series ]['datetime_end_gmt'],
			'An occurrence that has not ended.'
		);
		$this->assertNull( $rows[ $dateless ], 'No occurrence to join.' );
	}

	/**
	 * The admin list of every event shows an ended series' latest occurrence.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_primary_occurrence
	 *
	 * @return void
	 */
	public function test_admin_list_of_every_event_shows_an_ended_series_latest_occurrence(): void {
		$series = $this->series_started_weeks_ago(
			( new \DateTimeImmutable( '-2 weeks', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d' )
		);
		$query  = $this->admin_list_of_every_event( array( 'post__in' => array( $series ) ) );
		$latest = ( new \DateTimeImmutable( '-2 weeks', new \DateTimeZone( 'UTC' ) ) )->format( 'Ymd' ) . 'T120000';

		$this->assertCount( 1, $query->posts );
		$this->assertSame( $latest, Current_Occurrence::from_post( $query->posts[0] )['recurrence_id'] ?? null );
	}

	/**
	 * The admin list of every event sorts by the occurrence each row shows.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_primary_occurrence
	 *
	 * @return void
	 */
	public function test_admin_list_of_every_event_sorts_by_the_primary_occurrence(): void {
		$series   = $this->series_started_weeks_ago();
		$one_date = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $one_date ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days +1 hour' ) ),
				'timezone'       => 'UTC',
			)
		);

		$query = $this->admin_list_of_every_event(
			array(
				'post__in' => array( $series, $one_date ),
				'orderby'  => 'datetime',
				'order'    => 'ASC',
			)
		);

		// The series started three weeks ago, before the one occurrence, but shows its next occurrence, after it.
		$this->assertSame( array( $one_date, $series ), wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * Lists of each event once pass a canceled occurrence, as the event's primary one does.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::active_condition
	 *
	 * @return void
	 */
	public function test_lists_of_each_event_once_pass_a_canceled_occurrence(): void {
		$series    = $this->series_started_weeks_ago();
		$overrides = Occurrence_Overrides::get_instance();
		$next      = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		$this->assertSame(
			'',
			Utility::invoke_hidden_method(
				new Occurrence_Query(),
				'active_condition',
				array( 'occurrences', Occurrence_Status::canceled(), Occurrence_Status::kept() )
			)
		);
		$this->assertTrue( Occurrence_Status::set( get_post( $overrides->save( $series, $next ) ), 'canceled' ) );

		$primary = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;
		$shown   = static fn( WP_Query $query ): array => array_map(
			static fn( \WP_Post $post ): ?string => Current_Occurrence::from_post( $post )['recurrence_id'] ?? null,
			$query->posts
		);

		$this->assertNotSame( $next, $primary );
		$this->assertStringContainsString(
			"'{$series}:{$next}'",
			Utility::invoke_hidden_method(
				new Occurrence_Query(),
				'active_condition',
				array( 'occurrences', Occurrence_Status::canceled(), Occurrence_Status::kept() )
			)
		);
		$this->assertSame(
			array( $primary ),
			$shown( $this->admin_list_of_every_event( array( 'post__in' => array( $series ) ) ) ),
			'The admin list.'
		);

		$list = array(
			'post_type'              => Event::POST_TYPE,
			'post__in'               => array( $series ),
			'posts_per_page'         => -1,
			Query::EVENT_QUERY_PARAM => 'upcoming',
		);

		$this->assertSame(
			array( $primary ),
			$shown( new WP_Query( $list + array( Query::OCCURRENCES_PARAM => false ) ) ),
			'An upcoming list of each event once.'
		);
		$this->assertContains(
			$next,
			$shown( new WP_Query( $list + array( Query::OCCURRENCES_PARAM => true ) ) ),
			'A list of each occurrence keeps the canceled one.'
		);

		global $wpdb;

		// Every event, in a window that starts on the canceled occurrence, and past ones, which show the latest.
		$within = $wpdb->prepare(
			' AND %i.post_id = %d AND %i.recurrence_id >= %s',
			Occurrence_Index::ALIAS,
			$series,
			Occurrence_Index::ALIAS,
			$next
		);
		$pieces = array(
			'join'    => '',
			'fields'  => '',
			'orderby' => '',
		);
		$now    = gmdate( Event::DATETIME_FORMAT );
		$window = Occurrence_Query::join_shown_occurrence( $pieces, 'all', 'datetime_end_gmt', $now, 'ASC', $within );
		$past   = Occurrence_Query::join_shown_occurrence( $pieces, 'past', 'datetime_end_gmt', $now, 'ASC' );

		// phpcs:disable WordPress.DB -- Running the clauses under test.
		$this->assertSame(
			$primary,
			$wpdb->get_var(
				'SELECT ' . Occurrence_Index::SHOWN_ALIAS . ".recurrence_id FROM {$wpdb->posts}{$window['join']}"
			),
			'A month or window of every event.'
		);
		// phpcs:enable WordPress.DB
		$this->assertStringNotContainsString( 'NOT IN', $past['join'] );

		// The whole series canceled, but for one.
		$later = $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT MAX( recurrence_id ) FROM %i WHERE post_id = %d',
				Occurrence_Index::table(),
				$series
			)
		);

		( new Event_Status( $series ) )->set( 'canceled' );
		Occurrence_Status::set( get_post( $overrides->save( $series, $later ) ), 'scheduled' );

		$this->assertSame( $later, ( new Event( $series ) )->occurrences()->primary()->recurrence_id );
		$this->assertSame(
			array( $later ),
			$shown( new WP_Query( $list + array( Query::OCCURRENCES_PARAM => false ) ) ),
			'The one that goes ahead.'
		);

		// Another series, with one canceled on its own.
		$other = $this->series_started_weeks_ago();
		$first = ( new Event( $other ) )->occurrences()->primary()->recurrence_id;

		Occurrence_Status::set( get_post( $overrides->save( $other, $first ) ), 'canceled' );

		$list['post__in'] = array( $series, $other );

		$this->assertEqualsCanonicalizing(
			array( $later, ( new Event( $other ) )->occurrences()->primary()->recurrence_id ),
			$shown( new WP_Query( $list + array( Query::OCCURRENCES_PARAM => false ) ) ),
			'Both rules in one list.'
		);
	}

	/**
	 * A weekly series indexed only a month ahead, and the occurrence eight weeks from now, which has no row.
	 *
	 * @since TBD
	 *
	 * @param string|null $ends_on The series' last day, or null for a series without an end.
	 *
	 * @return array{0: int, 1: \GatherPress\Core\Event\Occurrence\Occurrence|null} The series' post ID and the
	 *                                                                             occurrence.
	 */
	protected function series_past_a_month_horizon( ?string $ends_on = null ): array {
		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => 1 );

		$series = $this->series_started_weeks_ago( $ends_on );
		$from   = new \DateTimeImmutable( '+8 weeks', new \DateTimeZone( 'UTC' ) );
		$far    = ( new Event( $series ) )->occurrences()->starting_in( $from, $from->modify( '+1 week' ) );

		return array( $series, $far[0] ?? null );
	}

	/**
	 * Cancel every upcoming occurrence the index holds for a series, one by one.
	 *
	 * @since TBD
	 *
	 * @param int $series The series' post ID.
	 *
	 * @return void
	 */
	protected function cancel_indexed_occurrences( int $series ): void {
		global $wpdb;

		$keys = $wpdb->get_col( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT recurrence_id FROM %i WHERE post_id = %d AND datetime_end_gmt >= %s',
				Occurrence_Index::table(),
				$series,
				gmdate( Event::DATETIME_FORMAT )
			)
		);

		$this->assertNotEmpty( $keys );

		foreach ( $keys as $key ) {
			$override = get_post( Occurrence_Overrides::get_instance()->save( $series, $key ) );

			$this->assertTrue( Occurrence_Status::set( $override, 'canceled' ) );
		}
	}

	/**
	 * Run an upcoming list that shows each event once.
	 *
	 * @since TBD
	 *
	 * @param int[]                $post_ids The events to list.
	 * @param array<string, mixed> $args     More query args.
	 *
	 * @return WP_Query The query.
	 */
	protected function upcoming_once( array $post_ids, array $args = array() ): WP_Query {
		return new WP_Query(
			$args + array(
				'post_type'              => Event::POST_TYPE,
				'post__in'               => $post_ids,
				'orderby'                => 'datetime',
				'order'                  => 'ASC',
				Query::EVENT_QUERY_PARAM => 'upcoming',
				Query::OCCURRENCES_PARAM => false,
			)
		);
	}

	/**
	 * The occurrence each row of a list shows, by its key.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query.
	 *
	 * @return array<int, string|null> The keys, in list order.
	 */
	protected function shown_keys( WP_Query $query ): array {
		return array_map(
			static fn( \WP_Post $post ): ?string => Current_Occurrence::from_post( $post )['recurrence_id'] ?? null,
			$query->posts
		);
	}

	/**
	 * Lists of each event once show the occurrence kept in a canceled series when it is past the index's horizon.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_lists_show_a_kept_occurrence_past_the_horizon(): void {
		list( $series, $far ) = $this->series_past_a_month_horizon();

		( new Event_Status( $series ) )->set( 'canceled' );
		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $series, $far->recurrence_id ) ),
			'scheduled'
		);

		$upcoming = $this->upcoming_once( array( $series ) );

		$this->assertSame(
			$far->recurrence_id,
			( new Event( $series ) )->occurrences()->primary()->recurrence_id,
			"The event's own link."
		);
		$this->assertSame( array( $far->recurrence_id ), $this->shown_keys( $upcoming ), 'An upcoming list.' );
		$this->assertSame(
			Current_Occurrence::from_occurrence( $far ),
			Current_Occurrence::from_post( $upcoming->posts[0] ),
			'Its dates too.'
		);
		$this->assertSame(
			array( $far->recurrence_id ),
			$this->shown_keys( $this->admin_list_of_every_event( array( 'post__in' => array( $series ) ) ) ),
			'The admin list.'
		);

		global $wpdb;

		// phpcs:ignore WordPress.DB -- Explaining the list's query.
		$plan = array_column( $wpdb->get_results( 'EXPLAIN ' . $upcoming->request ), 'select_type' );

		$this->assertContains( 'UNION', $plan );
		$this->assertNotContains( 'DEPENDENT SUBQUERY', $plan, 'Nothing runs again for each row.' );
	}

	/**
	 * Lists of each event once pass every occurrence canceled within the horizon, and sort by the one after it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_lists_pass_every_occurrence_canceled_within_the_horizon(): void {
		$series = $this->series_past_a_month_horizon()[0];
		$other  = $this->series_past_a_month_horizon()[0];
		$dated  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start  = new \DateTimeImmutable( '+3 weeks', new \DateTimeZone( 'UTC' ) );

		( new Event( $dated ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( Event::DATETIME_FORMAT ),
				'timezone'       => 'UTC',
			)
		);
		$this->cancel_indexed_occurrences( $series );

		$primary = ( new Event( $series ) )->occurrences()->primary();
		$query   = $this->upcoming_once( array( $series, $other, $dated ) );

		$this->assertFalse( ( new Event( $series ) )->occurrences()->is_indexed( $primary->start ) );
		$this->assertSame(
			array( $other, $dated, $series ),
			wp_list_pluck( $query->posts, 'ID' ),
			'Sorted by the occurrence shown.'
		);
		$this->assertSame( $primary->recurrence_id, $this->shown_keys( $query )[2] );
	}

	/**
	 * A list limited to a window shows an occurrence within it, not one past the horizon.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_a_window_shows_no_occurrence_past_the_horizon(): void {
		$series = $this->series_past_a_month_horizon()[0];
		$next   = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		$this->cancel_indexed_occurrences( $series );

		$query = $this->upcoming_once(
			array( $series ),
			array( 'date_query' => array( 'before' => gmdate( 'Y-m-d', time() + 2 * WEEK_IN_SECONDS ) ) )
		);

		$this->assertSame( array( $next ), $this->shown_keys( $query ) );
	}

	/**
	 * The query is as it was when the index holds the occurrence to show, or nothing goes ahead.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_lists_add_nothing_when_the_index_has_the_occurrence(): void {
		$series = $this->series_past_a_month_horizon()[0];
		$next   = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $series, $next ) ),
			'canceled'
		);

		$one_canceled = $this->upcoming_once( array( $series ) );

		$this->assertSame(
			array( ( new Event( $series ) )->occurrences()->primary()->recurrence_id ),
			$this->shown_keys( $one_canceled )
		);
		$this->assertStringNotContainsString( 'UNION', $one_canceled->request );

		// A series that ends within the horizon, with every occurrence left canceled.
		$ending = $this->series_past_a_month_horizon( gmdate( 'Y-m-d', time() + 2 * WEEK_IN_SECONDS ) )[0];
		$first  = ( new Event( $ending ) )->occurrences()->primary()->recurrence_id;

		$this->cancel_indexed_occurrences( $ending );

		$all_canceled = $this->upcoming_once( array( $ending ) );

		$this->assertSame( array( $first ), $this->shown_keys( $all_canceled ), 'It stays on the first.' );
		$this->assertStringNotContainsString( 'UNION', $all_canceled->request );
	}

	/**
	 * A series without a primary occurrence keeps the canceled one the index holds.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon_skips_a_series_without_a_primary_occurrence(): void {
		$series = $this->series_past_a_month_horizon()[0];
		$next   = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		$this->cancel_indexed_occurrences( $series );
		add_filter( 'gatherpress_event_primary_occurrence', '__return_null' );

		$query     = new Occurrence_Query();
		$condition = Utility::invoke_hidden_method(
			$query,
			'active_condition',
			array( Occurrence_Index::ALIAS, Occurrence_Status::canceled(), Occurrence_Status::kept() )
		);

		$selects = Utility::invoke_hidden_method(
			$query,
			'past_horizon',
			array( array( $series ), $condition, gmdate( Event::DATETIME_FORMAT ) )
		);

		$this->assertSame( array(), $selects );

		$upcoming = $this->upcoming_once( array( $series ) );

		$this->assertSame( array( $next ), $this->shown_keys( $upcoming ) );
	}

	/**
	 * An upcoming list without unfinished events shows no occurrence that has started, whatever a plugin picks.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon_follows_the_date_condition_of_the_list(): void {
		$series  = $this->series_past_a_month_horizon()[0];
		$next    = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;
		$start   = new \DateTimeImmutable( '-10 minutes', new \DateTimeZone( 'UTC' ) );
		$running = new Occurrence( $series, $start->format( 'Ymd\THis' ), $start, $start->modify( '+1 hour' ) );

		$this->cancel_indexed_occurrences( $series );
		add_filter( 'gatherpress_event_primary_occurrence', static fn(): Occurrence => $running );

		$not_started = $this->upcoming_once( array( $series ), array( 'include_unfinished' => 0 ) );
		$unfinished  = $this->upcoming_once( array( $series ), array( 'include_unfinished' => 1 ) );

		$this->assertSame( array( $next ), $this->shown_keys( $not_started ), 'It has started.' );
		$this->assertStringNotContainsString( 'UNION', $not_started->request );
		$this->assertSame( array( $running->recurrence_id ), $this->shown_keys( $unfinished ), 'It has not ended.' );
	}

	/**
	 * Only the events with an occurrence canceled or kept are read again, not every event's occurrences.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::join_shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon_reads_only_events_that_can_need_it(): void {
		$canceled = $this->series_past_a_month_horizon()[0];
		$active   = $this->series_past_a_month_horizon()[0];

		list( $kept, $far ) = $this->series_past_a_month_horizon();

		$this->cancel_indexed_occurrences( $canceled );
		( new Event_Status( $kept ) )->set( 'canceled' );
		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $kept, $far->recurrence_id ) ),
			'scheduled'
		);

		$reads = array();

		add_filter(
			'query',
			static function ( string $sql ) use ( &$reads ): string {
				if ( str_contains( $sql, 'HAVING MAX(' ) ) {
					$reads[] = $sql;
				}

				return $sql;
			}
		);
		$this->upcoming_once( array( $canceled, $active, $kept ) );

		$this->assertCount( 1, $reads );
		$this->assertStringContainsString( ".post_id IN ( {$canceled}, {$kept} )", $reads[0] );
	}

	/**
	 * The overrides of every event read from its rules are loaded in one query.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon_loads_overrides_together(): void {
		$series = array(
			$this->series_past_a_month_horizon()[0],
			$this->series_past_a_month_horizon()[0],
			$this->series_past_a_month_horizon()[0],
		);

		array_map( array( $this, 'cancel_indexed_occurrences' ), $series );

		$query     = new Occurrence_Query();
		$condition = Utility::invoke_hidden_method(
			$query,
			'active_condition',
			array( Occurrence_Index::ALIAS, Occurrence_Status::canceled(), Occurrence_Status::kept() )
		);
		$lookups   = 0;

		add_filter(
			'query',
			static function ( string $sql ) use ( &$lookups ): string {
				$lookups += (int) str_contains( $sql, 'post_parent IN' );

				return $sql;
			}
		);
		wp_cache_flush();

		$selects = Utility::invoke_hidden_method(
			$query,
			'past_horizon',
			array( $series, $condition, gmdate( Event::DATETIME_FORMAT ) )
		);

		$this->assertSameSets( $series, array_keys( $selects ) );
		$this->assertSame( 1, $lookups );
	}

	/**
	 * Only events whose next occurrence going ahead has no row yet are read from their rules.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Query::past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon(): void {
		global $wpdb;

		$passed = $this->series_past_a_month_horizon()[0];
		$ending = $this->series_past_a_month_horizon( gmdate( 'Y-m-d', time() + 2 * WEEK_IN_SECONDS ) )[0];
		$active = $this->series_past_a_month_horizon()[0];

		$this->cancel_indexed_occurrences( $passed );
		$this->cancel_indexed_occurrences( $ending );

		$query     = new Occurrence_Query();
		$condition = Utility::invoke_hidden_method(
			$query,
			'active_condition',
			array( Occurrence_Index::ALIAS, Occurrence_Status::canceled(), Occurrence_Status::kept() )
		);
		$selects   = Utility::invoke_hidden_method(
			$query,
			'past_horizon',
			array( array( $passed, $ending, $active ), $condition, gmdate( Event::DATETIME_FORMAT ) )
		);

		$this->assertArrayHasKey( $passed, $selects );
		$this->assertArrayNotHasKey( $ending, $selects, 'Nothing goes ahead.' );
		$this->assertArrayNotHasKey( $active, $selects, 'Its next occurrence has a row.' );
		$this->assertSame(
			array( 'post_id' => (string) $passed )
				+ Current_Occurrence::from_occurrence( ( new Event( $passed ) )->occurrences()->primary() ),
			$wpdb->get_row( $selects[ $passed ], ARRAY_A ) // phpcs:ignore WordPress.DB
		);
	}
}
