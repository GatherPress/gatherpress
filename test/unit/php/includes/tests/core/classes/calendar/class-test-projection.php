<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\Projection.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\Date_Range;
use GatherPress\Core\Calendar\Projection;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence_Index;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Projection.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\Projection
 */
class Test_Projection extends Base {

	/**
	 * Start each test with an empty, ready date index.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Index::table() ) );
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		delete_option( Occurrence_Index::STALE_OPTION );
	}

	/**
	 * A published event that repeats from last week.
	 *
	 * @since TBD
	 *
	 * @param string $rrule  How it repeats.
	 * @param string $status The post status.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $rrule = 'FREQ=WEEKLY', string $status = 'publish' ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $status,
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '-7 days' ) ),
					'rrule'     => $rrule,
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
				),
			)
		);

		return $post_id;
	}

	/**
	 * A calendar month some months past the horizon.
	 *
	 * @since TBD
	 *
	 * @param int $months Months past the horizon's month, or before it when negative.
	 *
	 * @return Date_Range The date range.
	 */
	protected function month( int $months ): Date_Range {
		$day = Occurrence_Index::get_instance()->horizon()->modify( 'first day of this month' );
		$day = $day->modify( sprintf( '%+d months', $months ) );

		return Date_Range::from_attributes( array( 'selectedDate' => $day->format( 'Y-m-d' ) ) );
	}

	/**
	 * The calendar's query arguments for events.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $more More arguments.
	 *
	 * @return array<string, mixed> The arguments.
	 */
	protected function args( array $more = array() ): array {
		return array_merge(
			array(
				'post_type'      => Event::POST_TYPE,
				'posts_per_page' => 100,
				'date_query'     => array( array( 'after' => '2000-01-01' ) ),
			),
			$more
		);
	}

