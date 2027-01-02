<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Repeating_Vevents and Rule_Vevent.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\External;
use GatherPress\Core\Calendar\External\Repeating_Vevents;
use GatherPress\Core\Calendar\External\Rule_Vevent;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Event\Occurrence\Move_Fixture;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Repeating_Vevents.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Repeating_Vevents
 */
class Test_Repeating_Vevents extends Base {

	use Move_Fixture;

	/**
	 * Leave no occurrence shown for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * A published event with rules that start in January 2030, in New York.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> ...$rows Each rule, as changes to Mondays from 7:00 pm to 8:30 pm.
	 *
	 * @return int The post ID.
	 */
	private function series( array ...$rows ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Weekly Huddle',
			)
		);

		$this->assertTrue(
			( new Event( $post_id ) )->rules()->replace(
				array_map(
					static fn( array $row ): array => array_merge(
						array(
							'starts_on' => '2030-01-07',
							'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
							'times'     => array( '19:00' ),
							'timezone'  => 'America/New_York',
							'duration'  => 90,
						),
						$row
					),
					$rows ? $rows : array( array() )
				)
			)
		);

		return $post_id;
	}

	/**
	 * The lines of each `VEVENT` block with the given properties, in order.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event post ID.
	 * @param string[] $names   The names of the properties.
	 *
	 * @return array<int, string[]> The lines of each block.
	 */
	private function vevents( int $post_id, array $names ): array {
		$ical   = str_replace( "\r\n ", '', ( new External( $post_id ) )->get_ical_event_string() );
		$blocks = explode( "\r\nEND:VEVENT", $ical );

		$this->assertSame( '', array_pop( $blocks ) );

		return array_map(
			static fn( string $block ): array => array_values(
				array_filter(
					explode( "\r\n", $block ),
					static fn( string $line ): bool => in_array( strtok( $line, ':;' ), $names, true )
				)
			),
			$blocks
		);
	}

	/**
	 * The lines about dates of each `VEVENT` block.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, string[]> The lines of each block.
	 */
	private function dates( int $post_id ): array {
		return $this->vevents( $post_id, array( 'DTSTART', 'DTEND', 'RRULE', 'EXDATE', 'RECURRENCE-ID', 'UID' ) );
	}

	/**
	 * Show an occurrence for the rest of the test.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return void
	 */
	private function show( int $post_id, string $recurrence_id ): void {
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		$this->assertInstanceOf( Occurrence::class, $occurrence );
		Current_Occurrence::get_instance()->set( $post_id, Current_Occurrence::from_occurrence( $occurrence ) );
	}

	/**
	 * Give an occurrence a status of its own.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param string $status        The status.
	 *
	 * @return void
	 */
	private function set_status( int $post_id, string $recurrence_id, string $status ): void {
		Occurrence_Status::set(
			get_post( Occurrence_Overrides::get_instance()->save( $post_id, $recurrence_id ) ),
			$status
		);
	}

	/**
	 * A rule is one repeating entry in local time, with the `UID` an event that doesn't repeat has.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::exists
	 * @covers ::get_vevents
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::all
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::__construct
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::date_lines
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::until
	 * @covers \GatherPress\Core\Calendar\External\External::get_ical_event_string
	 * @covers \GatherPress\Core\Calendar\External\External::get_vevent
	 *
	 * @return void
	 */
	public function test_one_rule(): void {
		$series = $this->series();

		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=America/New_York:20300107T190000',
					'DTEND;TZID=America/New_York:20300107T203000',
					'RRULE:FREQ=WEEKLY;BYDAY=MO',
					'UID:gatherpress_' . $series,
				),
			),
			$this->dates( $series )
		);
		$this->assertSame(
			array( array( 'URL:' . get_permalink( $series ), 'SUMMARY:Weekly Huddle' ) ),
			$this->vevents( $series, array( 'URL', 'SUMMARY' ) )
		);

		$ended = $this->series( array( 'ends_on' => '2030-03-18' ) );

		$this->assertContains(
			'RRULE:FREQ=WEEKLY;BYDAY=MO;UNTIL=20300319T035959Z',
			$this->dates( $ended )[0],
			'The end of the last day, in summer time by then.'
		);
	}

	/**
	 * An all-day rule has dates without a time zone, and ends on the day after its last.
	 *
	 * @since TBD
	 *
	 * @covers ::get_vevents
	 * @covers ::get_occurrence_vevent
	 * @covers ::shown_date_lines
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::date_lines
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::until
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::value
	 *
	 * @return void
	 */
	public function test_all_day_rule(): void {
		$series = $this->series(
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 2 * DAY_IN_SECONDS / MINUTE_IN_SECONDS,
				'ends_on'    => '2030-02-04',
			)
		);
		$uid    = 'UID:gatherpress_' . $series;

		$this->set_status( $series, '20300114', Status::STATUS_CANCELED );

		$this->assertSame(
			array(
				array(
					'DTSTART;VALUE=DATE:20300107',
					'DTEND;VALUE=DATE:20300109',
					'RRULE:FREQ=WEEKLY;BYDAY=MO;UNTIL=20300204',
					'EXDATE;VALUE=DATE:20300114',
					$uid,
				),
			),
			$this->dates( $series )
		);

		$this->show( $series, '20300121' );

		$this->assertSame(
			array(
				array(
					'DTSTART;VALUE=DATE:20300121',
					'DTEND;VALUE=DATE:20300123',
					'RECURRENCE-ID;VALUE=DATE:20300121',
					$uid,
				),
			),
			$this->dates( $series )
		);
	}

	/**
	 * Each time of day is an entry, and a start date the pattern doesn't have is one of its own.
	 *
	 * @since TBD
	 *
	 * @covers ::get_vevents
	 * @covers ::get_own_vevent
	 * @covers ::get_occurrence_vevent
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::all
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::parts_of
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::first_id
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::has_date
	 *
	 * @return void
	 */
	public function test_times_of_day_and_start_off_the_pattern(): void {
		$series = $this->series(
			array(
				'starts_on' => '2030-01-02',
				'times'     => array( '16:00', '18:30' ),
			)
		);
		$uid    = 'UID:gatherpress_' . $series;

		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=America/New_York:20300102T160000',
					'DTEND;TZID=America/New_York:20300102T173000',
					$uid,
				),
				array(
					'DTSTART;TZID=America/New_York:20300102T183000',
					'DTEND;TZID=America/New_York:20300102T200000',
					$uid . '_20300102T183000',
				),
				array(
					'DTSTART;TZID=America/New_York:20300107T160000',
					'DTEND;TZID=America/New_York:20300107T173000',
					'RRULE:FREQ=WEEKLY;BYDAY=MO',
					$uid . '_20300107T160000',
				),
				array(
					'DTSTART;TZID=America/New_York:20300107T183000',
					'DTEND;TZID=America/New_York:20300107T200000',
					'RRULE:FREQ=WEEKLY;BYDAY=MO',
					$uid . '_20300107T183000',
				),
			),
			$this->dates( $series )
		);

		// The rule ends before its pattern's first date.
		$single = $this->series(
			array(
				'starts_on' => '2030-01-02',
				'ends_on'   => '2030-01-05',
			)
		);

		$this->assertCount( 1, $this->dates( $single ) );
	}

	/**
	 * Entries that start at the same time still have a `UID` each.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::all
	 *
	 * @return void
	 */
	public function test_uid_of_rules_that_start_together(): void {
		$series = $this->series( array(), array( 'rrule' => 'FREQ=DAILY' ), array( 'rrule' => 'FREQ=MONTHLY' ) );
		$uid    = 'gatherpress_' . $series;

		$this->assertSame(
			array( $uid, $uid . '_20300107T190000', $uid . '_20300107T190000_2' ),
			wp_list_pluck( Rule_Vevent::all( new Event( $series ) ), 'uid' )
		);
		$this->assertSame( array(), Rule_Vevent::all( new Event( 0 ) ) );
	}

	/**
	 * An occurrence canceled on its own is left out, and other changed ones follow their series.
	 *
	 * @since TBD
	 *
	 * @covers ::get_vevents
	 * @covers ::changes
	 * @covers ::get_own_vevent
	 * @covers ::shown_date_lines
	 *
	 * @return void
	 */
	public function test_changed_occurrences(): void {
		$series    = $this->series();
		$uid       = 'UID:gatherpress_' . $series;
		$overrides = Occurrence_Overrides::get_instance();

		foreach ( array( '20300121T190000', '20300114T190000' ) as $canceled ) {
			$this->set_status( $series, $canceled, Status::STATUS_CANCELED );
		}

		wp_update_post(
			array(
				'ID'         => $overrides->save( $series, '20300128T190000' ),
				'post_title' => 'Huddle with Nilo',
			)
		);
		$this->move( $series, '20300204T190000', '2030-02-05 18:00:00', '2030-02-05 20:00:00' );

		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=America/New_York:20300107T190000',
					'DTEND;TZID=America/New_York:20300107T203000',
					'RRULE:FREQ=WEEKLY;BYDAY=MO',
					'EXDATE;TZID=America/New_York:20300114T190000,20300121T190000',
					$uid,
				),
				array(
					'DTSTART;TZID=America/New_York:20300128T190000',
					'DTEND;TZID=America/New_York:20300128T203000',
					'RECURRENCE-ID;TZID=America/New_York:20300128T190000',
					$uid,
				),
				array(
					'DTSTART;TZID=America/New_York:20300205T180000',
					'DTEND;TZID=America/New_York:20300205T200000',
					'RECURRENCE-ID;TZID=America/New_York:20300204T190000',
					$uid,
				),
			),
			$this->dates( $series )
		);
		$this->assertSame(
			array( 'SUMMARY:Weekly Huddle', 'SUMMARY:Huddle with Nilo', 'SUMMARY:Weekly Huddle' ),
			array_merge( ...$this->vevents( $series, array( 'SUMMARY' ) ) )
		);
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ), 'None stays shown.' );
	}

	/**
	 * In a canceled series, the occurrence that is still on has an entry that says so.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_canceled_series(): void {
		$series = $this->series();

		( new Status( $series ) )->set( Status::STATUS_CANCELED );
		$this->set_status( $series, '20300114T190000', Status::STATUS_SCHEDULED );

		$this->assertSame(
			array( array( 'STATUS:CANCELLED' ), array( 'STATUS:CONFIRMED' ) ),
			$this->vevents( $series, array( 'STATUS' ) )
		);
	}

	/**
	 * A changed occurrence two rules make is in the feed once, and one date canceled stays, as canceled.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_changed_occurrence_of_two_rules(): void {
		$series = $this->series(
			array( 'rrule' => null ),
			array(
				'starts_on' => '2030-01-14',
				'ends_on'   => '2030-01-28',
			),
			array( 'rrule' => 'FREQ=DAILY' )
		);

		$this->set_status( $series, '20300107T190000', Status::STATUS_CANCELED );
		Occurrence_Overrides::get_instance()->save( $series, '20300121T190000' );

		// The single date and the daily rule start together, and the daily one makes the weekly one's dates too.
		$changes = Utility::invoke_hidden_method( new Repeating_Vevents( new External( $series ) ), 'changes' );

		$this->assertSame(
			array(
				array(
					1 => array( '20300107T190000' ),
					2 => array( '20300121T190000', '20300114T190000', '20300128T190000' ),
				),
				array( 1 => array( '20300121T190000' ) ),
			),
			$changes
		);
		$this->assertSame(
			array( 'STATUS:CANCELLED', 'STATUS:CONFIRMED', 'STATUS:CONFIRMED', 'STATUS:CONFIRMED' ),
			array_merge( ...$this->vevents( $series, array( 'STATUS' ) ) )
		);
	}

	/**
	 * An occurrence that two rules make is in the first one's entry, and the other leaves it out.
	 *
	 * @since TBD
	 *
	 * @covers ::get_vevents
	 * @covers ::changes
	 * @covers ::shared
	 * @covers ::ids_in_both
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::look_ahead
	 *
	 * @return void
	 */
	public function test_occurrence_of_two_rules(): void {
		// Every Tuesday, and the first of each month. In 2030, only January and October start on one.
		$tuesdays = array(
			'starts_on' => '2030-01-01',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=TU',
		);
		$monthly  = array(
			'starts_on' => '2030-01-01',
			'rrule'     => 'FREQ=MONTHLY;BYMONTHDAY=1',
		);
		$names    = array( 'RRULE', 'EXDATE', 'RECURRENCE-ID' );

		$this->assertSame(
			array(
				array( 'RRULE:FREQ=WEEKLY;BYDAY=TU' ),
				array(
					'RRULE:FREQ=MONTHLY;BYMONTHDAY=1',
					'EXDATE;TZID=America/New_York:20300101T190000,20301001T190000',
				),
			),
			$this->vevents( $this->series( $tuesdays, $monthly ), $names )
		);

		// A canceled one is left out of both, and a changed one belongs to the first. Neither is left out twice.
		$ends   = array( 'ends_on' => '2030-01-28' );
		$series = $this->series( $ends, array( 'rrule' => 'FREQ=DAILY' ) + $ends );

		$this->set_status( $series, '20300114T190000', Status::STATUS_CANCELED );
		Occurrence_Overrides::get_instance()->save( $series, '20300121T190000' );

		$this->assertSame(
			array(
				array(
					'RRULE:FREQ=WEEKLY;BYDAY=MO;UNTIL=20300129T045959Z',
					'EXDATE;TZID=America/New_York:20300114T190000',
				),
				array( 'RECURRENCE-ID;TZID=America/New_York:20300121T190000' ),
				array(
					'RRULE:FREQ=DAILY;UNTIL=20300129T045959Z',
					'EXDATE;TZID=America/New_York:20300107T190000,20300114T190000,20300121T190000,20300128T190000',
				),
			),
			$this->vevents( $series, $names )
		);
	}

	/**
	 * An occurrence of two rules has the length and venue the site shows, which come from the first rule in the list.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::shared
	 * @covers ::is_alike
	 *
	 * @return void
	 */
	public function test_occurrence_of_two_rules_with_other_details(): void {
		// The second rule starts first, so its entry has the shared occurrence.
		$series = $this->series(
			array(
				'starts_on' => '2030-01-14',
				'rrule'     => null,
				'duration'  => 120,
			),
			array( 'ends_on' => '2030-01-21' )
		);
		$site   = ( new Event( $series ) )->occurrences()->find( '20300114T190000' );

		$this->assertSame( '21:00', $site->end->format( 'H:i' ) );
		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=America/New_York:20300107T190000',
					'DTEND;TZID=America/New_York:20300107T203000',
					'RRULE:FREQ=WEEKLY;BYDAY=MO;UNTIL=20300122T045959Z',
					'UID:gatherpress_' . $series,
				),
				array(
					'DTSTART;TZID=America/New_York:20300114T190000',
					'DTEND;TZID=America/New_York:20300114T210000',
					'RECURRENCE-ID;TZID=America/New_York:20300114T190000',
					'UID:gatherpress_' . $series,
				),
			),
			$this->dates( $series ),
			'The single date is not an entry of its own as well.'
		);

		$rules = ( new Event( $this->series( array(), array( 'venue' => 5 ) ) ) )->rules()->all();

		foreach ( array( true, false ) as $index => $expected ) {
			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method(
					new Repeating_Vevents( new External( $series ) ),
					'is_alike',
					array( $rules[0], $rules[ $index ] )
				)
			);
		}
	}

	/**
	 * An imported rule in another timezone keeps its occurrences, and so do the rules that share theirs.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::is_same_moment
	 *
	 * @return void
	 */
	public function test_shared_occurrence_beside_another_timezone(): void {
		$ends   = array( 'ends_on' => '2030-01-14' );
		$series = $this->series( $ends, $ends );
		$berlin = array_merge(
			get_post_meta( $series, 'gatherpress_rule', false )[0],
			array( 'timezone' => 'Europe/Berlin' )
		);

		// Saving rules refuses this, and an import doesn't.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		$this->assertIsInt( add_post_meta( $series, 'gatherpress_rule', $berlin ) );

		// 7:00 pm in Berlin is first.
		$this->assertSame(
			array(
				array( 'DTSTART;TZID=Europe/Berlin:20300107T190000' ),
				array( 'DTSTART;TZID=America/New_York:20300107T190000' ),
				array(
					'DTSTART;TZID=America/New_York:20300107T190000',
					'EXDATE;TZID=America/New_York:20300107T190000,20300114T190000',
				),
			),
			$this->vevents( $series, array( 'DTSTART', 'EXDATE', 'RECURRENCE-ID' ) )
		);

		$rules = ( new Event( $series ) )->rules()->all();

		foreach ( array(
			1 => true,
			2 => false,
		) as $index => $expected ) {
			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method(
					new Repeating_Vevents( new External( $series ) ),
					'is_same_moment',
					array( '20300107T190000', $rules[0], $rules[ $index ] )
				)
			);
		}
	}

	/**
	 * Two rules with different times share the occurrence that a clock change puts together.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_occurrence_a_clock_change_makes_shared(): void {
		// Clocks in New York skip from 2:00 to 3:00 am on March 10, 2030.
		$row    = array(
			'starts_on' => '2030-03-03',
			'ends_on'   => '2030-03-17',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=SU',
		);
		$series = $this->series(
			array( 'times' => array( '02:30' ) ) + $row,
			array( 'times' => array( '03:30' ) ) + $row
		);

		$this->assertSame(
			array( array(), array( 'EXDATE;TZID=America/New_York:20300310T033000' ) ),
			$this->vevents( $series, array( 'EXDATE', 'RECURRENCE-ID' ) )
		);
	}

	/**
	 * Rules are compared for more dates than one read gives, and only where both run and name the same moment.
	 *
	 * @since TBD
	 *
	 * @covers ::ids_in_both
	 *
	 * @return void
	 */
	public function test_ids_in_both(): void {
		$repeating = new Repeating_Vevents( new External( $this->series() ) );
		$ids       = static function ( array $row, array $other ) use ( $repeating ): array {
			$rules = array_map(
				static fn( array $changes ): Rule => Rule::from_meta(
					array_merge(
						array(
							'starts_on'  => '2020-01-01',
							'ends_on'    => null,
							'rrule'      => 'FREQ=DAILY',
							'is_all_day' => false,
							'times'      => array( '19:00' ),
							'timezone'   => 'America/New_York',
							'duration'   => 90,
						),
						$changes
					)
				),
				array( $row, $other )
			);

			return Utility::invoke_hidden_method( $repeating, 'ids_in_both', $rules );
		};

		// Four years of dates, one of them a leap year.
		$four_years = $ids( array( 'ends_on' => '2023-12-31' ), array() );

		$this->assertCount( 1461, $four_years );
		$this->assertCount( 1461, array_unique( $four_years ) );
		$this->assertSame( '20231231t190000', end( $four_years ) );

		// Without an end, as far ahead as the occurrence index goes.
		$endless = $ids( array(), array() );

		$this->assertGreaterThan(
			Index::get_instance()->horizon()->modify( '-3 days' )->format( 'Ymd\THis' ),
			strtoupper( end( $endless ) )
		);

		// As after a schedule change.
		$this->assertSame(
			array(),
			$ids( array( 'ends_on' => '2020-01-31' ), array( 'starts_on' => '2020-02-01' ) )
		);
		$this->assertSame(
			array(),
			$ids( array( 'ends_on' => '2020-01-31' ), array( 'timezone' => 'Europe/Berlin' ) ),
			'The same local times, at other moments.'
		);

		$all_day = array(
			'ends_on'    => '2020-01-02',
			'is_all_day' => true,
			'times'      => array(),
			'duration'   => 1440,
		);

		$this->assertSame( array( '20200101', '20200102' ), $ids( $all_day, $all_day ) );
	}

	/**
	 * Rules that follow each other, as after a schedule change, leave nothing out.
	 *
	 * @since TBD
	 *
	 * @covers ::shared
	 *
	 * @return void
	 */
	public function test_rules_after_each_other(): void {
		$series = $this->series(
			array( 'ends_on' => '2030-02-03' ),
			array(
				'starts_on' => '2030-02-04',
				'rrule'     => 'FREQ=DAILY',
			)
		);

		$this->assertSame(
			array(
				array( 'RRULE:FREQ=WEEKLY;BYDAY=MO;UNTIL=20300204T045959Z' ),
				array( 'RRULE:FREQ=DAILY' ),
			),
			$this->vevents( $series, array( 'RRULE', 'EXDATE', 'RECURRENCE-ID' ) )
		);
	}

	/**
	 * One occurrence's entry names it within its series, also when it's canceled, and one single date has no series.
	 *
	 * @since TBD
	 *
	 * @covers ::get_occurrence_vevent
	 * @covers \GatherPress\Core\Calendar\External\External::get_ical_event_string
	 * @covers \GatherPress\Core\Calendar\External\External::get_date_lines
	 *
	 * @return void
	 */
	public function test_one_occurrence(): void {
		$series = $this->series( array( 'starts_on' => '2030-01-02' ) );
		$uid    = 'UID:gatherpress_' . $series;

		$this->set_status( $series, '20300114T190000', Status::STATUS_CANCELED );
		$this->show( $series, '20300114T190000' );

		$this->assertSame(
			array(
				array(
					'STATUS:CANCELLED',
					'RECURRENCE-ID;TZID=America/New_York:20300114T190000',
					$uid . '_20300107T190000',
				),
			),
			$this->vevents( $series, array( 'STATUS', 'RECURRENCE-ID', 'UID' ) )
		);

		$this->show( $series, '20300102T190000' );

		$this->assertSame( array( array( $uid ) ), $this->vevents( $series, array( 'RECURRENCE-ID', 'UID' ) ) );

		// An occurrence no rule makes, as another plugin can supply.
		$shown = array_merge(
			Current_Occurrence::get_instance()->get( $series ),
			array( 'recurrence_id' => '20300103T190000' )
		);

		Current_Occurrence::get_instance()->set( $series, $shown );

		$this->assertSame(
			array( array( 'DTSTART:20300103T000000Z', 'DTEND:20300103T013000Z', $uid . '_20300103T190000' ) ),
			$this->dates( $series ),
			'It does not replace the series in a calendar.'
		);
	}

	/**
	 * An occurrence at a time a clock change skips is named by the time its rule gives it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::instance
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::has_date
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::local
	 *
	 * @return void
	 */
	public function test_instance_at_a_skipped_time(): void {
		$series = $this->series(
			array(
				'starts_on' => '2030-03-03',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=SU',
				'times'     => array( '02:30' ),
			)
		);
		$entry  = Rule_Vevent::all( new Event( $series ) )[0];

		$this->assertSame( '20300303T023000', $entry->instance( '20300303T023000' ) );
		$this->assertSame( '20300310T023000', $entry->instance( '20300310T033000' ) );
		$this->assertNull( $entry->instance( '20300310T023000' ) );
		$this->assertNull( $entry->instance( '20300311T023000' ), 'Not on its weekday.' );
		$this->assertNull( $entry->instance( '20300224T023000' ), 'Before it starts.' );
		$this->assertNull( $entry->instance( 'junk' ) );

		// Clocks in Santiago skip the hour from midnight.
		$santiago = $this->series(
			array(
				'starts_on' => '2030-09-01',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=SU',
				'times'     => array( '00:00' ),
				'timezone'  => 'America/Santiago',
			)
		);

		$this->assertSame(
			'20300908T000000',
			Rule_Vevent::all( new Event( $santiago ) )[0]->instance( '20300908T010000' )
		);

		// Samoa skipped all of Friday, December 30, 2011, so that occurrence is on the next date.
		$apia = $this->series(
			array(
				'starts_on' => '2011-12-23',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=FR',
				'timezone'  => 'Pacific/Apia',
			)
		);

		$this->assertSame(
			'20111230T190000',
			Rule_Vevent::all( new Event( $apia ) )[0]->instance( '20111231T190000' )
		);
	}

	/**
	 * An occurrence that a clock change makes longer or shorter has an entry of its own, with its own length.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::get_vevents
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::clock_change_ids
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::date_lines
	 *
	 * @return void
	 */
	public function test_clock_changes_during_an_occurrence(): void {
		// Clocks in New York go forward on March 10, 2030, and back on November 3.
		$row    = array(
			'starts_on' => '2030-03-09',
			'ends_on'   => '2030-11-30',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=SA',
			'times'     => array( '22:00' ),
			'duration'  => 360,
		);
		$series = $this->series( $row );
		$names  = array( 'DTSTART', 'DTEND', 'DURATION', 'RRULE', 'EXDATE', 'RECURRENCE-ID' );

		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=America/New_York:20300309T220000',
					'DURATION:PT21600S',
					'RRULE:FREQ=WEEKLY;BYDAY=SA;UNTIL=20301201T045959Z',
				),
				array(
					'DTSTART;TZID=America/New_York:20300309T220000',
					'DURATION:PT18000S',
					'RECURRENCE-ID;TZID=America/New_York:20300309T220000',
				),
				array(
					'DTSTART;TZID=America/New_York:20301102T220000',
					'DURATION:PT25200S',
					'RECURRENCE-ID;TZID=America/New_York:20301102T220000',
				),
			),
			$this->vevents( $series, $names )
		);

		// A canceled one is only left out.
		$this->set_status( $series, '20301102T220000', Status::STATUS_CANCELED );

		$entries = $this->vevents( $series, $names );

		$this->assertCount( 2, $entries );
		$this->assertContains( 'EXDATE;TZID=America/New_York:20301102T220000', $entries[0] );

		// Nothing to tell apart in a timezone without clock changes, at a time they miss, or all day.
		$evens = array(
			array( 'timezone' => 'Asia/Tokyo' ),
			array( 'timezone' => '+05:30' ),
			array(
				'times'    => array( '19:00' ),
				'duration' => 60,
			),
			// It crosses the change in March, and lasts as long as the others.
			array(
				'ends_on'  => '2030-03-30',
				'rrule'    => 'FREQ=WEEKLY;BYDAY=SU',
				'times'    => array( '01:30' ),
				'duration' => 60,
			),
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 1440,
			),
		);

		foreach ( $evens as $changes ) {
			$event = new Event( $this->series( array_merge( $row, $changes ) ) );
			$ids   = Rule_Vevent::all( $event )[0]->clock_change_ids();

			$this->assertSame( array(), $ids, wp_json_encode( $changes ) );
		}
	}

	/**
	 * An occurrence that starts before the look-ahead ends counts, though the clocks change after it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::clock_change_ids
	 *
	 * @return void
	 */
	public function test_clock_change_after_the_look_ahead(): void {
		// A year from the start is midnight UTC on March 10, 2030. The last occurrence starts
		// an hour before that, and the clocks change seven hours after it.
		$event = new Event(
			$this->series(
				array(
					'starts_on' => '2029-03-10',
					'ends_on'   => '2030-03-31',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=SA',
					'times'     => array( '18:00' ),
					'duration'  => 600,
				)
			)
		);

		$this->assertSame(
			array( '20290310T180000', '20291103T180000', '20300309T180000' ),
			Rule_Vevent::all( $event )[0]->clock_change_ids()
		);

		// Berlin's last one starts half an hour before midnight UTC, and ends an hour and a half later, not half an
		// hour, since 2:00 am is when the clocks have gone back.
		$berlin = new Event(
			$this->series(
				array(
					'starts_on' => '2029-10-27',
					'ends_on'   => '2030-10-27',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '01:30' ),
					'timezone'  => 'Europe/Berlin',
					'duration'  => 30,
				)
			)
		);

		$this->assertSame(
			array( '20291028T013000', '20301027T013000' ),
			Rule_Vevent::all( $berlin )[0]->clock_change_ids()
		);
	}

	/**
	 * An occurrence that starts the second time the clocks show its time has an entry of its own, in UTC.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::shown_date_lines
	 * @covers \GatherPress\Core\Calendar\External\Rule_Vevent::clock_change_ids
	 *
	 * @return void
	 */
	public function test_start_in_a_repeated_hour(): void {
		// Clocks in Berlin go back on October 27, 2030. PHP picks the second 2:30 am, and calendars the first.
		$row    = array(
			'starts_on' => '2030-10-20',
			'ends_on'   => '2030-11-03',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=SU',
			'times'     => array( '02:30' ),
			'timezone'  => 'Europe/Berlin',
			'duration'  => 60,
		);
		$series = $this->series( $row );
		$night  = array(
			'DTSTART:20301027T013000Z',
			'DURATION:PT3600S',
			'RECURRENCE-ID;TZID=Europe/Berlin:20301027T023000',
		);

		$this->assertSame(
			array(
				array(
					'DTSTART;TZID=Europe/Berlin:20301020T023000',
					'DTEND;TZID=Europe/Berlin:20301020T033000',
					'RRULE:FREQ=WEEKLY;BYDAY=SU;UNTIL=20301103T225959Z',
				),
				$night,
			),
			$this->vevents( $series, array( 'DTSTART', 'DTEND', 'DURATION', 'RRULE', 'RECURRENCE-ID' ) )
		);

		// PHP and calendars both pick New York's first 1:30 am, on November 3.
		$new_york = new Event(
			$this->series(
				array_merge(
					$row,
					array(
						'times'    => array( '01:30' ),
						'timezone' => 'America/New_York',
						'duration' => 15,
					)
				)
			)
		);

		$this->assertSame( array(), Rule_Vevent::all( $new_york )[0]->clock_change_ids() );
	}

	/**
	 * A rule's own venue is its entry's location, read from an occurrence without a venue of its own.
	 *
	 * @since TBD
	 *
	 * @covers ::rule_venue
	 * @covers \GatherPress\Core\Calendar\External\External::get_vevent
	 *
	 * @return void
	 */
	public function test_rule_venue(): void {
		$terms = array();

		foreach ( array( 'hall', 'park', 'pier' ) as $name ) {
			$this->factory()->post->create(
				array(
					'post_type'  => Venue::POST_TYPE,
					'post_title' => $name,
					'post_name'  => $name,
				)
			);

			$terms[ $name ] = get_term_by( 'slug', '_' . $name, '_gatherpress_venue' )->term_id;
		}

		$series = $this->series(
			array( 'ends_on' => '2030-02-03' ),
			array(
				'starts_on' => '2030-02-04',
				'ends_on'   => '2030-02-11',
				'venue'     => $terms['park'],
			)
		);

		wp_set_object_terms( $series, $terms['hall'], '_gatherpress_venue' );

		$override = Occurrence_Overrides::get_instance()->save( $series, '20300204T190000' );

		wp_set_object_terms( $override, $terms['pier'], '_gatherpress_venue' );

		$this->assertSame(
			array( array( 'LOCATION:hall' ), array( 'LOCATION:park' ), array( 'LOCATION:pier' ) ),
			$this->vevents( $series, array( 'LOCATION' ) )
		);

		// With changes to every occurrence of the rule, no date shows its entry's location.
		Occurrence_Overrides::get_instance()->save( $series, '20300211T190000' );

		$this->assertSame(
			array( 'LOCATION:hall' ),
			$this->vevents( $series, array( 'LOCATION' ) )[1]
		);
	}

	/**
	 * Nothing is given for an occurrence the event doesn't have, or an event that doesn't exist.
	 *
	 * @since TBD
	 *
	 * @covers ::get_own_vevent
	 * @covers ::exists
	 * @covers \GatherPress\Core\Calendar\External\External::get_vevent
	 * @covers \GatherPress\Core\Calendar\External\External::get_ical_event_string
	 *
	 * @return void
	 */
	public function test_missing(): void {
		$repeating = new Repeating_Vevents( new External( $this->series() ) );

		$this->assertSame( '', Utility::invoke_hidden_method( $repeating, 'get_own_vevent', array( null ) ) );
		$this->assertFalse( ( new Repeating_Vevents( new External( 0 ) ) )->exists() );
		$this->assertSame( '', ( new External( 0 ) )->get_vevent( array(), 'x' ) );
		$this->assertSame( '', ( new External( 0 ) )->get_ical_event_string() );
	}

	/**
	 * Other plugins can add lines, which are folded like the others.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\External::get_vevent
	 *
	 * @return void
	 */
	public function test_properties_filter(): void {
		$series = $this->series();
		$ids    = array();
		$filter = static function ( array $properties, int $post_id ) use ( &$ids ): array {
			$ids[]        = $post_id;
			$properties[] = 'CATEGORIES:' . str_repeat( 'A', 80 );

			return $properties;
		};

		add_filter( 'gatherpress_calendar_external_vevent_properties', $filter, 10, 2 );

		$this->assertStringEndsWith(
			"\r\nCATEGORIES:" . str_repeat( 'A', 64 ) . "\r\n " . str_repeat( 'A', 16 ) . "\r\nEND:VEVENT",
			( new External( $series ) )->get_ical_event_string()
		);
		$this->assertSame( array( $series ), $ids );
	}

	/**
	 * Writing rules marks the event as modified, so subscribed calendars take the new schedule.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::write
	 *
	 * @return void
	 */
	public function test_writing_rules_raises_the_sequence(): void {
		$series = $this->series();

		$GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->posts,
			array( 'post_modified_gmt' => '2021-01-01 10:00:00' ),
			array( 'ID' => $series )
		);
		clean_post_cache( $series );

		$row = array_merge(
			get_post_meta( $series, 'gatherpress_rule', false )[0],
			array( 'times' => array( '18:00' ) )
		);

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array( $row ) ) );
		$this->assertGreaterThan( '2021-01-01 10:00:00', get_post( $series )->post_modified_gmt );
	}
}
