<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Timezone.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\External\Timezone;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Timezone.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Timezone
 */
class Test_Timezone extends Base {

	/**
	 * The definition of the one time zone a line names.
	 *
	 * @since TBD
	 *
	 * @param string $line The line.
	 *
	 * @return string The `VTIMEZONE` block.
	 */
	private function definition( string $line ): string {
		$definitions = Timezone::definitions( "BEGIN:VEVENT\r\n{$line}\r\nEND:VEVENT" );

		$this->assertCount( 1, $definitions );

		return $definitions[0];
	}

	/**
	 * Date lines have the form their value and time zone need.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::line
	 * @covers ::tzid
	 *
	 * @return void
	 */
	public function test_line(): void {
		$new_york = new Timezone( new DateTimeZone( 'America/New_York' ) );
		$times    = '20300107T190000,20300114T190000';

		$this->assertSame( 'EXDATE;VALUE=DATE:20300107', $new_york->line( 'EXDATE', '20300107' ) );
		$this->assertSame(
			'EXDATE;TZID=America/New_York:' . $times,
			$new_york->line( 'EXDATE', $times )
		);
		$this->assertSame(
			'EXDATE:20300107T190000Z,20300114T190000Z',
			( new Timezone( new DateTimeZone( 'UTC' ) ) )->line( 'EXDATE', $times )
		);
		$this->assertSame(
			'DTSTART:20300107T190000Z',
			( new Timezone( new DateTimeZone( '+00:00' ) ) )->line( 'DTSTART', '20300107T190000' )
		);
		$this->assertSame(
			'DTSTART;TZID=UTC+0530:20300107T190000',
			( new Timezone( new DateTimeZone( '+05:30' ) ) )->line( 'DTSTART', '20300107T190000' ),
			'A colon would end the parameter.'
		);
	}

	/**
	 * Near a clock change the end is a length, since a repeated local time is read as the first of the two.
	 *
	 * @since TBD
	 *
	 * @covers ::end_line
	 *
	 * @return void
	 */
	public function test_end_line(): void {
		$line = static function ( string $start, string $zone ): string {
			$start = new DateTimeImmutable( $start, new DateTimeZone( $zone ) );
			$end   = $start->add( new DateInterval( 'PT30M' ) );

			return ( new Timezone( $start->getTimezone() ) )->end_line( $start, $end );
		};

		$this->assertSame(
			'DURATION:PT1800S',
			$line( '2030-11-03 01:30', 'America/New_York' ),
			'It ends at the second 1:00 am, and the first is before it starts.'
		);
		$this->assertSame(
			'DTEND;TZID=America/New_York:20301110T020000',
			$line( '2030-11-10 01:30', 'America/New_York' )
		);
		$this->assertSame( 'DTEND;TZID=UTC+0530:20301103T020000', $line( '2030-11-03 01:30', '+05:30' ) );
	}

	/**
	 * A start at the second of a repeated local time is in UTC, since the local time is read as the first.
	 *
	 * @since TBD
	 *
	 * @covers ::start_line
	 * @covers ::is_second_of_two
	 *
	 * @return void
	 */
	public function test_start_line(): void {
		$line = static fn( string $moment, string $zone ): string => ( new Timezone( new DateTimeZone( $zone ) ) )
			->start_line( new DateTimeImmutable( $moment ) );

		// Berlin's clocks show 2:00 to 3:00 am twice, from midnight UTC and from 1:00 am UTC.
		$first  = 'DTSTART;TZID=Europe/Berlin:20301027T023000';
		$second = 'DTSTART:20301027T013000Z';

		$this->assertSame( $first, $line( '2030-10-27T00:30:00Z', 'Europe/Berlin' ) );
		$this->assertSame( 'DTSTART:20301027T010000Z', $line( '2030-10-27T01:00:00Z', 'Europe/Berlin' ) );
		$this->assertSame( $second, $line( '2030-10-27T01:30:00Z', 'Europe/Berlin' ) );
		$this->assertSame(
			'DTSTART;TZID=Europe/Berlin:20301027T030000',
			$line( '2030-10-27T02:00:00Z', 'Europe/Berlin' )
		);

		// Lord Howe Island goes back half an hour, at 3:00 pm UTC.
		$this->assertSame( 'DTSTART:20300406T152900Z', $line( '2030-04-06T15:29:00Z', 'Australia/Lord_Howe' ) );
		$this->assertSame(
			'DTSTART;TZID=Australia/Lord_Howe:20300407T020000',
			$line( '2030-04-06T15:30:00Z', 'Australia/Lord_Howe' )
		);

		// PHP lists changes that don't follow a yearly rule differently, such as Morocco's for Ramadan. A past one,
		// since newer time zone data can drop those to come.
		$this->assertSame( 'DTSTART:20240310T020000Z', $line( '2024-03-10T02:00:00Z', 'Africa/Casablanca' ) );
		$this->assertSame(
			'DTSTART;TZID=Africa/Casablanca:20240310T025959',
			$line( '2024-03-10T01:59:59Z', 'Africa/Casablanca' )
		);

		// Nothing repeats when the clocks go forward, or never change.
		$this->assertSame(
			'DTSTART;TZID=Europe/Berlin:20300331T033000',
			$line( '2030-03-31T01:30:00Z', 'Europe/Berlin' )
		);
		$this->assertSame( 'DTSTART;TZID=UTC+0530:20301027T070000', $line( '2030-10-27T01:30:00Z', '+05:30' ) );
		$this->assertSame( 'DTSTART:20301027T013000Z', $line( '2030-10-27T01:30:00Z', 'UTC' ) );
	}

