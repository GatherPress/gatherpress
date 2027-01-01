<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Rules.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Schedule_Transaction;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Rules.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Rules
 */
class Test_Rules extends Base {

	/**
	 * Forget the parsed rules, which outlive a test, even one that failed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_static_property( Rules::class, 'parsed', array() );

		parent::tear_down();
	}

	/**
	 * An event has its valid rules, in saved order, and leaves invalid rows out.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::all
	 *
	 * @return void
	 */
	public function test_all(): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$row     = array(
			'starts_on' => '2026-12-11',
			'rrule'     => 'FREQ=MONTHLY;BYDAY=2FR',
			'times'     => array( '20:00' ),
			'timezone'  => 'America/New_York',
			'duration'  => 120,
		);

		$this->assertSame( array(), ( new Event( $post_id ) )->rules()->all(), 'An event without rules has none.' );

		// Raw rows, including one that is not a valid rule.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $row );
		add_post_meta( $post_id, Rules::META_KEY, array_merge( $row, array( 'rrule' => 'FREQ=HOURLY' ) ) );
		add_post_meta( $post_id, Rules::META_KEY, array_merge( $row, array( 'starts_on' => '2027-06-04' ) ) );

		$rules = ( new Event( $post_id ) )->rules();
		$all   = $rules->all();

		$this->assertCount( 2, $all, 'The invalid row is left out.' );
		$this->assertContainsOnlyInstancesOf( Rule::class, $all );
		$this->assertSame( '2026-12-11', $all[0]->starts_on->format( 'Y-m-d' ) );
		$this->assertSame( '2027-06-04', $all[1]->starts_on->format( 'Y-m-d' ) );

		delete_post_meta( $post_id, Rules::META_KEY );

		$this->assertCount( 2, $rules->all(), 'The rules are read once per instance.' );

		$post = $this->mock->post( array( 'post_type' => 'post' ) )->get()->ID;

