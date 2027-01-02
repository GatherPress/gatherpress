<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Aliases.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionMethod;

/**
 * Class Test_Aliases.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Aliases
 */
class Test_Aliases extends Base {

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
		$instance = Occurrence_Aliases::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_rules_write_result',
					'priority' => 10,
					'callback' => array( $instance, 'carry' ),
				),
			),
			$instance
		);
	}

	/**
	 * A time change carries each occurrence to the same day's new time, and remembers the old IDs.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::remember
	 * @covers ::follow
	 * @covers ::upcoming
	 * @covers ::first_id
	 * @covers \GatherPress\Core\Event\Repeat\Rules::written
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

		add_filter( 'gatherpress_event_occurrences_carry_result', $listen, 10, 4 );
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ) );
		remove_filter( 'gatherpress_event_occurrences_carry_result', $listen );

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990119T180000', $aliases->follow( $post_id, '20990119T190000' ) );
		$this->assertSame( '20990126T180000', $aliases->follow( $post_id, '20990126T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990112T190000' ), 'Before the change, nothing moved.' );
		$this->assertNull( $aliases->follow( $post_id, 'soon' ) );
		$this->assertSame( $post_id, $carried[0] );
		$this->assertSame( '20990119T180000', $carried[1]['20990119T190000'] );
		$this->assertSame( '20990105T190000', $carried[2], 'The first occurrence before the change.' );
	}

	/**
	 * The occurrences that moved from a day are found by the day alone, each once.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_day
	 *
	 * @return void
	 */
	public function test_follow_day(): void {
		$post_id = $this->series();
		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( array(), $aliases->follow_day( $post_id, '20990119' ), 'Nothing has moved.' );

		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				'20990119T190000' => '20990120T200000',
				'20990119T200000' => '20990120T200000',
				'20990126T190000' => '20990127T190000',
				'20990126T210000' => '20990128T210000',
				'20990202'        => '20990203',
				'20990209T190000' => 5,
			)
		);

		$this->assertSame( array( '20990120T200000' ), $aliases->follow_day( $post_id, '20990119' ), 'Moved twice.' );
		$this->assertSame(
			array( '20990127T190000', '20990128T210000' ),
			$aliases->follow_day( $post_id, '20990126' ),
			'Two moved apart.'
		);
		$this->assertSame( array(), $aliases->follow_day( $post_id, '20990202' ), 'An all-day ID is for follow().' );
		$this->assertSame( array(), $aliases->follow_day( $post_id, '20990209' ), 'Not an ID.' );
		$this->assertSame( array(), $aliases->follow_day( $post_id, '20990112' ), 'Nothing moved from this day.' );
	}

	/**
	 * Schedules compared from an occurrence list their occurrences from that occurrence on, and pair an occurrence with
	 * its new time.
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
		$compared = Occurrence_Aliases::get_instance()->compare(
			$post_id,
			$previous,
			$next,
			'2099-01-19',
			static fn(): bool => true
		);

		$this->assertSame(
			'20990119T190000',
			$compared['before'][0]->recurrence_id,
			'No occurrence before the change.'
		);
		$this->assertSame( '20990119T180000', $compared['after'][0]->recurrence_id );
		$this->assertSame( '20990119T180000', $compared['map']['20990119T190000'] );
		$this->assertArrayNotHasKey( '20990112T190000', $compared['map'] );
	}

	/**
	 * Compared schedules say the last occurrence both lists hold, when either goes on past its list.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::through
	 *
	 * @return void
	 */
	public function test_compare_through(): void {
		$aliases  = Occurrence_Aliases::get_instance();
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
	 * The last occurrence both lists hold, called directly, since xdebug misses it when `compare()` calls it.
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
			Occurrence_Aliases::get_instance(),
			'through',
			array( $listed, $ends, $post_id )
		);

		$this->assertCount( 4, $dates );
		$this->assertNull( $through( $dates, array() ), 'Both lists hold every occurrence.' );
		// The earliest end wins, and the last listed occurrence by then is named.
		$this->assertSame( $dates[1], $through( $dates, array( $dates[3]->start, $dates[1]->start ) ) );
		$this->assertSame( $dates[2], $through( $dates, array( $dates[3]->start->modify( '-1 day' ) ) ) );

		// No listed occurrence by then: the day before, which the lists hold in full, as an all-day occurrence.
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
		$post_id = $this->series();
		$start   = new DateTimeImmutable( '2099-01-01' );
		$covered = static fn( array $dates, array $rows ): ?string => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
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
			'The list\'s last occurrence comes before the end of the rule\'s window.'
		);
		$this->assertSame(
			'2104-01-04 09:59:59',
			$covered( $dates, array( $sparse, $later ) ),
			'The first rule\'s window ends before the second\'s occurrences, and misses its 2105 and 2111 ones.'
		);

		// A rule read up to the limit stops there, though the list goes on with a later rule's occurrences.
		$read = static fn( array $rows, array $cut ): ?string => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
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
	 * A rule cut at the limit is compared only to its last occurrence read, though a later rule's occurrence ends the
	 * list.
	 *
	 * A change from an occurrence leaves out the occurrence read from the day before, which makes room for the later
	 * rule's.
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
		$daily    = array(
			'rrule'   => 'FREQ=DAILY',
			'ends_on' => '2102-12-31',
		);
		$post_id  = $this->series_of( $this->row( $daily ), $this->row( array( 'starts_on' => '2103-01-05' ) ) );
		$previous = ( new Event( $post_id ) )->rules()->all();
		$next     = array( Rule::from_meta( $this->row( array( 'ends_on' => '2099-01-19' ) + $daily ) ) );
		$gone     = static fn(): bool => true;
		$compared = Occurrence_Aliases::get_instance()->compare( $post_id, $previous, $next, '2099-01-20', $gone );

		$this->assertSame( '21030105T190000', end( $compared['before'] )->recurrence_id, 'The later rule\'s.' );
		$this->assertSame( '21011015T190000', $compared['through']?->recurrence_id, 'The last daily occurrence read.' );
	}

	/**
	 * A schedule's occurrences, called directly, since xdebug misses it when `compare()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::upcoming
	 *
	 * @return void
	 */
	public function test_upcoming(): void {
		$post_id = $this->series();
		$start   = new DateTimeImmutable( '2099-01-01' );
		$cut     = array();
		$rules   = array(
			Rule::from_meta( $this->row() ),
			Rule::from_meta( $this->row( array( 'rrule' => 'FREQ=DAILY' ) ) ),
		);
		$method  = new ReflectionMethod( Occurrence_Aliases::class, 'upcoming' );
		$dates   = $method->invokeArgs( null, array( $rules, $post_id, $start, static fn(): bool => true, &$cut ) );

		$this->assertCount( Occurrence_Aliases::LIMIT, $dates );
		$this->assertSame( array( 1 ), array_keys( $cut ), 'Only the daily rule reached the limit.' );
		$this->assertSame( '2101-10-01 19:00:00', $cut[1]->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A schedule whose next occurrence is past the comparison's window still goes on past its list.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::through
	 * @covers ::first_after
	 *
	 * @return void
	 */
	public function test_compare_through_sparse_occurrences(): void {
		$sparse   = array( 'rrule' => 'FREQ=YEARLY;INTERVAL=6' );
		$post_id  = $this->series_of( $this->row( $sparse ) );
		$previous = ( new Event( $post_id ) )->rules()->all();
		$ended    = array( Rule::from_meta( $this->row( $sparse + array( 'ends_on' => '2101-01-01' ) ) ) );
		$gone     = static fn(): bool => true;
		$compared = Occurrence_Aliases::get_instance()->compare( $post_id, $previous, $ended, null, $gone );

		$this->assertCount( 1, $compared['before'], 'The next occurrence, in 2105, is past the window.' );
		$this->assertSame( '20990105T190000', $compared['through']?->recurrence_id );
	}

	/**
	 * A schedule's next occurrence, called directly, since xdebug misses it when `covered()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::first_after
	 *
	 * @return void
	 */
	public function test_first_after(): void {
		$post_id = $this->series();
		$goes_on = static fn( array $rows, string $after ): bool => null !== Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'first_after',
			array(
				array_map( array( Rule::class, 'from_meta' ), $rows ),
				$post_id,
				new DateTimeImmutable( $after ),
			)
		);
		$sparse  = $this->row( array( 'rrule' => 'FREQ=YEARLY;INTERVAL=6' ) );
		$ended   = $this->row( array( 'ends_on' => '2099-01-26' ) );

		$this->assertTrue(
			$goes_on( array( $this->row() ), '2099-01-05 19:00:00' ),
			'An occurrence within the window.'
		);
		$this->assertTrue(
			$goes_on( array( $ended, $sparse ), '2099-01-26 19:00:00' ),
			'An occurrence past the window.'
		);
		$this->assertFalse( $goes_on( array( $ended ), '2099-01-26 19:00:00' ), 'Past the schedule\'s end.' );
		$this->assertFalse( $goes_on( array(), '2099-01-05 19:00:00' ), 'No rules.' );
	}

	/**
	 * A change of day carries each occurrence, in order, to the new day.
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

		// A rule's start always counts as an occurrence, so the Thursday rule starts on a Thursday.
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-22',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			)
		);

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990122T190000', $aliases->follow( $post_id, '20990119T190000' ), 'Monday to Thursday.' );
		$this->assertSame( '20990129T190000', $aliases->follow( $post_id, '20990126T190000' ) );
	}

	/**
	 * Schedules are compared only as far as both lists of occurrences go, so a cut-off list doesn't read as removed
	 * occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_cut_off_occurrences_are_not_removed(): void {
		$post_id = $this->series_of(
			$this->row(
				array(
					'starts_on' => '2099-01-01',
					'rrule'     => 'FREQ=DAILY',
				)
			)
		);

		// Each day at 09:00 too: twice the occurrences, so its list ends sooner.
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

		$this->assertEmpty(
			get_post_meta( $post_id, Occurrence_Aliases::META_KEY, true ),
			'Each 19:00 occurrence stays.'
		);
	}

	/**
	 * The last occurrence compared carries over too, to its new time just past the end of the list.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 * @covers ::pair
	 * @covers ::first_after
	 *
	 * @return void
	 */
	public function test_last_occurrence_compared_carries(): void {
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

		$last = ( new DateTimeImmutable( '2099-01-01' ) )->modify(
			sprintf( '+%d days', Occurrence_Aliases::LIMIT - 1 )
		);

		$this->assertSame(
			$last->format( 'Ymd' ) . 'T200000',
			Occurrence_Aliases::get_instance()->follow( $post_id, $last->format( 'Ymd' ) . 'T190000' )
		);
	}

	/**
	 * An all-day occurrence, whose ID is a number, keeps its alias when it moves.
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

		$this->assertSame( '20990120', Occurrence_Aliases::get_instance()->follow( $post_id, '20990119' ) );
	}

	/**
	 * A schedule with more occurrences carries a removed occurrence only to an added one after the removed occurrence
	 * before it.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_more_occurrences_are_not_carried_earlier(): void {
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

		// Weekly from December 15, before the first monthly occurrence.
		$rules->replace( array( $this->row( array( 'starts_on' => '2098-12-15' ) ) ) );

		$aliases = Occurrence_Aliases::get_instance();

		// Each monthly occurrence to the weekly one nearest it, not the next by position.
		$this->assertSame( '20990202T190000', $aliases->follow( $post_id, '20990201T190000' ), 'Not to December 22.' );
		$this->assertNotSame( '20990202T190000', $aliases->follow( $post_id, '20990901T190000' ) );
	}

	/**
	 * A schedule with fewer occurrences carries a removed occurrence only to an added one before the next removed
	 * occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_fewer_occurrences_are_not_carried_further(): void {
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

		$aliases = Occurrence_Aliases::get_instance();

		// Each Monday to a Thursday of its own week when it has one, never weeks away.
		$this->assertSame( '20990122T190000', $aliases->follow( $post_id, '20990119T190000' ), 'Next Thursday.' );
		$this->assertNull( $aliases->follow( $post_id, '20990126T190000' ), 'No Thursday that week.' );
		$this->assertSame( '20990205T190000', $aliases->follow( $post_id, '20990202T190000' ) );
		$this->assertSame( '20990219T190000', $aliases->follow( $post_id, '20990216T190000' ), 'Not March 19.' );
	}

	/**
	 * Schedules with a different number of occurrences a week carry each occurrence to its own new one.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::nearest
	 *
	 * @return void
	 */
	public function test_occurrences_carry_within_their_week(): void {
		$aliases = Occurrence_Aliases::get_instance();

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
	 * Occurrences on several days a week, or at several times a day, move with their own week and day.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::match_groups
	 * @covers ::match_in_order
	 * @covers ::week_start
	 *
	 * @dataProvider data_week_changes
	 *
	 * @param string                     $days    The old weekdays.
	 * @param string[]                   $times   The old times.
	 * @param array<string, mixed>       $changes The new rule's fields.
	 * @param array<string, string|null> $moves   Old IDs to the new ones expected, null for one that isn't carried.
	 *
	 * @return void
	 */
	public function test_week_changes( string $days, array $times, array $changes, array $moves ): void {
		$post_id = $this->series_of(
			$this->row(
				array(
					'rrule' => 'FREQ=WEEKLY;BYDAY=' . $days,
					'times' => $times,
				)
			)
		);

		$this->change( $post_id, '2099-01-12', $changes );

		$aliases = Occurrence_Aliases::get_instance();

		foreach ( $moves as $from => $to ) {
			$this->assertSame( $to, $aliases->follow( $post_id, $from ), $from );
		}
	}

	/**
	 * Schedule changes from Monday, January 12, 2099, and where the occurrences go.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, string[], array<string, mixed>, array<string, string|null>}>
	 */
	public function data_week_changes(): array {
		$weekly = static fn( string $starts_on, string $days, string ...$times ): array => array(
			'starts_on' => $starts_on,
			'rrule'     => 'FREQ=WEEKLY;BYDAY=' . $days,
			'times'     => $times ? $times : array( '19:00' ),
		);
		$one    = array( '19:00' );
		$two    = array( '19:00', '21:00' );

		return array(
			'Two days to two later ones'               => array(
				'MO,WE',
				$one,
				$weekly( '2099-01-15', 'TH,FR' ),
				array(
					'20990112T190000' => '20990115T190000',
					'20990114T190000' => '20990116T190000',
					'20990119T190000' => '20990122T190000',
					'20990121T190000' => '20990123T190000',
				),
			),
			'Two days running to two later ones'       => array(
				'MO,TU',
				$one,
				$weekly( '2099-01-15', 'TH,FR' ),
				array(
					'20990119T190000' => '20990122T190000',
					'20990120T190000' => '20990123T190000',
				),
			),
			'One day past one that stays'              => array(
				'MO,WE',
				$one,
				$weekly( '2099-01-14', 'WE,FR' ),
				array(
					'20990119T190000' => '20990123T190000',
					'20990121T190000' => null,
				),
			),
			'Each to the next day'                     => array(
				'MO,WE',
				$one,
				$weekly( '2099-01-13', 'TU,TH' ),
				array(
					'20990119T190000' => '20990120T190000',
					'20990121T190000' => '20990122T190000',
				),
			),
			'A day kept at a new time'                 => array(
				'MO,WE',
				$one,
				$weekly( '2099-01-14', 'WE,FR', '20:00' ),
				array(
					'20990119T190000' => '20990123T200000',
					'20990121T190000' => '20990121T200000',
				),
			),
			'Sundays to Mondays'                       => array(
				'SU',
				$one,
				$weekly( '2099-01-12', 'MO' ),
				array( '20990118T190000' => '20990119T190000' ),
			),
			'Mondays to Sundays'                       => array(
				'MO',
				$one,
				$weekly( '2099-01-18', 'SU' ),
				array(
					'20990112T190000' => '20990118T190000',
					'20990119T190000' => '20990125T190000',
				),
			),
			'Mondays to Fridays'                       => array(
				'MO',
				$one,
				$weekly( '2099-01-16', 'FR' ),
				array(
					'20990112T190000' => '20990116T190000',
					'20990119T190000' => '20990123T190000',
				),
			),
			'One day past the weekend, one stays'      => array(
				'MO,WE',
				$one,
				$weekly( '2099-01-12', 'MO,SA' ),
				array(
					'20990114T190000' => '20990117T190000',
					'20990121T190000' => '20990124T190000',
				),
			),
			'Each a day later, over a weekend'         => array(
				'WE,SU',
				$one,
				$weekly( '2099-01-12', 'MO,TH' ),
				array(
					'20990114T190000' => '20990115T190000',
					'20990118T190000' => '20990119T190000',
				),
			),
			'A weekend a day later'                    => array(
				'SA,SU',
				$one,
				$weekly( '2099-01-12', 'SU,MO' ),
				array(
					'20990117T190000' => '20990119T190000',
					'20990118T190000' => null,
				),
			),
			'A time past one that stays'               => array(
				'MO',
				$two,
				$weekly( '2099-01-12', 'MO', '21:00', '22:00' ),
				array(
					'20990112T190000' => '20990112T220000',
					'20990119T190000' => '20990119T220000',
					'20990119T210000' => null,
				),
			),
			'A time before one that stays'             => array(
				'MO',
				$two,
				$weekly( '2099-01-12', 'MO', '17:00', '19:00' ),
				array(
					'20990119T190000' => null,
					'20990119T210000' => '20990119T170000',
				),
			),
			'Both times later'                         => array(
				'MO',
				$two,
				$weekly( '2099-01-12', 'MO', '22:00', '23:00' ),
				array(
					'20990119T190000' => '20990119T220000',
					'20990119T210000' => '20990119T230000',
				),
			),
			'Both times to another day'                => array(
				'MO',
				$two,
				$weekly( '2099-01-13', 'TU', '19:00', '21:00' ),
				array(
					'20990119T190000' => '20990120T190000',
					'20990119T210000' => '20990120T210000',
				),
			),
			'Two times to one, nearer the second'      => array(
				'MO',
				$two,
				$weekly( '2099-01-12', 'MO', '20:30' ),
				array(
					'20990119T190000' => null,
					'20990119T210000' => '20990119T203000',
				),
			),
			'One time to two, nearer the second'       => array(
				'MO',
				$one,
				$weekly( '2099-01-12', 'MO', '09:00', '20:00' ),
				array( '20990119T190000' => '20990119T200000' ),
			),
			'Every other week, to a later day of each' => array(
				'MO,WE',
				$one,
				array(
					'starts_on' => '2099-01-15',
					'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=TH,FR',
				),
				array(
					'20990112T190000' => '20990115T190000',
					'20990114T190000' => '20990116T190000',
					'20990119T190000' => null,
					'20990121T190000' => null,
					'20990126T190000' => '20990129T190000',
				),
			),
		);
	}

	/**
	 * A later rule, or one that ended just before, doesn't change how a week's occurrences move.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::pair
	 * @covers ::is_weekly
	 *
	 * @return void
	 */
	public function test_other_rules_leave_weeks_alone(): void {
		$rule   = fn( string $rrule, string $starts_on, ?string $ends_on = null ): Rule => Rule::from_meta(
			$this->row(
				array(
					'rrule'     => $rrule,
					'starts_on' => $starts_on,
					'ends_on'   => $ends_on,
				)
			)
		);
		$cases  = array(
			'A later weekend rule' => array( $rule( 'FREQ=WEEKLY;BYDAY=SA,SU', '2099-06-06' ), '2099-06-05' ),
			'A later monthly rule' => array( $rule( 'FREQ=MONTHLY', '2099-07-01' ), '2099-06-30' ),
			'An ended monthly one' => array( $rule( 'FREQ=MONTHLY', '2098-11-11', '2099-01-11' ), '2099-12-31' ),
		);
		$always = static fn(): bool => true;

		foreach ( $cases as $label => list( $other, $ends_on ) ) {
			$map = Occurrence_Aliases::get_instance()->compare(
				1,
				array( $rule( 'FREQ=WEEKLY;BYDAY=MO,WE', '2099-01-12', $ends_on ), $other ),
				array( $rule( 'FREQ=WEEKLY;BYDAY=TH,FR', '2099-01-15', $ends_on ), $other ),
				'2099-01-12',
				$always
			)['map'];

			$this->assertSame( '20990115T190000', $map['20990112T190000'] ?? null, $label );
			$this->assertSame( '20990122T190000', $map['20990119T190000'] ?? null, $label );
			$this->assertSame( '20990123T190000', $map['20990121T190000'] ?? null, $label );
		}
	}

	/**
	 * Every other day moved a day later moves each occurrence a day, not by the week.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::is_weekly
	 *
	 * @return void
	 */
	public function test_every_other_day_moves_a_day(): void {
		$rrule   = array( 'rrule' => 'FREQ=DAILY;INTERVAL=2' );
		$post_id = $this->series_of( $this->row( array( 'starts_on' => '2099-01-12' ) + $rrule ) );

		$this->change( $post_id, '2099-01-12', array( 'starts_on' => '2099-01-13' ) + $rrule );

		foreach ( array( 12, 14, 16, 18, 20, 22, 24 ) as $day ) {
			$this->assertSame(
				sprintf( '209901%dT190000', $day + 1 ),
				Occurrence_Aliases::get_instance()->follow( $post_id, sprintf( '209901%dT190000', $day ) )
			);
		}
	}

	/**
	 * Saved after the old weekday, a move over the weekend goes to the nearer day, not almost a week later.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::week_start
	 * @covers ::suits_better
	 *
	 * @return void
	 */
	public function test_moves_over_a_weekend_from_midweek(): void {
		$weekly  = static fn( string $starts_on, string $days ): array => array(
			'starts_on' => $starts_on,
			'rrule'     => 'FREQ=WEEKLY;BYDAY=' . $days,
		);
		$aliases = Occurrence_Aliases::get_instance();
		$cases   = array(
			array( 'MO', $weekly( '2099-01-18', 'SU' ), '20990119', '20990118' ),
			array( 'MO', $weekly( '2099-01-17', 'SA' ), '20990119', '20990117' ),
			array( 'MO,TH', $weekly( '2099-01-15', 'TH,SU' ), '20990119', '20990118' ),
			// Nearer by only a day, so in the same week.
			array( 'MO', $weekly( '2099-01-16', 'FR' ), '20990119', '20990123' ),
			// One would move earlier and one later, so both stay in their week.
			array( 'MO,WE', $weekly( '2099-01-17', 'SA,SU' ), '20990119', '20990124' ),
			array( 'MO,WE', $weekly( '2099-01-17', 'SA,SU' ), '20990121', '20990125' ),
		);

		foreach ( $cases as list( $days, $changes, $from, $to ) ) {
			$post_id = $this->series_of( $this->row( array( 'rrule' => 'FREQ=WEEKLY;BYDAY=' . $days ) ) );

			$this->change( $post_id, '2099-01-13', $changes );

			$this->assertSame(
				$to . 'T190000',
				$aliases->follow( $post_id, $from . 'T190000' ),
				$days . ' to ' . $changes['rrule']
			);
		}
	}

	/**
	 * A week's occurrences go to the same days whether or not the schedule ends.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::suits_better
	 * @covers ::week_cost
	 *
	 * @return void
	 */
	public function test_an_end_date_leaves_weeks_alone(): void {
		foreach ( array( null, '2099-03-15' ) as $ends_on ) {
			$post_id = $this->series_of( $this->row( array( 'ends_on' => $ends_on ) ) );

			$this->change(
				$post_id,
				'2099-01-12',
				array(
					'starts_on' => '2099-01-17',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=SA,SU',
					'ends_on'   => $ends_on,
				)
			);

			$aliases = Occurrence_Aliases::get_instance();

			$this->assertSame( '20990117T190000', $aliases->follow( $post_id, '20990112T190000' ) );
			$this->assertSame( '20990124T190000', $aliases->follow( $post_id, '20990119T190000' ) );
		}
	}

	/**
	 * Every other week, a week's occurrences stay in it when the change starts midweek.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::week_start
	 * @covers ::week_cost
	 *
	 * @return void
	 */
	public function test_every_other_week_from_midweek(): void {
		$post_id = $this->series_of(
			$this->row(
				array(
					'starts_on' => '2099-01-14',
					'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=WE,SA',
				)
			)
		);

		$this->change(
			$post_id,
			'2099-01-15',
			array(
				'starts_on' => '2099-01-15',
				'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=TU,TH',
			)
		);

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990115T190000', $aliases->follow( $post_id, '20990117T190000' ) );
		$this->assertSame( '20990127T190000', $aliases->follow( $post_id, '20990128T190000' ) );
		$this->assertSame( '20990129T190000', $aliases->follow( $post_id, '20990131T190000' ) );
	}

	/**
	 * An occurrence the old schedule has years past the ones compared is no target either.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::pair
	 * @covers ::first_after
	 *
	 * @return void
	 */
	public function test_occurrences_years_apart_are_no_target(): void {
		$rule   = fn( string $starts_on, string $rrule = '' ): Rule => Rule::from_meta(
			$this->row(
				array(
					'starts_on' => $starts_on,
					'rrule'     => $rrule,
				)
			)
		);
		$years  = 'FREQ=YEARLY;INTERVAL=12';
		$before = array( $rule( '2099-01-05', $years ), $rule( '2111-01-06' ) );
		$moment = new DateTimeImmutable( '2099-01-05 19:00', new DateTimeZone( 'UTC' ) );
		$first  = static fn( array $rules ): ?Occurrence => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'first_after',
			array( $rules, 1, $moment )
		);

		$this->assertSame( '21110105T190000', $first( $before )?->recurrence_id );
		$this->assertNull( $first( array( $rule( '2099-01-05' ) ) ), 'A single date has no next one.' );

		$this->assertSame(
			array(),
			Occurrence_Aliases::get_instance()->compare(
				1,
				$before,
				array( $rule( '2099-01-05' ), $rule( '2111-01-05', $years ) ),
				'2099-01-05',
				static fn( Occurrence $occurrence ): bool => '21110106T190000' === $occurrence->recurrence_id
			)['map']
		);
	}

	/**
	 * With only times removed, none is carried onto one the old schedule has past the end of its cut list.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_removed_times_carry_nowhere_past_the_cut(): void {
		$hours = array_map( static fn( int $hour ): string => sprintf( '%02d:00', $hour ), range( 0, 23 ) );
		$rule  = fn( array $times, string $timezone = 'UTC' ): Rule => Rule::from_meta(
			$this->row(
				array(
					'starts_on' => '2099-01-01',
					'rrule'     => 'FREQ=DAILY',
					'times'     => $times,
					'timezone'  => $timezone,
				)
			)
		);

		foreach (
			array(
				array( $hours, array_slice( $hours, 16 ), 'UTC' ),
				// The same local times, so the same IDs, but earlier moments.
				array( $hours, array_slice( $hours, 16 ), 'Pacific/Auckland' ),
				array( array( '09:00', '12:00', '15:00', '18:00' ), array( '09:00', '12:00', '15:00' ), 'UTC' ),
			) as list( $before, $after, $timezone )
		) {
			$compared = Occurrence_Aliases::get_instance()->compare(
				1,
				array( $rule( $before ) ),
				array( $rule( $after, $timezone ) ),
				'2099-01-01',
				static fn( Occurrence $occurrence ): bool =>
					! in_array( $occurrence->start->format( 'H:i' ), $after, true )
			);

			$this->assertCount( 1000, $compared['before'] );
			$this->assertSame( array(), $compared['map'], $timezone );
		}
	}

	/**
	 * A later rule in another timezone doesn't let removed times carry onto one the old schedule has past its cut list.
	 *
	 * The later rule's date is the first the list lacks, but the daily rule's
	 * last 23:00, which it lacks too, has an earlier local time.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::first_unlisted
	 *
	 * @return void
	 */
	public function test_removed_times_carry_nowhere_past_a_cut_between_timezones(): void {
		$daily  = fn( array $times ): Rule => Rule::from_meta(
			$this->row(
				array(
					'starts_on' => '2099-01-01',
					'ends_on'   => '2099-05-23',
					'rrule'     => 'FREQ=DAILY',
					'times'     => $times,
					'timezone'  => '-05:00',
				)
			)
		);
		$single = Rule::from_meta(
			$this->row(
				array(
					'starts_on' => '2099-05-24',
					'ends_on'   => '2099-05-24',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '00:30' ),
					'timezone'  => '-03:00',
				)
			)
		);
		$times  = array( '17:00', '18:00', '19:00', '20:00', '21:00', '22:00', '23:00' );
		$rules  = array( $daily( $times ), $single );

		$compared = Occurrence_Aliases::get_instance()->compare(
			1,
			$rules,
			array( $daily( array( '23:00' ) ) ),
			'2099-01-01',
			static fn( Occurrence $occurrence ): bool => '23:00' !== $occurrence->start->format( 'H:i' )
		);

		$this->assertCount( 1000, $compared['before'] );
		$this->assertSame( '20990523T220000', end( $compared['before'] )->recurrence_id );
		$this->assertSame( array(), $compared['map'] );

		// Called directly, since xdebug misses it when `compare()` calls it.
		$first = static fn( array $rules, string $after ): ?string => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'first_unlisted',
			array( $rules, 1, new DateTimeImmutable( $after ) )
		)?->recurrence_id;
		$cut   = '2099-05-23 22:00:00 -05:00';

		$this->assertSame( '20990523T230000', $first( $rules, $cut ) );
		$this->assertSame( '20990523T230000', $first( array_reverse( $rules ), $cut ) );
		$this->assertNull( $first( $rules, '2099-05-25 00:00:00' ), 'Past the schedule\'s end.' );
	}

	/**
	 * Days are in local order, even when a later rule's timezone starts its date before the day ahead of it.
	 *
	 * March 16 at 00:30 in +14:00 starts before March 15 at 18:00 in -12:00.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::match_nearest_days
	 *
	 * @return void
	 */
	public function test_days_between_distant_timezones_are_in_local_order(): void {
		$monthly = fn( string $day ): Rule => Rule::from_meta(
			$this->row(
				array(
					'starts_on' => '2099-01-' . $day,
					'ends_on'   => '2099-03-' . $day,
					'rrule'     => 'FREQ=MONTHLY;BYMONTHDAY=' . $day,
					'times'     => array( '18:00' ),
					'timezone'  => '-12:00',
				)
			)
		);
		$single  = Rule::from_meta(
			$this->row(
				array(
					'starts_on' => '2099-03-16',
					'ends_on'   => '2099-03-16',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '00:30' ),
					'timezone'  => '+14:00',
				)
			)
		);

		$compared = Occurrence_Aliases::get_instance()->compare(
			1,
			array( $monthly( '15' ), $single ),
			array( $monthly( '14' ), $single ),
			'2099-01-01',
			static fn(): bool => true
		);

		$this->assertSame(
			array( '20990115T180000', '20990215T180000', '20990316T003000', '20990315T180000' ),
			array_column( $compared['before'], 'recurrence_id' )
		);
		$this->assertSame(
			array(
				'20990115T180000' => '20990114T180000',
				'20990215T180000' => '20990214T180000',
				'20990315T180000' => '20990314T180000',
			),
			$compared['map']
		);
	}

	/**
	 * A time dropped from a day that stays doesn't move to another day, but a day that goes does.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_a_dropped_time_stays_on_a_day_that_stays(): void {
		$rule    = fn( string $from, string $to, array $times ): Rule => Rule::from_meta(
			$this->row(
				array(
					'starts_on' => $from,
					'ends_on'   => $to,
					'rrule'     => 'FREQ=DAILY',
					'times'     => $times,
				)
			)
		);
		$map     = static fn( array $before, array $after ): array => Occurrence_Aliases::get_instance()->compare(
			1,
			$before,
			$after,
			'2099-01-01',
			static fn(): bool => true
		)['map'];
		$both    = array( '16:00', '17:00' );
		$earlier = $rule( '2099-01-05', '2099-01-06', $both );
		$before  = array( $earlier, $rule( '2099-01-07', '2099-01-07', $both ) );
		$added   = $rule( '2099-02-10', '2099-02-10', $both );

		$this->assertSame(
			array(),
			$map( $before, array( $earlier, $rule( '2099-01-07', '2099-01-07', array( '17:00' ) ), $added ) ),
			'The last day keeps 17:00, so 16:00 has nowhere to go.'
		);
		$this->assertSame(
			array(),
			$map( $before, array( $earlier, $rule( '2099-01-07', '2099-01-07', array( '16:00' ) ), $added ) ),
			'The last day keeps 16:00, so 17:00 has nowhere to go.'
		);
		$this->assertSame(
			array(
				'20990107T160000' => '20990210T160000',
				'20990107T170000' => '20990210T170000',
			),
			$map( $before, array( $earlier, $added ) ),
			'The last day is gone, so it moved.'
		);
	}

	/**
	 * When a day's times all change, one the day has no room for goes to a new day nearby.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_times_spread_over_more_days(): void {
		$rule = fn( array $row ): Rule => Rule::from_meta( $this->row( $row ) );
		$map  = static fn( Rule $before, Rule $after, callable $gone ): array => Occurrence_Aliases::get_instance()
			->compare( 1, array( $before ), array( $after ), '2099-01-01', $gone )['map'];
		$gone = static fn(): bool => true;

		$this->assertSame(
			array(
				'20990105T100000' => '20990105T120000',
				'20990105T140000' => '20990106T120000',
				'20990107T100000' => '20990107T120000',
				'20990107T140000' => '20990108T120000',
			),
			self::sorted(
				$map(
					$rule(
						array(
							'starts_on' => '2099-01-05',
							'ends_on'   => '2099-01-08',
							'rrule'     => 'FREQ=DAILY;INTERVAL=2',
							'times'     => array( '10:00', '14:00' ),
						)
					),
					$rule(
						array(
							'starts_on' => '2099-01-05',
							'ends_on'   => '2099-01-08',
							'rrule'     => 'FREQ=DAILY',
							'times'     => array( '12:00' ),
						)
					),
					$gone
				)
			),
			'Every other day twice to every day once.'
		);

		// The new list is cut at 1,000 occurrences, before the old one, and a day past the cut keeps its 10:00.
		$kept = $map(
			$rule(
				array(
					'starts_on' => '2099-01-08',
					'rrule'     => 'FREQ=DAILY;INTERVAL=3',
					'times'     => array( '10:00', '11:00', '15:00' ),
				)
			),
			$rule(
				array(
					'starts_on' => '2099-01-08',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '10:00', '14:00' ),
				)
			),
			static fn( Occurrence $occurrence ): bool => '10:00' !== $occurrence->start->format( 'H:i' )
		);

		$this->assertNotEmpty( $kept );

		foreach ( $kept as $from => $to ) {
			$this->assertSame( substr( $from, 0, 8 ), substr( $to, 0, 8 ), 'Only within a day that stays.' );
		}
	}

	/**
	 * A map in order of its old IDs, so two can be compared whatever order they were matched in.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $map Old IDs to new ones.
	 *
	 * @return array<string, string> The same map, by old ID.
	 */
	protected static function sorted( array $map ): array {
		ksort( $map );

		return $map;
	}

	/**
	 * A monthly event's several times move together to its new day, in their own month.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 * @covers ::match_nearest_days
	 * @covers ::is_weekly
	 *
	 * @return void
	 */
	public function test_monthly_times_move_together(): void {
		$times   = array( 'times' => array( '19:00', '21:00' ) );
		$monthly = array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=MONTHLY;BYDAY=1MO',
		);
		$post_id = $this->series_of( $this->row( $monthly + $times ) );

		// The first Monday to the first Thursday: February 2 to February 5.
		$this->change(
			$post_id,
			'2099-02-01',
			array(
				'starts_on' => '2099-02-05',
				'rrule'     => 'FREQ=MONTHLY;BYDAY=1TH',
			) + $times
		);

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990205T190000', $aliases->follow( $post_id, '20990202T190000' ) );
		$this->assertSame( '20990205T210000', $aliases->follow( $post_id, '20990202T210000' ) );
	}

	/**
	 * The pairing's helpers, called directly, since xdebug misses them when `pair()` calls them.
	 *
	 * @since TBD
	 *
	 * @covers ::is_weekly
	 * @covers ::local_time
	 * @covers ::day_number
	 * @covers ::week_from
	 * @covers ::week_start
	 * @covers ::suits_better
	 * @covers ::week_cost
	 * @covers ::match_groups
	 * @covers ::match_nearest_days
	 * @covers ::match_in_order
	 * @covers ::nearest
	 *
	 * @return void
	 */
	public function test_pairing_helpers(): void {
		$call  = static fn( string $method, mixed ...$args ): mixed => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			$method,
			$args
		);
		$on    = static function ( string ...$starts ): array {
			$occurrences = array();

			foreach ( $starts as $start ) {
				$moment = new DateTimeImmutable( $start );
				$id     = $moment->format( 'Ymd\THis' );

				$occurrences[ $id ] = new Occurrence( 1, $id, $moment, $moment->modify( '+1 hour' ), false );
			}

			return $occurrences;
		};
		$rule  = fn( array $changes ): Rule => Rule::from_meta( $this->row( $changes ) );
		$june  = $on( '2099-06-01', '2099-06-08' );
		$month = array( 'rrule' => 'FREQ=MONTHLY' );
		$day   = static fn( string $start ): int => $call( 'day_number', current( $on( $start ) ) );

		$week  = $rule( array() );
		$ends  = static fn( string $day ): array => $month + array( 'ends_on' => $day );
		$every = static fn( int $days ): array => array( 'rrule' => 'FREQ=DAILY;INTERVAL=' . $days );

		$this->assertTrue( $call( 'is_weekly', array( $week, $rule( $month ) ), array() ), 'Nothing differs.' );
		$this->assertTrue( $call( 'is_weekly', array( $week ), $june ) );
		$this->assertFalse( $call( 'is_weekly', array( $week, $rule( $month ) ), $june ) );
		$this->assertTrue(
			$call( 'is_weekly', array( $rule( $ends( '2099-05-31' ) ) ), $june ),
			'A monthly rule that ended the day before.'
		);
		$this->assertFalse( $call( 'is_weekly', array( $rule( $ends( '2099-06-01' ) ) ), $june ) );
		$this->assertTrue(
			$call( 'is_weekly', array( $rule( array( 'starts_on' => '2099-06-09' ) + $month ) ), $june ),
			'A monthly rule that starts the day after.'
		);
		$this->assertTrue( $call( 'is_weekly', array( $rule( $every( 1 ) ) ), $june ) );
		$this->assertFalse( $call( 'is_weekly', array( $rule( $every( 2 ) ) ), $june ) );
		$this->assertTrue( $call( 'is_weekly', array( $rule( array( 'rrule' => '' ) ) ), $june ), 'A single date.' );

		$this->assertSame( 72000, $call( 'local_time', current( $on( '1970-01-01 20:00 America/New_York' ) ) ) );
		$this->assertSame( 0, $day( '1970-01-05 23:00' ) );
		$this->assertSame( -1, $day( '1970-01-04 01:00' ) );
		$this->assertSame( 7, $day( '1970-01-12 00:00' ) );

		$sunday = $on( '2099-01-18' );
		$monday = $on( '2099-01-12', '2099-01-19' );

		$this->assertSame( 0, $call( 'week_from', 0 )( current( $on( '1970-01-11' ) ) ) );
		$this->assertSame( 1, $call( 'week_from', 6 )( current( $on( '1970-01-18' ) ) ) );
		$this->assertSame( 0, $call( 'week_start', array(), array() ), 'Monday, unless another suits better.' );
		$this->assertSame( 1, $call( 'week_start', $sunday, $monday ), 'The first that suits Sundays to Mondays.' );
		$this->assertSame( 0, $call( 'week_start', $on( '2099-01-19' ), $on( '2099-01-16', '2099-01-23' ) ) );
		$monday_cost = array( 1, 4.0, 2.0, 10, 5 );

		foreach (
			array(
				'Two fewer matched'                => array( array( 0, 1.0, 0.0, 8, 8 ), false ),
				'More left behind'                 => array( array( 2, 1.0, 0.0, 10, 10 ), false ),
				'Fewer left behind, a day more'    => array( array( 0, 5.0, 5.0, 9, 0 ), true ),
				'Fewer left behind, farther'       => array( array( 0, 5.1, 0.0, 10, 10 ), false ),
				'Less far, and less far earlier'   => array( array( 1, 3.9, 1.9, 10, 5 ), true ),
				'Less far, but as far earlier'     => array( array( 1, 3.0, 2.0, 10, 5 ), false ),
				'All earlier, two days less far'   => array( array( 1, 2.0, 2.0, 10, 0 ), true ),
				'All earlier, but only a day'      => array( array( 1, 3.0, 3.0, 10, 0 ), false ),
				'Two days less far, but one later' => array( array( 1, 2.0, 2.0, 10, 1 ), false ),
			) as $label => list( $cost, $better )
		) {
			$this->assertSame( $better, $call( 'suits_better', $cost, $monday_cost ), $label );
		}

		$this->assertSame( array( 0, 6.0, 6.0, 1, 0 ), $call( 'week_cost', $sunday, $monday, 0 ) );
		$this->assertSame( array( 0, 1.0, 0.0, 1, 1 ), $call( 'week_cost', $sunday, $monday, 6 ) );
		$this->assertSame( array( 1, 0.0, 0.0, 0, 0 ), $call( 'week_cost', $sunday, array(), 0 ) );
		$this->assertSame( array( 0, 0.0, 0.0, 0, 0 ), $call( 'week_cost', array(), array(), 0 ) );

		$this->assertSame( 12, $call( 'nearest', array( 8, 12, 20 ), 10, 5, 15 ), 'The later of two as near.' );
		$this->assertNull( $call( 'nearest', array( 5, 15 ), 10, 5, 15 ), 'Only the days on either side.' );
		$this->assertSame( 8, $call( 'nearest', array( 8, 20 ), 10, null, null ) );

		$old = $on( '2099-01-12 19:00', '2099-01-12 21:00', '2099-02-12 19:00' );
		$new = $on( '2099-01-13 19:00', '2099-01-13 21:00' );

		$this->assertSame(
			array(
				'20990112T190000' => '20990113T190000',
				'20990112T210000' => '20990113T210000',
			),
			$call( 'match_nearest_days', $old, $new, array( $day( '2099-01-12' ), $day( '2099-02-12' ) ) )
		);
		$this->assertSame(
			array( '20990112T210000' => '20990112T220000' ),
			$call(
				'match_groups',
				$old,
				$on( '2099-01-12 22:00' ),
				static fn( Occurrence $occurrence ): string => $occurrence->start->format( 'Ymd' )
			)
		);
		$this->assertSame(
			array(
				'20990112T190000' => '20990113T190000',
				'20990112T210000' => '20990113T210000',
			),
			$call( 'match_in_order', array_values( array_slice( $old, 0, 2 ) ), array_values( $new ) )
		);
		$this->assertSame(
			array( '20990112T190000' => '20990113T190000' ),
			$call( 'match_in_order', array_values( array_slice( $old, 0, 1 ) ), array_values( $new ) ),
			'The nearer, with one left over after it.'
		);
		$this->assertSame(
			array( '20990112T190000' => '20990112T200000' ),
			$call(
				'match_in_order',
				array( $old['20990112T190000'] ),
				array_values( $on( '2099-01-12 18:00', '2099-01-12 20:00' ) )
			),
			'The later of two as near.'
		);
		$this->assertSame(
			array( '20990112T190000' => '20990112T200000' ),
			$call(
				'match_in_order',
				array_values( array_slice( $old, 0, 2 ) ),
				array_values( $on( '2099-01-12 20:00' ) )
			),
			'The one that moves later, of two as near.'
		);
	}

	/**
	 * Occurrences both schedules have keep their IDs, and dropped ones carry over only to added ones.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_shared_occurrences_stay(): void {
		$post_id = $this->series();

		// Every two weeks from January 19: each of its occurrences was already an occurrence, so none is added,
		// and the weeks in between are dropped, not carried.
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) );

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990126T190000' ), 'Dropped.' );

		// Mondays and Thursdays from January 19: Mondays stay, nothing is dropped.
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,TH' ) );

		$this->assertNull( $aliases->follow( $post_id, '20990202T190000' ) );

		// Thursdays only: each Thursday was already an occurrence, so the Mondays are dropped rather
		// than merged into another occurrence's roster.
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
	 * A date that comes back with records of its own keeps them, and nothing else is carried onto it.
	 *
	 * The event repeats on Mondays and Thursdays, loses its Thursdays, and then has its
	 * Mondays changed to Thursdays. January 22 is the Thursday with a record.
	 *
	 * @since TBD
	 *
	 * @covers ::blocked
	 * @covers ::carry
	 * @covers ::compare
	 *
	 * @dataProvider data_records
	 *
	 * @param string $type   The kind of record: a comment type, or the status of an override.
	 * @param string $status The comment's `comment_approved`, or an empty string for an override.
	 * @param bool   $blocks Whether the record keeps January 19 from being carried there.
	 *
	 * @return void
	 */
	public function test_returning_date_keeps_its_records( string $type, string $status, bool $blocks ): void {
		$post_id   = $this->series_of( $this->row( array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,TH' ) ) );
		$links     = Occurrence_Link::get_instance();
		$overrides = Occurrence_Overrides::get_instance();
		$aliases   = Occurrence_Aliases::get_instance();
		$comment   = fn( string $kind, string $id ): int => $this->linked_comment( $post_id, $kind, $id );
		$monday    = $comment( Rsvp::COMMENT_TYPE, '20990119T190000' );
		$next      = $comment( Rsvp::COMMENT_TYPE, '20990126T190000' );
		$own       = $overrides->save( $post_id, '20990119T190000' );
		$thursday  = '' === $status
			? $overrides->save( $post_id, '20990122T190000', $type )
			: $comment( $type, '20990122T190000' );

		$this->assertIsInt( $own );
		$this->assertIsInt( $thursday );

		if ( '' !== $status ) {
			$this->set_comment_status( $thursday, $status );
		}

		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO' ) );
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'starts_on' => '2099-01-22',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
			)
		);

		$now = $blocks ? '20990119T190000' : '20990122T190000';

		$this->assertSame( $blocks ? null : $now, $aliases->follow( $post_id, '20990119T190000' ) );
		$this->assertSame( $now, $links->linked_occurrence( $monday, $post_id ) );
		$this->assertSame( $own, $overrides->find( $post_id, $now )?->ID );

		if ( '' === $status ) {
			$this->assertSame( $thursday, $overrides->find( $post_id, '20990122T190000' )?->ID );
		} else {
			$this->assertSame( '20990122T190000', $links->linked_occurrence( $thursday, $post_id ) );
		}

		// The next week's Thursday has nothing of its own.
		$this->assertSame( '20990129T190000', $links->linked_occurrence( $next, $post_id ) );
		$this->assertSame( '20990129T190000', $aliases->follow( $post_id, '20990126T190000' ) );
	}

	/**
	 * What a removed occurrence can have kept.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, string, bool}> The kind of record, its status and whether it counts.
	 */
	public function data_records(): array {
		return array(
			'an RSVP'                => array( Rsvp::COMMENT_TYPE, '1', true ),
			'a pending RSVP'         => array( Rsvp::COMMENT_TYPE, '0', true ),
			'a comment'              => array( 'comment', '1', true ),
			'a published override'   => array( Occurrence_Overrides::STATUS, '', true ),
			'a draft override'       => array( Occurrence_Overrides::DRAFT, '', true ),
			'a comment in the trash' => array( 'comment', 'trash', false ),
			'a spam comment'         => array( 'comment', 'spam', false ),
			'a moved RSVP'           => array( Rsvp::COMMENT_TYPE, Schedule_Change::MOVED, false ),
			'a canceled RSVP'        => array( Rsvp::COMMENT_TYPE, Schedule_Change::CANCELED, false ),
		);
	}

	/**
	 * An occurrence kept apart from a returning date loses the alias an earlier change gave it to that date.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_statuses
	 *
	 * @covers ::carry
	 * @covers ::remember
	 *
	 * @param string $status The event's status when the change is made.
	 *
	 * @return void
	 */
	public function test_blocked_occurrence_loses_its_alias( string $status ): void {
		$post_id   = $this->series();
		$aliases   = Occurrence_Aliases::get_instance();
		$thursdays = array(
			'starts_on' => '2099-01-22',
			'ends_on'   => '2099-01-22',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
		);

		$this->linked_comment( $post_id, 'comment', '20990119T190000' );
		$this->change( $post_id, '2099-01-19', $thursdays );
		$this->assertSame( '20990122T190000', $aliases->follow( $post_id, '20990119T190000' ) );

		// The Monday comes back next to its Thursday, and then the Thursday is removed.
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;BYDAY=MO,TH' ) );
		$this->change( $post_id, '2099-01-19', array( 'ends_on' => '2099-01-19' ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
		$this->change( $post_id, '2099-01-19', $thursdays );

		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ) );
	}

	/**
	 * Data provider for test_blocked_occurrence_loses_its_alias().
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_statuses(): array {
		return array(
			'published'     => array( 'publish' ),
			'back to draft' => array( 'draft' ),
		);
	}

	/**
	 * A change is refused, and undone, when the records its new dates have can't be read.
	 *
	 * @since TBD
	 *
	 * @covers ::blocked
	 * @covers ::carry
	 * @covers ::compare
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrences_in_use
	 *
	 * @return void
	 */
	public function test_unreadable_records_refuse_the_change(): void {
		global $wpdb;

		$post_id = $this->series();
		$comment = $this->linked_comment( $post_id, 'comment', '20990119T190000' );
		$break   = static fn( string $query ): string => str_contains( $query, 'SELECT DISTINCT l.recurrence_id' )
			? 'SELECT broken FROM nowhere_at_all'
			: $query;

		add_filter( 'query', $break );
		$shown   = $wpdb->suppress_errors();
		$refused = ( new Event( $post_id ) )->rules()->change_from(
			'2099-01-19',
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-19',
						'times'     => array( '18:00' ),
					)
				),
			)
		);
		$wpdb->suppress_errors( $shown );
		remove_filter( 'query', $break );

		$this->assertWPError( $refused );
		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
		$this->assertNotNull( ( new Event( $post_id ) )->occurrences()->find( '20990119T190000' ) );
		$this->assertSame(
			'20990119T190000',
			Occurrence_Link::get_instance()->linked_occurrence( $comment, $post_id )
		);
	}

	/**
	 * A series' override slugs are read past the cache, and a failed read isn't taken for none.
	 *
	 * @since TBD
	 *
	 * @covers ::override_slugs
	 *
	 * @return void
	 */
	public function test_override_slugs(): void {
		$post_id   = $this->series();
		$overrides = Occurrence_Overrides::get_instance();
		$slugs     = static fn(): ?array => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'override_slugs',
			array( $post_id )
		);

		$this->assertSame( array(), $slugs() );

		$overrides->save( $post_id, '20990112T190000' );
		$overrides->save( $post_id, '20990119T190000', Occurrence_Overrides::DRAFT );
		wp_cache_set( $post_id, array(), Occurrence_Overrides::CACHE_GROUP );

		$this->assertEqualsCanonicalizing(
			array( '20990112t190000', '20990119t190000' ),
			$slugs()
		);

		$break = static fn( string $query ): string => str_contains( $query, 'SELECT o.post_name' ) ? '' : $query;

		add_filter( 'query', $break );
		$unread = $slugs();
		remove_filter( 'query', $break );

		$this->assertNull( $unread );
	}

	/**
	 * Without a pair, there is nothing to block.
	 *
	 * @since TBD
	 *
	 * @covers ::blocked
	 *
	 * @return void
	 */
	public function test_blocked(): void {
		$post_id = $this->series();
		$blocked = static fn( array $map ): ?array => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'blocked',
			array( $post_id, $map )
		);

		$this->linked_comment( $post_id, 'comment', '20990120' );

		$this->assertSame( array(), $blocked( array() ) );
		$this->assertSame(
			array( '20990119' => '20990120' ),
			$blocked(
				array(
					'20990119' => '20990120',
					'20990126' => '20990127',
				)
			),
			'All-day IDs are numeric keys.'
		);

		// A query that never runs leaves no error behind, but isn't an answer either.
		foreach ( array( 'SELECT DISTINCT l.recurrence_id', 'SELECT o.post_name' ) as $select ) {
			$break = static fn( string $query ): string => str_contains( $query, $select ) ? '' : $query;

			add_filter( 'query', $break );
			$unread = $blocked( array( '20990119' => '20990120' ) );
			remove_filter( 'query', $break );

			$this->assertNull( $unread, $select );
		}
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

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990119T170000', $aliases->follow( $post_id, '20990119T190000' ), 'Straight to now.' );
		$this->assertSame( '20990119T170000', $aliases->follow( $post_id, '20990119T180000' ) );

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertNull( $aliases->follow( $post_id, '20990119T190000' ), 'Back to its own ID.' );
		$this->assertSame( '20990119T190000', $aliases->follow( $post_id, '20990119T170000' ) );
	}

	/**
	 * A schedule change drops the aliases of dates over a year past, and keeps the rest pointing at current IDs.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 * @covers ::prune
	 *
	 * @return void
	 */
	public function test_change_drops_old_aliases(): void {
		$post_id = $this->series();
		$aliases = Occurrence_Aliases::get_instance();
		$old     = gmdate( 'Ymd', strtotime( '-2 years' ) );
		$recent  = gmdate( 'Ymd', strtotime( '-1 month' ) );
		$next    = gmdate( 'Ymd', strtotime( '+1 week' ) );

		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				$old . 'T190000'    => '20990119T190000',
				$old                => '20990119T190000',
				$recent . 'T190000' => '20990119T190000',
				$next . 'T190000'   => '20990119T190000',
				$next               => '20990126T190000',
			)
		);

		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ) );

		$this->assertNull( $aliases->follow( $post_id, $old . 'T190000' ), 'Two years past.' );
		$this->assertNull( $aliases->follow( $post_id, $old ), 'Two years past, all day.' );
		$this->assertSame( '20990119T180000', $aliases->follow( $post_id, $recent . 'T190000' ), 'Within the year.' );
		$this->assertSame( '20990119T180000', $aliases->follow( $post_id, $next . 'T190000' ), 'Still to come.' );
		$this->assertSame( '20990126T180000', $aliases->follow( $post_id, $next ), 'Still to come, all day.' );
		$this->assertSame( '20990119T180000', $aliases->follow( $post_id, '20990119T190000' ), 'The new one.' );
	}

	/**
	 * A change that moves nothing still drops the aliases of dates over a year past.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_change_that_moves_nothing_drops_old_aliases(): void {
		$post_id = $this->series();
		$next    = gmdate( 'Ymd\THis', strtotime( '+1 week' ) );

		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				gmdate( 'Ymd\THis', strtotime( '-2 years' ) ) => '20990119T190000',
				$next => '20990119T190000',
			)
		);

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertSame(
			array( $next => '20990119T190000' ),
			get_post_meta( $post_id, Occurrence_Aliases::META_KEY, true )
		);
	}

	/**
	 * Aliases are kept for a year after their old date, whether timed or all-day.
	 *
	 * @since TBD
	 *
	 * @covers ::prune
	 *
	 * @return void
	 */
	public function test_prune_by_age(): void {
		$today = strtotime( 'today UTC' );
		// A day inside the year, so midnight passing during the test doesn't matter.
		$kept = gmdate( 'Ymd', strtotime( '-1 year +1 day', $today ) );
		$gone = gmdate( 'Ymd', strtotime( '-1 year -1 day', $today ) );

		$this->assertSame(
			array(
				$kept . 'T000000' => '20990119T190000',
				$kept             => '20990119',
			),
			Utility::invoke_hidden_method(
				Occurrence_Aliases::get_instance(),
				'prune',
				array(
					array(
						$gone . 'T235959' => '20990119T190000',
						$kept . 'T000000' => '20990119T190000',
						$gone             => '20990119',
						$kept             => '20990119',
					),
				)
			)
		);
	}

	/**
	 * Over the most an event keeps, the aliases with old dates nearest today stay, in their order.
	 *
	 * @since TBD
	 *
	 * @covers ::prune
	 *
	 * @return void
	 */
	public function test_prune_over_the_most_kept(): void {
		$today   = strtotime( 'today UTC' );
		$aliases = array();

		// The furthest ahead first, so the order kept isn't the order of nearness. Every other one is all-day.
		for ( $day = Occurrence_Aliases::MAX_ALIASES; $day >= 1; $day-- ) {
			$key = gmdate( 'Ymd', $today + $day * DAY_IN_SECONDS ) . ( $day % 2 ? 'T190000' : '' );

			$aliases[ $key ] = '20990119T190000';
		}

		$prune = static fn( array $aliases ): array => Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'prune',
			array( $aliases )
		);

		$this->assertSame( $aliases, $prune( $aliases ), 'As many as are kept.' );

		$yesterday = array( gmdate( 'Ymd', $today - DAY_IN_SECONDS ) . 'T190000' => '20990119T190000' );

		$this->assertSame(
			array_slice( $aliases, 1, null, true ) + $yesterday,
			$prune( $aliases + $yesterday ),
			'The one furthest ahead goes, not the one just past.'
		);

		$furthest = array_slice( $aliases, 0, 1, true );
		$second   = array_key_first( array_slice( $aliases, 1, 1, true ) );
		$kept     = Utility::invoke_hidden_method(
			Occurrence_Aliases::get_instance(),
			'prune',
			array( $aliases + $yesterday, $furthest )
		);

		$this->assertCount( Occurrence_Aliases::MAX_ALIASES, $kept );
		$this->assertArrayHasKey( array_key_first( $furthest ), $kept, 'The newest change\'s own stays.' );
		$this->assertArrayNotHasKey( $second, $kept, 'The furthest ahead of the earlier ones goes instead.' );
	}

	/**
	 * A change over the most an event keeps drops earlier changes' aliases, not the ones it just added.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 * @covers ::prune
	 *
	 * @return void
	 */
	public function test_newest_change_keeps_its_aliases(): void {
		$post_id = $this->series();
		$today   = strtotime( 'today UTC' );
		$earlier = array();

		for ( $day = 1; $day <= Occurrence_Aliases::MAX_ALIASES; $day++ ) {
			$earlier[ gmdate( 'Ymd', $today + $day * DAY_IN_SECONDS ) ] = '20990105T190000';
		}

		update_post_meta( $post_id, Occurrence_Aliases::META_KEY, $earlier );
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ) );

		$this->assertCount(
			Occurrence_Aliases::MAX_ALIASES,
			get_post_meta( $post_id, Occurrence_Aliases::META_KEY, true )
		);
		$this->assertSame(
			'20990119T180000',
			Occurrence_Aliases::get_instance()->follow( $post_id, '20990119T190000' ),
			'Further ahead than every earlier one, but just moved.'
		);
	}

	/**
	 * Malformed aliases, such as imported ones, are dropped rather than failing the schedule change.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_change_drops_malformed_aliases(): void {
		$post_id = $this->series();
		$next    = gmdate( 'Ymd\THis', strtotime( '+1 week' ) );

		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				$next             => '20990119T190000',
				'20990202T190000' => null,
				'20990209T190000' => array( '20990210T190000' ),
			)
		);

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertSame(
			array( $next => '20990119T190000' ),
			get_post_meta( $post_id, Occurrence_Aliases::META_KEY, true )
		);
	}

	/**
	 * A draft's occurrences were never public, so nothing is carried; nor is a change that moves nothing.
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

		$this->assertSame( '', get_post_meta( $draft, Occurrence_Aliases::META_KEY, true ) );

		$post_id = $this->series();

		$this->change( $post_id, '2099-01-19', array() );

		$this->assertSame( '', get_post_meta( $post_id, Occurrence_Aliases::META_KEY, true ), 'The same schedule.' );
	}

	/**
	 * When the new schedule has fewer occurrences, the old ones past its end carry nowhere.
	 *
	 * @since TBD
	 *
	 * @covers ::pair
	 *
	 * @return void
	 */
	public function test_fewer_occurrences(): void {
		$post_id = $this->series();

		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'times'   => array( '18:00' ),
				'ends_on' => '2099-01-26',
			)
		);

		$aliases = Occurrence_Aliases::get_instance();

		$this->assertSame( '20990126T180000', $aliases->follow( $post_id, '20990126T190000' ) );
		$this->assertNull( $aliases->follow( $post_id, '20990202T190000' ), 'Past the new end.' );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( Occurrence_Aliases::get_instance(), 'pair', array( array(), array() ) )
		);
	}

	/**
	 * A comment linked to an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $type          The comment type.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return int The comment ID.
	 */
	protected function linked_comment( int $post_id, string $type, string $recurrence_id ): int {
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => $type,
			)
		);

		$this->assertTrue( Occurrence_Link::get_instance()->link( $comment_id, $post_id, $recurrence_id ) );

		return $comment_id;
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
	 * Change a series' schedule from an occurrence, starting on that occurrence.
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
}
