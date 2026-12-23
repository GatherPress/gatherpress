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
		$offset = Utility::invoke_hidden_static_method( Window_Offset::class, 'create', array( '5', '24', 1 ) );

		$this->assertSame( 5, $offset->amount );
		$this->assertSame( Window_Offset::DAY, $offset->unit );
		$this->assertNull(
			Utility::invoke_hidden_static_method( Window_Offset::class, 'create', array( '0', '24', 1 ) )
		);
		$this->assertSame(
			0,
			Utility::invoke_hidden_static_method( Window_Offset::class, 'create', array( '0', '24', 0 ) )->amount
		);
	}

	/**
	 * Hours count to the minute, and days and weeks to the beginning of the day.
	 *
	 * @since TBD
	 *
	 * @covers ::opening
	 * @covers ::is_exact
	 *
	 * @return void
	 */
	public function test_opening(): void {
		$zone   = new DateTimeZone( 'America/New_York' );
		$start  = new DateTimeImmutable( '2026-03-08 19:30', $zone );
		$before = static fn( string $value ): ?string => Window_Offset::parse( $value )
			?->opening( $start )->format( 'c' );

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
	 * A plugin can offer other units, as a number of hours and a name.
	 *
	 * @since TBD
	 *
	 * @covers ::units
	 * @covers ::default_unit
	 *
	 * @return void
	 */
	public function test_units_filter(): void {
		$this->assertSame( Window_Offset::DAY, Window_Offset::default_unit() );
		$this->assertSame( array( 1, 24, 168 ), array_keys( Window_Offset::units() ) );

		add_filter(
			'gatherpress_rsvp_window_units',
			static fn(): array => array(
				336    => 'Fortnights',
				168    => 'Weeks',
				0      => 'nothing',
				8761   => 'too long',
				'days' => 'days',
				48     => array( 'not a name' ),
			)
		);

		$this->assertSame(
			array(
				1   => 'Hours',
				168 => 'Weeks',
				336 => 'Fortnights',
			),
			Window_Offset::units(),
			'Only numbers with names are kept, in order, and hours are always there.'
		);
		$this->assertSame( Window_Offset::HOUR, Window_Offset::default_unit() );
	}

	/**
	 * A day loses its time, and a time of day names its timezone once.
	 *
	 * @since TBD
	 *
	 * @covers ::display_format
	 *
	 * @return void
	 */
	public function test_display_format(): void {
		$days  = Window_Offset::parse( '2*24' );
		$hours = Window_Offset::parse( '2*1' );

		$this->assertSame( 'F j', $days->display_format( 'F j', true ) );
		$this->assertSame( 'F j', $days->display_format( 'F j g:i a', true ) );
		$this->assertSame( 'g:i a', $days->display_format( 'g:i a', true ) );
		$this->assertSame( 'F j g:i a T', $hours->display_format( 'F j g:i a', true ) );
		$this->assertSame( 'F j g:i a', $hours->display_format( 'F j g:i a', false ) );
		$this->assertSame( 'g:i a P', $hours->display_format( 'g:i a P', true ) );
		$this->assertSame( 'F j \\a\\t g:i a T', $hours->display_format( 'F j \\a\\t g:i a', true ) );
	}

	/**
	 * RSVPs close to the minute, at the end of a day, or for 0 at the start.
	 *
	 * @since TBD
	 *
	 * @covers ::closing
	 * @covers ::is_exact
	 * @covers ::parse
	 * @covers ::sanitize
	 *
	 * @return void
	 */
	public function test_closing(): void {
		$start   = new DateTimeImmutable( '2026-03-08 19:30', new DateTimeZone( 'America/New_York' ) );
		$closing = static fn( string $value ): ?string => Window_Offset::parse( $value, 0 )
			?->closing( $start )->format( 'c' );

		$this->assertSame( '2026-03-08T17:30:00-04:00', $closing( '2*1' ) );
		$this->assertSame( '2026-03-06T23:59:59-05:00', $closing( '2*24' ) );
		$this->assertSame( '2026-03-08T19:30:00-04:00', $closing( '0*1' ) );
		$this->assertSame( '2026-03-08T19:30:00-04:00', $closing( '0*24' ), 'Not the end of the day.' );
		$this->assertNull( Window_Offset::parse( '0*24' ) );
		$this->assertSame( '0*24', Window_Offset::sanitize( '0*24', 0 ) );
		$this->assertSame( '', Window_Offset::sanitize( '', 0 ) );
	}
}