		$this->assertSame( array(), ( new Event( $post ) )->rules()->all(), 'A post that is not an event has none.' );
	}

	/**
	 * The frequency and weekday lists a form can offer.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_lists(): void {
		$this->assertSame( array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), Rules::FREQUENCIES );
		$this->assertSame( array( 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ), Rules::WEEKDAYS );
		$this->assertSame( 'gatherpress_rule', Rules::META_KEY );
	}

	/**
	 * Create an event.
	 *
	 * @since TBD
	 *
	 * @param string $status The post status.
	 *
	 * @return int The post ID.
	 */
	protected function event( string $status = 'draft' ): int {
		return $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $status,
			)
		);
	}

	/**
	 * A rule row.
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
	 * Save an event's occurrences.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $start   Local start.
	 * @param string $end     Local end.
	 *
	 * @return void
	 */
	protected function save_dates( int $post_id, string $start, string $end ): void {
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start,
				'datetime_end'   => $end,
				'timezone'       => 'America/New_York',
			)
		);
	}

	/**
	 * An event's saved local start and end, and whether it is all day.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The start, end, timezone and all-day flag.
	 */
	protected function saved( int $post_id ): array {
		return array(
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			get_post_meta( $post_id, 'gatherpress_datetime_end', true ),
			get_post_meta( $post_id, 'gatherpress_timezone', true ),
			get_post_meta( $post_id, 'gatherpress_is_all_day', true ) ? 'all day' : 'timed',
		);
	}

	/**
	 * The rows stored for an event, without their change IDs.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function stored( int $post_id ): array {
		return array_map(
			static fn( array $row ): array => array_diff_key( $row, array( 'change_id' => '' ) ),
			get_post_meta( $post_id, Rules::META_KEY, false )
		);
	}

	/**
	 * Replacing rules stores them in canonical form under one change ID, and moves the saved dates to the first
	 * occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::replace
	 * @covers ::prepare
	 * @covers ::write
	 * @covers ::sync_saved_dates
	 * @covers ::is_published
	 *
	 * @return void
	 */
	public function test_replace(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();
		$result  = $rules->replace(
			array(
				$this->row(
					array(
						'starts_on' => '2027-01-04',
						'rrule'     => 'FREQ=WEEKLY',
					)
				),
				$this->row(),
			)
		);

		$this->assertTrue( $result );
		$this->assertSame( 'FREQ=WEEKLY;BYDAY=MO', $rules->all()[0]->rrule(), 'Rows are stored in canonical form.' );
		$this->assertSame( $rules->all()[0]->change_id, $rules->all()[1]->change_id, 'One change ID for the change.' );
		$this->assertTrue( wp_is_uuid( $rules->all()[0]->change_id ) );
		$this->assertSame(
			array( '2026-12-11 20:00:00', '2026-12-11 22:00:00', 'America/New_York', 'timed' ),
			$this->saved( $post_id ),
			'The saved dates move to the earliest first occurrence, whatever the order.'
		);

		$this->assertTrue(
			$rules->replace(
				array(
					$this->row(
						array(
							'starts_on'  => '2026-12-12',
							'is_all_day' => true,
							'times'      => array(),
							'duration'   => 1440,
						)
					),
				)
			)
		);
		$this->assertSame(
			array( '2026-12-12 00:00:00', '2026-12-12 23:59:59', 'America/New_York', 'all day' ),
			$this->saved( $post_id ),
			'An all-day first occurrence makes the event all day.'
		);

		$this->assertTrue( $rules->replace( array() ) );
		$this->assertSame( array(), $rules->all(), 'An empty list removes every rule.' );
		$this->assertSame( '2026-12-12 00:00:00', $this->saved( $post_id )[0], 'Without rules, the saved dates stay.' );
	}

	/**
	 * A rule that starts near year 9999 is refused, and nothing is stored.
	 *
	 * It used to pass, and then the save threw while its dates were compared.
	 *
	 * @since TBD
	 *
	 * @covers ::replace
	 * @covers ::prepare
	 *
	 * @return void
	 */
	public function test_replace_refuses_a_rule_near_year_9999(): void {
		$post_id = $this->event();
		$result  = ( new Event( $post_id ) )->rules()->replace(
			array(
				$this->row(
					array(
						'starts_on' => '9999-06-15',
						'rrule'     => 'FREQ=YEARLY',
					)
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_invalid_rule', $result->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written.' );

		// Reading takes an end past the latest year as its last day, but a new rule can't have one.
		$rules = ( new Event( $post_id ) )->rules();
		$late  = $rules->replace( array( $this->row( array( 'ends_on' => '9001-01-01' ) ) ) );

		$this->assertSame( 'gatherpress_invalid_rule', $late->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written for a late end either.' );
	}

	/**
	 * The day after a rule date, or null for one that isn't on the calendar.
	 *
	 * @since TBD
	 *
	 * @covers ::day_after
	 *
	 * @return void
	 */
	public function test_day_after(): void {
		$this->assertSame( '2027-03-01', Rules::day_after( '2027-02-28' ) );
		$this->assertSame( '2029-01-01', Rules::day_after( '2028-12-31' ) );
		$this->assertNull( Rules::day_after( '2027-02-30' ), 'Not rolled into March.' );
	}

	/**
	 * Replacing is refused for invalid rows, for a post that isn't an event, and on a published event that has started.
	 *
	 * @since TBD
	 *
	 * @covers ::replace
	 * @covers ::prepare
	 * @covers ::is_published
	 *
	 * @return void
	 */
	public function test_replace_refusals(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();
		$result  = $rules->replace( array( $this->row(), $this->row( array( 'rrule' => 'FREQ=HOURLY' ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_invalid_rule', $result->get_error_code() );
		$this->assertSame( 'Rule 2 is not a valid repeat rule.', $result->get_error_message() );
		$this->assertSame( array( 'index' => 1 ), $result->get_error_data() );
		$this->assertSame( 'gatherpress_invalid_rule', $rules->replace( array( 'FREQ=DAILY' ) )->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written.' );

		$post = $this->factory()->post->create();

		$this->assertSame(
			'gatherpress_rules_not_an_event',
			( new Event( $post ) )->rules()->replace( array() )->get_error_code()
		);

		$published = $this->event( 'publish' );

		$this->save_dates( $published, '2020-01-10 20:00:00', '2020-01-10 22:00:00' );
		$this->assertSame(
			'gatherpress_rules_past_occurrences',
			( new Event( $published ) )->rules()->replace( array( $this->row() ) )->get_error_code()
		);

		// A later, upcoming occurrence of the event is current, as in a loop row; the saved start still decides.
		$previous = Current_Occurrence::get_instance()->replace(
			$published,
			array(
				'recurrence_id'      => '20990109T200000',
				'datetime_start'     => '2099-01-09 20:00:00',
				'datetime_start_gmt' => '2099-01-09 20:00:00',
				'datetime_end'       => '2099-01-09 22:00:00',
				'datetime_end_gmt'   => '2099-01-09 22:00:00',
				'timezone'           => 'UTC',
			)
		);

		try {
			$this->assertSame(
				'gatherpress_rules_past_occurrences',
				( new Event( $published ) )->rules()->replace( array() )->get_error_code(),
				'A row of a later occurrence does not lift the guard.'
			);
		} finally {
			Current_Occurrence::get_instance()->replace( $published, $previous );
		}

		$upcoming = $this->event( 'publish' );

		$this->save_dates( $upcoming, '2099-01-09 20:00:00', '2099-01-09 22:00:00' );
		$this->assertTrue(
			( new Event( $upcoming ) )->rules()->replace( array( $this->row() ) ),
			'A published event that has not started can still be replaced.'
		);
	}

	/**
	 * Rules whose occurrences could share a key are refused, and a change into another timezone is not.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::has_shared_keys
	 * @covers ::refusal
	 *
	 * @return void
	 */
	public function test_shared_keys_are_refused(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();
		$result  = $rules->replace(
			array(
				$this->row(),
				$this->row( array( 'timezone' => 'America/Los_Angeles' ) ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_rules_shared_keys', $result->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written.' );
		$morning = $this->row( array( 'times' => array( '09:00' ) ) );

		$this->assertTrue( $rules->replace( array( $this->row(), $morning ) ), 'One timezone.' );
		$this->assertTrue(
			$rules->change_from(
				'2027-03-01',
				array(
					$this->row(
						array(
							'starts_on' => '2027-03-12',
							'timezone'  => 'Asia/Tokyo',
						)
					),
				)
			),
			'The rule it ends stops before the new one starts.'
		);
	}

	/**
	 * Rules in different timezones can share a key when their occurrences overlap, or across a skipped hour at the
	 * change.
	 *
	 * @since TBD
	 *
	 * @covers ::can_share_key
	 * @covers ::shares_key_near
	 *
	 * @return void
	 */
	public function test_can_share_key(): void {
		$rules    = ( new Event( $this->event() ) )->rules();
		$rule     = fn( array $changes ): Rule => Rule::from_meta( $this->row( $changes ) );
		$daily    = fn( array $changes ): Rule => $rule( $changes + array( 'rrule' => 'FREQ=DAILY' ) );
		$shares   = static fn( Rule $a, Rule $b ): bool => Utility::invoke_hidden_method(
			$rules,
			'can_share_key',
			array( $a, $b )
		);
		$new_york = $daily( array( 'ends_on' => '2026-12-31' ) );

		$this->assertFalse( $shares( $new_york, $daily( array() ) ), 'One timezone.' );
		$los_angeles = $daily( array( 'timezone' => 'America/Los_Angeles' ) );

		$this->assertTrue( $shares( $new_york, $los_angeles ) );
		$this->assertTrue( $shares( $los_angeles, $new_york ), 'Either order.' );
		$this->assertTrue(
			$shares(
				$new_york,
				$daily(
					array(
						'starts_on' => '2026-12-01',
						'timezone'  => 'UTC',
					)
				)
			),
			'A rule that started earlier and has no end.'
		);
		$this->assertFalse(
			$shares(
				$new_york,
				$daily(
					array(
						'starts_on' => '2027-01-01',
						'timezone'  => 'Asia/Tokyo',
					)
				)
			),
			'The next day, with no skipped hour.'
		);
		$this->assertFalse(
			$shares(
				$new_york,
				$daily(
					array(
						'starts_on' => '2027-01-05',
						'timezone'  => 'Asia/Tokyo',
					)
				)
			),
			'Days apart.'
		);
		$this->assertFalse(
			$shares(
				$rule( array( 'rrule' => null ) ),
				$daily(
					array(
						'starts_on' => '2026-12-12',
						'timezone'  => 'UTC',
					)
				)
			),
			'One occurrence, then a rule from the next day.'
		);

		// Dhaka skipped 23:00 to 00:00 on June 19, 2009, so 23:45 that night is June 20 at 00:45.
		$dhaka = $rule(
			array(
				'starts_on' => '2009-06-19',
				'rrule'     => null,
				'times'     => array( '23:45' ),
				'timezone'  => 'Asia/Dhaka',
			)
		);
		$after = fn( string $time, string $timezone ): Rule => $rule(
			array(
				'starts_on' => '2009-06-20',
				'rrule'     => null,
				'times'     => array( $time ),
				'timezone'  => $timezone,
			)
		);

		$this->assertTrue( $shares( $dhaka, $after( '00:45', 'UTC' ) ), 'One key, two moments.' );
		$this->assertFalse( $shares( $dhaka, $after( '01:00', 'UTC' ) ), 'Different keys.' );
		$this->assertFalse( $shares( $dhaka, $after( '00:45', 'Asia/Bangkok' ) ), 'One key, one moment.' );
	}

	/**
	 * A change from an occurrence ends the current rules the day before and keeps their past.
	 *
	 * @since TBD
	 *
	 * @covers ::change_from
	 * @covers ::stop
	 * @covers ::end_before
	 * @covers ::is_after_today
	 * @covers ::parse_date
	 *
	 * @return void
	 */
	public function test_change_from(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace(
			array(
				$this->row( array( 'starts_on' => '2020-01-10' ) ),
				$this->row(
					array(
						'starts_on' => '2020-01-01',
						'ends_on'   => '2020-06-30',
						'rrule'     => 'FREQ=DAILY',
					)
				),
				$this->row(
					array(
						'starts_on' => '2099-02-05',
						'rrule'     => 'FREQ=YEARLY',
					)
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$first  = $rules->all()[0]->change_id;
		$result = $rules->change_from(
			'2099-01-01',
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY',
					)
				),
			)
		);

		$this->assertTrue( $result );
		$this->assertSame(
			array(
				array( '2020-01-10', '2098-12-31', 'FREQ=MONTHLY;BYDAY=2FR' ),
				array( '2020-01-01', '2020-06-30', 'FREQ=DAILY' ),
				array( '2099-01-05', null, 'FREQ=WEEKLY;BYDAY=MO' ),
			),
			array_map(
				static fn( array $row ): array => array( $row['starts_on'], $row['ends_on'], $row['rrule'] ),
				$this->stored( $post_id )
			),
			'Running rules end the day before, ended ones stay, and one starting after the occurrence is removed.'
		);
		$this->assertNotSame( $first, $rules->all()[2]->change_id, 'The new rule has a new change ID.' );
		$this->assertSame( $rules->all()[2]->change_id, $rules->all()[0]->change_id, 'An ended rule shares the ID.' );
		$this->assertSame( $first, $rules->all()[1]->change_id, 'A rule that had already ended keeps its ID.' );
		$this->assertSame( '2020-01-01 20:00:00', $this->saved( $post_id )[0], 'The first occurrence is unchanged.' );

		$this->assertTrue( $rules->stop( '2099-03-01' ) );
		$this->assertSame( '2099-02-28', $rules->all()[2]->ends_on->format( 'Y-m-d' ), 'Stopping ends every rule.' );
	}

	/**
	 * A change is refused for an invalid date, a rule before it, or a published event changing from today.
	 *
	 * @since TBD
	 *
	 * @covers ::change_from
	 * @covers ::stop
	 * @covers ::change_rows
	 * @covers ::prepare
	 * @covers ::is_after_today
	 * @covers ::parse_date
	 *
	 * @return void
	 */
	public function test_change_from_refusals(): void {
		$post_id = $this->event( 'publish' );
		$rules   = ( new Event( $post_id ) )->rules();
		$today   = wp_date( 'Y-m-d', null, new DateTimeZone( 'America/New_York' ) );

		$this->save_dates( $post_id, '2020-01-10 20:00:00', '2020-01-10 22:00:00' );

		$this->assertSame(
			'gatherpress_rules_invalid_date',
			$rules->change_from( '2099-02-30', array() )->get_error_code()
		);
		$this->assertSame(
			'gatherpress_rules_invalid_date',
			$rules->change_from( 'tomorrow', array() )->get_error_code()
		);

		$before = $rules->change_from( '2099-01-10', array( $this->row( array( 'starts_on' => '2099-01-09' ) ) ) );

		$this->assertSame( 'gatherpress_invalid_rule', $before->get_error_code() );
		$this->assertSame(
			'Rule 1 starts before the date the change takes effect.',
			$before->get_error_message()
		);
		$this->assertSame( 'gatherpress_rules_past_change', $rules->stop( $today )->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written.' );

		$draft = $this->event();

		( new Event( $draft ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2020-01-10' ) ) ) );

		$this->assertTrue( ( new Event( $draft ) )->rules()->stop( $today ), 'A draft can change from any date.' );

		$later = $this->event();

		( new Event( $later ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-07' ) ) ) );

		$this->assertSame(
			'gatherpress_rules_no_occurrences',
			( new Event( $later ) )->rules()->stop( '2099-01-01' )->get_error_code(),
			'A stop before the first occurrence would leave no occurrences.'
		);
		$this->assertCount( 1, $this->stored( $later ), 'Nothing is written.' );
	}

	/**
	 * An event without rules keeps its saved date as a rule of one occurrence when its schedule changes.
	 *
	 * @since TBD
	 *
	 * @covers ::change_from
	 * @covers ::stop
	 * @covers ::end_before
	 * @covers ::seed
	 *
	 * @return void
	 */
	public function test_change_from_keeps_the_saved_date(): void {
		$timed = $this->event( 'publish' );

		$this->save_dates( $timed, '2020-03-05 18:00:00', '2020-03-05 20:30:00' );
		$new = array( $this->row( array( 'starts_on' => '2099-01-01' ) ) );

		( new Event( $timed ) )->rules()->change_from( '2099-01-01', $new );

		$this->assertSame(
			array(
				'starts_on'  => '2020-03-05',
				'ends_on'    => null,
				'rrule'      => null,
				'is_all_day' => false,
				'times'      => array( '18:00' ),
				'timezone'   => 'America/New_York',
				'duration'   => 150,
			),
			$this->stored( $timed )[0]
		);
		$this->assertSame( '2020-03-05 18:00:00', $this->saved( $timed )[0] );
		$this->assertSame(
			get_post_meta( $timed, Rules::META_KEY, false )[1]['change_id'],
			get_post_meta( $timed, Rules::META_KEY, false )[0]['change_id'],
			'The kept occurrence takes the change ID.'
		);

		$all_day = $this->event( 'publish' );

		update_post_meta( $all_day, 'gatherpress_is_all_day', true );
		$this->save_dates( $all_day, '2020-03-05 00:00:00', '2020-03-06 23:59:59' );
		( new Event( $all_day ) )->rules()->stop( '2099-01-01' );

		$row = $this->stored( $all_day )[0];

		$this->assertSame( array( true, array(), 2880 ), array( $row['is_all_day'], $row['times'], $row['duration'] ) );

		$long = $this->event( 'publish' );

		$this->save_dates( $long, '2020-01-01 10:00:00', '2022-01-01 10:00:00' );

		$this->assertSame(
			'gatherpress_rules_saved_date',
			( new Event( $long ) )->rules()->stop( '2099-01-01' )->get_error_code(),
			'A saved date too long for a rule would be lost, so the change is refused.'
		);
		$this->assertSame( array(), $this->stored( $long ) );

		$undated = $this->event();

		( new Event( $undated ) )->rules()->change_from( '2099-01-01', $new );

		$this->assertCount( 1, $this->stored( $undated ), 'An event without a saved date has nothing to keep.' );
	}

	/**
	 * A rule a change keeps keeps the keys this version doesn't know, which a later version may have added.
	 *
	 * @since TBD
	 *
	 * @covers ::end_before
	 *
	 * @return void
	 */
	public function test_change_from_keeps_unknown_keys(): void {
		$post_id = $this->event();

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			$this->row(
				array(
					'change_id' => wp_generate_uuid4(),
					'venue'     => 9,
				)
			)
		);
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->stop( '2099-01-01' ) );

		$row = get_post_meta( $post_id, Rules::META_KEY, false )[0];

		$this->assertSame( array( 9, '2098-12-31' ), array( $row['venue'] ?? null, $row['ends_on'] ) );
	}

	/**
	 * A write that would leave more rules than the filter allows is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::refusal
	 *
	 * @return void
	 */
	public function test_max_rules(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();
		$rows    = array( $this->row(), $this->row( array( 'times' => array( '09:00' ) ) ) );
		$one     = static fn(): int => 1;

		add_filter( 'gatherpress_event_rules_max_count', $one );

		$this->assertSame( 'gatherpress_rules_too_many', $rules->replace( $rows )->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'Nothing is written.' );

		remove_filter( 'gatherpress_event_rules_max_count', $one );

		$this->assertTrue( $rules->replace( $rows ), 'The default allows more.' );
	}

	/**
	 * A listener on the write result undoes the write by returning false, and keeps it by returning nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::written
	 * @covers ::in_transaction
	 * @covers ::not_carried
	 *
	 * @return void
	 */
	public function test_write_result_filter(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();

		add_filter( 'gatherpress_event_rules_write_result', '__return_false', 99 );

		$refused = $rules->replace( array( $this->row() ) );

		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
		$this->assertSame( array(), $this->stored( $post_id ), 'The write is undone.' );

		remove_filter( 'gatherpress_event_rules_write_result', '__return_false', 99 );
		add_filter( 'gatherpress_event_rules_write_result', '__return_null', 99 );

		$this->assertTrue( $rules->replace( array( $this->row() ) ), 'Returning nothing does not refuse.' );
		$this->assertCount( 1, $this->stored( $post_id ), 'The write is kept.' );

		remove_filter( 'gatherpress_event_rules_write_result', '__return_null', 99 );
	}

	/**
	 * A write keeps rows that aren't valid rules, which a later version may have written.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 *
	 * @return void
	 */
	public function test_write_keeps_unknown_rows(): void {
		$post_id = $this->event();

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $this->row( array( 'rrule' => 'FREQ=MONTHLY;BYMONTHDAY=-1' ) ) );
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );

		$rows = get_post_meta( $post_id, Rules::META_KEY, false );

		$this->assertCount( 2, $rows );
		$this->assertSame( 'FREQ=MONTHLY;BYMONTHDAY=-1', $rows[0]['rrule'] );
	}

	/**
	 * Direct writes of the rule meta are refused, except during a rule write, on revisions, deleting
	 * the key everywhere, or when the filter allows it.
	 *
	 * @since TBD
	 *
	 * @covers ::guard_write
	 * @covers ::guard_delete
	 * @covers ::may_write
	 *
	 * @return void
	 */
	public function test_guards(): void {
		$post_id = $this->event();

		$this->assertFalse( add_post_meta( $post_id, Rules::META_KEY, $this->row() ) );
		$this->assertSame( array(), $this->stored( $post_id ) );
		$this->assertIsInt( add_post_meta( $post_id, 'gatherpress_other', 'x' ), 'Other keys are not affected.' );

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );

		$changed = $this->row( array( 'starts_on' => '2027-01-08' ) );

		$this->assertFalse( update_post_meta( $post_id, Rules::META_KEY, $changed ) );
		$this->assertFalse( delete_post_meta( $post_id, Rules::META_KEY ) );
		$this->assertCount( 1, $this->stored( $post_id ), 'The rule is unchanged.' );

		$revision = $this->factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $post_id,
				'post_status' => 'inherit',
			)
		);

		$this->assertIsInt(
			add_metadata( 'post', $revision, Rules::META_KEY, $this->row() ),
			'Revisions can copy rules.'
		);

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		$this->assertIsInt(
			add_post_meta( $post_id, Rules::META_KEY, $this->row() ),
			'The filter lets a write through.'
		);
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		$this->assertTrue( delete_post_meta_by_key( Rules::META_KEY ), 'Deleting the key everywhere is allowed.' );
		$this->assertSame( array(), $this->stored( $post_id ) );
	}

	/**
	 * The synced occurrences survive the next save of the event, which rewrites them from the editor's JSON.
	 *
	 * @since TBD
	 *
	 * @covers ::sync_saved_dates
	 *
	 * @return void
	 */
	public function test_sync_survives_a_save(): void {
		$post_id = $this->event();

		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			'{"dateTimeStart":"2026-01-01 09:00:00","dateTimeEnd":"2026-01-01 10:00:00","timezone":"UTC"}'
		);
		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Saved again',
			)
		);

		$this->assertSame(
			array( '2026-12-11 20:00:00', '2026-12-11 22:00:00', 'America/New_York', 'timed' ),
			$this->saved( $post_id )
		);
		$this->assertSame(
			array(
				'dateTimeStart' => '2026-12-11 20:00:00',
				'dateTimeEnd'   => '2026-12-11 22:00:00',
				'timezone'      => 'America/New_York',
			),
			json_decode( get_post_meta( $post_id, 'gatherpress_datetime', true ), true )
		);
	}

	/**
	 * A timezone saved in an old spelling, before timezones were normalized, still works.
	 *
	 * @since TBD
	 *
	 * @covers ::seed
	 * @covers ::is_after_today
	 *
	 * @return void
	 */
	public function test_legacy_timezone(): void {
		$post_id = $this->event( 'publish' );

		$this->save_dates( $post_id, '2020-03-05 18:00:00', '2020-03-05 20:00:00' );
		update_post_meta( $post_id, 'gatherpress_timezone', 'UTC+10' );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->stop( '2099-01-01' ) );
		$this->assertSame( '+10:00', $this->stored( $post_id )[0]['timezone'] );
	}

	/**
	 * Today counts in the timezone furthest ahead, so a rule there can't change the day it is already on.
	 *
	 * @since TBD
	 *
	 * @covers ::is_after_today
	 *
	 * @return void
	 */
	public function test_today_in_the_timezone_furthest_ahead(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace(
			array(
				$this->row(
					array(
						'starts_on' => '2026-01-01',
						'rrule'     => 'FREQ=DAILY',
						'timezone'  => 'Pacific/Kiritimati',
					)
				),
			)
		);
		update_post_meta( $post_id, 'gatherpress_timezone', 'Pacific/Pago_Pago' );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$kiritimati = new DateTimeZone( 'Pacific/Kiritimati' );
		$today      = wp_date( 'Y-m-d', null, $kiritimati );
		$tomorrow   = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS, $kiritimati );

		$this->assertSame( 'gatherpress_rules_past_change', $rules->stop( $today )->get_error_code() );
		$this->assertTrue( $rules->stop( $tomorrow ) );
	}

	/**
	 * A private event counts as published.
	 *
	 * @since TBD
	 *
	 * @covers ::replace
	 * @covers ::is_published
	 *
	 * @return void
	 */
	public function test_private_event_is_published(): void {
		$post_id = $this->event( 'private' );

		$this->save_dates( $post_id, '2020-01-10 20:00:00', '2020-01-10 22:00:00' );

		$this->assertSame(
			'gatherpress_rules_past_occurrences',
			( new Event( $post_id ) )->rules()->replace( array( $this->row() ) )->get_error_code()
		);
	}

	/**
	 * A rule write lets through only the post being written.
	 *
	 * @since TBD
	 *
	 * @covers ::may_write
	 * @covers ::write
	 *
	 * @return void
	 */
	public function test_write_lets_through_only_its_post(): void {
		$post_id = $this->event();
		$other   = $this->event();
		$results = array();
		$listen  = static function ( $meta_id, $object_id, $meta_key ) use ( $other, &$results ): void {
			if ( Rules::META_KEY === $meta_key && $other !== $object_id ) {
				$results[] = add_post_meta( $other, Rules::META_KEY, array( 'starts_on' => '2026-12-11' ) );
			}
		};

		add_action( 'added_post_meta', $listen, 10, 3 );
		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		remove_action( 'added_post_meta', $listen );

		$this->assertSame( array( false ), $results, 'A write to another post during the rule write is refused.' );
		$this->assertSame( array(), $this->stored( $other ) );
	}

	/**
	 * A change reads the persisted rules, not ones another `Rules` object has since rewritten.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::change_from
	 * @covers ::end_before
	 *
	 * @return void
	 */
	public function test_change_from_reads_persisted_rules(): void {
		$post_id = $this->event();
		$stale   = ( new Event( $post_id ) )->rules();

		$this->assertSame( array(), $stale->all() );
		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		$this->assertTrue( $stale->stop( '2099-01-01' ) );

		$rows = $this->stored( $post_id );

		$this->assertCount( 1, $rows );
		$this->assertSame(
			array( 'FREQ=MONTHLY;BYDAY=2FR', '2098-12-31' ),
			array( $rows[0]['rrule'], $rows[0]['ends_on'] ),
			'The rule the other object wrote is ended, not lost.'
		);
	}

	/**
	 * A timed saved date with seconds can't be kept as a rule, so the change is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::change_from
	 * @covers ::end_before
	 * @covers ::seed
	 *
	 * @return void
	 */
	public function test_seed_refuses_seconds(): void {
		$post_id = $this->event( 'publish' );

		$this->save_dates( $post_id, '2020-03-05 18:00:30', '2020-03-05 20:30:45' );

		$this->assertSame(
			'gatherpress_rules_saved_date',
			( new Event( $post_id ) )->rules()->stop( '2099-01-01' )->get_error_code()
		);
		$this->assertSame( array(), $this->stored( $post_id ) );
		$this->assertSame(
			array( '2020-03-05 18:00:30', '2020-03-05 20:30:45' ),
			array_slice( $this->saved( $post_id ), 0, 2 ),
			'The saved date is unchanged.'
		);
	}

	/**
	 * A saved date that a clock change makes longer or shorter keeps its end time as a rule.
	 *
	 * @since TBD
	 *
	 * @covers ::seed
	 *
	 * @return void
	 */
	public function test_seed_counts_by_the_clock(): void {
		// Clocks in New York go forward on March 10, 2030, and back on November 3.
		$nights = array(
			'2030-03-09' => '2030-03-10',
			'2030-11-02' => '2030-11-03',
		);

		foreach ( $nights as $evening => $morning ) {
			$post_id = $this->event( 'publish' );

			$this->save_dates( $post_id, $evening . ' 22:00:00', $morning . ' 04:00:00' );

			$rule = Utility::invoke_hidden_method( ( new Event( $post_id ) )->rules(), 'seed', array( 'change' ) )[0];

			$this->assertSame( 'America/New_York', $rule->timezone->getName() );
			$this->assertSame( 360, $rule->duration, $evening );
			$this->assertSame(
				$morning . ' 04:00:00',
				$rule->first_occurrence( $post_id, 'publish' )->end->format( Event::DATETIME_FORMAT )
			);
		}
	}

	/**
	 * The rows a change would leave are its first problem when the new rows or the kept rules can't be built.
	 *
	 * @since TBD
	 *
	 * @covers ::rows_after
	 *
	 * @return void
	 */
	public function test_rows_after_refusals(): void {
		$rules   = ( new Event( $this->event() ) )->rules();
		$invalid = $rules->rows_after( array( 'not a rule' ), '2099-01-01' );

		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'gatherpress_invalid_rule', $invalid->get_error_code(), 'The new rows come first.' );

		$post_id = $this->event( 'publish' );

		$this->save_dates( $post_id, '2020-03-05 18:00:30', '2020-03-05 20:30:45' );

		$kept = ( new Event( $post_id ) )->rules()->rows_after(
			array( $this->row( array( 'starts_on' => '2099-01-01' ) ) ),
			'2099-01-01'
		);

		$this->assertInstanceOf( WP_Error::class, $kept );
		$this->assertSame( 'gatherpress_rules_saved_date', $kept->get_error_code(), 'Then the rules it keeps.' );
	}

	/**
	 * A write keeps backslashes in the rows it keeps.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 *
	 * @return void
	 */
	public function test_write_keeps_backslashes(): void {
		$post_id = $this->event();
		$unknown = $this->row(
			array(
				'rrule' => 'FREQ=MONTHLY;BYMONTHDAY=-1',
				'note'  => 'C:\plans',
			)
		);

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, wp_slash( $unknown ) );
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );

		$this->assertSame( $unknown, get_post_meta( $post_id, Rules::META_KEY, false )[0] );
	}

	/**
	 * Today also counts in a new rule's timezone, so a new rule can't start on a day already under way there.
	 *
	 * @since TBD
	 *
	 * @covers ::change_from
	 * @covers ::is_after_today
	 *
	 * @return void
	 */
	public function test_today_in_a_new_rules_timezone(): void {
		$post_id = $this->event( 'publish' );

		$this->save_dates( $post_id, '2020-03-05 18:00:00', '2020-03-05 20:00:00' );
		update_post_meta( $post_id, 'gatherpress_timezone', 'Pacific/Pago_Pago' );

		$rules      = ( new Event( $post_id ) )->rules();
		$kiritimati = new DateTimeZone( 'Pacific/Kiritimati' );
		$today      = wp_date( 'Y-m-d', null, $kiritimati );
		$tomorrow   = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS, $kiritimati );
		$new        = static fn( string $date ): array => array(
			'starts_on' => $date,
			'rrule'     => 'FREQ=DAILY',
			'times'     => array( '00:00' ),
			'timezone'  => 'Pacific/Kiritimati',
			'duration'  => 60,
		);

		$this->assertSame(
			'gatherpress_rules_past_change',
			$rules->change_from( $today, array( $new( $today ) ) )->get_error_code()
		);
		$this->assertTrue( $rules->change_from( $tomorrow, array( $new( $tomorrow ) ) ) );
	}

	/**
	 * A row that fails to save puts the previous rows back and reports the failure.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::clear_rows
	 * @covers ::add_rows
	 *
	 * @return void
	 */
	public function test_write_restores_on_failure(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace( array( $this->row() ) );

		$before = $this->stored( $post_id );
		$calls  = 0;
		$fail   = static function ( $check, $object_id, $meta_key ) use ( &$calls ) {
			// The second row of the new write fails; the restore after it succeeds.
			return Rules::META_KEY === $meta_key && 2 === ++$calls ? false : $check;
		};

		// Priority 11: after the rule guard at 10, which lets the write through.
		add_filter( 'add_post_metadata', $fail, 11, 3 );
		$result = $rules->replace( array( $this->row( array( 'starts_on' => '2027-01-08' ) ), $this->row() ) );
		remove_filter( 'add_post_metadata', $fail, 11 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_rules_not_saved', $result->get_error_code() );
		$this->assertSame( $before, $this->stored( $post_id ), 'The schedule is as it was.' );
	}

	/**
	 * A failed delete changes nothing, and a failed restore says the schedule may be incomplete.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::clear_rows
	 * @covers ::add_rows
	 *
	 * @return void
	 */
	public function test_write_reports_delete_and_restore_failures(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace( array( $this->row() ) );

		$before    = $this->stored( $post_id );
		$no_delete = static fn( $check, $object_id, $meta_key ) => Rules::META_KEY === $meta_key ? false : $check;

		// Priority 11: after the rule guard at 10, which lets the write through.
		add_filter( 'delete_post_metadata', $no_delete, 11, 3 );
		$result = $rules->replace( array( $this->row( array( 'starts_on' => '2027-01-08' ) ) ) );
		remove_filter( 'delete_post_metadata', $no_delete, 11 );

		$this->assertSame( 'gatherpress_rules_not_saved', $result->get_error_code() );
		$this->assertSame( $before, $this->stored( $post_id ), 'Nothing was added on top of the old rows.' );

		$calls  = 0;
		$no_add = static function ( $check, $object_id, $meta_key ) use ( &$calls ) {
			// The first new row saves, the second fails, and the restore fails too.
			return Rules::META_KEY === $meta_key && 2 <= ++$calls ? false : $check;
		};

		add_filter( 'add_post_metadata', $no_add, 11, 3 );
		$result = $rules->replace( array( $this->row( array( 'starts_on' => '2027-01-08' ) ), $this->row() ) );
		remove_filter( 'add_post_metadata', $no_add, 11 );

		$this->assertSame( 'gatherpress_rules_lost', $result->get_error_code() );
	}

	/**
	 * The locked writes, the first-publish flag, saved-date upkeep and the seed check.
	 *
	 * @since TBD
	 *
	 * @covers ::locked
	 * @covers ::replace_rows
	 * @covers ::keep_saved_dates
	 * @covers ::seed_rows
	 *
	 * @return void
	 */
	public function test_locked_writes_and_helpers(): void {
		$post_id = $this->event( 'publish' );
		$rules   = ( new Event( $post_id ) )->rules();
		$past    = $this->row( array( 'starts_on' => '2020-01-10' ) );

		$this->save_dates( $post_id, '2020-01-10 20:00:00', '2020-01-10 22:00:00' );

		$this->assertIsArray( $rules->seed_rows(), 'A whole-minute saved date can be a rule.' );
		$this->assertInstanceOf(
			WP_Error::class,
			Utility::invoke_hidden_method( $rules, 'replace_rows', array( array( $past ), false ) ),
			'A published event with past occurrences is refused.'
		);
		$this->assertTrue(
			Utility::invoke_hidden_method( $rules, 'replace_rows', array( array( $past ), true ) ),
			'Unless the caller decided before publishing.'
		);
		$wrote = static fn(): bool => true;

		$this->assertTrue( Utility::invoke_hidden_method( $rules, 'locked', array( $wrote ) ), 'Runs the write.' );

		$this->save_dates( $post_id, '2030-01-10 20:00:00', '2030-01-10 22:00:00' );
		$rules->keep_saved_dates();

		$this->assertSame( '2020-01-10 20:00:00', $this->saved( $post_id )[0], 'Back on the series start.' );
		$this->assertIsArray( $rules->seed_rows(), 'An event with rules needs no seed.' );

		$one_off = $this->event( 'publish' );

		$this->save_dates( $one_off, '2020-01-10 20:00:30', '2020-01-10 22:00:00' );
		( new Event( $one_off ) )->rules()->keep_saved_dates();

		$this->assertSame( '2020-01-10 20:00:30', $this->saved( $one_off )[0], 'Without rules, the saved dates stay.' );
		$this->assertInstanceOf( WP_Error::class, ( new Event( $one_off ) )->rules()->seed_rows(), 'Seconds.' );
	}

	/**
	 * A published series with past rules can't be replaced, even after its saved dates move ahead.
	 *
	 * @since TBD
	 *
	 * @covers ::replace_rows
	 * @covers ::has_past_rules
	 *
	 * @return void
	 */
	public function test_replace_refuses_past_rules(): void {
		$post_id = $this->event( 'publish' );

		Utility::invoke_hidden_method(
			( new Event( $post_id ) )->rules(),
			'replace_rows',
			array( array( $this->row( array( 'starts_on' => '2020-01-10' ) ) ), true )
		);
		$this->save_dates( $post_id, '2030-01-10 20:00:00', '2030-01-10 22:00:00' );

		$rules  = ( new Event( $post_id ) )->rules();
		$result = $rules->replace( array( $this->row( array( 'starts_on' => '2030-01-10' ) ) ) );

		$this->assertTrue( Utility::invoke_hidden_method( $rules, 'has_past_rules' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( '2020-01-10', $rules->all()[0]->starts_on->format( 'Y-m-d' ), 'The rules stay.' );
	}

	/**
	 * Each path of a schedule change, called directly since the lock runs it in a closure.
	 *
	 * @since TBD
	 *
	 * @covers ::change_rows
	 *
	 * @return void
	 */
	public function test_change_rows(): void {
		$post_id = $this->event();
		$rules   = ( new Event( $post_id ) )->rules();
		$change  = static fn( string $date, array $rows ): mixed => Utility::invoke_hidden_method(
			$rules,
			'change_rows',
			array( $date, $rows )
		);

		$rules->replace( array( $this->row( array( 'starts_on' => '2099-01-08' ) ) ) );

		$this->assertSame( 'gatherpress_rules_invalid_date', $change( 'soon', array() )->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $change( '2099-03-01', array( array( 'rrule' => 'FREQ=HOURLY' ) ) ) );
		$this->assertTrue( $change( '2099-03-01', array( $this->row( array( 'starts_on' => '2099-03-01' ) ) ) ) );
		$this->assertCount( 2, $this->stored( $post_id ), 'The old rule ends, the new one starts.' );

		$published = $this->event( 'publish' );
		$started   = ( new Event( $published ) )->rules();

		$old = array( $this->row( array( 'starts_on' => '2020-01-10' ) ) );
		$new = array( $this->row( array( 'starts_on' => '2020-02-01' ) ) );

		Utility::invoke_hidden_method( $started, 'replace_rows', array( $old, true ) );

		$past = Utility::invoke_hidden_method( $started, 'change_rows', array( '2020-02-01', $new ) );

		$this->assertSame( 'gatherpress_rules_past_change', $past->get_error_code() );
	}

	/**
	 * Rules in different timezones can't be in effect together, so no two occurrences share an ID.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::has_shared_keys
	 *
	 * @return void
	 */
	public function test_rules_in_different_timezones(): void {
		$rules  = ( new Event( $this->event() ) )->rules();
		$london = array(
			'timezone'  => 'Europe/London',
			'starts_on' => '2027-01-09',
		);
		$early  = $this->row( array( 'ends_on' => '2027-01-08' ) );
		$later  = $this->row( $london );
		$once   = $this->row( array( 'rrule' => null ) );

		$clash = $rules->replace( array( $this->row(), $later ) );

		$this->assertSame( 'gatherpress_rules_shared_keys', $clash->get_error_code() );
		$this->assertTrue( $rules->replace( array( $early, $later ) ), 'One after the other.' );
		$this->assertTrue( $rules->replace( array( $later, $early ) ), 'In either order.' );
		$this->assertTrue( $rules->replace( array( $once, $later ) ), 'A single occurrence ends the day it starts.' );
		$this->assertTrue(
			$rules->replace( array( $this->row(), $this->row( array( 'starts_on' => '2027-01-08' ) ) ) ),
			'One timezone.'
		);
	}

	/**
	 * An event's rules are parsed once per request, however many event objects read them.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::parse
	 *
	 * @return void
	 */
	public function test_all_is_parsed_once_per_request(): void {
		$post_id = $this->event();

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $this->row() ) ) );

		$first  = ( new Event( $post_id ) )->rules()->all();
		$second = ( new Event( $post_id ) )->rules()->all();

		$this->assertCount( 1, $first );
		$this->assertSame( $first[0], $second[0], 'The same rule object is shared.' );
	}

	/**
	 * A new read has the current rules after each way their rows can change.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::parse
	 *
	 * @return void
	 */
	public function test_all_reflects_every_write(): void {
		$post_id = $this->event();
		$starts  = static fn(): array => array_map(
			static fn( Rule $rule ): string => $rule->starts_on->format( 'Y-m-d' ),
			( new Event( $post_id ) )->rules()->all()
		);

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		$this->assertSame( array( '2026-12-11' ), $starts() );

		( new Event( $post_id ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2027-01-08' ) ) ) );
		$this->assertSame( array( '2027-01-08' ), $starts(), 'After replace().' );

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		$added = $this->row( array( 'starts_on' => '2027-06-11' ) );

		add_post_meta( $post_id, Rules::META_KEY, $added );
		$this->assertSame( array( '2027-01-08', '2027-06-11' ), $starts(), 'After a direct add.' );

		$updated = $this->row( array( 'starts_on' => '2027-07-09' ) );

		update_post_meta( $post_id, Rules::META_KEY, $updated, $added );
		$this->assertSame( array( '2027-01-08', '2027-07-09' ), $starts(), 'After a direct update.' );

		delete_post_meta( $post_id, Rules::META_KEY, $updated );
		$this->assertSame( array( '2027-01-08' ), $starts(), 'After a direct delete.' );

		delete_post_meta_by_key( Rules::META_KEY );
		$this->assertSame( array(), $starts(), 'After a delete for every post.' );
	}

	/**
	 * Rules read inside a write that is undone don't outlive it.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::parse
	 *
	 * @return void
	 */
	public function test_all_reflects_rollback(): void {
		$post_id = $this->event();
		$starts  = static fn(): string => ( new Event( $post_id ) )->rules()->all()[0]->starts_on->format( 'Y-m-d' );
		$inside  = '';

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		$result = ( new Schedule_Transaction( $post_id ) )->run(
			function () use ( $post_id, $starts, &$inside ): bool {
				update_post_meta( $post_id, Rules::META_KEY, $this->row( array( 'starts_on' => '2027-01-08' ) ) );

				$inside = $starts();

				return false;
			}
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( '2027-01-08', $inside, 'The write is read while it runs.' );
		$this->assertSame( '2026-12-11', $starts(), 'The old rules are back once it is undone.' );
	}

	/**
	 * Parsed rules follow the limit on times of day, and only so many rows are kept.
	 *
	 * @since TBD
	 *
	 * @covers ::parse
	 *
	 * @return void
	 */
	public function test_parse(): void {
		$row   = $this->row( array( 'times' => array( '18:00', '20:00' ) ) );
		$parse = static fn( int $post_id, int $count = 1 ): array => Utility::invoke_hidden_static_method(
			Rules::class,
			'parse',
			array( $post_id, array_fill( 0, $count, $row ) )
		);
		$kept  = static fn(): array => array_keys( Utility::get_hidden_static_property( Rules::class, 'parsed' ) );

		Utility::set_and_get_hidden_static_property( Rules::class, 'parsed', array() );

		$first = $parse( 1 );

		$this->assertCount( 1, $first );
		$this->assertSame( $first, $parse( 1 ) );

		$one = static fn(): int => 1;

		add_filter( 'gatherpress_event_rule_max_times', $one );
		$this->assertSame( array(), $parse( 1 ), 'A lower limit makes the rule invalid.' );
		remove_filter( 'gatherpress_event_rule_max_times', $one );
		$this->assertCount( 1, $parse( 1 ) );

		$parse( 2, 2 );
		$parse( 3, Rules::MAX_PARSED - 3 );
		$this->assertSame( array( 1, 2, 3 ), $kept(), 'All are kept up to the limit.' );

		$parse( 4, 2 );
		$this->assertSame( array( 3, 4 ), $kept(), 'The oldest are dropped until the rest fit.' );

		$this->assertCount( Rules::MAX_PARSED + 1, $parse( 5, Rules::MAX_PARSED + 1 ) );
		$this->assertSame( array( 5 ), $kept(), 'An event over the limit on its own is kept alone.' );
	}

	/**
	 * Two sites' events with the same post ID each have their own rules.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::all
	 * @covers ::parse
	 *
	 * @return void
	 */
	public function test_all_after_switching_sites(): void {
		$post_id = $this->event();
		$starts  = static fn(): string => ( new Event( $post_id ) )->rules()->all()[0]->starts_on->format( 'Y-m-d' );
		$site_id = $this->factory()->blog->create();

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $this->row() );

		$this->assertSame( '2026-12-11', $starts() );

		switch_to_blog( $site_id );

		$other_id = wp_insert_post(
			array(
				'import_id'  => $post_id,
				'post_title' => 'Other site',
				'post_type'  => Event::POST_TYPE,
			)
		);

		add_post_meta( $post_id, Rules::META_KEY, $this->row( array( 'starts_on' => '2027-01-08' ) ) );

		$other = $starts();

		restore_current_blog();

		$this->assertSame( $post_id, $other_id, 'Both events have the same post ID.' );
		$this->assertSame( '2027-01-08', $other, "The other site's rule." );
		$this->assertSame( '2026-12-11', $starts(), "This site's rule again." );
	}
}
