<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Nearby.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Nearby as Nearby_Occurrences;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Nearby.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Nearby
 */
class Test_Nearby extends Base {

	/**
	 * Sign out.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * The key of a day at 19:00, counted from today.
	 *
	 * @since TBD
	 *
	 * @param int $days Days from today.
	 *
	 * @return string The key.
	 */
	protected function key( int $days ): string {
		return gmdate( 'Ymd', time() + $days * DAY_IN_SECONDS ) . 'T190000';
	}

	/**
	 * A published event repeating at 19:00 UTC, with days counted from today.
	 *
	 * @since TBD
	 *
	 * @param int      $first The first day.
	 * @param int|null $last  The last day, or null for a series without an end.
	 * @param string   $rrule The pattern.
	 * @param array    $extra Other fields of the rule, such as its `duration`.
	 *
	 * @return int The post ID.
	 */
	protected function series( int $first, ?int $last, string $rrule = 'FREQ=DAILY', array $extra = array() ): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$saved   = ( new Event( $post_id ) )->rules()->replace(
			array(
				$extra + array(
					'starts_on' => gmdate( 'Y-m-d', time() + $first * DAY_IN_SECONDS ),
					'ends_on'   => null === $last ? null : gmdate( 'Y-m-d', time() + $last * DAY_IN_SECONDS ),
					'rrule'     => $rrule,
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertTrue( $saved, 'The rules are saved.' );

		return $post_id;
	}

	/**
	 * The keys of the occurrences around one, counted from today.
	 *
	 * @since TBD
	 *
	 * @param int  $post_id      The event.
	 * @param int  $day          The active occurrence's day.
	 * @param int  $count        How many occurrences.
	 * @param bool $include_past Whether to include ended occurrences.
	 *
	 * @return string[] The keys.
	 */
	protected function around( int $post_id, int $day, int $count, bool $include_past = false ): array {
		$nearby = new Nearby_Occurrences( new Event( $post_id ) );
		$active = $nearby->active( $this->key( $day ) );

		$this->assertSame( $this->key( $day ), $active->recurrence_id, 'The active occurrence is found.' );

		return array_map(
			static fn( Occurrence $date ): string => $date->recurrence_id,
			$nearby->around( $active, $count, $include_past )
		);
	}

	/**
	 * The keys of a run of days.
	 *
	 * @since TBD
	 *
	 * @param int $from The first day.
	 * @param int $to   The last day.
	 * @param int $step Days between them.
	 *
	 * @return string[] The keys.
	 */
	protected function keys( int $from, int $to, int $step = 1 ): array {
		return array_map( fn( int $day ): string => $this->key( $day ), range( $from, $to, $step ) );
	}

	/**
	 * The active occurrence is the one named, the current one, or the next, and only a repeating event has one.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::active
	 *
	 * @return void
	 */
	public function test_active(): void {
		$post_id = $this->series( -10, 10 );
		$event   = new Event( $post_id );
		$nearby  = new Nearby_Occurrences( $event );
		$next    = $event->occurrences()->primary();

		$this->assertSame( $this->key( 3 ), $nearby->active( $this->key( 3 ) )->recurrence_id );
		$this->assertSame( $next->recurrence_id, $nearby->active()->recurrence_id );
		$this->assertSame( $next->recurrence_id, $nearby->active( '19990101T190000' )->recurrence_id );

		$current = Current_Occurrence::get_instance()->with(
			$post_id,
			$event->occurrences()->find( $this->key( -4 ) ),
			static fn(): ?Occurrence => $nearby->active()
		);

		$this->assertSame( $this->key( -4 ), $current->recurrence_id );

		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertNull( ( new Nearby_Occurrences( new Event( $single ) ) )->active() );
		$this->assertNull( ( new Nearby_Occurrences( new Event( 0 ) ) )->active() );
	}

	/**
	 * The active occurrence sits in the middle, or nearer an end where the occurrences run out.
	 *
	 * @since TBD
	 *
	 * @covers ::around
	 * @covers ::before
	 * @covers ::after
	 * @covers ::between
	 *
	 * @return void
	 */
	public function test_around(): void {
		$post_id = $this->series( 1, 40 );

		$this->assertSame( $this->keys( 18, 22 ), $this->around( $post_id, 20, 5 ), 'As many before as after.' );
		$this->assertSame( $this->keys( 1, 5 ), $this->around( $post_id, 1, 5 ), 'More after the first occurrence.' );
		$this->assertSame(
			$this->keys( 36, 40 ),
			$this->around( $post_id, 40, 5 ),
			'More before the last occurrence.'
		);
		$this->assertSame(
			$this->keys( 1, 40 ),
			$this->around( $post_id, 20, 1000 ),
			'Every occurrence of a short series.'
		);
		$this->assertSame( $this->keys( 20, 20 ), $this->around( $post_id, 20, 0 ), 'At least the active occurrence.' );
	}

	/**
	 * Occurrences that have ended show only when included, except the active one.
	 *
	 * @since TBD
	 *
	 * @covers ::around
	 * @covers ::before
	 * @covers ::after
	 * @covers ::between
	 *
	 * @return void
	 */
	public function test_around_past_occurrences(): void {
		// Yesterday is the last ended occurrence and tomorrow the next one, whatever the time now.
		$post_id = $this->series( -41, 39, 'FREQ=DAILY;INTERVAL=2' );

		$this->assertSame(
			array_merge( $this->keys( -21, -21 ), $this->keys( 1, 5, 2 ) ),
			$this->around( $post_id, -21, 4 ),
			'From a past occurrence, the occurrences to come.'
		);
		$this->assertSame(
			$this->keys( 1, 7, 2 ),
			$this->around( $post_id, 1, 4 ),
			'No occurrences before the next one.'
		);
		$this->assertSame( $this->keys( -23, -17, 2 ), $this->around( $post_id, -21, 4, true ) );
		$this->assertSame(
			$this->keys( -41, -35, 2 ),
			$this->around( $post_id, -41, 4, true ),
			'The first occurrence.'
		);
	}

	/**
	 * Occurrences stop at the index's horizon, except an active occurrence past it.
	 *
	 * @since TBD
	 *
	 * @covers ::around
	 * @covers ::after
	 *
	 * @return void
	 */
	public function test_around_stops_at_the_horizon(): void {
		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => 1 );

		$post_id = $this->series( 1, null, 'FREQ=DAILY;INTERVAL=10' );

		$this->assertSame( $this->keys( 1, 21, 10 ), $this->around( $post_id, 1, 3 ) );
		$this->assertLessThanOrEqual( 4, count( $this->around( $post_id, 1, 50 ) ) );

		$past = $this->around( $post_id, 201, 2 );

		$this->assertSame( $this->key( 201 ), $past[1] );
		$this->assertContains( $past[0], $this->keys( 21, 31, 10 ), 'The last one before the horizon.' );
	}

	/**
	 * An occurrence that started before the active one stays while it runs, and many long ones don't hide the nearest.
	 *
	 * @since TBD
	 *
	 * @covers ::before
	 * @covers ::after
	 * @covers ::earliest_running
	 *
	 * @return void
	 */
	public function test_around_running_occurrences(): void {
		$post_id = $this->series( -10, 10, 'FREQ=DAILY', array( 'duration' => 3 * 1440 ) );

		$this->assertSame( $this->keys( -2, 0 ), $this->around( $post_id, -1, 3 ) );

		$post_id = $this->series(
			-400,
			null,
			'FREQ=DAILY',
			array(
				'duration' => 366 * 1440,
				'times'    => array( '08:00', '12:00', '19:00' ),
			)
		);
		$day     = static fn( int $days ): string => gmdate( 'Ymd', time() + $days * DAY_IN_SECONDS );

		$this->assertSame(
			array( $day( 1 ) . 'T120000', $this->key( 1 ), $day( 2 ) . 'T080000' ),
			$this->around( $post_id, 1, 3 )
		);
		$this->assertSame(
			array( $day( -5 ) . 'T120000', $this->key( -5 ), $day( -4 ) . 'T080000' ),
			$this->around( $post_id, -5, 3 )
		);
	}

	/**
	 * The nearest occurrences are found even when a week has more than one read returns.
	 *
	 * @since TBD
	 *
	 * @covers ::before
	 * @covers ::between
	 *
	 * @return void
	 */
	public function test_around_many_occurrences(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rules   = array();

		// Seven times an hour, all day: 1176 a week.
		foreach ( range( 0, 48, 8 ) as $minute ) {
			$rules[] = array(
				'starts_on' => gmdate( 'Y-m-d', time() - 20 * DAY_IN_SECONDS ),
				'ends_on'   => null,
				'rrule'     => 'FREQ=DAILY',
				'times'     => array_map(
					static fn( int $hour ): string => sprintf( '%02d:%02d', $hour, $minute ),
					range( 0, 23 )
				),
				'timezone'  => 'UTC',
				'duration'  => 5,
			);
		}

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $rules ), 'The rules are saved.' );

