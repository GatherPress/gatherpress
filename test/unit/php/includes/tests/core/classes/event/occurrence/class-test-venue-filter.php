<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Venue_Filter.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Blocks\Calendar_Query;
use GatherPress\Core\Calendar\Date_Range;
use GatherPress\Core\Calendar\Projection;
use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Event\Occurrence\Venue_Filter;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/**
 * Class Test_Venue_Filter.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Venue_Filter
 */
class Test_Venue_Filter extends Base {

	/**
	 * The venue taxonomy.
	 *
	 * @since TBD
	 * @var string
	 */
	const TAXONOMY = '_gatherpress_venue';

	/**
	 * The venues' terms, by name.
	 *
	 * @since TBD
	 * @var array<string, WP_Term>
	 */
	protected array $terms = array();

	/**
	 * A weekly event at the hall for two weeks, then at the park for two.
	 *
	 * @since TBD
	 * @var int
	 */
	protected int $series = 0;

	/**
	 * Create the venues and the event.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( Index::SCHEMA_OPTION, Index::SCHEMA_VERSION );
		delete_option( Index::STALE_OPTION );

		foreach ( array( 'hall', 'park', 'cafe' ) as $name ) {
			$this->factory()->post->create(
				array(
					'post_type'  => Venue::POST_TYPE,
					'post_title' => $name,
					'post_name'  => $name,
				)
			);
			$this->terms[ $name ] = get_term_by( 'slug', "_{$name}", self::TAXONOMY );
		}

		$this->series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$row          = array(
			'starts_on' => $this->day( 1 ),
			'ends_on'   => $this->day( 14 ),
			'rrule'     => 'FREQ=WEEKLY',
			'times'     => array( '19:00' ),
			'timezone'  => 'UTC',
			'duration'  => 60,
		);

		wp_set_object_terms( $this->series, '_hall', self::TAXONOMY );
		$this->assertTrue(
			( new Event( $this->series ) )->rules()->replace(
				array(
					$row,
					array_merge(
						$row,
						array(
							'starts_on' => $this->day( 15 ),
							'ends_on'   => $this->day( 28 ),
							'venue'     => $this->terms['park']->term_id,
						)
					),
				)
			)
		);
	}

	/**
	 * A date some days from today.
	 *
	 * @since TBD
	 *
	 * @param int $days Days from today.
	 *
	 * @return string The date, as `Y-m-d`.
	 */
	protected function day( int $days ): string {
		return gmdate( 'Y-m-d', strtotime( "+{$days} days" ) );
	}

	/**
	 * The dates an events list shows.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args More query arguments.
	 *
	 * @return string[] The dates of its rows, as `Y-m-d`.
	 */
	protected function dates( array $args ): array {
		$query = new WP_Query(
			array_merge(
				array(
					'post_type'              => Event::POST_TYPE,
					Query::EVENT_QUERY_PARAM => 'upcoming',
					'orderby'                => 'datetime',
					'order'                  => 'ASC',
					'posts_per_page'         => 20,
				),
				$args
			)
		);

		return array_map(
			static fn( WP_Post $post ): string => substr( Current::from_post( $post )['datetime_start'], 0, 10 ),
			$query->posts
		);
	}

	/**
	 * A term filter.
	 *
	 * @since TBD
	 *
	 * @param string $name    The venue's name.
	 * @param array  $changes Fields to replace.
	 *
	 * @return array<string, mixed> The filter.
	 */
	protected function filter( string $name, array $changes = array() ): array {
		return array_merge(
			array(
				'taxonomy' => self::TAXONOMY,
				'field'    => 'slug',
				'terms'    => "_{$name}",
			),
			$changes
		);
	}