	/**
	 * The number of rows in the date index.
	 *
	 * @since TBD
	 *
	 * @return int The count.
	 */
	protected function rows(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Occurrence_Index::table() ) );
	}

	/**
	 * A calendar past the horizon gets each date of a repeating event in its range, and nothing is stored.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::add_entries
	 * @covers ::range
	 * @covers ::series
	 *
	 * @return void
	 */
	public function test_add_entries(): void {
		$daily  = $this->series( 'FREQ=DAILY' );
		$draft  = $this->series( 'FREQ=DAILY', 'draft' );
		$single = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$range  = $this->month( 3 );
		$rows   = $this->rows();

		( new Event( $single ) )->save_datetimes(
			array(
				'datetime_start' => $range->start_date . ' 10:00:00',
				'datetime_end'   => $range->start_date . ' 11:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$known   = array(
			array(
				'post_id'    => $single,
				'occurrence' => null,
			),
		);
		$entries = ( new Projection( $range ) )->add_entries( $known, $this->args() );
		$added   = array_slice( $entries, 1 );
		$days    = array_map(
			static fn( array $entry ): string => substr( $entry['occurrence']['datetime_start'], 0, 10 ),
			$added
		);
		$expect  = array();

		for ( $day = $range->start; $day <= $range->end; $day = $day->modify( '+1 day' ) ) {
			$expect[] = $day->format( 'Y-m-d' );
		}

		$this->assertSame( $known[0], $entries[0], 'The entries it was given come first.' );
		$this->assertSame( $expect, $days, 'Every day in the calendar, and none of the days either side.' );
		$this->assertSame( array( $daily ), array_values( array_unique( array_column( $added, 'post_id' ) ) ) );
		$this->assertNotContains( $draft, array_column( $entries, 'post_id' ), 'A draft isn\'t in the query.' );
		$this->assertSame( '19:00:00', substr( $added[0]['occurrence']['datetime_start'], 11 ) );
		$this->assertSame( 'America/New_York', $added[0]['occurrence']['timezone'] );
		$this->assertSame( $rows + 1, $this->rows(), 'Only the saved event was stored.' );

		// A date the index already gave isn't added again.
		$again = ( new Projection( $range ) )->add_entries( array( $added[0] ), $this->args() );

		$this->assertCount( count( $added ), $again );

		// The calendar's other filters still apply, joined to any meta query of its own.
		add_post_meta( $daily, 'gatherpress_test_flag', '1' );

		$meta    = 'meta_query';
		$flagged = array(
			array(
				'key'   => 'gatherpress_test_flag',
				'value' => '1',
			),
		);
		$missing = array(
			array(
				'key'   => 'gatherpress_test_flag',
				'value' => '2',
			),
		);

		$this->assertCount(
			count( $added ),
			( new Projection( $range ) )->add_entries( array(), $this->args( array( $meta => $flagged ) ) )
		);
		$this->assertSame(
			array(),
			( new Projection( $range ) )->add_entries( array(), $this->args( array( $meta => $missing ) ) )
		);

		// The calendar's entry limit counts these dates too.
		add_filter( 'gatherpress_calendar_posts_per_page', static fn(): int => 3 );

		$this->assertCount( 3, ( new Projection( $range ) )->add_entries( $known, $this->args() ) );
	}

	/**
	 * Nothing is added within the horizon, past the limit, for other post types, or before the index is ready.
	 *
	 * @since TBD
	 *
	 * @covers ::add_entries
	 * @covers ::range
	 *
	 * @return void
	 */
	public function test_add_entries_adds_nothing(): void {
		$this->series( 'FREQ=DAILY' );

		$far = $this->month( 3 );

		$this->assertSame( array(), ( new Projection( $this->month( -3 ) ) )->add_entries( array(), $this->args() ) );
		$this->assertSame( array(), ( new Projection( $this->month( 80 ) ) )->add_entries( array(), $this->args() ) );
		$this->assertSame(
			array(),
			( new Projection( $far ) )->add_entries( array(), $this->args( array( 'post_type' => 'post' ) ) )
		);

		delete_option( Occurrence_Index::SCHEMA_OPTION );

		$this->assertSame( array(), ( new Projection( $far ) )->add_entries( array(), $this->args() ) );
	}

	/**
	 * The range starts a little before the horizon and ends at the limit, allowing for every timezone.
	 *
	 * @since TBD
	 *
	 * @covers ::range
	 *
	 * @return void
	 */
	public function test_range(): void {
		$horizon = Occurrence_Index::get_instance()->horizon();
		$range   = static fn( Date_Range $month ) => Utility::invoke_hidden_method(
			new Projection( $month ),
			'range',
			array()
		);
		$day     = static fn( DateTimeImmutable $moment ): string => $moment->format( 'Y-m-d' );

		$this->assertNull( $range( $this->month( -3 ) ), 'A calendar within the horizon.' );
		$this->assertNull( $range( $this->month( 80 ) ), 'A calendar past the limit.' );

		$at = $range( $this->month( 0 ) );

		$this->assertSame( $day( $horizon->modify( '-7 days' ) ), $day( $at[0] ), 'From a week before the horizon.' );

		$far   = $this->month( 3 );
		$past  = $range( $far );
		$first = new DateTimeImmutable( $far->start_date, new DateTimeZone( 'UTC' ) );
		$last  = new DateTimeImmutable( $far->end_date, new DateTimeZone( 'UTC' ) );

		$this->assertEquals( $first->modify( '-14 hours' ), $past[0], 'Or the calendar\'s first day, if later.' );
		$this->assertEquals( $last->modify( '+1 day +14 hours' ), $past[1], 'To the end of its last day.' );

		add_filter( 'gatherpress_calendar_projection_months', static fn(): int => 15 );

		$capped = $range( $this->month( 3 ) );

		$this->assertEquals( Projection::limit(), $capped[1], 'Or the limit, if sooner.' );
	}

	/**
	 * The limit defaults to 60 months, can be changed, and is never before the horizon.
	 *
	 * @since TBD
	 *
	 * @covers ::limit
	 *
	 * @return void
	 */
	public function test_limit(): void {
		$today = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
		$day   = static fn( DateTimeImmutable $moment ): string => $moment->format( 'Y-m-d' );

		$this->assertSame( $day( $today->modify( '+60 months' ) ), $day( Projection::limit() ) );

		add_filter( 'gatherpress_calendar_projection_months', static fn(): int => 24 );
		$this->assertSame( $day( $today->modify( '+24 months' ) ), $day( Projection::limit() ) );

		add_filter( 'gatherpress_calendar_projection_months', static fn(): int => 0, 11 );
		$this->assertSame(
			$day( Occurrence_Index::get_instance()->horizon() ),
			$day( Projection::limit() ),
			'Never before the horizon.'
		);
	}

	/**
	 * Only a repeating event's date at or past the horizon was worked out.
	 *
	 * @since TBD
	 *
	 * @covers ::is_projected
	 *
	 * @return void
	 */
	public function test_is_projected(): void {
		$series  = $this->series();
		$single  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$horizon = Occurrence_Index::get_instance()->horizon();
		$date    = static fn( string $modify ): array => array(
			'datetime_start_gmt' => $horizon->modify( $modify )->format( Event::DATETIME_FORMAT ),
		);

		$this->assertTrue( Projection::is_projected( $series, $date( '+1 month' ) ) );
		$this->assertFalse( Projection::is_projected( $series, $date( '-1 month' ) ), 'A date the index holds.' );
		$this->assertFalse( Projection::is_projected( $single, $date( '+1 month' ) ), 'An event with one date.' );
		$this->assertFalse( Projection::is_projected( $series, null ), 'An entry without a date.' );
		$this->assertFalse( Projection::is_projected( $series, array() ) );
		$this->assertFalse( Projection::is_projected( $series, array( 'datetime_start_gmt' => '' ) ) );
		$this->assertFalse( Projection::is_projected( $series, array( 'datetime_start_gmt' => 5 ) ) );
	}

	/**
	 * A calendar's Next link stops past the limit, unless an event that is stored whole comes later.
	 *
	 * @since TBD
	 *
	 * @covers ::continues_after
	 *
	 * @return void
	 */
	public function test_continues_after(): void {
		$this->series();

		$near = $this->month( 1 );
		$far  = $this->month( Projection::LIMIT_MONTHS );

		$this->assertTrue( Projection::continues_after( $near, Event::POST_TYPE ), 'Before the limit.' );
		$this->assertTrue( Projection::continues_after( $far, 'post' ), 'A calendar of posts has no limit.' );
		$this->assertFalse(
			Projection::continues_after( $far, Event::POST_TYPE ),
			'Past the limit a repeating event has nothing to show.'
		);

		$single = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$start  = $far->end->modify( '+3 months' )->setTime( 12, 0 );

		( new Event( $single ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( Event::DATETIME_FORMAT ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( Event::DATETIME_FORMAT ),
				'timezone'       => 'UTC',
			)
		);

		$this->assertTrue(
			Projection::continues_after( $far, Event::POST_TYPE ),
			'An event with one date past the limit is still there to reach.'
		);
		$later = Date_Range::from_attributes(
			array( 'selectedDate' => $start->modify( '+1 month' )->format( 'Y-m-d' ) )
		);

		$this->assertFalse( Projection::continues_after( $later, Event::POST_TYPE ), 'Nothing comes after it.' );
	}
}