	/**
	 * Clock changes that follow one rule each year are one repeating part, from the year before the earliest date.
	 *
	 * @since TBD
	 *
	 * @covers ::definitions
	 * @covers ::definition
	 * @covers ::observances
	 * @covers ::observance
	 * @covers ::merge
	 * @covers ::observance_lines
	 * @covers ::offset
	 * @covers ::from_tzid
	 *
	 * @return void
	 */
	public function test_daylight_saving(): void {
		$this->assertSame(
			implode(
				"\r\n",
				array(
					'BEGIN:VTIMEZONE',
					'TZID:America/New_York',
					'BEGIN:DAYLIGHT',
					'TZOFFSETFROM:-0500',
					'TZOFFSETTO:-0400',
					'TZNAME:EDT',
					'DTSTART:20290311T020000',
					'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU',
					'END:DAYLIGHT',
					'BEGIN:STANDARD',
					'TZOFFSETFROM:-0400',
					'TZOFFSETTO:-0500',
					'TZNAME:EST',
					'DTSTART:20291104T020000',
					'RRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU',
					'END:STANDARD',
					'END:VTIMEZONE',
				)
			),
			$this->definition( 'DTSTART;TZID=America/New_York:20300107T190000' )
		);

		$this->assertStringContainsString(
			"DTSTART:20290325T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\n",
			$this->definition( 'DTSTART;TZID=Europe/Berlin:20300107T190000' ),
			'The last Sunday, which is the fourth in some years and the fifth in others.'
		);
	}

	/**
	 * Clock changes whose rule ended have an end, and a time zone without any has its one offset.
	 *
	 * @since TBD
	 *
	 * @covers ::definition
	 * @covers ::observances
	 * @covers ::observance
	 * @covers ::merge
	 * @covers ::observance_lines
	 * @covers ::from_tzid
	 *
	 * @return void
	 */
	public function test_other_time_zones(): void {
		$moscow = $this->definition( 'DTSTART;TZID=Europe/Moscow:20080107T190000' );

		$this->assertStringContainsString(
			"DTSTART:20070325T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU;UNTIL=20100327T230000Z\r\n",
			$moscow
		);
		$this->assertStringContainsString(
			"TZOFFSETFROM:+0400\r\nTZOFFSETTO:+0300\r\nTZNAME:MSK\r\nDTSTART:20141026T020000\r\nEND:STANDARD",
			$moscow,
			'A change that happened once does not repeat.'
		);

		$zones = array(
			'Asia/Tokyo' => array( '+0900', 'JST', '20290101T090000' ),
			'UTC+0530'   => array( '+0530', '+05:30', '20290101T053000' ),
			'UTC-0330'   => array( '-0330', '-03:30', '20281231T203000' ),
		);

		foreach ( $zones as $tzid => list( $offset, $name, $start ) ) {
			$this->assertSame(
				implode(
					"\r\n",
					array(
						'BEGIN:VTIMEZONE',
						'TZID:' . $tzid,
						'BEGIN:STANDARD',
						'TZOFFSETFROM:' . $offset,
						'TZOFFSETTO:' . $offset,
						'TZNAME:' . $name,
						'DTSTART:' . $start,
						'END:STANDARD',
						'END:VTIMEZONE',
					)
				),
				$this->definition( "DTSTART;TZID={$tzid}:20300107T190000" )
			);
		}
	}

