<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Window_Offset.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Rsvp\Window_Offset;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Window_Offset.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Window_Offset
 */
class Test_Window_Offset extends Base {

	/**
	 * Values to store, and what is stored.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{mixed, string}> A value and what is stored.
	 */
	public function data_sanitize(): array {
		return array(
			'hours'           => array( '2*1', '2*1' ),
			'days'            => array( '30*24', '30*24' ),
			'weeks stay'      => array( '2*168', '2*168' ),
			'a new unit'      => array( '1*336', '1*336' ),
			'too many'        => array( '99999999999999999999*24', '999*24' ),
			'unit too long'   => array( '1*8761', '' ),
			'no unit'         => array( '1*0', '' ),
			'none'            => array( '0*24', '' ),
			'empty'           => array( '', '' ),
			'words'           => array( '2 weeks', '' ),
			'a number'        => array( 30, '' ),
			'form'            => array(
				array(
					'amount' => '3',
					'unit'   => '168',
				),
				'3*168',
			),
			'form, no amount' => array(
				array(
					'amount' => '',
					'unit'   => '168',
				),
				'',
			),
			'form, bad unit'  => array(
				array(
					'amount' => '3',
					'unit'   => 'weeks',
				),
				'',
			),
			'form, unit list' => array(
				array(
					'amount' => '3',
					'unit'   => array( '24' ),
				),
				'',
			),
			'form, no parts'  => array( array(), '' ),
		);
	}

	/**
	 * Only an amount and a unit in hours are stored.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_sanitize
	 * @covers ::sanitize
	 * @covers ::parse
	 * @covers ::create
	 * @covers ::__construct
	 *
	 * @param mixed  $value    The value.
	 * @param string $expected The stored value.
	 *
	 * @return void
	 */
	public function test_sanitize( mixed $value, string $expected ): void {
		$this->assertSame( $expected, Window_Offset::sanitize( $value ) );
	}

	/**
	 * The parts make an offset.
	 *
	 * @since TBD
	 *
	 * @covers ::create
	 *
	 * @return void
	 */
	public function test_create(): void {
		$offset = Utility::invoke_hidden_static_method( Window_Offset::class, 'create', array( '5', '24' ) );

		$this->assertSame( 5, $offset->amount );
		$this->assertSame( Window_Offset::DAY, $offset->unit );
		$this->assertNull( Utility::invoke_hidden_static_method( Window_Offset::class, 'create', array( '0', '24' ) ) );
	}

	/**
	 * Hours count to the minute, and days and weeks to the beginning of the day.
	 *
	 * @since TBD
	 *
	 * @covers ::before
	 * @covers ::is_exact
	 *
	 * @return void
	 */
	public function test_before(): void {
		$zone   = new DateTimeZone( 'America/New_York' );
		$start  = new DateTimeImmutable( '2026-03-08 19:30', $zone );
		$before = static fn( string $value ): ?string => Window_Offset::parse( $value )
			?->before( $start )->format( 'c' );

		$this->assertTrue( Window_Offset::parse( '2*1' )?->is_exact() );
		$this->assertFalse( Window_Offset::parse( '2*24' )?->is_exact() );
		$this->assertSame( '2026-03-08T17:30:00-04:00', $before( '2*1' ) );
		$this->assertSame( '2026-03-06T00:00:00-05:00', $before( '2*24' ) );
		$this->assertSame( '2026-02-22T00:00:00-05:00', $before( '2*168' ) );

		// A unit made of whole days counts days, whatever its length.
		$this->assertSame( '2026-02-22T00:00:00-05:00', $before( '1*336' ) );

		// 24 hours across the change to daylight saving time are 24 hours.
		$this->assertSame( '2026-03-07T18:30:00-05:00', $before( '24*1' ) );
	}

	/**
	 * A unit that isn't offered shows as the longest one that fits.
	 *
	 * @since TBD
	 *
	 * @covers ::in_offered_unit
	 * @covers ::units
	 *
	 * @return void
	 */
	public function test_in_offered_unit(): void {
		$expected = array(
			'14*24' => array( 14, Window_Offset::DAY ),
			'1*336' => array( 2, Window_Offset::WEEK ),
			'1*240' => array( 10, Window_Offset::DAY ),
			'3*12'  => array( 36, Window_Offset::HOUR ),
			'2*12'  => array( 24, Window_Offset::HOUR ),
		);

		$this->assertSame( array( 1, 24, 168 ), array_keys( Window_Offset::units() ) );

		foreach ( $expected as $value => $parts ) {
			$offset = Window_Offset::parse( $value )?->in_offered_unit();

			$this->assertSame( $parts, array( $offset?->amount, $offset?->unit ), $value );
		}
	}

	/**
	 * A plugin can offer other units, as a number of hours and a name.
	 *
	 * @since TBD
	 *
	 * @covers ::units
	 * @covers ::default_unit
	 * @covers ::in_offered_unit
	 *
	 * @return void
	 */
	public function test_units_filter(): void {
		$this->assertSame( Window_Offset::DAY, Window_Offset::default_unit() );

		add_filter(
			'gatherpress_rsvp_window_units',
			static fn(): array => array(
				336    => 'fortnights',
				168    => 'weeks',
				0      => 'nothing',
				8761   => 'too long',
				'days' => 'days',
				48     => array( 'not a name' ),
			)
		);

		$this->assertSame(
			array(
				1   => 'hours',
				168 => 'weeks',
				336 => 'fortnights',
			),
			Window_Offset::units(),
			'Only numbers with names are kept, in order, and hours are always there.'
		);
		$this->assertSame( Window_Offset::HOUR, Window_Offset::default_unit() );
		$this->assertSame( 336, Window_Offset::parse( '1*336' )?->in_offered_unit()->unit );
	}
}
