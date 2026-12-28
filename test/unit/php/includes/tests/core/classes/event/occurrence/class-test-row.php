<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Row.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Row as Occurrence_Row;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Topic;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Row.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Row
 */
class Test_Row extends Base {

	/**
	 * Sign in as an administrator, who sees every event in the list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Occurrence_Link::get_instance()->maybe_install();
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Restore the front end, the current user and the assets.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_dequeue_script( 'gatherpress-event-list' );
		wp_deregister_script( 'gatherpress-event-list' );
		wp_dequeue_style( 'wp-components' );
		set_current_screen( 'front' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * A published event repeating weekly at 19:00 UTC, from Monday, January 5, 2099 unless told otherwise.
	 *
	 * @since TBD
	 *
	 * @param int    $count How many occurrences it has.
	 * @param string $start The first day. The occurrence index holds only a series' first occurrence past its horizon.
	 *
	 * @return int The post ID.
	 */
	protected function series( int $count = 30, string $start = '2099-01-05' ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Huddle',
			)
		);

		$last  = strtotime( sprintf( '%s +%d weeks', $start, $count - 1 ) );
		$saved = ( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start,
					'ends_on'   => gmdate( 'Y-m-d', $last ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=' . strtoupper( substr( gmdate( 'D', $last ), 0, 2 ) ),
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertTrue( $saved, 'The rules are saved.' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * The timestamps of 30 weekly occurrences at 19:00 UTC, half of them past.
	 *
	 * @since TBD
	 *
	 * @return int[] The timestamps.
	 */
	protected function weeks(): array {
		$first = strtotime( gmdate( 'Y-m-d 19:00:00', time() - 15 * WEEK_IN_SECONDS ) );

		return array_map( static fn( int $week ): int => $first + $week * WEEK_IN_SECONDS, range( 0, 29 ) );
	}

	/**
	 * Request one of the class's routes.
	 *
	 * @since TBD
	 *
	 * @param string                    $route  The route's name.
	 * @param array<string, int|string> $params The parameters.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function request( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', sprintf( '/%s/event/%s', GATHERPRESS_REST_NAMESPACE, $route ) );

		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Row::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'load-edit.php',
					'priority' => 10,
					'callback' => array( $instance, 'enqueue_assets' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'post_row_actions',
					'priority' => 10,
					'callback' => array( $instance, 'add_edit_action' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'page_row_actions',
					'priority' => 10,
					'callback' => array( $instance, 'add_edit_action' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'wp_ajax_inline-save',
					'priority' => PHP_INT_MIN,
					'callback' => array( $instance, 'prepare_quick_edit' ),
				),
			),
			$instance
		);
	}

	/**
	 * The script loads on the list of events, and on no other list.
	 *
	 * @since TBD
	 *
	 * @covers ::enqueue_assets
	 *
	 * @return void
	 */
	public function test_enqueue_assets(): void {
		$instance = Occurrence_Row::get_instance();

		set_current_screen( 'edit-post' );
		$instance->enqueue_assets();
		$this->assertFalse( wp_script_is( 'gatherpress-event-list' ), 'Not on the list of posts.' );

		set_current_screen( 'edit-' . Event::POST_TYPE );
		$instance->enqueue_assets();
		$this->assertTrue( wp_script_is( 'gatherpress-event-list' ), 'On the list of events.' );
		$this->assertTrue( wp_style_is( 'wp-components' ), 'With the styles its field needs.' );
	}

	/**
	 * A repeating event's row can edit the occurrence it shows, next to editing the event.
	 *
	 * @since TBD
	 *
	 * @covers ::add_edit_action
	 *
	 * @return void
	 */
	public function test_add_edit_action(): void {
		$instance = Occurrence_Row::get_instance();
		$post     = get_post( $this->series() );
		$one_off  = get_post( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );
		$date     = ( new Event( $post->ID ) )->occurrences()->find( '20990112T190000' );
		$actions  = array(
			'edit'  => 'Edit',
			'trash' => 'Trash',
		);
		$with     = static fn( array $given ): array => Current_Occurrence::get_instance()->with(
			$post->ID,
			$date,
			static fn(): array => $instance->add_edit_action( $given, $post )
		);

		$this->assertSame( $actions, $instance->add_edit_action( $actions, $one_off ), 'It has one occurrence.' );
		$this->assertSame( $actions, $instance->add_edit_action( $actions, $post ), 'No occurrence is shown.' );
		$this->assertSame( array( 'untrash' => 'Restore' ), $with( array( 'untrash' => 'Restore' ) ), 'No Edit.' );

		$added = $with( $actions );

		$this->assertSame( array( 'edit', 'gatherpress_edit_occurrence', 'trash' ), array_keys( $added ) );
		$this->assertStringContainsString( 'occurrence=20990112T190000', $added['gatherpress_edit_occurrence'] );
		$this->assertStringContainsString( 'post=' . $post->ID, $added['gatherpress_edit_occurrence'] );
		$this->assertStringContainsString( 'Huddle&#8221;: January 12, 2099', $added['gatherpress_edit_occurrence'] );
		$this->assertStringContainsString( '>Edit Occurrence</a>', $added['gatherpress_edit_occurrence'] );
	}

	/**
	 * The row Quick Edit answers with shows the event's primary occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_quick_edit
	 * @covers ::add_primary_occurrence
	 *
	 * @return void
	 */
	public function test_quick_edit_row_has_an_occurrence(): void {
		$instance = Occurrence_Row::get_instance();
		$post     = get_post( $this->series() );
		$one_off  = get_post( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$instance->prepare_quick_edit();
		$this->assertSame( 9, has_action( 'the_post', array( $instance, 'add_primary_occurrence' ) ) );

		$instance->add_primary_occurrence( $post );
		$instance->add_primary_occurrence( $one_off );

		$this->assertSame( '20990105T190000', Current_Occurrence::from_post( $post )['recurrence_id'] ?? null );
		$this->assertNull(
			Current_Occurrence::from_post( $one_off ),
			'An event that does not repeat has one occurrence.'
		);

		// A row that already carries an occurrence keeps it.
		$post->gatherpress_occurrence_recurrence_id = '20990112T190000';
		$instance->add_primary_occurrence( $post );
		$this->assertSame( '20990112T190000', Current_Occurrence::from_post( $post )['recurrence_id'] ?? null );
	}

	/**
	 * A repeating event's date is wrapped for the script, and another event's is text.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 * @covers ::has_occurrences
	 *
	 * @return void
	 */
	public function test_render(): void {
		$instance = Occurrence_Row::get_instance();
		$post_id  = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$date     = ( new Event( $post_id ) )->occurrences()->find( '20990112T190000' );

		$this->assertSame( Event::DATETIME_PLACEHOLDER, html_entity_decode( $instance->render( $one_off ) ) );
		$this->assertStringNotContainsString( '<div', $instance->render( $post_id ), 'No occurrence shown.' );

		$html = Current_Occurrence::get_instance()->with(
			$post_id,
			$date,
			static fn(): string => $instance->render( $post_id )
		);

		$this->assertStringContainsString( 'data-recurrence-id="20990112T190000" data-title="Huddle"', $html );
		$this->assertStringContainsString( sprintf( 'data-post-id="%d"', $post_id ), $html );
		$this->assertStringContainsString( '>January 12, 2099 7:00 pm to 8:00 pm', $html );
	}

	/**
	 * The script gets the event's full title as plain text, also when it has a `<`.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_gives_the_full_title(): void {
		$instance = Occurrence_Row::get_instance();
		$post_id  = $this->series();

		// As an administrator saves it. Others' titles are stored with the `<` encoded.
		kses_remove_filters();
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'I <3 <em>WordPress</em>',
			)
		);

		$html = Current_Occurrence::get_instance()->with(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( '20990112T190000' ),
			static fn(): string => $instance->render( $post_id )
		);

		$this->assertStringContainsString( 'data-title="I &lt;3 WordPress"', $html );
	}

	/**
	 * Only a user who sees the event in the list can use the routes.
	 *
	 * @since TBD
	 *
	 * @covers ::can_list
	 * @covers ::occurrences_route
	 * @covers ::row_route
	 *
	 * @return void
	 */
	public function test_can_list(): void {
		$params = array(
			'post_id'       => $this->series(),
			'recurrence_id' => '20990105T190000',
		);

		foreach ( array( 'row', 'row-occurrences' ) as $route ) {
			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );
			$this->assertSame( 200, $this->request( $route, $params )->get_status(), $route );

			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertSame( 403, $this->request( $route, $params )->get_status(), $route );

			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->request( $route, $params )->get_status(), $route );
		}

		// Another author's private event isn't in a contributor's list.
		wp_update_post(
			array(
				'ID'          => $params['post_id'],
				'post_status' => 'private',
			)
		);
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( 403, $this->request( 'row', $params )->get_status() );

		$this->assertSame( 'row-occurrences', Occurrence_Row::get_instance()->occurrences_route()['route'] );
		$this->assertSame( 'row', Occurrence_Row::get_instance()->row_route()['route'] );

		$missing = new WP_REST_Request();
		$missing->set_query_params( array( 'post_id' => 0 ) );
		$this->assertFalse( Occurrence_Row::can_list( $missing ) );
	}

	/**
	 * Without a search, the occurrences around the one shown are offered, before and after it.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::indexed_occurrences
	 * @covers ::label
	 *
	 * @return void
	 */
	public function test_occurrences_around_the_shown_one(): void {
		$weeks   = $this->weeks();
		$post_id = $this->series( 30, gmdate( 'Y-m-d', $weeks[0] ) );
		$dates   = fn( string $shown ): array => $this->request(
			'row-occurrences',
			array(
				'post_id'       => $post_id,
				'recurrence_id' => $shown,
			)
		)->get_data()['occurrences'];
		$all     = array_map( static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ), $weeks );

		$this->assertSame( array_slice( $all, 5, 20 ), array_column( $dates( $all[15] ), 'value' ), 'Middle.' );
		$this->assertSame( array_slice( $all, 0, 20 ), array_column( $dates( $all[0] ), 'value' ), 'First.' );
		$this->assertSame( array_slice( $all, 10, 20 ), array_column( $dates( $all[29] ), 'value' ), 'Last.' );
		$this->assertStringStartsWith(
			gmdate( 'F j, Y', $weeks[0] ) . ' 7:00 pm to 8:00 pm',
			$dates( $all[0] )[0]['label']
		);
		$this->assertSame(
			array(),
			Utility::get_hidden_property( Current_Occurrence::get_instance(), 'current' ),
			'Labeling the occurrences leaves none of them shown.'
		);
	}

	/**
	 * A search finds the occurrences whose text contains it, ignoring case.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 *
	 * @return void
	 */
	public function test_occurrences_search(): void {
		$weeks  = $this->weeks();
		$month  = gmdate( 'Ym', $weeks[8] );
		$params = array(
			'post_id'       => $this->series( 30, gmdate( 'Y-m-d', $weeks[0] ) ),
			'recurrence_id' => gmdate( 'Ymd\T190000', $weeks[20] ),
			'search'        => strtoupper( gmdate( 'F', $weeks[8] ) ),
		);

		$this->assertSame(
			array_values(
				array_filter(
					array_map( static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ), $weeks ),
					static fn( string $date ): bool => str_starts_with( $date, $month )
				)
			),
			array_column( $this->request( 'row-occurrences', $params )->get_data()['occurrences'], 'value' )
		);

		$params['search'] = 'nothing like it';
		$this->assertSame( array(), $this->request( 'row-occurrences', $params )->get_data()['occurrences'] );
	}

	/**
	 * The timestamps of weekly occurrences at 19:00 UTC, the last ones still to come.
	 *
	 * @since TBD
	 *
	 * @param int $count How many occurrences there are.
	 *
	 * @return int[] The timestamps.
	 */
	protected function long_weeks( int $count ): array {
		$first = strtotime( gmdate( 'Y-m-d 19:00:00', time() - ( $count - 10 ) * WEEK_IN_SECONDS ) );

		return array_map(
			static fn( int $week ): int => $first + $week * WEEK_IN_SECONDS,
			range( 0, $count - 1 )
		);
	}

	/**
	 * Search a series' occurrences, counting the occurrences labeled and the index rows read for it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $shown   The recurrence ID of the occurrence shown.
	 * @param string $search  The search.
	 *
	 * @return array{found: string[], labeled: int, limits: int[]} The recurrence IDs found, how many occurrences were
	 *                                                             labeled, and the `LIMIT` of each query of the index.
	 */
	protected function measured_search( int $post_id, string $shown, string $search ): array {
		$labeled = 0;
		$limits  = array();
		$count   = static function ( string $format ) use ( &$labeled ): string {
			++$labeled;

			return $format;
		};
		$watch   = static function ( string $query ) use ( &$limits ): string {
			if ( str_contains( $query, Occurrence_Index::table() ) ) {
				$limits[] = 1 === preg_match( '/ LIMIT (\d+)$/', $query, $match ) ? (int) $match[1] : PHP_INT_MAX;
			}

			return $query;
		};

		add_filter( 'gatherpress_date_format', $count );
		add_filter( 'query', $watch );

		$found = $this->request(
			'row-occurrences',
			array(
				'post_id'       => $post_id,
				'recurrence_id' => $shown,
				'search'        => $search,
			)
		)->get_data()['occurrences'];

		remove_filter( 'gatherpress_date_format', $count );
		remove_filter( 'query', $watch );

		return array(
			'found'   => array_column( $found, 'value' ),
			'labeled' => $labeled,
			'limits'  => $limits,
		);
	}

	/**
	 * Without a search, only the occurrences around the one shown are read and labeled, however long the series is.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::shown_or_first
	 * @covers ::indexed_occurrences
	 *
	 * @return void
	 */
	public function test_occurrences_without_search_reads_a_window(): void {
		$weeks   = $this->long_weeks( 200 );
		$all     = array_map( static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ), $weeks );
		$post_id = $this->series( 200, gmdate( 'Y-m-d', $weeks[0] ) );
		$result  = $this->measured_search( $post_id, $all[100], '' );

		$this->assertSame( array_slice( $all, 90, 20 ), $result['found'] );
		$this->assertSame( 20, $result['labeled'] );
		$this->assertSame( array( 1, 20, 20 ), $result['limits'], 'The one shown, and a window on each side.' );

		$this->assertSame(
			array_slice( $all, 0, 20 ),
			$this->measured_search( $post_id, '20000101T190000', '' )['found'],
			'From the first, when the event has no such occurrence.'
		);
	}

	/**
	 * A search stops labeling occurrences once it has enough matches.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::nearest_matches
	 *
	 * @return void
	 */
	public function test_occurrences_with_search_stops_after_limit_matches(): void {
		$weeks   = $this->long_weeks( 200 );
		$all     = array_map( static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ), $weeks );
		$post_id = $this->series( 200, gmdate( 'Y-m-d', $weeks[0] ) );
		$result  = $this->measured_search( $post_id, $all[100], '7:00 PM' );

		$this->assertSame( array_slice( $all, 90, 20 ), $result['found'] );
		$this->assertSame( 20, $result['labeled'] );
	}

	/**
	 * A search finds what labeling every occurrence would, wherever its matches are.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::nearest_matches
	 *
	 * @return void
	 */
	public function test_occurrences_with_search_finds_the_nearest_matches(): void {
		$weeks   = $this->long_weeks( 200 );
		$all     = array_map( static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ), $weeks );
		$post_id = $this->series( 200, gmdate( 'Y-m-d', $weeks[0] ) );
		// A month with matches on both sides, a year at one end, and a single day far from most of them.
		$searches = array(
			gmdate( 'F', $weeks[100] ),
			gmdate( 'Y', $weeks[0] ),
			gmdate( 'F j, Y', $weeks[2] ),
		);

		foreach ( $searches as $search ) {
			foreach ( array( 0, 5, 100, 195, 199 ) as $at ) {
				$matches = array_filter(
					$weeks,
					static fn( int $week ): bool => str_contains( gmdate( 'F j, Y', $week ), $search )
				);
				$before  = count( array_filter( array_keys( $matches ), static fn( int $key ): bool => $key < $at ) );
				$offset  = max( 0, min( $before - 10, count( $matches ) - 20 ) );

				$this->assertSame(
					array_map(
						static fn( int $week ): string => gmdate( 'Ymd\T190000', $week ),
						array_slice( $matches, $offset, 20 )
					),
					$this->measured_search( $post_id, $all[ $at ], $search )['found'],
					sprintf( '"%s" from occurrence %d.', $search, $at )
				);
			}
		}
	}

	/**
	 * A search that finds little labels no more occurrences than the cap, nearest the one shown first.
	 *
	 * @since TBD
	 *
	 * @covers ::nearest_matches
	 *
	 * @return void
	 */
	public function test_nearest_matches_stops_at_the_cap(): void {
		$post_id = $this->series( 2 );
		$rows    = static fn( int $step ): array => array_map(
			static function ( int $day ) use ( $step ): array {
				$date = gmdate( 'Y-m-d', strtotime( '2050-01-01' ) + $step * $day * DAY_IN_SECONDS );

				return array(
					'recurrence_id'      => str_replace( '-', '', $date ) . 'T190000',
					'datetime_start'     => $date . ' 19:00:00',
					'datetime_start_gmt' => $date . ' 19:00:00',
					'datetime_end'       => $date . ' 20:00:00',
					'datetime_end_gmt'   => $date . ' 20:00:00',
					'timezone'           => 'UTC',
				);
			},
			range( 1, Occurrence_Row::MAX_LABELED )
		);
		$before  = $rows( -1 );
		$after   = $rows( 1 );
		$labeled = 0;
		$search  = static fn( array $row ): array => array_column(
			Utility::invoke_hidden_method(
				Occurrence_Row::get_instance(),
				'nearest_matches',
				array(
					$post_id,
					$before,
					$after,
					strtolower( gmdate( 'F j, Y', strtotime( $row['datetime_start'] ) ) ),
				)
			),
			'value'
		);

		add_filter(
			'gatherpress_date_format',
			static function ( string $format ) use ( &$labeled ): string {
				++$labeled;

				return $format;
			}
		);

		$last = intdiv( Occurrence_Row::MAX_LABELED, 2 ) - 1;

		$this->assertSame(
			array( $before[ $last ]['recurrence_id'] ),
			$search( $before[ $last ] ),
			'The last labeled.'
		);
		$this->assertSame( Occurrence_Row::MAX_LABELED, $labeled );
		$this->assertSame( array(), $search( $before[ $last + 1 ] ), 'The first left out.' );
		$this->assertSame( 2 * Occurrence_Row::MAX_LABELED, $labeled );

		// Every row on one side matches and none on the other, so the cap stops the search for the other's half.
		$labeled = 0;
		$found   = static fn( array $earlier, array $later, string $year ): array => array_column(
			Utility::invoke_hidden_method(
				Occurrence_Row::get_instance(),
				'nearest_matches',
				array( $post_id, $earlier, $later, $year )
			),
			'value'
		);

		$this->assertSame(
			array_column( array_slice( $after, 0, 20 ), 'recurrence_id' ),
			$found( $before, $after, ', 2050' ),
			'The list is filled from the side with matches.'
		);
		$this->assertSame( Occurrence_Row::MAX_LABELED, $labeled );
		$this->assertSame(
			array_reverse( array_column( array_slice( $before, 0, 20 ), 'recurrence_id' ) ),
			$found( $before, $after, ', 2049' ),
			'The same, before the one shown.'
		);
		$this->assertSame(
			array_column(
				array_merge( array_reverse( array_slice( $before, 0, 10 ) ), array_slice( $after, 0, 10 ) ),
				'recurrence_id'
			),
			$found(
				// Fifteen that don't match come first, so the other side has run out by the time these do.
				array_merge( array_fill( 0, 15, array( 'timezone' => 'Asia/Tokyo' ) + $after[0] ), $before ),
				array_slice( $after, 0, 12 ),
				' 7:00 pm to 8:00 pm utc'
			),
			'A side that runs out with more than half the list still leaves the other its half.'
		);
	}

	/**
	 * Occurrences that start together are split by recurrence ID, so none is missed or read twice.
	 *
	 * @since TBD
	 *
	 * @covers ::indexed_occurrences
	 * @covers ::shown_or_first
	 *
	 * @return void
	 */
	public function test_indexed_occurrences_that_start_together(): void {
		global $wpdb;

		$instance = Occurrence_Row::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$ids      = array( '20990105T190000', '20990112T190000', '20990119T190000' );

		$this->assertNull( Utility::invoke_hidden_method( $instance, 'shown_or_first', array( $post_id, $ids[0] ) ) );
		$this->assertSame( array(), $this->measured_search( $post_id, $ids[0], '' )['found'], 'It has none.' );

		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A plugin-owned table.
			$wpdb->insert(
				Occurrence_Index::table(),
				array(
					'post_id'            => $post_id,
					'recurrence_id'      => $id,
					'datetime_start_gmt' => '2099-01-12 19:00:00',
				)
			);
		}

		$from = Utility::invoke_hidden_method( $instance, 'shown_or_first', array( $post_id, $ids[1] ) );
		$read = static fn( bool $before ): array => array_column(
			Utility::invoke_hidden_method( $instance, 'indexed_occurrences', array( $post_id, $from, $before, 20 ) ),
			'recurrence_id'
		);

		$this->assertSame( array( $ids[0] ), $read( true ) );
		$this->assertSame( array( $ids[1], $ids[2] ), $read( false ) );
	}

	/**
	 * A row describes the occurrence asked for: its title, RSVPs and topics.
	 *
	 * @since TBD
	 *
	 * @covers ::row
	 * @covers ::render_row
	 *
	 * @return void
	 */
	public function test_row(): void {
		$post_id = $this->series();
		$date    = '20990112T190000';
		$topics  = $this->factory()->term->create_many( 2, array( 'taxonomy' => Topic::TAXONOMY ) );
		$rsvp_id = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		Occurrence_Link::get_instance()->link( $rsvp_id, $post_id, $date );
		wp_set_object_terms( $post_id, array( $topics[0] ), Topic::TAXONOMY );

		$override = Occurrence_Overrides::get_instance()->save( $post_id, $date );

		wp_update_post(
			array(
				'ID'         => $override,
				'post_title' => 'Picnic',
			)
		);
		wp_set_object_terms( $override, array( $topics[1] ), Topic::TAXONOMY );
		set_current_screen( 'front' );

		$screen = get_current_screen();
		$row    = fn( string $recurrence_id ): string => $this->request(
			'row',
			array(
				'post_id'       => $post_id,
				'recurrence_id' => $recurrence_id,
			)
		)->get_data()['row'];
		$first  = $row( '20990105T190000' );
		$second = $row( $date );

		$this->assertStringStartsWith( sprintf( '<tr id="post-%d"', $post_id ), $first );
		$this->assertStringContainsString( '>Huddle</a>', $first );
		$this->assertStringContainsString( get_term( $topics[0] )->name . '</a>', $first );
		$this->assertStringNotContainsString( 'gatherpress-rsvp-approved', $first );

		$this->assertStringContainsString( '>Picnic</a>', $second );
		$this->assertStringContainsString( get_term( $topics[1] )->name . '</a>', $second );
		$this->assertStringContainsString( 'gatherpress-rsvp-approved', $second );
		$this->assertStringContainsString( 'recurrence_id=' . $date, $second );
		$this->assertStringContainsString(
			'<div class="post_title">Huddle</div>',
			$second,
			'Quick Edit edits the event.'
		);
		$this->assertSame( $screen, get_current_screen(), 'The screen is put back.' );
	}

	/**
	 * An occurrence the event doesn't have is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::row
	 *
	 * @return void
	 */
	public function test_row_without_the_occurrence(): void {
		$response = $this->request(
			'row',
			array(
				'post_id'       => $this->series(),
				'recurrence_id' => '20990106T190000',
			)
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'gatherpress_occurrence_not_found', $response->get_data()['code'] );
	}

	/**
	 * The helpers the routes call, called directly so their lines are traced.
	 *
	 * @since TBD
	 *
	 * @covers ::render_row
	 * @covers ::has_occurrences
	 * @covers ::indexed_occurrences
	 * @covers ::label
	 *
	 * @return void
	 */
	public function test_helpers(): void {
		$instance = Occurrence_Row::get_instance();
		$weeks    = $this->weeks();
		$post_id  = $this->series( 2, gmdate( 'Y-m-d', $weeks[0] ) );
		$page_id  = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$first    = Utility::invoke_hidden_method( $instance, 'shown_or_first', array( $post_id, '' ) );
		$dates    = Utility::invoke_hidden_method(
			$instance,
			'indexed_occurrences',
			array( $post_id, $first, false, 20 )
		);

		$this->assertSame(
			array( gmdate( 'Ymd\T190000', $weeks[0] ), gmdate( 'Ymd\T190000', $weeks[1] ) ),
			array_column( $dates, 'recurrence_id' )
		);
		$this->assertStringStartsWith(
			gmdate( 'F j, Y', $weeks[1] ),
			Utility::invoke_hidden_method( $instance, 'label', array( $post_id, $dates[1] ) )
		);
		$this->assertTrue( Utility::invoke_hidden_method( $instance, 'has_occurrences', array( $post_id ) ) );
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'has_occurrences', array( $page_id ) ) );
		$this->assertStringContainsString(
			'>Huddle</a>',
			Utility::invoke_hidden_method( $instance, 'render_row', array( get_post( $post_id ) ) )
		);
	}
}
