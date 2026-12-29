<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Clock.
 *
 * @package GatherPress\Core\Event\Repeat
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Repeat\Clock;
use GatherPress\Tests\Base;

/**
 * Class Test_Clock.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Clock
 */
class Test_Clock extends Base {

	/**
	 * A length is what the clock shows, whether or not the clocks change.
	 *
	 * @since TBD
	 *
	 * @covers ::minutes_between
	 *
	 * @return void
	 */
	public function test_minutes_between(): void {
		$this->assertSame( 360, Clock::minutes_between( '2027-03-13 22:00:00', '2027-03-14 04:00:00' ) );
		$this->assertSame( 0, Clock::minutes_between( '2027-03-14 02:30:00', '2027-03-14 02:30:00' ) );
		$this->assertSame( -30, Clock::minutes_between( '2027-11-07 01:30:00', '2027-11-07 01:00:00' ) );
	}

	/**
	 * A later moment is when the clock shows it, and never before the start.
	 *
	 * @since TBD
	 *
	 * @covers ::add_minutes
	 *
	 * @return void
	 */
	public function test_add_minutes(): void {
		$ends = array();

		foreach (
			array(
				array( '2027-03-13 22:00', 360 ),
				array( '2027-11-06 22:00', 360 ),
				array( '2027-03-13 22:30', 240 ),
				array( '2027-03-14 02:45', 30 ),
				array( '2027-11-07 01:30', 0 ),
			) as list( $start, $minutes )
		) {
			$ends[] = Clock::add_minutes(
				new DateTimeImmutable( $start, new DateTimeZone( 'America/New_York' ) ),
				$minutes
			)->format( 'Y-m-d H:i T' );
		}

		$this->assertSame(
			array(
				'2027-03-14 04:00 EDT',
				'2027-11-07 04:00 EST',
				// 2:30 doesn't exist that night.
				'2027-03-14 03:30 EDT',
				// It starts at 3:45, since 2:45 doesn't exist.
				'2027-03-14 04:15 EDT',
				'2027-11-07 01:30 EDT',
			),
			$ends
		);
	}
}
