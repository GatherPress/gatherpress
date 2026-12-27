<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Schedule.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Schedule;
use GatherPress\Core\Event\Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Schedule.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Schedule
 */
class Test_Schedule extends Base {

	use Move_Fixture;

	/**
	 * The Mondays' schedule with some moved.
	 *
	 * @since TBD
	 *
	 * @param array<string, string[]> $moves Each one's new local start and end, by recurrence ID in lowercase.
	 * @param array<string, mixed>    $row   Optional. Changes to the rule.
	 *
	 * @return Schedule The schedule.
	 */
	private function schedule( array $moves, array $row = array() ): Schedule {
		$post_id = $this->mondays( $row );

		return new Schedule(
			$post_id,
			( new Event( $post_id ) )->rules()->all(),
			Status::STATUS_SCHEDULED,
			array_map( static fn( array $dates ): array => array_combine( array( 'start', 'end' ), $dates ), $moves )
		);
	}

	/**
	 * A moment in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $moment The moment.
	 *
	 * @return DateTimeImmutable The moment.
	 */
	private function moment( string $moment ): DateTimeImmutable {
		return new DateTimeImmutable( $moment, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A moved occurrence is found at its new date by the key it had, and one the rules don't make is left out.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::moved
	 * @covers ::scheduled
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find(): void {
		$schedule = $this->schedule(
			array(
				'20990112t190000' => array( '2099-01-13 18:00:00', '2099-01-13 19:30:00' ),
				'20990113t190000' => array( '2099-01-14 18:00:00', '2099-01-14 19:30:00' ),
			)
		);

		$this->assertSame( array( '20990112t190000' ), array_keys( $schedule->moved() ) );
		$this->assertSame(
			array(
				'20990112T190000 2099-01-13 18:00',
				'20990112T190000 2099-01-12 19:00',
				'20990105T190000 2099-01-05 19:00',
				'',
			),
			$this->starts(
				array(
					$schedule->find( '20990112T190000' ),
					$schedule->scheduled( '20990112T190000' ),
					$schedule->find( '20990105T190000' ),
					$schedule->find( '20990113T190000' ),
				)
			)
		);
	}

	/**
	 * A range has the occurrences that are in it now, wherever the rules put them.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::made_by
	 * @covers ::is_passed
	 * @covers ::merge
	 *
	 * @return void
	 */
	public function test_in_range(): void {
		$schedule = $this->schedule(
			array(
				'20990105t190000' => array( '2099-01-20 10:00:00', '2099-01-20 11:00:00' ),
				'20990119t190000' => array( '2099-03-02 19:00:00', '2099-03-02 20:00:00' ),
			)
		);
		$from     = $this->moment( '2099-01-05 00:00' );
		$to       = $this->moment( '2099-01-27 00:00' );
		$expected = array(
			'20990112T190000 2099-01-12 19:00',
			'20990105T190000 2099-01-20 10:00',
			'20990126T190000 2099-01-26 19:00',
		);

		$this->assertSame( $expected, $this->starts( $schedule->in_range( $from, $to, true ) ) );
		$this->assertSame( $expected, $this->starts( $schedule->in_range( $from, $to, false ) ) );

		$during = array( $this->moment( '2099-01-20 10:30' ), $this->moment( '2099-01-21 00:00' ) );

		$this->assertCount( 1, $schedule->in_range( $during[0], $during[1], true ), 'It is on.' );
		$this->assertSame( array(), $schedule->in_range( $during[0], $during[1], false ), 'It started before.' );
	}

	/**
	 * A full read stays full when some of what the rules make moved away, and ends with the rule.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::made_by
	 *
	 * @return void
	 */
	public function test_full_range(): void {
		$moves    = array( '20990106t190000' => array( '2199-01-01 19:00:00', '2199-01-01 20:00:00' ) );
		$schedule = $this->schedule( $moves, array( 'rrule' => 'FREQ=DAILY' ) );
		$found    = $schedule->in_range( $this->moment( '2099-01-05' ), $this->moment( '2109-01-01' ), true );

		$this->assertCount( Occurrences::MAX_OCCURRENCES, $found );
		$this->assertSame(
			gmdate( 'Y-m-d', strtotime( '2099-01-05 +1000 days' ) ),
			end( $found )->start->format( 'Y-m-d' ),
			'One more than the limit was read, in place of the one that moved.'
		);

		$all  = array(
			'rrule'   => 'FREQ=DAILY',
			'ends_on' => gmdate( 'Y-m-d', strtotime( '2099-01-05 +999 days' ) ),
		);
		$rule = ( new Event( $this->mondays( $all ) ) )->rules()->all()[0];

		$this->assertCount(
			Occurrences::MAX_OCCURRENCES - 1,
			Utility::invoke_hidden_method(
				$this->schedule( $moves, $all ),
				'made_by',
				array( $rule, $this->moment( '2099-01-05' ), $this->moment( '2109-01-01' ), false )
			),
			'There are no more.'
		);
	}

	/**
	 * The next, last and first occurrence go by the dates they have.
	 *
	 * @since TBD
	 *
	 * @covers ::next
	 * @covers ::last_ended
	 * @covers ::first
	 * @covers ::is_passed
	 *
	 * @return void
	 */
	public function test_next_last_and_first(): void {
		$schedule = $this->schedule(
			array(
				'20990105t190000' => array( '2099-01-14 19:00:00', '2099-01-14 20:00:00' ),
				'20990126t190000' => array( '2099-01-21 19:00:00', '2099-01-21 20:00:00' ),
			),
			array( 'ends_on' => '2099-01-26' )
		);
		$next     = fn( string $now, string ...$skip ): string => $this->starts(
			array( $schedule->next( $this->moment( $now ), $skip ) )
		)[0];

		$this->assertSame( '20990112T190000 2099-01-12 19:00', $next( '2099-01-01' ), 'The first moved past it.' );
		$this->assertSame( '20990105T190000 2099-01-14 19:00', $next( '2099-01-13' ) );
		$this->assertSame( '20990119T190000 2099-01-19 19:00', $next( '2099-01-13', '20990105t190000' ) );
		$this->assertSame( '20990105T190000 2099-01-14 19:00', $next( '2099-01-01', '20990112t190000' ) );
		$this->assertSame( '', $next( '2099-01-22' ), 'The last one moved to before this.' );

		$this->assertSame(
			array(
				'20990105T190000 2099-01-14 19:00',
				'20990119T190000 2099-01-19 19:00',
				'20990126T190000 2099-01-21 19:00',
			),
			$this->starts( $schedule->last_ended( $this->moment( '2099-02-01' ) ) )
		);
		$this->assertSame( array(), $schedule->last_ended( $this->moment( '2099-01-12' ) ) );
		$this->assertSame( array( '20990112T190000 2099-01-12 19:00' ), $this->starts( array( $schedule->first() ) ) );

		$empty = new Schedule( 0, array(), Status::STATUS_SCHEDULED, array() );

		$this->assertNull( $empty->first() );
		$this->assertNull( $empty->next( $this->moment( '2099-01-01' ) ) );
	}
}