	/**
	 * Query arguments with term filters.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $filters The term filters.
	 *
	 * @return array<string, mixed> The arguments.
	 */
	protected function args( array $filters ): array {
		return array( 'tax_query' => $filters ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
	}

	/**
	 * A filter for a query's term filters.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $tax_query The term filters.
	 *
	 * @return Venue_Filter The filter.
	 */
	protected function venue_filter( array $tax_query ): Venue_Filter {
		$query = new WP_Query();
		$query->parse_query( $this->args( $tax_query ) );
		$query->parse_tax_query( $query->query_vars );

		return new Venue_Filter( $query );
	}

	/**
	 * Which of the event's occurrences a filter leaves: at the hall, and at the park.
	 *
	 * @since TBD
	 *
	 * @param Venue_Filter $filter The filter.
	 *
	 * @return bool[] Whether it leaves the first, and the last.
	 */
	protected function allowed( Venue_Filter $filter ): array {
		$occurrences = ( new Event( $this->series ) )->occurrences()->in_range(
			date_create_immutable( $this->day( 0 ) ),
			date_create_immutable( $this->day( 40 ) )
		);

		return array( $filter->allows( $occurrences[0] ), $filter->allows( end( $occurrences ) ) );
	}

	/**
	 * A condition built from a list's term filters.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::sql
	 * @covers ::allows
	 * @covers ::carrying
	 * @covers ::either
	 * @covers ::sets_of
	 * @covers ::set_of
	 *
	 * @return void
	 */
	public function test_filters(): void {
		$hall = $this->terms['hall']->term_id;
		$park = $this->terms['park']->term_id;

		$at_park = $this->venue_filter( array( $this->filter( 'park' ) ) );
		$this->assertSame(
			" AND `i`.venue_term_id IN ( 0, {$park} )"
			. ' AND NOT ( `i`.venue_term_id = 0 AND `i`.post_id IN ( '
			. Venues::only_carrying_sql( array( $park ) ) . ' ) )',
			$at_park->sql( 'i' )
		);
		$this->assertSame( array( false, true ), $this->allowed( $at_park ) );

		$at_hall = $this->venue_filter( array( $this->filter( 'hall' ) ) );
		$this->assertSame( array( true, false ), $this->allowed( $at_hall ) );

		$either = $this->venue_filter(
			array(
				'relation' => 'OR',
				$this->filter( 'hall' ),
				$this->filter(
					'park',
					array(
						'field' => 'term_id',
						'terms' => array( $park ),
					)
				),
			)
		);
		$this->assertSame( array( true, true ), $this->allowed( $either ) );
		$queries = get_num_queries();
		$this->assertStringContainsString( "venue_term_id IN ( 0, {$hall}, {$park} )", $either->sql( 'i' ) );
		$this->assertSame( $queries, get_num_queries(), "The list's query finds the events itself." );

		$nested = $this->venue_filter(
			array(
				'relation' => 'OR',
				array( $this->filter( 'park' ), $this->filter( 'cafe' ) ),
				$this->filter( 'hall' ),
			)
		);
		$this->assertSame( array( true, false ), $this->allowed( $nested ), 'At the park, but not the cafe too.' );

		$both = $this->venue_filter( array( $this->filter( 'hall' ), $this->filter( 'park' ) ) );
		$this->assertSame( array( false, false ), $this->allowed( $both ), 'No occurrence is at both.' );
	}

	/**
	 * Term filters that don't say which venue an occurrence is at.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::sql
	 * @covers ::allows
	 * @covers ::sets_of
	 * @covers ::set_of
	 *
	 * @return void
	 */
	public function test_other_filters(): void {
		$topic = array(
			'taxonomy' => 'category',
			'field'    => 'slug',
			'terms'    => 'news',
		);
		wp_insert_term( 'Online', self::TAXONOMY, array( 'slug' => 'online-event' ) );

		$filters = array(
			'no terms'           => array(),
			'another taxonomy'   => array( $topic ),
			'an excluded venue'  => array( $this->filter( 'park', array( 'operator' => 'NOT IN' ) ) ),
			'online events'      => array( $this->filter( 'online', array( 'terms' => 'online-event' ) ) ),
			'a missing venue'    => array( $this->filter( 'missing' ) ),
			'a venue or a topic' => array(
				'relation' => 'OR',
				$this->filter( 'park' ),
				$topic,
			),
		);

		foreach ( $filters as $name => $tax_query ) {
			$filter = $this->venue_filter( $tax_query );

			$this->assertSame( '', $filter->sql( 'i' ), $name );
			$this->assertSame( array( true, true ), $this->allowed( $filter ), $name );
		}

		$this->assertSame( '', ( new Venue_Filter( null ) )->sql( 'i' ) );
	}

	/**
	 * A list filtered by a venue has only the occurrences there, whether it shows each one or the event once.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Query
	 * @covers \GatherPress\Core\Event\Occurrence\Query
	 *
	 * @return void
	 */
	public function test_lists(): void {
		$at = fn( string $name ): array => $this->args( array( $this->filter( $name ) ) );

		$this->assertSame( array( $this->day( 1 ), $this->day( 8 ) ), $this->dates( $at( 'hall' ) ) );
		$this->assertSame( array( $this->day( 15 ), $this->day( 22 ) ), $this->dates( $at( 'park' ) ) );
		$this->assertSame( array(), $this->dates( $at( 'cafe' ) ) );
		$this->assertCount( 4, $this->dates( array() ) );

		$once = array( Query::PER_OCCURRENCE_PARAM => false );
		$this->assertSame( array( $this->day( 1 ) ), $this->dates( $at( 'hall' ) + $once ) );
		$this->assertSame( array( $this->day( 15 ) ), $this->dates( $at( 'park' ) + $once ), 'Its first one there.' );
	}

	/**
	 * The calendar editor's preview lists only the occurrences at the venue it's filtered by.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Blocks\Calendar_Query::add_rest_occurrences
	 * @covers \GatherPress\Core\Blocks\Calendar_Query::rest_post_type_query
	 * @covers \GatherPress\Core\Blocks\Calendar_Query::venue_filter
	 *
	 * @return void
	 */
	public function test_calendar_editor(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$calendar = Calendar_Query::get_instance();
		$request  = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );
		$request->set_param( Query_Builder::CALENDAR_QUERY_PARAM, 1 );
		$request->set_param( 'start_date', $this->day( 0 ) );
		$request->set_param( 'end_date', $this->day( 40 ) );
		$request->set_param( '_fields', 'id,gatherpress_occurrences' );

		$dates = function ( string $name ) use ( $calendar, $request ): array {
			$args = $this->args( array( $this->filter( $name ) ) ) + array( 'post_type' => Event::POST_TYPE );
			$calendar->rest_post_type_query( $args, $request );

			$response = $calendar->add_rest_occurrences(
				new WP_REST_Response( array() ),
				get_post( $this->series ),
				$request
			);

			return array_map(
				static fn( array $row ): string => substr( $row['start'], 0, 10 ),
				$response->get_data()['gatherpress_occurrences']
			);
		};

		$this->assertSame( array( $this->day( 15 ), $this->day( 22 ) ), $dates( 'park' ) );
		$this->assertSame( array( $this->day( 1 ), $this->day( 8 ) ), $dates( 'hall' ) );

		// The venue a calendar on its page is filtered by.
		$page_filter = static fn(): Venue_Filter => Utility::invoke_hidden_method(
			$calendar,
			'venue_filter',
			array( array( 'post_type' => Event::POST_TYPE ), $request )
		);
		$request->set_param( 'gatherpress_shadow_source_post_type', Venue::POST_TYPE );
		$request->set_param(
			'gatherpress_shadow_source_post_id',
			get_page_by_path( 'park', OBJECT, Venue::POST_TYPE )->ID
		);
		$this->assertSame( array( true, true ), $this->allowed( $page_filter() ), 'Not asked for.' );

		$request->set_param( 'shadow_filter', 1 );
		$this->assertSame( array( false, true ), $this->allowed( $page_filter() ) );
	}

	/**
	 * A calendar filtered by a venue leaves out projected occurrences somewhere else.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\Projection
	 *
	 * @return void
	 */
	public function test_calendar_past_the_index(): void {
		$row = array(
			'starts_on' => $this->day( 1 ),
			'rrule'     => 'FREQ=WEEKLY',
			'times'     => array( '19:00' ),
			'timezone'  => 'UTC',
			'duration'  => 60,
			'venue'     => $this->terms['park']->term_id,
		);
		( new Event( $this->series ) )->rules()->replace( array( $row ) );

		$month  = Index::get_instance()->horizon()->modify( 'first day of this month' )->modify( '+3 months' );
		$range  = Date_Range::from_attributes( array( 'selectedDate' => $month->format( 'Y-m-d' ) ) );
		$counts = array();

		foreach ( array( 'hall', 'park' ) as $name ) {
			$counts[ $name ] = count(
				( new Projection( $range ) )->add_entries(
					array(),
					$this->args( array( $this->filter( $name ) ) ) + array(
						'post_type'      => Event::POST_TYPE,
						'posts_per_page' => 100,
					)
				)
			);
		}

		$this->assertSame( 0, $counts['hall'] );
		$this->assertGreaterThan( 0, $counts['park'] );
	}
}