	/**
	 * A yearly rule that ends within the years read has an end, however far ahead that is.
	 *
	 * @since TBD
	 *
	 * @covers ::known_until
	 * @covers ::observance_lines
	 *
	 * @return void
	 */
	public function test_known_until(): void {
		$until = static fn( int $year ): int => Utility::invoke_hidden_method(
			new Timezone( new DateTimeZone( 'UTC' ) ),
			'known_until',
			array( $year )
		);

		$this->assertSame( 2030, $until( 2030 ) );
		$this->assertContains( $until( 2040 ), array( 2040, Timezone::LAST_KNOWN_YEAR ), 'It depends on PHP.' );

		$lines = Utility::invoke_hidden_method(
			new Timezone( new DateTimeZone( 'UTC' ) ),
			'observance_lines',
			array(
				array(
					'first'    => gmmktime( 3, 0, 0, 4, 3, 2039 ),
					'last'     => gmmktime( 3, 0, 0, 4, 1, 2040 ),
					'year'     => 2040,
					'count'    => 2,
					'from'     => 0,
					'to'       => HOUR_IN_SECONDS,
					'name'     => 'X',
					'is_dst'   => true,
					'ordinals' => array( 1 ),
				),
				2041,
			)
		);

		$this->assertContains( 'RRULE:FREQ=YEARLY;BYMONTH=4;BYDAY=1SU;UNTIL=20400401T030000Z', $lines );
	}

	/**
	 * Each time zone in the data is defined once, from its earliest date, and one PHP doesn't know is left out.
	 *
	 * @since TBD
	 *
	 * @covers ::definitions
	 * @covers ::from_tzid
	 *
	 * @return void
	 */
	public function test_definitions(): void {
		$lines = array(
			'DTSTART;TZID=Asia/Tokyo:20300107T190000',
			'DTSTART;TZID=America/New_York:20310107T190000',
			'RECURRENCE-ID;TZID=America/New_York:20300107T190000',
			'DTSTART;TZID=Moon/Crater:20300107T190000',
			'DTSTART:20300107T190000Z',
			' DTSTART;TZID=Europe/Paris:20300107T190000',
		);

		$definitions = Timezone::definitions( implode( "\r\n", $lines ) );

		$this->assertCount( 2, $definitions );
		$this->assertStringContainsString( 'TZID:Asia/Tokyo', $definitions[0] );
		$this->assertStringContainsString( 'DTSTART:20290311T020000', $definitions[1] );
		$this->assertSame( array(), Timezone::definitions( 'BEGIN:VEVENT' ) );

		foreach ( array(
			'DTSTART;VALUE=DATE-TIME;TZID=Asia/Tokyo:20300107T190000',
			'DTSTART;TZID=Asia/Tokyo;VALUE=DATE-TIME:20300107T190000',
			"DTSTART;VALUE=DATE-TIME;TZID=Asia/\r\n Tokyo:20300107T190000",
		) as $line ) {
			$this->assertStringContainsString( 'TZID:Asia/Tokyo', $this->definition( $line ), $line );
		}
	}

	/**
	 * A year without the clock change, or one on another week of the month, starts a new rule.
	 *
	 * @since TBD
	 *
	 * @covers ::merge
	 * @covers ::offset
	 *
	 * @return void
	 */
	public function test_merge_and_offset(): void {
		$change = static fn( string $date ): array => Utility::invoke_hidden_method(
			new Timezone( new DateTimeZone( 'UTC' ) ),
			'observance',
			array(
				(int) strtotime( $date . ' UTC' ),
				0,
				array(
					'offset' => HOUR_IN_SECONDS,
					'abbr'   => 'X',
					'isdst'  => true,
				),
			)
		);
		$merge  = static fn( string $first, string $next ): ?array => Utility::invoke_hidden_method(
			new Timezone( new DateTimeZone( 'UTC' ) ),
			'merge',
			array( $change( $first ), $change( $next ) )
		);

		$this->assertSame( array( 2 ), $merge( '2029-03-11', '2030-03-10' )['ordinals'] );
		$this->assertSame( 2, $merge( '2029-03-11', '2030-03-10' )['count'] );
		$this->assertNull( $merge( '2029-03-11', '2030-03-17' ), 'Another week.' );
		$this->assertNull( $merge( '2029-03-11', '2031-03-09' ), 'A year without it.' );
		$this->assertSame(
			'-045602',
			Utility::invoke_hidden_method( new Timezone( new DateTimeZone( 'UTC' ) ), 'offset', array( -17762 ) )
		);
	}
}
