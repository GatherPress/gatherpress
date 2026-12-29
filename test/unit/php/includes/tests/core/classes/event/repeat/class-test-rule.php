<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Rule.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Repeat\Clock;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Rule.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Rule
 */
class Test_Rule extends Base {

	/**
	 * A valid rule row, with fields replaced by the ones given.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields to replace or add.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function row( array $changes = array() ): array {
		return array_merge(
			array(
				'change_id' => 'change-1',
				'starts_on' => '2026-12-11',
				'rrule'     => 'FREQ=MONTHLY;BYDAY=2FR',
				'times'     => array( '20:00' ),
				'timezone'  => 'America/New_York',
				'duration'  => 120,
			),
			$changes
		);
	}

	/**
	 * A rule from a row, failing the test if the row is invalid.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields to replace or add.
	 *
	 * @return Rule The rule.
	 */
	protected function rule( array $changes = array() ): Rule {
		$rule = Rule::from_meta( $this->row( $changes ) );

		$this->assertInstanceOf( Rule::class, $rule, 'The row should be a valid rule.' );

		return $rule;
	}

	/**
	 * A parsed pattern with only a frequency, for a rule built without `from_meta()`.
	 *
	 * @since TBD
	 *
	 * @param string $frequency The frequency.
	 *
	 * @return array<string, mixed> The pattern.
	 */
	protected function pattern( string $frequency ): array {
		return array(
			'frequency'       => $frequency,
			'interval'        => 1,
			'weekdays'        => array(),
			'ordinal_weekday' => null,
			'month_day'       => null,
			'week_start'      => 'MO',
		);
	}

	/**
	 * The first date the pattern gives, whichever date the rule starts and ends on.
	 *
	 * @since TBD
	 *
	 * @covers ::first_pattern_date
	 *
	 * @return void
	 */
	public function test_first_pattern_date(): void {
		$first = fn( array $changes ): ?string => $this->rule( $changes )->first_pattern_date()?->format( 'Y-m-d' );

		$this->assertSame( '2026-12-11', $first( array() ), 'The start date is one of the pattern\'s.' );
		$this->assertSame( '2026-12-11', $first( array( 'starts_on' => '2026-12-02' ) ) );
		$this->assertSame(
			'2026-12-11',
			$first(
				array(
					'starts_on' => '2026-12-02',
					'ends_on'   => '2026-12-05',
				)
			),
			'It can be after the rule\'s end.'
		);
		$this->assertNull( $first( array( 'rrule' => null ) ) );
	}