		$day = gmdate( 'Ymd', time() + DAY_IN_SECONDS );

		$this->assertSame(
			array( $day . 'T184800', $this->key( 1 ), $day . 'T190800' ),
			$this->around( $post_id, 1, 3, true )
		);
	}

	/**
	 * Keeps both of two occurrences that start together when a read ends between them.
	 *
	 * @since TBD
	 *
	 * @covers ::between
	 *
	 * @return void
	 */
	public function test_between_keeps_occurrences_tied_at_the_end_of_a_read(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event   = new Event( $post_id );
		$day     = static fn( int $days ): string => gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
		$rule    = array(
			'rrule'    => 'FREQ=DAILY',
			'duration' => 60,
		);

		// The first rule's 1000th occurrence and the second rule's first both start at 23:00 UTC.
		$saved = $event->rules()->replace(
			array(
				$rule + array(
					'starts_on' => $day( 1 ),
					'ends_on'   => $day( 1000 ),
					'times'     => array( '23:00' ),
					'timezone'  => 'UTC',
				),
				$rule + array(
					'starts_on' => $day( 1001 ),
					'ends_on'   => $day( 1003 ),
					'times'     => array( '01:00' ),
					'timezone'  => 'Africa/Johannesburg',
				),
			)
		);

		$this->assertTrue( $saved, 'The rules are saved.' );

		$from  = new DateTimeImmutable( $day( 1 ), new DateTimeZone( 'UTC' ) );
		$range = array( $from, $from->modify( '+1100 days' ) );

		$this->assertCount( Occurrences::MAX_OCCURRENCES, $event->occurrences()->starting_in( ...$range ) );

		$dates = Utility::invoke_hidden_method( new Nearby_Occurrences( $event ), 'between', array( ...$range, null ) );

		$this->assertCount( 1003, $dates );
		$this->assertEquals( $dates[999]->start, $dates[1000]->start );
		$this->assertNotSame( $dates[999]->recurrence_id, $dates[1000]->recurrence_id );
	}

	/**
	 * Holds the occurrences that start in a range, without those over by the cutoff.
	 *
	 * @since TBD
	 *
	 * @covers ::between
	 * @covers ::earliest_running
	 *
	 * @return void
	 */
	public function test_between(): void {
		$post_id = $this->series( 1, 3 );
		$nearby  = new Nearby_Occurrences( new Event( $post_id ) );
		$day     = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		$start   = new DateTimeImmutable( $day . ' 19:00:00', new DateTimeZone( 'UTC' ) );
		$end     = $start->modify( '+2 hours' );
		$count   = static fn( mixed ...$range ): int => count(
			Utility::invoke_hidden_method( $nearby, 'between', $range )
		);

		$this->assertSame( 0, $count( $end, $start, null ), 'An empty range.' );
		$this->assertSame( 1, $count( $start, $end, null ) );
		$this->assertSame( 0, $count( $start->modify( '+1 minute' ), $end, null ), 'It started before the range.' );
		$this->assertSame( 1, $count( $start, $end, $start->modify( '+30 minutes' ) ), 'It is running.' );
		$this->assertSame( 0, $count( $start, $end, $start->modify( '+90 minutes' ) ), 'It is over.' );
		$this->assertEquals(
			$start->modify( '-60 minutes -1 day' ),
			Utility::invoke_hidden_method( $nearby, 'earliest_running', array( $start ) )
		);
	}

	/**
	 * The helpers for each side return at most the limit, nearest the occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::before
	 * @covers ::after
	 *
	 * @return void
	 */
	public function test_before_and_after(): void {
		$nearby = new Nearby_Occurrences( new Event( $this->series( 1, 40 ) ) );
		$active = $nearby->active( $this->key( 20 ) );
		$keys   = static fn( array $dates ): array => array_column( $dates, 'recurrence_id' );

		$this->assertSame(
			$this->keys( 8, 19 ),
			$keys( Utility::invoke_hidden_method( $nearby, 'before', array( $active, 12, null ) ) )
		);
		$this->assertSame(
			$this->keys( 21, 32 ),
			$keys( Utility::invoke_hidden_method( $nearby, 'after', array( $active, 12, null ) ) )
		);
		$this->assertSame( array(), Utility::invoke_hidden_method( $nearby, 'before', array( $active, 0, null ) ) );
	}

	/**
	 * The route gives an editor the occurrences, and refuses everyone else.
	 *
	 * @since TBD
	 *
	 * @covers ::route
	 * @covers ::respond
	 *
	 * @return void
	 */
	public function test_route(): void {
		// Called directly too, as the server may already have its routes from an earlier test.
		$this->assertSame( 'nearby-occurrences', Nearby_Occurrences::route()['route'] );

		$post_id = $this->series( 1, 5 );
		$request = static function ( int $id, array $params = array() ): WP_REST_Response {
			$request = new WP_REST_Request(
				'GET',
				sprintf( '/%s/event/nearby-occurrences', GATHERPRESS_REST_NAMESPACE )
			);

			$request->set_query_params( array( 'post_id' => $id ) + $params );

			return rest_get_server()->dispatch( $request );
		};

		$this->assertSame( 401, $request( $post_id )->get_status() );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$data = $request(
			$post_id,
			array(
				'recurrence_id' => $this->key( 3 ),
				'count'         => 3,
			)
		)->get_data();
		$day  = gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );

		$this->assertSame( $this->key( 3 ), $data['active'] );
		$this->assertSame( $this->keys( 2, 4 ), array_column( $data['occurrences'], 'recurrence_id' ) );
		$this->assertSame(
			array(
				'recurrence_id' => $this->key( 2 ),
				'start'         => $day . ' 19:00:00',
				'end'           => $day . ' 20:00:00',
				'is_all_day'    => false,
				'timezone'      => 'UTC',
			),
			$data['occurrences'][0]
		);
		$this->assertSame( 400, $request( $post_id, array( 'count' => 51 ) )->get_status() );

		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame(
			array(
				'active'      => '',
				'occurrences' => array(),
			),
			$request( $single )->get_data()
		);
	}

	/**
	 * An occurrence with a status of its own brings it to the editor, and the others follow the event.
	 *
	 * @since TBD
	 *
	 * @covers ::respond
	 *
	 * @return void
	 */
	public function test_respond_gives_an_occurrences_own_status(): void {
		$post_id   = $this->series( 1, 5 );
		$overrides = Occurrence_Overrides::get_instance();

		Occurrence_Status::set( get_post( $overrides->save( $post_id, $this->key( 2 ) ) ), 'canceled' );

		$request = new WP_REST_Request( 'GET', '/' );
		$request->set_query_params(
			array(
				'post_id'       => $post_id,
				'recurrence_id' => $this->key( 3 ),
				'count'         => 3,
				'include_past'  => false,
			)
		);

		$occurrences = array_column(
			Nearby_Occurrences::respond( $request )->get_data()['occurrences'],
			null,
			'recurrence_id'
		);

		$this->assertSame( 'canceled', $occurrences[ $this->key( 2 ) ]['status'] );
		$this->assertArrayNotHasKey( 'status', $occurrences[ $this->key( 3 ) ] );
	}

	/**
	 * A moved occurrence is listed among those around its new date, even one long enough to be on still.
	 *
	 * @since TBD
	 *
	 * @covers ::before
	 * @covers ::earliest_running
	 *
	 * @return void
	 */
	public function test_moved_occurrence(): void {
		$post_id = $this->series( -10, 30 );
		$move    = function ( int $day, string $start, string $end ) use ( $post_id ): void {
			$override = Occurrence_Overrides::get_instance()->save( $post_id, $this->key( $day ) );

			$this->assertTrue(
				( new Move( get_post( $override ) ) )->set(
					array(
						'start' => gmdate( 'Y-m-d 08:00:00', strtotime( $start ) ),
						'end'   => gmdate( 'Y-m-d 08:00:00', strtotime( $end ) ),
					)
				)
			);
		};

		$move( 5, '+20 days', '+21 days' );
		$this->assertNotContains( $this->key( 5 ), $this->around( $post_id, 4, 5 ) );
		$this->assertContains( $this->key( 5 ), $this->around( $post_id, 20, 5 ) );

		$move( -9, '-30 days', '+30 days' );
		$this->assertSame( $this->key( -9 ), $this->around( $post_id, 1, 1000 )[0], 'Started before all others.' );
	}
}
