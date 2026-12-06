<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat_Pattern.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event\Repeat_Pattern;
use GatherPress\Tests\Base;

/**
 * Class Test_Repeat_Pattern.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat_Pattern
 */
class Test_Repeat_Pattern extends Base {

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
}
