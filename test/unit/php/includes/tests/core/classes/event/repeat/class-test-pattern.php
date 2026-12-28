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
			Repeat_Pattern::rrule(
				array(
					'frequency'  => 'weekly',
					'interval'   => 2,
					'weekdays'   => array( 'TU', 'TH' ),
					'week_start' => 'SU',
				)
			)
		);
		$this->assertSame(
			'FREQ=MONTHLY;BYDAY=-1FR',
			Repeat_Pattern::rrule(
				array(
					'frequency'       => 'MONTHLY',
					'ordinal_weekday' => array( -1, 'fr' ),
				)
			)
		);
		$this->assertSame(
			'FREQ=MONTHLY;BYMONTHDAY=11',
			Repeat_Pattern::rrule(
				array(
					'frequency' => 'monthly',
					'month_day' => 11,
				)
			)
		);
		$this->assertSame(
			'FREQ=WEEKLY',
			Repeat_Pattern::rrule( array( 'frequency' => 'WEEKLY' ) ),
			'Weeks start Monday.'
		);
		$this->assertSame( 'FREQ=', Repeat_Pattern::rrule( array() ), 'Without a frequency, Rule refuses it.' );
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
		$this->assertTrue( Repeat_Pattern::names_its_days( array( 'frequency' => 'DAILY' ) ) );
		$this->assertTrue( Repeat_Pattern::names_its_days( array( 'frequency' => 'yearly' ) ) );
		$this->assertFalse( Repeat_Pattern::names_its_days( array( 'frequency' => 'WEEKLY' ) ) );
		$this->assertTrue(
			Repeat_Pattern::names_its_days(
				array(
					'frequency' => 'weekly',
					'weekdays'  => array( 'MO' ),
				)
			)
		);
		$this->assertFalse( Repeat_Pattern::names_its_days( array( 'frequency' => 'MONTHLY' ) ) );
		$this->assertTrue(
			Repeat_Pattern::names_its_days(
				array(
					'frequency' => 'MONTHLY',
					'month_day' => 3,
				)
			)
		);
		$this->assertTrue(
			Repeat_Pattern::names_its_days(
				array(
					'frequency'       => 'MONTHLY',
					'ordinal_weekday' => array( 2, 'TU' ),
				)
			)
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
			Repeat_Pattern::follow_start( array( 'weekdays' => array( 'MO' ) ), $monday, $moved )['weekdays'],
			'Mondays from a Monday follow it to Tuesdays.'
		);
		$this->assertSame(
			array( 'TU' ),
			Repeat_Pattern::follow_start( array( 'weekdays' => array( 'mo' ) ), $monday, $moved )['weekdays'],
			'Lowercase, as Rule accepts it.'
		);
		$this->assertSame(
			array( 'WE' ),
			Repeat_Pattern::follow_start( array( 'weekdays' => array( 'WE' ) ), $monday, $moved )['weekdays'],
			'A day picked apart from the first date stays.'
		);
		$this->assertSame(
			array( 'MO', 'TH' ),
			Repeat_Pattern::follow_start( array( 'weekdays' => array( 'MO', 'TH' ) ), $monday, $moved )['weekdays'],
			'Several days were picked, so they stay.'
		);
		$this->assertSame(
			9,
			Repeat_Pattern::follow_start( array( 'month_day' => 1 ), $monday, $moved )['month_day']
		);
		$this->assertSame(
			array( 2, 'TU' ),
			Repeat_Pattern::follow_start(
				array( 'ordinal_weekday' => array( 1, 'MO' ) ),
				$monday,
				$moved
			)['ordinal_weekday'],
			'The first Monday becomes the second Tuesday.'
		);

		// March 29, 2027 is the fifth and last Monday.
		$last = new DateTimeImmutable( '2027-03-29', $zone );

		$this->assertSame(
			array( -1, 'TU' ),
			Repeat_Pattern::follow_start(
				array( 'ordinal_weekday' => array( -1, 'MO' ) ),
				$last,
				new DateTimeImmutable( '2027-03-30', $zone )
			)['ordinal_weekday'],
			'The last Monday becomes the last Tuesday.'
		);
		$this->assertSame(
			array( -1, 'TU' ),
			Repeat_Pattern::follow_start(
				array( 'ordinal_weekday' => array( -1, 'MO' ) ),
				$last,
				new DateTimeImmutable( '2027-02-23', $zone )
			)['ordinal_weekday'],
			'Moved to a Tuesday that is both the fourth and the last, it stays the last.'
		);
		$this->assertSame(
			array( 2, 'MO' ),
			Repeat_Pattern::follow_start(
				array( 'ordinal_weekday' => array( -1, 'MO' ) ),
				$last,
				new DateTimeImmutable( '2027-03-08', $zone )
			)['ordinal_weekday'],
			'Moved to a Monday that is not the last, it counts from the start.'
		);
		$this->assertSame(
			array( 'frequency' => 'DAILY' ),
			Repeat_Pattern::follow_start( array( 'frequency' => 'DAILY' ), $monday, $moved ),
			'A pattern without a day is unchanged.'
		);
	}
}
