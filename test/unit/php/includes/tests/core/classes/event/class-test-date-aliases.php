<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Date_Aliases.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use DateTimeImmutable;
use GatherPress\Core\Event\Date_Aliases;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Rule;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionMethod;

/**
 * Class Test_Date_Aliases.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Date_Aliases
 */
class Test_Date_Aliases extends Base {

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
		$instance = Date_Aliases::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_rules_written',
					'priority' => 10,
					'callback' => array( $instance, 'carry' ),
				),
			),
			$instance
		);
	}

	/**
	 * A time change carries each date to the same day's new time, and remembers the old IDs.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::remember
	 * @covers ::follow
	 * @covers ::upcoming
	 * @covers ::first_id
	 * @covers \GatherPress\Core\Event\Rules::written
	 *
	 * @return void
	 */
	public function test_time_change(): void {
		$post_id = $this->series();
		$carried = array();
		$listen  = static function ( mixed $done, int $id, array $map, ?string $first ) use ( &$carried ): mixed {
			$carried = array( $id, $map, $first );

			return $done;
		};

		add_filter( 'gatherpress_event_dates_carried', $listen, 10, 4 );
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ) );
		remove_filter( 'gatherpress_event_dates_carried', $listen );

		$aliases = Date_Aliases::get_instance();

		$this->assertSame( '20990119T180000', $aliases->follow( $post_id, '20990119T190000' ) );
		$this->assertSame( '20990126T180000', $aliases->follow( $post_id, '20990126T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990112T190000' ), 'Before the change, nothing moved.' );
		$this->assertNull( $aliases->follow( $post_id, 'soon' ) );
		$this->assertSame( $post_id, $carried[0] );
		$this->assertSame( '20990119T180000', $carried[1]['20990119T190000'] );
		$this->assertSame( '20990105T190000', $carried[2], 'The first date before the change.' );
	}

	/**
	 * Schedules compared from a date list their dates from that date on, and pair a date with its new time.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_compare_from_a_date(): void {
		$post_id  = $this->series();
		$previous = ( new Event( $post_id ) )->rules()->all();
		$next     = array( Rule::from_meta( $this->row( array( 'times' => array( '18:00' ) ) ) ) );
		$compared = Date_Aliases::get_instance()->compare(
			$post_id,
			$previous,
			$next,
			'2099-01-19',
			static fn(): bool => true
		);

		$this->assertSame( '20990119T190000', $compared['before'][0]->recurrence_id, 'No date before the change.' );
		$this->assertSame( '20990119T180000', $compared['after'][0]->recurrence_id );
		$this->assertSame( '20990119T180000', $compared['map']['20990119T190000'] );
		$this->assertArrayNotHasKey( '20990112T190000', $compared['map'] );
	}

	/**
	 * Compared schedules say the last date both lists hold, when either goes on past its list.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::through
	 *
	 * @return void
	 */
	public function test_compare_through(): void {
		$aliases  = Date_Aliases::get_instance();
		$gone     = static fn(): bool => true;
		$post_id  = $this->series();
		$previous = ( new Event( $post_id ) )->rules()->all();
		$earlier  = array( Rule::from_meta( $this->row( array( 'times' => array( '18:00' ) ) ) ) );
		$short    = array( Rule::from_meta( $this->row( array( 'ends_on' => '2099-03-02' ) ) ) );
		$both     = $aliases->compare( $post_id, $previous, $earlier, null, $gone );
		$one      = $aliases->compare( $post_id, $previous, $short, null, $gone );
		$finite   = $this->series_of( $this->row( array( 'ends_on' => '2099-06-01' ) ) );
		$neither  = $aliases->compare(
			$finite,
			( new Event( $finite ) )->rules()->all(),
			array(
				Rule::from_meta(
					$this->row(
						array(
							'ends_on' => '2099-06-01',
							'times'   => array( '18:00' ),
						)
					)
				),
			),
			null,
			$gone
		);

		// Both go on past their lists, which end on the same day: the earlier time is the last both hold.
		$this->assertSame( end( $both['after'] )->recurrence_id, $both['through']->recurrence_id );
		$this->assertSame( end( $one['before'] )->recurrence_id, $one['through']->recurrence_id );
		$this->assertNull( $neither['through'] );
	}

	/**
	 * The last date both lists hold, called directly, since xdebug misses it when `compare()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::through
	 *
	 * @return void
	 */
	public function test_through(): void {
		$post_id = $this->series();
		$rules   = ( new Event( $post_id ) )->rules()->all();
		$dates   = $rules[0]->starting(
			new DateTimeImmutable( '2099-01-01' ),
			new DateTimeImmutable( '2099-02-01' ),
			$post_id,
			'scheduled',
			10
		);
		$through = static fn( array $listed, array $ends ): ?Occurrence => Utility::invoke_hidden_method(
			Date_Aliases::get_instance(),
			'through',
			array( $listed, $ends, $post_id )
		);

		$this->assertCount( 4, $dates );
		$this->assertNull( $through( $dates, array() ), 'Both lists hold every date.' );
		// The earliest end wins, and the last listed date by then is named.
		$this->assertSame( $dates[1], $through( $dates, array( $dates[3]->start, $dates[1]->start ) ) );
		$this->assertSame( $dates[2], $through( $dates, array( $dates[3]->start->modify( '-1 day' ) ) ) );

		// No listed date by then: the day before, which the lists hold in full, as an all-day date.
		$day = $through( $dates, array( new DateTimeImmutable( '2099-01-04 09:59:59' ) ) );

		$this->assertSame( '2099-01-03 23:59:59', $day->start->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '20990103', $day->recurrence_id );
		$this->assertTrue( $day->is_all_day );
	}

	/**
	 * A list is complete only to the end of the earliest window a rule goes on past.
	 *
	 * @since TBD
	 *
	 * @covers ::covered
	 *
	 * @return void
	 */
	public function test_covered(): void {
		$this->window_of_months( 60 );
		$post_id = $this->series();
		$start   = new DateTimeImmutable( '2099-01-01' );
		$covered = static fn( array $dates, array $rows ): ?string => Utility::invoke_hidden_method(
			Date_Aliases::get_instance(),
			'covered',
			array( $dates, array_map( array( Rule::class, 'from_meta' ), $rows ), $post_id, $start )
		)?->format( 'Y-m-d H:i:s' );
		$sparse  = $this->row(
			array(
				'rrule'   => 'FREQ=YEARLY;INTERVAL=6',
				'ends_on' => '2112-12-31',
			)
		);
		$later   = $this->row( array( 'starts_on' => '2113-01-05' ) );
		$ended   = $this->row( array( 'ends_on' => '2099-01-26' ) );
		$dates   = Rule::from_meta( $later )->starting(
			new DateTimeImmutable( '2113-01-01' ),
			new DateTimeImmutable( '2113-02-01' ),
			$post_id,
			'scheduled',
			10
		);

		$this->assertNull( $covered( array(), array( $ended ) ), 'Nothing past the window.' );
		$this->assertNull( $covered( array(), array() ), 'No rules.' );
		$this->assertSame(
			end( $dates )->start->format( 'Y-m-d H:i:s' ),
			$covered( $dates, array( $later ) ),
			'The list\'s last date comes before the end of the rule\'s window.'
		);
		$this->assertSame(
			'2104-01-04 09:59:59',
			$covered( $dates, array( $sparse, $later ) ),
			'The first rule\'s window ends before the dates the second adds, and misses its 2105 and 2111 dates.'
		);

		// A rule read up to the limit stops there, though the list goes on with a later rule's dates.
		$read = static fn( array $rows, array $cut ): ?string => Utility::invoke_hidden_method(
			Date_Aliases::get_instance(),
			'covered',
			array( $dates, array_map( array( Rule::class, 'from_meta' ), $rows ), $post_id, $start, $cut )
		)?->format( 'Y-m-d H:i:s' );
		$stop = new DateTimeImmutable( '2099-01-12 19:00:00' );

		$more = array( $this->row( array( 'ends_on' => '2112-12-31' ) ) );
		$done = array( $this->row( array( 'ends_on' => '2099-01-12' ) ) );

		$this->assertSame( '2099-01-12 19:00:00', $read( $more, array( $stop ) ) );
		$this->assertNull( $read( $done, array( $stop ) ), 'It had no more.' );
	}

	/**
	 * A rule cut at the limit is compared only to its last date read, though a later rule's date ends the list.
	 *
	 * A change from a date leaves out the date read from the day before, which makes room for the later rule's.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::upcoming
	 * @covers ::covered
	 *
	 * @return void
	 */
	public function test_compare_through_a_cut_rule(): void {
		$this->window_of_months( 60 );
		$daily    = array(
			'rrule'   => 'FREQ=DAILY',
			'ends_on' => '2102-12-31',
		);
		$post_id  = $this->series_of( $this->row( $daily ), $this->row( array( 'starts_on' => '2103-01-05' ) ) );
		$previous = ( new Event( $post_id ) )->rules()->all();
		$next     = array( Rule::from_meta( $this->row( array( 'ends_on' => '2099-01-19' ) + $daily ) ) );
		$gone     = static fn(): bool => true;
		$compared = Date_Aliases::get_instance()->compare( $post_id, $previous, $next, '2099-01-20', $gone );

		$this->assertSame( '21030105T190000', end( $compared['before'] )->recurrence_id, 'The later rule\'s.' );
		$this->assertSame( '21011015T190000', $compared['through']?->recurrence_id, 'The last daily date read.' );
	}

	/**
	 * A schedule's dates, called directly, since xdebug misses it when `compare()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::upcoming
	 *
	 * @return void
	 */
	public function test_upcoming(): void {
		$this->window_of_months( 60 );
		$post_id = $this->series();
		$start   = new DateTimeImmutable( '2099-01-01' );
		$cut     = array();
		$rules   = array(
			Rule::from_meta( $this->row() ),
			Rule::from_meta( $this->row( array( 'rrule' => 'FREQ=DAILY' ) ) ),
		);
		$method  = new ReflectionMethod( Date_Aliases::class, 'upcoming' );
		$dates   = $method->invokeArgs( null, array( $rules, $post_id, $start, static fn(): bool => true, &$cut ) );

		$this->assertCount( Date_Aliases::LIMIT, $dates );
		$this->assertSame( array( 1 ), array_keys( $cut ), 'Only the daily rule reached the limit.' );
		$this->assertSame( '2101-10-01 19:00:00', $cut[1]->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A schedule's dates are read as far ahead as repeating events are indexed.
	 *
	 * @since TBD
	 *
	 * @covers ::upcoming
	 *
	 * @return void
	 */
	public function test_upcoming_reads_to_the_horizon(): void {
		$post_id = $this->series();
		$rules   = array( Rule::from_meta( $this->row( array( 'rrule' => 'FREQ=DAILY' ) ) ) );
		$method  = new ReflectionMethod( Date_Aliases::class, 'upcoming' );
		$start   = new DateTimeImmutable( '2099-01-01' );
		$last    = static fn(): string => end(
			$method->invokeArgs( null, array( $rules, $post_id, $start, '__return_true' ) )
		)->recurrence_id;

		$this->assertSame( '21000103T190000', $last(), 'Twelve months by default.' );

		$this->window_of_months( 3 );

		$this->assertSame( '20990403T190000', $last(), 'The index\'s filter changes it.' );
	}

	/**
	 * A schedule whose next date is past the comparison's window still goes on past its list.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::through
	 * @covers ::goes_on
	 *
	 * @return void
	 */
	public function test_compare_through_sparse_dates(): void {
		$sparse   = array( 'rrule' => 'FREQ=YEARLY;INTERVAL=6' );
		$post_id  = $this->series_of( $this->row( $sparse ) );
		$previous = ( new Event( $post_id ) )->rules()->all();
		$ended    = array( Rule::from_meta( $this->row( $sparse + array( 'ends_on' => '2101-01-01' ) ) ) );
		$gone     = static fn(): bool => true;
		$compared = Date_Aliases::get_instance()->compare( $post_id, $previous, $ended, null, $gone );

		$this->assertCount( 1, $compared['before'], 'The next date, in 2105, is past the window.' );
		$this->assertSame( '20990105T190000', $compared['through']?->recurrence_id );
	}

	/**
	 * Whether a schedule goes on, called directly, since xdebug misses it when `through()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::goes_on
	 *
	 * @return void
	 */
	public function test_goes_on(): void {
		$post_id = $this->series();
		$goes_on = static fn( array $rows, string $after ): bool => Utility::invoke_hidden_method(
			Date_Aliases::get_instance(),
			'goes_on',
			array(
				array_map( array( Rule::class, 'from_meta' ), $rows ),
				$post_id,
				new DateTimeImmutable( $after ),
			)
		);
		$sparse  = $this->row( array( 'rrule' => 'FREQ=YEARLY;INTERVAL=6' ) );
		$ended   = $this->row( array( 'ends_on' => '2099-01-26' ) );

		$this->assertTrue( $goes_on( array( $this->row() ), '2099-01-05 19:00:00' ), 'A date within the window.' );
		$this->assertTrue( $goes_on( array( $ended, $sparse ), '2099-01-26 19:00:00' ), 'A date past the window.' );
		$this->assertFalse( $goes_on( array( $ended ), '2099-01-26 19:00:00' ), 'Past the schedule\'s end.' );
		$this->assertFalse( $goes_on( array(), '2099-01-05 19:00:00' ), 'No rules.' );
	}

	/**
	 * A change of day carries each date, in order, to the new day.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_day_change(): void {
		$post_id = $this->series();

		// A rule's start always counts as a date, so the Thursday rule starts on a Thursday.
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-22',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			)
		);

		$aliases = Date_Aliases::get_instance();

		$this->assertSame( '20990122T190000', $aliases->follow( $post_id, '20990119T190000' ), 'Monday to Thursday.' );
		$this->assertSame( '20990129T190000', $aliases->follow( $post_id, '20990126T190000' ) );
	}

	/**
	 * Schedules are compared only as far as both lists of dates go, so a cut-off list doesn't read as removed dates.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_cut_off_dates_are_not_removed(): void {
		$post_id = $this->series_of(
			$this->row(
				array(
					'starts_on' => '2099-01-01',
					'rrule'     => 'FREQ=DAILY',
				)
			)
		);

		// Each day at 09:00 too: twice the dates, so its list ends sooner.
		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-01',
						'rrule'     => 'FREQ=DAILY',
						'times'     => array( '09:00', '19:00' ),
					)
				),
			)
		);

		$this->assertEmpty( get_post_meta( $post_id, Date_Aliases::META_KEY, true ), 'Each 19:00 date stays.' );
	}

	/**
	 * The last date compared carries over too, to its new time just past the end of the list.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::pair
	 * @covers ::first_after
	 *
	 * @return void
	 */
	public function test_last_date_compared_carries(): void {
		$this->window_of_months( 60 );
		$post_id = $this->series_of(
			$this->row(
				array(
					'starts_on' => '2099-01-01',
					'rrule'     => 'FREQ=DAILY',
				)
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-01',
						'rrule'     => 'FREQ=DAILY',
						'times'     => array( '20:00' ),
					)
				),
			)
		);

		$last = ( new DateTimeImmutable( '2099-01-01' ) )->modify( sprintf( '+%d days', Date_Aliases::LIMIT - 1 ) );

		$this->assertSame(
			$last->format( 'Ymd' ) . 'T200000',
			Date_Aliases::get_instance()->follow( $post_id, $last->format( 'Ymd' ) . 'T190000' )
		);
	}

	/**
	 * An all-day date, whose ID is a number, keeps its alias when it moves.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_all_day_aliases(): void {
		$all_day = array(
			'is_all_day' => true,
			'times'      => array(),
			'duration'   => 1440,
		);
		$post_id = $this->series_of( $this->row( $all_day ) );

		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-20',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TU',
			) + $all_day
		);

		$this->assertSame( '20990120', Date_Aliases::get_instance()->follow( $post_id, '20990119' ) );
	}

	/**
	 * A schedule with more dates carries a removed date only to an added one after the removed date before it.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_more_dates_are_not_carried_earlier(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace(
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-01',
						'rrule'     => 'FREQ=MONTHLY;BYMONTHDAY=1',
					)
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		// Weekly from December 15, before the first monthly date.
		$rules->replace( array( $this->row( array( 'starts_on' => '2098-12-15' ) ) ) );

		$aliases = Date_Aliases::get_instance();

		// Each monthly date to the weekly one nearest it, not the next by position.
		$this->assertSame( '20990202T190000', $aliases->follow( $post_id, '20990201T190000' ), 'Not to December 22.' );
		$this->assertNotSame( '20990202T190000', $aliases->follow( $post_id, '20990901T190000' ) );
	}

	/**
	 * A schedule with fewer dates carries a removed date only to an added one before the next removed date.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_fewer_dates_are_not_carried_further(): void {
		$post_id = $this->series();

		// Weekly Mondays to every two weeks on Thursday from January 22.
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-22',
				'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=TH',
			)
		);

		$aliases = Date_Aliases::get_instance();

		// Each Monday to a Thursday of its own week when it has one, never weeks away.
		$this->assertSame( '20990122T190000', $aliases->follow( $post_id, '20990119T190000' ), 'Next Thursday.' );
		$this->assertNull( $aliases->follow( $post_id, '20990126T190000' ), 'No Thursday that week.' );
		$this->assertSame( '20990205T190000', $aliases->follow( $post_id, '20990202T190000' ) );
		$this->assertSame( '20990219T190000', $aliases->follow( $post_id, '20990216T190000' ), 'Not March 19.' );
	}

	/**
	 * Schedules with a different number of dates a week carry each date to its own new one.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::nearest
	 *
	 * @return void
	 */
	public function test_dates_carry_within_their_week(): void {
		$aliases = Date_Aliases::get_instance();

		// Mondays to Mondays and Wednesdays at 20:00: each Monday to its own 20:00.
		$both = $this->series();

		$this->change(
			$both,
			'2099-01-19',
			array(
				'rrule' => 'FREQ=WEEKLY;BYDAY=MO,WE',
				'times' => array( '20:00' ),
			)
		);

		$this->assertSame( '20990119T200000', $aliases->follow( $both, '20990119T190000' ) );
		$this->assertSame( '20990126T200000', $aliases->follow( $both, '20990126T190000' ), 'Not Wednesday.' );
		$this->assertSame( '20990202T200000', $aliases->follow( $both, '20990202T190000' ) );

		// Every other Monday at 20:00: the Mondays left keep carrying.
		$every_other = $this->series();

		$this->change(
			$every_other,
			'2099-01-19',
			array(
				'rrule' => 'FREQ=WEEKLY;INTERVAL=2',
				'times' => array( '20:00' ),
			)
		);

		$this->assertSame( '20990119T200000', $aliases->follow( $every_other, '20990119T190000' ) );
		$this->assertNull( $aliases->follow( $every_other, '20990126T190000' ), 'Dropped.' );
		$this->assertSame( '20990202T200000', $aliases->follow( $every_other, '20990202T190000' ) );

		// Two rules, Mondays and Wednesdays, to Mondays at 20:00: the Wednesdays are dropped.
		$two = $this->series_of(
			$this->row(),
			$this->row(
				array(
					'starts_on' => '2099-01-07',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
				)
			)
		);

		( new Event( $two ) )->rules()->replace( array( $this->row( array( 'times' => array( '20:00' ) ) ) ) );

		$this->assertSame( '20990119T200000', $aliases->follow( $two, '20990119T190000' ) );
		$this->assertNull( $aliases->follow( $two, '20990121T190000' ), 'A Wednesday dropped.' );
		$this->assertSame( '20990126T200000', $aliases->follow( $two, '20990126T190000' ) );
	}

	/**
	 * Dates both schedules have keep their IDs, and dropped ones carry over only to added ones.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_shared_dates_stay(): void {
		$post_id = $this->series();

		// Every two weeks from January 19: each of its dates was already a date, so none is added,
		// and the weeks in between are dropped, not carried.
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) );

		$aliases = Date_Aliases::get_instance();

		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990126T190000' ), 'Dropped.' );

		// Mondays and Thursdays from January 19: Mondays stay, nothing is dropped.
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,TH' ) );

		$this->assertNull( $aliases->follow( $post_id, '20990202T190000' ) );

		// Thursdays only: each Thursday was already a date, so the Mondays are dropped rather
		// than merged into another date's roster.
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-22',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			)
		);

		$this->assertNull( $aliases->follow( $post_id, '20990122T190000' ), 'A Thursday that stays.' );
		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ), 'A Monday dropped.' );
	}

	/**
	 * A second change keeps every old ID one step from the current one, and drops one that's current again.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_aliases_follow_later_changes(): void {
		$post_id = $this->series();

		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ) );
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '17:00' ) ) );

		$aliases = Date_Aliases::get_instance();

		$this->assertSame( '20990119T170000', $aliases->follow( $post_id, '20990119T190000' ), 'Straight to now.' );
		$this->assertSame( '20990119T170000', $aliases->follow( $post_id, '20990119T180000' ) );

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ), 'Back to its own ID.' );
		$this->assertSame( '20990119T190000', $aliases->follow( $post_id, '20990119T170000' ) );
	}

	/**
	 * A draft's dates were never public, so nothing is carried; nor is a change that moves nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_nothing_to_carry(): void {
		$draft = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $draft ) )->rules()->replace( array( $this->row() ) );
		( new Event( $draft ) )->rules()->replace( array( $this->row( array( 'times' => array( '18:00' ) ) ) ) );

		$this->assertSame( '', get_post_meta( $draft, Date_Aliases::META_KEY, true ) );

		$post_id = $this->series();

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertSame( '', get_post_meta( $post_id, Date_Aliases::META_KEY, true ), 'The same schedule.' );
	}

	/**
	 * When the new schedule has fewer dates, the old ones past its end carry nowhere.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_fewer_dates(): void {
		$post_id = $this->series();

		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'times'   => array( '18:00' ),
				'ends_on' => '2099-01-26',
			)
		);

		$aliases = Date_Aliases::get_instance();

		$this->assertSame( '20990126T180000', $aliases->follow( $post_id, '20990126T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990202T190000' ), 'Past the new end.' );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( Date_Aliases::get_instance(), 'pair', array( array(), array() ) )
		);
	}

	/**
	 * A published weekly series on Mondays at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * A published series of the given rules.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> ...$rows The rules.
	 *
	 * @return int The post ID.
	 */
	protected function series_of( array ...$rows ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace( $rows );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Change a series' schedule from a date, starting on that date.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param string               $from    The change date.
	 * @param array<string, mixed> $changes Fields of the new rule.
	 *
	 * @return void
	 */
	protected function change( int $post_id, string $from, array $changes ): void {
		$result = ( new Event( $post_id ) )->rules()->change_from(
			$from,
			array( $this->row( array_merge( array( 'starts_on' => $from ), $changes ) ) )
		);

		$this->assertTrue( $result );
	}

	/**
	 * A weekly rule row on Mondays at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function row( array $changes = array() ): array {
		return array_merge(
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
			$changes
		);
	}

	/**
	 * Set how many months ahead dates are indexed, and so compared, for the rest of the test.
	 *
	 * Five years lets a daily rule reach `LIMIT`.
	 *
	 * @since TBD
	 *
	 * @param int $months The number of months.
	 *
	 * @return void
	 */
	protected function window_of_months( int $months ): void {
		remove_all_filters( 'gatherpress_event_occurrence_index_horizon' );
		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => $months );
	}
}