	/**
	 * A moment in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $datetime The moment.
	 *
	 * @return DateTimeImmutable The moment.
	 */
	protected function utc( string $datetime ): DateTimeImmutable {
		return new DateTimeImmutable( $datetime, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The keys of the occurrences a rule produces in a range.
	 *
	 * @since TBD
	 *
	 * @param Rule   $rule The rule.
	 * @param string $from Start of the range, in UTC.
	 * @param string $to   End of the range, in UTC.
	 *
	 * @return string[] The keys.
	 */
	protected function keys( Rule $rule, string $from, string $to ): array {
		return array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$rule->occurrences( $this->utc( $from ), $this->utc( $to ), 7, 'scheduled' )
		);
	}

	/**
	 * A rule's meta row is canonical and reads back as the same rule.
	 *
	 * @since TBD
	 *
	 * @covers ::to_meta
	 *
	 * @return void
	 */
	public function test_to_meta(): void {
		$rule = $this->rule(
			array(
				'change_id' => 'abc',
				'ends_on'   => '2027-06-30',
				'rrule'     => 'freq=weekly;byday=fr,mo',
				'times'     => array( '20:00', '09:30' ),
			)
		);
		$row  = $rule->to_meta();

		$this->assertSame(
			array(
				'change_id'  => 'abc',
				'starts_on'  => '2026-12-11',
				'ends_on'    => '2027-06-30',
				'rrule'      => 'FREQ=WEEKLY;BYDAY=MO,FR',
				'is_all_day' => false,
				'times'      => array( '09:30', '20:00' ),
				'timezone'   => 'America/New_York',
				'duration'   => 120,
			),
			$row
		);
		$this->assertSame( $row, Rule::from_meta( $row )->to_meta(), 'The row reads back unchanged.' );
		$this->assertNull( $this->rule()->to_meta()['ends_on'], 'An open-ended rule has no end date.' );
	}

	/**
	 * The first occurrence is on the start date, at the earliest time.
	 *
	 * @since TBD
	 *
	 * @covers ::first_occurrence
	 *
	 * @return void
	 */
	public function test_first_occurrence(): void {
		$timed = $this->rule( array( 'times' => array( '20:00', '09:30' ) ) )->first_occurrence( 7, 'scheduled' );

		$this->assertSame( '20261211T093000', $timed->recurrence_id );
		$this->assertSame( 7, $timed->series_post_id );

		$all_day = $this->rule(
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 2880,
				'venue'      => 8,
			)
		)->first_occurrence( 7, 'scheduled' );

		$this->assertSame( '20261211', $all_day->recurrence_id );
		$this->assertSame( 8, $all_day->venue );
		$this->assertSame( '2026-12-12 23:59:59', $all_day->end->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A valid row becomes a rule with its fields, defaults and canonical pattern.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::__construct
	 * @covers ::rrule
	 * @covers ::weekday
	 * @covers ::parse_row
	 * @covers ::with_defaults
	 *
	 * @return void
	 */
	public function test_from_meta_reads_a_valid_row(): void {
		$rule = $this->rule( array( 'times' => array( '20:00', '18:30', '20:00' ) ) );

		$this->assertSame( '2026-12-11', $rule->starts_on->format( 'Y-m-d' ) );
		$this->assertNull( $rule->ends_on );
		$this->assertSame( array( '18:30', '20:00' ), $rule->times, 'Times are unique and in order.' );
		$this->assertSame( 'America/New_York', $rule->timezone->getName() );
		$this->assertSame( 'change-1', $rule->change_id );
		$this->assertSame( 'FREQ=MONTHLY;BYDAY=2FR', $rule->rrule() );

		$this->assertSame(
			'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR',
			$this->rule( array( 'rrule' => 'freq=weekly;byday=FR,MO;interval=2' ) )->rrule(),
			'The canonical form has a fixed order and upper case.'
		);
		$this->assertSame(
			'FREQ=WEEKLY;BYDAY=FR',
			$this->rule( array( 'rrule' => 'FREQ=WEEKLY' ) )->rrule(),
			'A weekly pattern defaults to the start date weekday.'
		);
		$this->assertSame(
			'FREQ=MONTHLY;BYMONTHDAY=11',
			$this->rule( array( 'rrule' => 'FREQ=MONTHLY' ) )->rrule(),
			'A monthly pattern defaults to the start date day of the month.'
		);
		$this->assertSame( 'FREQ=YEARLY', $this->rule( array( 'rrule' => 'FREQ=YEARLY' ) )->rrule() );
		$this->assertNull( $this->rule( array( 'rrule' => null ) )->rrule(), 'No pattern is one date.' );
		$this->assertSame( '', $this->rule( array( 'change_id' => 5 ) )->change_id );
		$this->assertSame(
			'+05:30',
			$this->rule( array( 'timezone' => 'UTC+5.5' ) )->timezone->getName(),
			'The timezone is normalized.'
		);
	}

	/**
	 * Rows that aren't valid rules are refused.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::parse_date
	 * @covers ::parse_times
	 * @covers ::can_repeat
	 * @covers ::next_pattern_date
	 * @covers ::parse_row
	 * @covers ::is_valid_length
	 *
	 * @return void
	 */
	public function test_from_meta_refuses_invalid_rows(): void {
		$cases = array(
			'not an array'          => 'nope',
			'no start'              => $this->row( array( 'starts_on' => null ) ),
			'start not a date'      => $this->row( array( 'starts_on' => '12/11/2026' ) ),
			'start overflows'       => $this->row( array( 'starts_on' => '2026-02-31' ) ),
			'end not a date'        => $this->row( array( 'ends_on' => 'soon' ) ),
			'end before start'      => $this->row( array( 'ends_on' => '2026-12-10' ) ),
			'bad timezone'          => $this->row( array( 'timezone' => 'Mars/Olympus' ) ),
			'timezone not a string' => $this->row( array( 'timezone' => array() ) ),
			'bad pattern'           => $this->row( array( 'rrule' => 'FREQ=HOURLY' ) ),
			'times not an array'    => $this->row( array( 'times' => '20:00' ) ),
			'bad time'              => $this->row( array( 'times' => array( '25:00' ) ) ),
			'time not a string'     => $this->row( array( 'times' => array( 2000 ) ) ),
			'no times, not all day' => $this->row( array( 'times' => array() ) ),
			'negative duration'     => $this->row( array( 'duration' => -5 ) ),
			'no duration'           => $this->row( array( 'duration' => null ) ),
			'all day, part days'    => $this->row(
				array(
					'is_all_day' => true,
					'duration'   => 1500,
				)
			),
			'all day, under a day'  => $this->row(
				array(
					'is_all_day' => true,
					'duration'   => 60,
				)
			),
			'lasts over a year'     => $this->row( array( 'duration' => Rule::MAX_DURATION + 1 ) ),
			'pattern never repeats' => $this->row(
				array(
					'starts_on' => '2026-02-10',
					'rrule'     => 'FREQ=MONTHLY;INTERVAL=12;BYMONTHDAY=30',
				)
			),
		);

		foreach ( $cases as $label => $row ) {
			$this->assertNull( Rule::from_meta( $row ), sprintf( 'Expected "%s" to be refused.', $label ) );
		}
	}

	/**
	 * Only the supported RRULE subset parses.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Rrule::parse
	 * @covers \GatherPress\Core\Event\Rrule::by_parts
	 *
	 * @return void
	 */
	public function test_rrule_subset(): void {
		$valid = array(
			''                           => null,
			'FREQ=DAILY'                 => 'FREQ=DAILY',
			'FREQ=DAILY;INTERVAL=3'      => 'FREQ=DAILY;INTERVAL=3',
			'FREQ=WEEKLY;BYDAY=TU,TH'    => 'FREQ=WEEKLY;BYDAY=TU,TH',
			'FREQ=MONTHLY;BYDAY=-1TU'    => 'FREQ=MONTHLY;BYDAY=-1TU',
			'FREQ=MONTHLY;BYMONTHDAY=31' => 'FREQ=MONTHLY;BYMONTHDAY=31',
			'FREQ=YEARLY;INTERVAL=1'     => 'FREQ=YEARLY',
			'FREQ=WEEKLY;WKST=SU'        => 'FREQ=WEEKLY;BYDAY=FR;WKST=SU',
			'FREQ=WEEKLY;WKST=MO'        => 'FREQ=WEEKLY;BYDAY=FR',
			'FREQ=DAILY;WKST=SU'         => 'FREQ=DAILY',
		);

		foreach ( $valid as $rrule => $canonical ) {
			$this->assertSame( $canonical, $this->rule( array( 'rrule' => $rrule ) )->rrule(), $rrule );
		}

		$invalid = array(
			array( 'not a string' ),
			'FREQ=DAILY;FREQ=WEEKLY',
			'FREQ=DAILY;COUNT=5',
			'FREQ=DAILY;UNTIL=20270101T000000Z',
			'INTERVAL=2',
			'FREQ=WEEKLY;INTERVAL=x',
			'FREQ=WEEKLY;INTERVAL=0',
			'FREQ=YEARLY;INTERVAL=1001',
			'FREQ=YEARLY;INTERVAL=99999999999999999999',
			'FREQ=WEEKLY;BYDAY=XX',
			'FREQ=WEEKLY;BYDAY=MO,MO',
			'FREQ=WEEKLY;BYMONTHDAY=3',
			'FREQ=MONTHLY;BYDAY=5FR',
			'FREQ=MONTHLY;BYDAY=FR',
			'FREQ=MONTHLY;BYMONTHDAY=0',
			'FREQ=MONTHLY;BYMONTHDAY=32',
			'FREQ=MONTHLY;BYMONTHDAY=x',
			'FREQ=MONTHLY;BYDAY=1FR;BYMONTHDAY=3',
			'FREQ=DAILY;BYDAY=MO',
			'FREQ=YEARLY;BYMONTHDAY=3',
			'FREQ=WEEKLY;WKST=XX',
			'FREQ=WEEKLY;WKST=SU;WKST=MO',
		);

		foreach ( $invalid as $rrule ) {
			$this->assertNull(
				Rule::from_meta( $this->row( array( 'rrule' => $rrule ) ) ),
				sprintf( 'Expected "%s" to be refused.', is_string( $rrule ) ? $rrule : gettype( $rrule ) )
			);
		}
	}

	/**
	 * The week start decides which dates share a week when a weekly rule skips weeks.
	 *
	 * @since TBD
	 *
	 * @covers ::week_of
	 * @covers ::period_of
	 * @covers ::dates_in_period
	 * @covers ::previous_pattern_date
	 * @covers ::rrule
	 *
	 * @return void
	 */
	public function test_week_start(): void {
		$monday = $this->rule(
			array(
				'starts_on' => '2026-11-29',
				'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,MO',
			)
		);
		$sunday = $this->rule(
			array(
				'starts_on' => '2026-11-29',
				'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,MO;WKST=SU',
			)
		);

		$this->assertSame( 'MO', $monday->week_start );
		$this->assertSame( 'SU', $sunday->week_start );
		$this->assertSame( 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,SU', $monday->rrule() );
		$this->assertSame( 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,SU;WKST=SU', $sunday->rrule() );
		$this->assertSame(
			array( '20261129T200000', '20261207T200000', '20261213T200000', '20261221T200000' ),
			$this->keys( $monday, '2026-11-29', '2026-12-23' )
		);
		$this->assertSame(
			array( '20261129T200000', '20261130T200000', '20261213T200000', '20261214T200000' ),
			$this->keys( $sunday, '2026-11-29', '2026-12-23' )
		);
		$this->assertSame( '2026-12-14', $sunday->previous_date( $this->utc( '2026-12-20' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2026-12-13', $monday->previous_date( $this->utc( '2026-12-20' ) )->format( 'Y-m-d' ) );

		$one_day = fn( string $week_start ): array => $this->keys(
			$this->rule(
				array(
					'starts_on' => '2026-11-29',
					'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO;WKST=' . $week_start,
				)
			),
			'2026-11-29',
			'2026-12-09'
		);

		$this->assertSame( array( '20261129T200000', '20261207T200000' ), $one_day( 'MO' ), 'One weekday.' );
		$this->assertSame( array( '20261129T200000', '20261130T200000' ), $one_day( 'SU' ), 'One weekday.' );
	}

	/**
	 * Each frequency expands to the right dates, with the start date always counted.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::occurrences_on
	 * @covers ::dates_from
	 * @covers ::next_date
	 * @covers ::next_pattern_date
	 * @covers ::period_of
	 * @covers ::period_limit
	 * @covers ::dates_in_period
	 * @covers ::ordinal_weekday_in
	 * @covers ::local_date
	 * @covers ::utc_date
	 * @covers ::week_of
	 * @covers ::weekday
	 * @covers ::span_days
	 *
	 * @return void
	 */
	public function test_occurrences_per_frequency(): void {
		$this->assertSame(
			array( '20261211T200000', '20270108T200000', '20270212T200000', '20270312T200000' ),
			$this->keys( $this->rule(), '2026-12-01', '2027-04-01' ),
			'The second Friday of each month.'
		);
		$this->assertSame(
			array( '20261229T200000', '20270126T200000', '20270223T200000' ),
			$this->keys(
				$this->rule(
					array(
						'starts_on' => '2026-12-29',
						'rrule'     => 'FREQ=MONTHLY;BYDAY=-1TU',
					)
				),
				'2026-12-01',
				'2027-03-01'
			),
			'The last Tuesday of each month.'
		);
		$this->assertSame(
			array( '20270131T200000', '20270331T200000', '20270531T200000' ),
			$this->keys(
				$this->rule(
					array(
						'starts_on' => '2027-01-31',
						'rrule'     => 'FREQ=MONTHLY',
					)
				),
				'2027-01-01',
				'2027-07-01'
			),
			'Months without the 31st are skipped.'
		);
		$this->assertSame(
			array( '20261214T200000', '20261216T200000', '20261228T200000', '20261230T200000' ),
			$this->keys(
				$this->rule(
					array(
						'starts_on' => '2026-12-14',
						'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE',
					)
				),
				'2026-12-01',
				'2027-01-01'
			),
			'Every other week on Monday and Wednesday.'
		);
		$this->assertSame(
			array( '20261211T200000', '20261214T200000', '20261217T200000' ),
			$this->keys( $this->rule( array( 'rrule' => 'FREQ=DAILY;INTERVAL=3' ) ), '2026-12-01', '2026-12-19' ),
			'Every third day.'
		);
		$this->assertSame(
			array( '20280229T200000', '20320229T200000' ),
			$this->keys(
				$this->rule(
					array(
						'starts_on' => '2028-02-29',
						'rrule'     => 'FREQ=YEARLY',
					)
				),
				'2028-01-01',
				'2033-01-01'
			),
			'February 29th only falls in leap years.'
		);
		$this->assertSame(
			array( '20261210T200000', '20261211T200000' ),
			$this->keys(
				$this->rule(
					array(
						'starts_on' => '2026-12-10',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=FR',
						'ends_on'   => '2026-12-11',
					)
				),
				'2026-12-01',
				'2027-01-01'
			),
			'The start date counts even when the pattern would not pick it, and the end date is the last.'
		);
		$this->assertSame(
			array( '20261211T200000' ),
			$this->keys( $this->rule( array( 'rrule' => null ) ), '2026-12-01', '2027-12-01' ),
			'A rule without a pattern is one date.'
		);
	}

	/**
	 * Occurrences carry their times, duration and status, and a range keeps only overlapping ones.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_occurrence_values_and_range_edges(): void {
		$rule        = $this->rule( array( 'times' => array( '18:00', '21:00' ) ) );
		$occurrences = $rule->occurrences( $this->utc( '2026-12-11' ), $this->utc( '2026-12-13' ), 7, 'canceled' );

		$this->assertCount( 2, $occurrences );
		$this->assertSame( 7, $occurrences[0]->series_post_id );
		$this->assertSame( '2026-12-11 18:00', $occurrences[0]->start->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-11 20:00', $occurrences[0]->end->format( 'Y-m-d H:i' ) );
		$this->assertSame( 'America/New_York', $occurrences[0]->start->getTimezone()->getName() );
		$this->assertTrue( $occurrences[1]->is_canceled() );

		// The 21:00 showing runs to 23:00 New York, 04:00 UTC the next day.
		$this->assertSame(
			array( '20261211T210000' ),
			$this->keys( $rule, '2026-12-12 03:00', '2026-12-12 05:00' ),
			'An occurrence that started before the range but is still running is included.'
		);
		$this->assertSame(
			array(),
			$this->keys( $rule, '2026-12-11 12:00', '2026-12-11 23:00' ),
			'A range that ends as the first showing starts is empty.'
		);
	}

	/**
	 * All-day rules span whole local days and use a date key.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 * @covers ::span_days
	 *
	 * @return void
	 */
	public function test_all_day_occurrences(): void {
		$rule = $this->rule(
			array(
				'starts_on'  => '2026-03-28',
				'rrule'      => 'FREQ=YEARLY',
				'is_all_day' => true,
				'times'      => array( '09:00' ),
				'timezone'   => 'Europe/Berlin',
				'duration'   => 2880,
			)
		);

		$this->assertSame( array(), $rule->times, 'An all-day rule has no times.' );

		$occurrences = $rule->occurrences( $this->utc( '2026-03-01' ), $this->utc( '2026-04-01' ), 7, 'scheduled' );

		$this->assertCount( 1, $occurrences );
		$this->assertSame( '20260328', $occurrences[0]->recurrence_id );
		$this->assertTrue( $occurrences[0]->is_all_day );
		$this->assertSame( '2026-03-28 00:00:00 CET', $occurrences[0]->start->format( 'Y-m-d H:i:s T' ) );
		// Two calendar days across the spring-forward night end at 23:59:59 local.
		$this->assertSame( '2026-03-29 23:59:59 CEST', $occurrences[0]->end->format( 'Y-m-d H:i:s T' ) );
	}

	/**
	 * A time in a spring-forward gap moves after it, keyed by the shifted start, and later dates don't drift.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_daylight_saving_gap(): void {
		$rule = $this->rule(
			array(
				'starts_on' => '2026-03-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '02:30' ),
				'duration'  => 60,
			)
		);

		$starts = array_map(
			static fn( Occurrence $o ): string => $o->recurrence_id . ' ' . $o->start->format( 'H:i T' ),
			$rule->occurrences( $this->utc( '2026-03-07 12:00' ), $this->utc( '2026-03-09 12:00' ), 7, 'scheduled' )
		);

		$this->assertSame( array( '20260308T033000 03:30 EDT', '20260309T023000 02:30 EDT' ), $starts );
		$this->assertSame(
			'2026-03-08 03:30',
			$rule->find( '20260308T033000', 7, 'scheduled' )->start->format( 'Y-m-d H:i' ),
			'The shifted key finds the shifted date.'
		);
	}

	/**
	 * Find returns the occurrence a key names, or null.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find(): void {
		$rule = $this->rule( array( 'times' => array( '18:00', '20:00' ) ) );

		$this->assertSame( '20270108T200000', $rule->find( '20270108T200000', 7, 'scheduled' )->recurrence_id );
		$this->assertNull( $rule->find( '20270109T200000', 7, 'scheduled' ), 'A date the rule does not produce.' );
		$this->assertNull( $rule->find( '20270108T190000', 7, 'scheduled' ), 'A time the rule does not produce.' );
		$this->assertNull( $rule->find( 'nope', 7, 'scheduled' ), 'Not a key.' );
	}

	/**
	 * The next occurrence is the first that hasn't ended, and null once the rule is over.
	 *
	 * @since TBD
	 *
	 * @covers ::next_occurrence
	 *
	 * @return void
	 */
	public function test_next_occurrence(): void {
		$rule = $this->rule( array( 'ends_on' => '2027-02-12' ) );

		$this->assertSame(
			'20270108T200000',
			$rule->next_occurrence( $this->utc( '2026-12-20' ), 7, 'scheduled' )->recurrence_id
		);
		$this->assertSame(
			'20270108T200000',
			$rule->next_occurrence( $this->utc( '2027-01-09 02:00' ), 7, 'scheduled' )->recurrence_id,
			'A date still running has not ended.'
		);
		$this->assertNull(
			$rule->next_occurrence( $this->utc( '2027-03-01' ), 7, 'scheduled' ),
			'Every date has ended.'
		);
	}

	/**
	 * The previous occurrence is the last that ended, and null before the first.
	 *
	 * @since TBD
	 *
	 * @covers ::previous_occurrence
	 * @covers ::dates_before
	 * @covers ::previous_date
	 * @covers ::previous_pattern_date
	 *
	 * @return void
	 */
	public function test_previous_occurrence(): void {
		$rule = $this->rule( array( 'ends_on' => '2027-02-12' ) );

		$this->assertSame(
			'20270212T200000',
			$rule->previous_occurrence( $this->utc( '2027-06-01' ), 7, 'scheduled' )->recurrence_id,
			'After the end, the last date.'
		);
		$this->assertSame(
			'20261211T200000',
			$rule->previous_occurrence( $this->utc( '2027-01-08 12:00' ), 7, 'scheduled' )->recurrence_id
		);
		$this->assertNull(
			$rule->previous_occurrence( $this->utc( '2026-12-01' ), 7, 'scheduled' ),
			'Nothing has ended yet.'
		);
	}

	/**
	 * Date lookups respect the start and end dates.
	 *
	 * @since TBD
	 *
	 * @covers ::next_date
	 * @covers ::previous_date
	 * @covers ::next_pattern_date
	 * @covers ::previous_pattern_date
	 *
	 * @return void
	 */
	public function test_next_and_previous_occurrence(): void {
		$weekly = $this->rule(
			array(
				'starts_on' => '2026-12-14',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
			)
		);
		$single = $this->rule( array( 'rrule' => null ) );

		$this->assertSame( '2026-12-14', $weekly->next_date( $this->utc( '2026-12-01' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2026-12-16', $weekly->next_date( $this->utc( '2026-12-15' ) )->format( 'Y-m-d' ) );
		$this->assertNull( $single->next_date( $this->utc( '2026-12-12' ) ), 'A single date has nothing after it.' );

		$this->assertSame(
			'2026-12-14',
			$weekly->previous_date( $this->utc( '2026-12-15' ) )->format( 'Y-m-d' ),
			'Before the first pattern date, the start date.'
		);
		$this->assertSame( '2026-12-23', $weekly->previous_date( $this->utc( '2026-12-27' ) )->format( 'Y-m-d' ) );
		$this->assertNull( $weekly->previous_date( $this->utc( '2026-12-13' ) ), 'Before the start date.' );
		$this->assertSame( '2026-12-11', $single->previous_date( $this->utc( '2027-06-01' ) )->format( 'Y-m-d' ) );

		$ended = $this->rule(
			array(
				'starts_on' => '2026-12-14',
				'ends_on'   => '2026-12-20',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
			)
		);

		$this->assertSame(
			'2026-12-16',
			$ended->previous_date( $this->utc( '2027-01-01' ) )->format( 'Y-m-d' ),
			'After the end date, the last date before it.'
		);
	}

	/**
	 * Weeks start on Monday, so a mid-week start counts its own week as the first.
	 *
	 * @since TBD
	 *
	 * @covers ::period_of
	 * @covers ::dates_in_period
	 *
	 * @return void
	 */
	public function test_weeks_start_on_monday(): void {
		$rule = $this->rule(
			array(
				'starts_on' => '2026-12-16',
				'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE,SU',
			)
		);

		// Wed Dec 16 is in the week of Mon Dec 14, which ends on Sun Dec 20, so
		// Dec 20 counts. A Sunday week start would put Dec 20 in the skipped week.
		$this->assertSame(
			array( '20261216T200000', '20261220T200000', '20261228T200000', '20261230T200000', '20270103T200000' ),
			$this->keys( $rule, '2026-12-01', '2027-01-05' )
		);
	}

	/**
	 * On a fall-back day, an ambiguous time uses its first instance and a duration counts time by the clock.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_daylight_saving_fall_back(): void {
		$ambiguous = $this->rule(
			array(
				'starts_on' => '2026-11-01',
				'rrule'     => null,
				'times'     => array( '01:30' ),
				'duration'  => 30,
			)
		);
		$across    = $this->rule(
			array(
				'starts_on' => '2026-11-01',
				'rrule'     => null,
				'times'     => array( '00:30' ),
				'duration'  => 120,
			)
		);

		$first = $ambiguous->occurrences( $this->utc( '2026-10-31' ), $this->utc( '2026-11-02' ), 7, 'scheduled' )[0];
		$long  = $across->occurrences( $this->utc( '2026-10-31' ), $this->utc( '2026-11-02' ), 7, 'scheduled' )[0];

		$this->assertSame( '01:30 EDT', $first->start->format( 'H:i T' ), 'The first of the repeated hour.' );
		$this->assertSame( '02:00 EST', $first->end->format( 'H:i T' ), 'When the clock shows thirty minutes later.' );
		$this->assertSame( '02:30 EST', $long->end->format( 'H:i T' ), 'Two hours by the clock, three elapsed.' );
		$this->assertSame( 10800, $long->end->getTimestamp() - $long->start->getTimestamp() );
	}

	/**
	 * Every occurrence ends at the same local time, also when the clocks change during the first.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 * @covers \GatherPress\Core\Event\Repeat\Clock::add_minutes
	 * @covers \GatherPress\Core\Event\Repeat\Clock::minutes_between
	 *
	 * @dataProvider data_nights_the_clocks_change
	 *
	 * @param string   $starts_on The first date, a Saturday.
	 * @param string[] $ends      The expected ends.
	 *
	 * @return void
	 */
	public function test_ends_at_the_same_time_after_a_clock_change( string $starts_on, array $ends ): void {
		$sunday = $this->utc( $starts_on )->modify( '+1 day' )->format( 'Y-m-d' );
		$rule   = $this->rule(
			array(
				'starts_on' => $starts_on,
				'rrule'     => 'FREQ=WEEKLY;BYDAY=SA',
				'times'     => array( '22:00' ),
				'duration'  => Clock::minutes_between( $starts_on . ' 22:00:00', $sunday . ' 04:00:00' ),
			)
		);

		$this->assertSame( 360, $rule->duration );
		$this->assertSame(
			$ends,
			array_map(
				static fn( Occurrence $o ): string => $o->end->format( 'Y-m-d H:i T' ),
				$rule->occurrences( $this->utc( $starts_on ), $this->utc( $starts_on )->modify( '+16 days' ), 7, '' )
			)
		);
	}

	/**
	 * Data provider for the nights the clocks change in New York.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string, 1: string[]}> The first date and the ends.
	 */
	public static function data_nights_the_clocks_change(): array {
		return array(
			'spring forward' => array(
				'2027-03-13',
				array( '2027-03-14 04:00 EDT', '2027-03-21 04:00 EDT', '2027-03-28 04:00 EDT' ),
			),
			'fall back'      => array(
				'2027-11-06',
				array( '2027-11-07 04:00 EST', '2027-11-14 04:00 EST', '2027-11-21 04:00 EST' ),
			),
		);
	}

	/**
	 * An end the clocks skip is after the gap, and a start they skip keeps its length.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Clock::add_minutes
	 *
	 * @return void
	 */
	public function test_ends_around_a_gap(): void {
		$ends = array();

		foreach ( array(
			'22:30' => 240,
			'02:45' => 30,
		) as $time => $duration ) {
			$rule = $this->rule(
				array(
					'starts_on' => '22:30' === $time ? '2027-03-13' : '2027-03-14',
					'rrule'     => null,
					'times'     => array( $time ),
					'duration'  => $duration,
				)
			);

			foreach ( $rule->occurrences( $this->utc( '2027-03-13' ), $this->utc( '2027-03-15' ), 7, '' ) as $found ) {
				$ends[] = $found->start->format( 'H:i T' ) . ' - ' . $found->end->format( 'H:i T' );
			}
		}

		$this->assertSame( array( '22:30 EST - 03:30 EDT', '03:45 EDT - 04:15 EDT' ), $ends );
	}

	/**
	 * Two showtimes in a spring-forward gap land on one instant with one key.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_spring_forward_gap_collision(): void {
		$rule = $this->rule(
			array(
				'starts_on' => '2026-03-08',
				'rrule'     => null,
				'times'     => array( '02:30', '03:30' ),
				'duration'  => 60,
			)
		);

		$this->assertSame(
			array( '20260308T033000' ),
			$this->keys( $rule, '2026-03-08', '2026-03-09' ),
			'The rule reports the shared instant once.'
		);
	}

	/**
	 * One expansion stops at MAX_DATES.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::dates_from
	 *
	 * @return void
	 */
	public function test_occurrences_stop_at_max_occurrences(): void {
		$rule = $this->rule(
			array(
				'starts_on' => '2026-01-01',
				'rrule'     => 'FREQ=DAILY',
			)
		);

		$keys = $this->keys( $rule, '2026-01-01', '2030-01-01' );

		$this->assertCount( Rule::MAX_DATES, $keys );
		$this->assertSame( '20260101T200000', $keys[0], 'The earliest dates are kept.' );
		$this->assertSame( '20280926T200000', end( $keys ), 'The thousandth date, 999 days in.' );
	}

	/**
	 * Find handles all-day keys, the start date, and dates past the end.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find_edges(): void {
		$all_day = $this->rule(
			array(
				'is_all_day' => true,
				'duration'   => 1440,
			)
		);
		$weekly  = $this->rule(
			array(
				'starts_on' => '2026-12-10',
				'ends_on'   => '2026-12-31',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=FR',
			)
		);

		$this->assertSame( '20270108', $all_day->find( '20270108', 7, 'scheduled' )->recurrence_id );
		$this->assertNull( $all_day->find( '20270108T200000', 7, 'scheduled' ), 'A timed key on an all-day rule.' );
		$this->assertSame(
			'20261210T200000',
			$weekly->find( '20261210T200000', 7, 'scheduled' )->recurrence_id,
			'The start date, though the pattern would not pick a Thursday.'
		);
		$this->assertNull( $weekly->find( '20270101T200000', 7, 'scheduled' ), 'Past the end date.' );
	}

	/**
	 * A key resolves when a skipped day moved its occurrence onto the next date.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find_shifted_occurrence(): void {
		// Samoa skipped December 30, 2011, so 10:00 that day starts on December 31.
		$rule = $this->rule(
			array(
				'starts_on' => '2011-12-30',
				'rrule'     => null,
				'times'     => array( '10:00' ),
				'timezone'  => 'Pacific/Apia',
			)
		);

		$this->assertSame(
			'2011-12-31 10:00',
			$rule->find( '20111231T100000', 7, 'scheduled' )->start->format( 'Y-m-d H:i' )
		);
		$this->assertNull( $rule->find( '20111231T110000', 7, 'scheduled' ), 'Another time on the next date.' );
		$this->assertNull( $rule->find( '20111230T100000', 7, 'scheduled' ), 'The skipped date has no occurrence.' );
	}

	/**
	 * A recurrence ID whose date overflows or is past the latest year is not found, and the last day a rule has is.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_find_overflowing_keys(): void {
		$daily   = $this->rule( array( 'rrule' => 'FREQ=DAILY' ) );
		$all_day = $this->rule(
			array(
				'rrule'      => 'FREQ=DAILY',
				'is_all_day' => true,
				'duration'   => 2880,
			)
		);

		$this->assertNull( $daily->find( '99991299T200000', 7, 'scheduled' ), 'Day 99 of December.' );
		$this->assertNull( $daily->find( '99991301T200000', 7, 'scheduled' ), 'Month 13.' );
		$this->assertNull( $daily->find( '99991231T200000', 7, 'scheduled' ), 'A real date past the latest year.' );
		$this->assertNull( $daily->find( '90010101T200000', 7, 'scheduled' ), 'The day after the latest one.' );
		$this->assertSame( '90001231T200000', $daily->find( '90001231T200000', 7, 'scheduled' )->recurrence_id );
		$this->assertSame(
			'9001-01-01 23:59:59',
			$all_day->find( '90001231', 7, 'scheduled' )->end->format( 'Y-m-d H:i:s' ),
			'A two-day date that ends past the latest year.'
		);
	}

	/**
	 * A rule can't start past the latest year, and a stored end past it reads as its last day.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::parse_row
	 * @covers ::parse_date
	 *
	 * @return void
	 */
	public function test_dates_past_the_latest_year(): void {
		$this->assertNull( Rule::from_meta( $this->row( array( 'starts_on' => '9001-01-01' ) ) ) );
		$this->assertNull( Rule::from_meta( $this->row( array( 'starts_on' => '9999-06-15' ) ) ) );
		$this->assertSame(
			'9000-12-31',
			$this->rule( array( 'ends_on' => '9001-01-01' ) )->ends_on->format( 'Y-m-d' ),
			'A stored end past the latest year.'
		);
		$this->assertInstanceOf(
			Rule::class,
			Rule::from_meta(
				$this->row(
					array(
						'starts_on' => '9000-12-31',
						'ends_on'   => '9000-12-31',
					)
				)
			),
			'The last day of the latest year.'
		);
	}

	/**
	 * A stored rule that ends past the latest year, such as an imported one, keeps its dates before it.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::parse_row
	 * @covers ::next_date
	 * @covers ::to_meta
	 *
	 * @return void
	 */
	public function test_stored_end_past_the_latest_year_keeps_earlier_dates(): void {
		$utc   = new DateTimeZone( 'UTC' );
		$daily = $this->rule(
			array(
				'starts_on' => '2020-01-01',
				'ends_on'   => '9999-12-31',
				'rrule'     => 'FREQ=DAILY',
			)
		);

		$next = static fn( string $day ): ?string =>
			$daily->next_date( new DateTimeImmutable( $day, $utc ) )?->format( 'Y-m-d' );

		$this->assertSame( '2027-01-01', $next( '2027-01-01' ), 'A date before the latest year is kept.' );
		$this->assertSame( '9000-12-31', $next( '9000-12-31' ) );
		$this->assertNull( $next( '9001-01-01' ) );
		$this->assertSame( '9000-12-31', $daily->to_meta()['ends_on'], 'Written again, it ends on the last day.' );
	}

	/**
	 * A rule that starts near year 9999, stored before the limit or by an import, gives no dates and doesn't throw.
	 *
	 * PHP can't parse the date string of year 10000, which reading such a rule used to build.
	 *
	 * @since TBD
	 *
	 * @covers ::next_occurrence
	 * @covers ::previous_occurrence
	 * @covers ::starting
	 * @covers ::occurrences
	 * @covers ::find
	 * @covers ::next_date
	 * @covers ::previous_date
	 *
	 * @return void
	 */
	public function test_rule_near_year_9999_gives_no_dates(): void {
		$utc    = new DateTimeZone( 'UTC' );
		$yearly = new Rule(
			new DateTimeImmutable( '9999-06-15', $utc ),
			null,
			$this->pattern( 'YEARLY' ),
			false,
			array( '19:00' ),
			new DateTimeZone( 'America/New_York' ),
			120
		);
		$now    = new DateTimeImmutable( '2026-12-28 12:00:00', $utc );
		$from   = new DateTimeImmutable( '9999-06-01', $utc );
		$far    = $from->modify( '+5 years' );

		$this->assertSame( '10004', $far->format( 'Y' ) );
		$this->assertNull( $yearly->next_occurrence( $now, 7, 'scheduled' ) );
		$this->assertNull( $yearly->previous_occurrence( $far, 7, 'scheduled' ) );
		$this->assertSame( array(), $yearly->starting( $from, $far, 7, 'scheduled' ) );
		$this->assertSame( array(), $yearly->occurrences( $from, $far, 7, 'scheduled' ) );
		$this->assertNull( $yearly->find( '99990615T190000', 7, 'scheduled' ) );
		$this->assertNull( $yearly->next_date( $yearly->starts_on ) );
		$this->assertNull( $yearly->previous_date( $far ) );
	}

	/**
	 * A rule without an end date stops at the end of the latest year, however far a caller reads.
	 *
	 * @since TBD
	 *
	 * @covers ::next_date
	 * @covers ::previous_date
	 * @covers ::last_date
	 * @covers ::local_date
	 * @covers ::next_occurrence
	 * @covers ::previous_occurrence
	 * @covers ::starting
	 *
	 * @return void
	 */
	public function test_rule_stops_at_the_latest_year(): void {
		$utc   = new DateTimeZone( 'UTC' );
		$date  = static fn( string $day ): DateTimeImmutable => new DateTimeImmutable( $day, $utc );
		$daily = $this->rule( array( 'rrule' => 'FREQ=DAILY' ) );
		$ended = $this->rule(
			array(
				'rrule'   => 'FREQ=DAILY',
				'ends_on' => '2027-01-31',
			)
		);
		$far   = $date( '9999-06-01' )->modify( '+5 years' );
		$late  = new Rule( $daily->starts_on, $far, $this->pattern( 'DAILY' ), false, array( '20:00' ), $utc, 120 );
		$last  = static fn( Rule $rule ): string =>
			Utility::invoke_hidden_method( $rule, 'last_date' )->format( 'Y-m-d' );

		$this->assertSame( '9000-12-31', $last( $daily ), 'Without an end date.' );
		$this->assertSame( '2027-01-31', $last( $ended ), 'With one.' );
		$this->assertSame(
			'9000-12-31',
			$last( $late ),
			'With one past the latest year.'
		);
		$this->assertSame( '9000-12-31', $daily->next_date( $date( '9000-12-31' ) )->format( 'Y-m-d' ) );
		$this->assertNull( $daily->next_date( $date( '9001-01-01' ) ) );
		$this->assertSame( '9000-12-31', $daily->previous_date( $far )->format( 'Y-m-d' ) );
		$this->assertSame( '2027-01-31', $ended->previous_date( $far )->format( 'Y-m-d' ) );
		$this->assertSame(
			'10004-05-31',
			Utility::invoke_hidden_method( $daily, 'local_date', array( $far ) )->format( 'Y-m-d' ),
			'The local date of a moment past year 9999, a day earlier in New York.'
		);
		$this->assertSame(
			'90001231T200000',
			$daily->next_occurrence( $date( '9000-12-31 12:00:00' ), 7, 'scheduled' )->recurrence_id,
			'The last occurrence, with no date after it to read.'
		);
		$this->assertSame( '90001231T200000', $daily->previous_occurrence( $far, 7, 'scheduled' )->recurrence_id );
		$this->assertSame(
			array( '90001230T200000', '90001231T200000' ),
			array_column( $daily->starting( $date( '9000-12-30 12:00:00' ), $far, 7, 'scheduled' ), 'recurrence_id' )
		);
	}

	/**
	 * Ranges wholly before the start or after the end are empty.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 *
	 * @return void
	 */
	public function test_ranges_outside_the_rule(): void {
		$rule = $this->rule( array( 'ends_on' => '2027-02-12' ) );

		$this->assertSame( array(), $this->keys( $rule, '2026-01-01', '2026-12-01' ) );
		$this->assertSame( array(), $this->keys( $rule, '2027-03-01', '2028-01-01' ) );
	}

	/**
	 * Stored values read the way REST reads them, and a bad date or duration makes the row invalid without throwing.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::parse_row
	 * @covers ::parse_date
	 *
	 * @return void
	 */
	public function test_stored_value_types(): void {
		$timed = $this->rule(
			array(
				'is_all_day' => 'false',
				'duration'   => 1440,
			)
		);

		$this->assertFalse( $timed->is_all_day, "The string 'false' is false, as REST reads it." );
		$this->assertSame( array( '20:00' ), $timed->times );
		$this->assertTrue(
			$this->rule(
				array(
					'is_all_day' => '1',
					'times'      => array(),
					'duration'   => '1440',
				)
			)->is_all_day
		);
		$this->assertSame( 120, $this->rule( array( 'duration' => '120' ) )->duration, 'A digit string counts.' );

		foreach ( array( '-0.5', 1.5, '12 minutes', null ) as $duration ) {
			$this->assertNull( Rule::from_meta( $this->row( array( 'duration' => $duration ) ) ), 'Not an integer.' );
		}

		$this->assertNull( Rule::from_meta( $this->row( array( 'starts_on' => '2026-13-01' ) ) ), 'Month 13.' );
		$this->assertNull( Rule::from_meta( $this->row( array( 'ends_on' => '2027-00-10' ) ) ), 'Month 0 is refused.' );
	}

	/**
	 * A rule whose next match is many intervals away within the Gregorian cycle is still found.
	 *
	 * @since TBD
	 *
	 * @covers ::period_limit
	 * @covers ::gcd
	 * @covers ::can_repeat
	 *
	 * @return void
	 */
	public function test_search_covers_the_cycle(): void {
		// Every 301 years from a leap day: 1705, 2006 and 2307 have no Feb 29; 2608 does.
		$rule = $this->rule(
			array(
				'starts_on' => '1404-02-29',
				'rrule'     => 'FREQ=YEARLY;INTERVAL=301',
			)
		);

		$this->assertSame( '2608-02-29', $rule->next_date( $this->utc( '1404-03-01' ) )->format( 'Y-m-d' ) );
		$this->assertSame( 401, Utility::invoke_hidden_method( $rule, 'period_limit' ), 'A full cycle of 400 years.' );
		$this->assertSame(
			3,
			Utility::invoke_hidden_method(
				$this->rule( array( 'rrule' => 'FREQ=YEARLY;INTERVAL=200' ) ),
				'period_limit'
			),
			'An interval sharing factors with the cycle repeats sooner.'
		);
		$this->assertSame( 4, Utility::invoke_hidden_method( $rule, 'gcd', array( 12, 8 ) ) );
	}

	/**
	 * A timed occurrence still running across a spring-forward change is found.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::next_occurrence
	 * @covers ::lookback_days
	 *
	 * @return void
	 */
	public function test_running_occurrence_across_spring_forward(): void {
		// From 23:30 EST on Mar 7 to 23:30 EDT on Mar 8, 03:30 on Mar 9 in UTC.
		$rule = $this->rule(
			array(
				'starts_on' => '2026-03-07',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '23:30' ),
				'duration'  => 1440,
			)
		);
		$now  = $this->utc( '2026-03-09 03:15' );

		$this->assertSame( '20260307T233000', $rule->next_occurrence( $now, 7, 'scheduled' )->recurrence_id );
		$this->assertSame( '20260307T233000', $this->keys( $rule, '2026-03-09 03:15', '2026-03-09 03:20' )[0] );
	}

	/**
	 * A day's occurrences come in start order even when a gap moves an earlier time past a later one.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_gap_day_order(): void {
		// 02:45 doesn't exist on Mar 8 and starts at 03:45, after 03:15.
		$rule = $this->rule(
			array(
				'starts_on' => '2026-03-08',
				'rrule'     => null,
				'times'     => array( '02:45', '03:15' ),
				'duration'  => 30,
			)
		);

		$this->assertSame(
			array( '20260308T031500', '20260308T034500' ),
			$this->keys( $rule, '2026-03-08', '2026-03-09' )
		);
	}

	/**
	 * A limit stops the expansion at the earliest occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 *
	 * @return void
	 */
	public function test_occurrences_limit(): void {
		$rule = $this->rule(
			array(
				'rrule' => 'FREQ=DAILY',
				'times' => array( '09:00', '20:00' ),
			)
		);
		$keys = array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$rule->occurrences( $this->utc( '2026-12-01' ), $this->utc( '2027-12-01' ), 7, 'scheduled', 3 )
		);

		$this->assertSame( array( '20261211T090000', '20261211T200000', '20261212T090000' ), $keys );
	}

	/**
	 * A gap-day collision counts once toward the limit, so the limit still returns that many dates.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::occurrences_on
	 *
	 * @return void
	 */
	public function test_occurrences_limit_counts_a_collision_once(): void {
		// On Mar 8, 02:30 doesn't exist and starts at 03:30, the same instant as 03:30.
		$rule = $this->rule(
			array(
				'starts_on' => '2026-03-07',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '02:30', '03:30', '04:00' ),
				'duration'  => 15,
			)
		);
		$keys = array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$rule->occurrences( $this->utc( '2026-03-07' ), $this->utc( '2026-04-07' ), 7, 'scheduled', 5 )
		);

		$this->assertSame(
			array( '20260307T023000', '20260307T033000', '20260307T040000', '20260308T033000', '20260308T040000' ),
			$keys
		);
	}

	/**
	 * A day a timezone skipped counts once, though its date lands on the next one.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 *
	 * @return void
	 */
	public function test_skipped_day_counts_once(): void {
		// Samoa skipped 2011-12-30, so that day's 10:00 is built as 10:00 on 2011-12-31.
		$rule = $this->rule(
			array(
				'starts_on' => '2011-12-29',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '10:00' ),
				'timezone'  => 'Pacific/Apia',
				'duration'  => 60,
			)
		);
		$keys = array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$rule->occurrences( $this->utc( '2011-12-28' ), $this->utc( '2012-01-05' ), 7, 'scheduled', 3 )
		);

		$this->assertSame( array( '20111229T100000', '20111231T100000', '20120101T100000' ), $keys );
	}

	/**
	 * Reading by start leaves out an occurrence that started earlier and still runs; reading by overlap keeps it.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::starting
	 * @covers ::collect
	 *
	 * @return void
	 */
	public function test_starting(): void {
		// The second Friday of December 2026, 20:00 New York, lasting three days.
		$rule = $this->rule( array( 'duration' => 3 * 1440 ) );
		$from = $this->utc( '2026-12-13' );
		$to   = $this->utc( '2027-02-01' );
		$keys = static fn( array $occurrences ): array => array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$occurrences
		);

		$this->assertSame(
			array( '20261211T200000', '20270108T200000' ),
			$keys( $rule->occurrences( $from, $to, 7, 'scheduled' ) )
		);
		$this->assertSame( array( '20270108T200000' ), $keys( $rule->starting( $from, $to, 7, 'scheduled' ) ) );
		$this->assertSame(
			array( '20270108T200000' ),
			$keys( Utility::invoke_hidden_method( $rule, 'collect', array( $from, $to, 7, 'scheduled', 5, false ) ) )
		);
		$this->assertSame(
			array( '20261211T200000' ),
			$keys( Utility::invoke_hidden_method( $rule, 'collect', array( $from, $to, 7, 'scheduled', 1, true ) ) ),
			'The limit keeps the earliest.'
		);
	}

	/**
	 * A rule accepts at most 24 times of day, a limit the filter can change.
	 *
	 * @since TBD
	 *
	 * @covers ::from_meta
	 * @covers ::parse_row
	 * @covers ::parse_times
	 * @covers ::max_times
	 *
	 * @return void
	 */
	public function test_max_times(): void {
		$hours = array_map( static fn( int $hour ): string => sprintf( '%02d:00', $hour ), range( 0, 23 ) );
		$more  = array_merge( $hours, array( '12:30' ) );

		$this->assertSame( $hours, $this->rule( array( 'times' => $hours ) )->times );
		$this->assertNull( Rule::from_meta( $this->row( array( 'times' => $more ) ) ) );
		$this->assertSame(
			array( '20:00' ),
			$this->rule( array( 'times' => array( '20:00', '20:00' ) ) )->times,
			'Duplicate times count once.'
		);

		add_filter( 'gatherpress_event_rule_max_times', static fn(): int => 48 );

		$this->assertCount( 25, $this->rule( array( 'times' => $more ) )->times );

		add_filter( 'gatherpress_event_rule_max_times', static fn(): int => 1 );

		$this->assertNull( Rule::from_meta( $this->row( array( 'times' => array( '09:00', '20:00' ) ) ) ) );
	}

	/**
	 * Lookback dates that add nothing don't count toward the most dates a range returns.
	 *
	 * @since TBD
	 *
	 * @covers ::collect
	 * @covers ::dates_from
	 *
	 * @return void
	 */
	public function test_lookback_occurrences_do_not_count(): void {
		$rule = $this->rule(
			array(
				'starts_on' => '2025-12-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '12:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			)
		);

		// 1,000 days from January 1, 2026, each with one noon.
		$keys = $this->keys( $rule, '2026-01-01', '2028-09-27' );

		$this->assertCount( Rule::MAX_DATES, $keys );
		$this->assertSame( '20280926T120000', end( $keys ) );
	}

	/**
	 * A showtime a skipped hour moves onto the next date still sorts after that date's earlier ones.
	 *
	 * @since TBD
	 *
	 * @covers ::collect
	 * @covers ::starting
	 * @covers ::next_occurrence
	 * @covers ::previous_occurrence
	 * @covers ::pick
	 *
	 * @return void
	 */
	public function test_skipped_hour_across_midnight(): void {
		// Dhaka moved its clocks from 23:00 to 00:00 on June 19, 2009, so 23:45 starts at 00:45 on June 20.
		$rule = $this->rule(
			array(
				'starts_on' => '2009-06-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '00:15', '23:45' ),
				'timezone'  => 'Asia/Dhaka',
				'duration'  => 10,
			)
		);
		$zone = new DateTimeZone( 'Asia/Dhaka' );
		$at   = static fn( string $moment ): DateTimeImmutable => new DateTimeImmutable( $moment, $zone );

		$this->assertSame(
			array( '20090620T001500' ),
			array_map(
				static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
				$rule->occurrences( $at( '2009-06-20 00:00' ), $at( '2009-06-20 01:00' ), 7, 'scheduled', 1 )
			),
			'The limit keeps the earliest.'
		);
		$this->assertSame(
			array( '20090620T001500', '20090620T004500' ),
			array_map(
				static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
				$rule->starting( $at( '2009-06-20 00:00' ), $at( '2009-06-20 01:00' ), 7, 'scheduled' )
			),
			'By start, the one moved from the date before is included.'
		);
		$this->assertSame(
			'20090620T001500',
			$rule->next_occurrence( $at( '2009-06-20 00:00' ), 7, 'scheduled' )->recurrence_id
		);
		$this->assertSame(
			'20090620T004500',
			$rule->previous_occurrence( $at( '2009-06-20 01:00' ), 7, 'scheduled' )->recurrence_id
		);
	}

	/**
	 * A date that only repeats an occurrence doesn't count toward the most dates a range returns.
	 *
	 * @since TBD
	 *
	 * @covers ::collect
	 *
	 * @return void
	 */
	public function test_repeated_occurrence_does_not_count(): void {
		// Samoa skipped December 30, 2011, so that date and the next both give December 31 at 10:00.
		$rule = $this->rule(
			array(
				'starts_on' => '2011-06-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '10:00' ),
				'timezone'  => 'Pacific/Apia',
				'duration'  => 60,
			)
		);
		$keys = $this->keys( $rule, '2011-05-31', '2015-01-01' );

		$this->assertCount( Rule::MAX_DATES, $keys );
		$this->assertSame( $keys, array_values( array_unique( $keys ) ) );
	}

	/**
	 * At the most dates a range returns, a showtime moved past midnight doesn't skip the next date's earlier one.
	 *
	 * @since TBD
	 *
	 * @covers ::collect
	 * @covers ::cut
	 *
	 * @return void
	 */
	public function test_skipped_hour_at_the_date_cap(): void {
		// June 19, 2009 is the 1,000th date, and Dhaka skipped its 23:00 hour that night.
		$rule = $this->rule(
			array(
				'starts_on' => '2006-09-24',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '00:15', '23:45' ),
				'timezone'  => 'Asia/Dhaka',
				'duration'  => 10,
			)
		);
		$keys = $this->keys( $rule, '2006-09-23', '2009-07-01' );

		$this->assertSame( array( '20090620T001500', '20090620T004500' ), array_slice( $keys, -2 ) );
		$this->assertCount( 2 * Rule::MAX_DATES + 1, $keys, 'The next date adds only what starts by the cut.' );
		$this->assertSame(
			array(),
			$rule->occurrences( $this->utc( '2009-06-01' ), $this->utc( '2009-07-01' ), 7, 'scheduled', 0 ),
			'A limit of zero returns nothing.'
		);
	}

	/**
	 * The cut keeps what starts by the latest of the first occurrences, wherever it sits in the list.
	 *
	 * @since TBD
	 *
	 * @covers ::cut
	 *
	 * @return void
	 */
	public function test_cut(): void {
		$zone = new DateTimeZone( 'UTC' );
		$at   = static fn( string $time ): Occurrence => new Occurrence(
			7,
			'20260101T' . str_replace( ':', '', $time ) . '00',
			new DateTimeImmutable( '2026-01-01 ' . $time, $zone ),
			new DateTimeImmutable( '2026-01-01 ' . $time, $zone )
		);
		$keys = static fn( array $occurrences ): array => array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$occurrences
		);
		$list = array( $at( '01:00' ), $at( '05:00' ), $at( '03:00' ), $at( '04:00' ), $at( '06:00' ) );

		$this->assertSame(
			array( '20260101T010000', '20260101T050000', '20260101T030000', '20260101T040000' ),
			$keys( Utility::invoke_hidden_method( $this->rule(), 'cut', array( $list, 3 ) ) )
		);
		$this->assertSame(
			array( '20260101T010000' ),
			$keys( Utility::invoke_hidden_method( $this->rule(), 'cut', array( $list, 1 ) ) )
		);
	}
}
