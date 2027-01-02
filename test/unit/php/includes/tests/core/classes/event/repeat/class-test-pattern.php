<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Pattern.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Repeat\Pattern as Repeat_Pattern;
use GatherPress\Tests\Base;

/**
 * Class Test_Pattern.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Pattern
 */
class Test_Pattern extends Base {

	/**
	 * A pattern becomes the `RRULE` `Rule` writes for it.
	 *
	 * @since TBD
	 *
	 * @covers ::rrule
	 *
	 * @return void
	 */
	public function test_rrule(): void {
		$this->assertSame(
			'FREQ=WEEKLY;INTERVAL=2;BYDAY=TU,TH;WKST=SU',
			( new Repeat_Pattern(
				array(
					'frequency'  => 'weekly',
					'interval'   => 2,
					'weekdays'   => array( 'TU', 'TH' ),
					'week_start' => 'SU',
				)
			) )->rrule()
		);
		$this->assertSame(
			'FREQ=MONTHLY;BYDAY=-1FR',
			( new Repeat_Pattern(
				array(
					'frequency'       => 'MONTHLY',
					'ordinal_weekday' => array( -1, 'fr' ),
				)
			) )->rrule()
		);
		$this->assertSame(
			'FREQ=MONTHLY;BYMONTHDAY=11',
			( new Repeat_Pattern(
				array(
					'frequency' => 'monthly',
					'month_day' => 11,
				)
			) )->rrule()
		);
		$this->assertSame(
			'FREQ=WEEKLY',
			( new Repeat_Pattern( array( 'frequency' => 'WEEKLY' ) ) )->rrule(),
			'Weeks start Monday.'
		);
		$this->assertSame(
			'FREQ=',
			( new Repeat_Pattern( array() ) )->rrule(),
			'Without a frequency, Rule refuses it.'
		);
	}

	/**
	 * A weekly or monthly pattern must name its days; others needn't.
	 *
	 * @since TBD
	 *
	 * @covers ::names_its_days
	 *
	 * @return void
	 */
	public function test_names_its_days(): void {
		$this->assertTrue( ( new Repeat_Pattern( array( 'frequency' => 'DAILY' ) ) )->names_its_days() );
		$this->assertTrue( ( new Repeat_Pattern( array( 'frequency' => 'yearly' ) ) )->names_its_days() );
		$this->assertFalse( ( new Repeat_Pattern( array( 'frequency' => 'WEEKLY' ) ) )->names_its_days() );
		$this->assertTrue(
			( new Repeat_Pattern(
				array(
					'frequency' => 'weekly',
					'weekdays'  => array( 'MO' ),
				)
			) )->names_its_days()
		);
		$this->assertFalse( ( new Repeat_Pattern( array( 'frequency' => 'MONTHLY' ) ) )->names_its_days() );
		$this->assertTrue(
			( new Repeat_Pattern(
				array(
					'frequency' => 'MONTHLY',
					'month_day' => 3,
				)
			) )->names_its_days()
		);
		$this->assertTrue(
			( new Repeat_Pattern(
				array(
					'frequency'       => 'MONTHLY',
					'ordinal_weekday' => array( 2, 'TU' ),
				)
			) )->names_its_days()
		);
	}

	/**
	 * A day the pattern took from its first date moves with a moved first date; one picked apart from it stays.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_start
	 * @covers ::weekday
	 * @covers ::ordinals
	 *
	 * @return void
	 */
	public function test_follow_start(): void {
		$zone   = new DateTimeZone( 'America/New_York' );
		$monday = new DateTimeImmutable( '2027-03-01', $zone );
		$moved  = new DateTimeImmutable( '2027-03-09', $zone );

		$this->assertSame(
			array( 'TU' ),
			( new Repeat_Pattern( array( 'weekdays' => array( 'MO' ) ) ) )->follow_start( $monday, $moved )['weekdays'],
			'Mondays from a Monday follow it to Tuesdays.'
		);
		$this->assertSame(
			array( 'TU' ),
			( new Repeat_Pattern( array( 'weekdays' => array( 'mo' ) ) ) )->follow_start( $monday, $moved )['weekdays'],
			'Lowercase, as Rule accepts it.'
		);
		$this->assertSame(
			array( 'WE' ),
			( new Repeat_Pattern( array( 'weekdays' => array( 'WE' ) ) ) )->follow_start( $monday, $moved )['weekdays'],
			'A day picked apart from the first date stays.'
		);
		$this->assertSame(
			array( 'MO', 'TH' ),
			( new Repeat_Pattern( array( 'weekdays' => array( 'MO', 'TH' ) ) ) )
				->follow_start( $monday, $moved )['weekdays'],
			'Several days were picked, so they stay.'
		);
		$this->assertSame(
			9,
			( new Repeat_Pattern( array( 'month_day' => 1 ) ) )->follow_start( $monday, $moved )['month_day']
		);
		$this->assertSame(
			array( 2, 'TU' ),
			( new Repeat_Pattern( array( 'ordinal_weekday' => array( 1, 'MO' ) ) ) )->follow_start(
				$monday,
				$moved
			)['ordinal_weekday'],
			'The first Monday becomes the second Tuesday.'
		);

		// March 29, 2027 is the fifth and last Monday.
		$last = new DateTimeImmutable( '2027-03-29', $zone );

		$this->assertSame(
			array( -1, 'TU' ),
			( new Repeat_Pattern( array( 'ordinal_weekday' => array( -1, 'MO' ) ) ) )->follow_start(
				$last,
				new DateTimeImmutable( '2027-03-30', $zone )
			)['ordinal_weekday'],
			'The last Monday becomes the last Tuesday.'
		);
		$this->assertSame(
			array( -1, 'TU' ),
			( new Repeat_Pattern( array( 'ordinal_weekday' => array( -1, 'MO' ) ) ) )->follow_start(
				$last,
				new DateTimeImmutable( '2027-02-23', $zone )
			)['ordinal_weekday'],
			'Moved to a Tuesday that is both the fourth and the last, it stays the last.'
		);
		$this->assertSame(
			array( 2, 'MO' ),
			( new Repeat_Pattern( array( 'ordinal_weekday' => array( -1, 'MO' ) ) ) )->follow_start(
				$last,
				new DateTimeImmutable( '2027-03-08', $zone )
			)['ordinal_weekday'],
			'Moved to a Monday that is not the last, it counts from the start.'
		);
		$this->assertSame(
			array( 'frequency' => 'DAILY' ),
			( new Repeat_Pattern( array( 'frequency' => 'DAILY' ) ) )->follow_start( $monday, $moved ),
			'A pattern without a day is unchanged.'
		);
	}
}
