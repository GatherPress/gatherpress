<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Lead_Time.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Rsvp\Lead_Time;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Lead_Time.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Lead_Time
 */
class Test_Lead_Time extends Base {

	/**
	 * Values to store, and what is stored.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{mixed, string}> A value and its duration.
	 */
	public function data_sanitize(): array {
		return array(
			'hours'           => array( 'PT2H', 'PT2H' ),
			'days'            => array( 'P30D', 'P30D' ),
			'weeks stay'      => array( 'P2W', 'P2W' ),
			'too many'        => array( 'P99999999999999999999D', 'P999D' ),
			'none'            => array( 'P0D', '' ),
			'empty'           => array( '', '' ),
			'another unit'    => array( 'P1M', '' ),
			'hours, no T'     => array( 'P2H', '' ),
			'a number'        => array( 30, '' ),
			'form'            => array(
				array(
					'amount' => '3',
					'unit'   => 'weeks',
				),
				'P3W',
			),
			'form, no amount' => array(
				array(
					'amount' => '',
					'unit'   => 'weeks',
				),
				'',
			),
			'form, bad unit'  => array(
				array(
					'amount' => '3',
					'unit'   => 'years',
				),
				'',
			),
			'form, unit list' => array(
				array(
					'amount' => '3',
					'unit'   => array( 'days' ),
				),
				'',
			),
			'form, no parts'  => array( array(), '' ),
		);
	}

	/**
	 * Only a duration in hours, days or weeks is stored.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_sanitize
	 * @covers ::sanitize
	 * @covers ::parse
	 * @covers ::create
	 * @covers ::duration
	 * @covers ::__construct
	 *
	 * @param mixed  $value    The value.
	 * @param string $expected The duration.
	 *
	 * @return void
	 */
	public function test_sanitize( mixed $value, string $expected ): void {
		$this->assertSame( $expected, Lead_Time::sanitize( $value ) );
	}

	/**
	 * The parts make a lead time.
	 *
	 * @since TBD
	 *
	 * @covers ::create
	 *
	 * @return void
	 */
	public function test_create(): void {
		$lead_time = Utility::invoke_hidden_static_method( Lead_Time::class, 'create', array( '5', 'days' ) );

		$this->assertSame( 5, $lead_time->amount );
		$this->assertSame( 'days', $lead_time->unit );
		$this->assertNull( Utility::invoke_hidden_static_method( Lead_Time::class, 'create', array( '0', 'days' ) ) );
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
		$zone  = new DateTimeZone( 'America/New_York' );
		$start = new DateTimeImmutable( '2026-03-08 19:30', $zone );

		$this->assertTrue( Lead_Time::parse( 'PT2H' )?->is_exact() );
		$this->assertFalse( Lead_Time::parse( 'P2D' )?->is_exact() );
		$this->assertSame( '2026-03-08T17:30:00-04:00', Lead_Time::parse( 'PT2H' )?->before( $start )->format( 'c' ) );
		$this->assertSame( '2026-03-06T00:00:00-05:00', Lead_Time::parse( 'P2D' )?->before( $start )->format( 'c' ) );
		$this->assertSame( '2026-02-22T00:00:00-05:00', Lead_Time::parse( 'P2W' )?->before( $start )->format( 'c' ) );

		// 24 hours across the change to daylight saving time are 24 hours.
		$this->assertSame( '2026-03-07T18:30:00-05:00', Lead_Time::parse( 'PT24H' )?->before( $start )->format( 'c' ) );
	}
}
