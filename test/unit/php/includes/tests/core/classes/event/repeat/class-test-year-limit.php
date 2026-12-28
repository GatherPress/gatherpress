<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Year_Limit.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Repeat\Year_Limit;
use GatherPress\Tests\Base;

/**
 * Class Test_Year_Limit.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Year_Limit
 */
class Test_Year_Limit extends Base {

	/**
	 * The last day a rule can have is December 31 of the latest year, at midnight UTC.
	 *
	 * @since TBD
	 *
	 * @covers ::last_day
	 *
	 * @return void
	 */
	public function test_last_day(): void {
		$this->assertSame( 9000, Year_Limit::MAX_YEAR );
		$this->assertSame( '9000-12-31 00:00:00 UTC', Year_Limit::last_day()->format( 'Y-m-d H:i:s T' ) );
	}

	/**
	 * A date is capped at the last day, and no date reads as the last day.
	 *
	 * @since TBD
	 *
	 * @covers ::cap
	 *
	 * @return void
	 */
	public function test_cap(): void {
		$utc = new DateTimeZone( 'UTC' );

		$this->assertSame( '9000-12-31', Year_Limit::cap( null )->format( 'Y-m-d' ), 'No date.' );
		$this->assertSame(
			'2027-01-31',
			Year_Limit::cap( new DateTimeImmutable( '2027-01-31', $utc ) )->format( 'Y-m-d' ),
			'An earlier date.'
		);
		$this->assertSame(
			'9000-12-31',
			Year_Limit::cap( new DateTimeImmutable( '9999-12-31', $utc ) )->format( 'Y-m-d' ),
			'A later date.'
		);
	}

	/**
	 * Strings and date objects past the latest year are past; anything else isn't.
	 *
	 * @since TBD
	 *
	 * @covers ::is_past
	 *
	 * @return void
	 */
	public function test_is_past(): void {
		$utc = new DateTimeZone( 'UTC' );

		$this->assertFalse( Year_Limit::is_past(), 'No dates.' );
		$this->assertFalse( Year_Limit::is_past( '9000-12-31', null, array(), 9001 ), 'In range, or not a date.' );
		$this->assertTrue( Year_Limit::is_past( '9001-01-01' ) );
		$this->assertTrue( Year_Limit::is_past( null, '2027-01-01', '9999-06-15' ), 'Any one of them.' );
		$this->assertFalse( Year_Limit::is_past( new DateTimeImmutable( '9000-12-31 23:00', $utc ) ) );
		$this->assertTrue(
			Year_Limit::is_past( ( new DateTimeImmutable( '9999-12-31', $utc ) )->modify( '+1 day' ) ),
			'A date object in a five-digit year.'
		);
		$this->assertTrue(
			Year_Limit::is_past(
				( new DateTimeImmutable( '9000-12-31 20:00', $utc ) )
					->setTimezone( new DateTimeZone( 'Pacific/Kiritimati' ) )
			),
			'Read in its own timezone, where it is already 9001.'
		);
	}

	/**
	 * The message names the latest year.
	 *
	 * @since TBD
	 *
	 * @covers ::message
	 *
	 * @return void
	 */
	public function test_message(): void {
		$this->assertSame(
			"A repeating event's dates can't be after the year 9000. Choose an earlier date.",
			Year_Limit::message()
		);
	}
}
