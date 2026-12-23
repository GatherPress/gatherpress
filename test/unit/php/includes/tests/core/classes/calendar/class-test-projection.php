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
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Occurrence;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Projection.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\Projection
 */
class Test_Projection extends Base {

	/**
	 * Start each test with an empty, ready occurrence index.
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
	 * The number of rows in the occurrence index.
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
	 * A calendar past the horizon gets each occurrence of a repeating event in its range, and nothing is stored.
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

		// An occurrence the index already gave isn't added again.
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

		// The calendar's entry limit counts these occurrences too.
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

		$overlap = $horizon->modify( sprintf( '-%d days', Projection::OVERLAP_DAYS ) );
		$opens   = ( new DateTimeImmutable( $this->month( 0 )->start_date, new DateTimeZone( 'UTC' ) ) )
			->modify( '-14 hours' );

		// Whichever is later, on any day of the month this runs.
		$this->assertSame(
			$day( max( $overlap, $opens ) ),
			$day( $at[0] ),
			'From a while before the horizon, or the calendar\'s first day.'
		);
		$this->assertSame(
			$day( $overlap ),
			$day( $range( $this->month( -1 ) )[0] ?? $overlap ),
			'A calendar of the month before starts where the overlap does, if it reaches the horizon.'
		);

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
		$this->assertFalse(
			Projection::is_projected( $series, $date( '-1 month' ) ),
			'An occurrence the index holds.'
		);
		$this->assertFalse( Projection::is_projected( $single, $date( '+1 month' ) ), 'An event with one occurrence.' );
		$far   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start = $horizon->modify( '+2 months' )->setTime( 19, 0 );

		( new Event( $far ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 90,
				),
			)
		);

		$at = static fn( DateTimeImmutable $moment ): array => array(
			'datetime_start_gmt' => $moment->format( Event::DATETIME_FORMAT ),
		);

		$this->assertFalse(
			Projection::is_projected( $far, $at( $start ) ),
			'The first occurrence of a series is in the index, however far ahead.'
		);
		$this->assertTrue( Projection::is_projected( $far, $at( $start->modify( '+7 days' ) ) ), 'Its next isn\'t.' );
		$this->assertFalse( Projection::is_projected( $series, null ), 'An entry without an occurrence.' );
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

		$near   = $this->month( 1 );
		$far    = $this->month( Projection::LIMIT_MONTHS );
		$events = array(
			'post_type'  => Event::POST_TYPE,
			'date_query' => array(
				array(
					'after'     => '2000-01-01 00:00:00',
					'before'    => '2000-01-31 23:59:59',
					'inclusive' => true,
					'column'    => 'datetime_start',
				),
			),
		);

		$this->assertTrue( Projection::continues_after( $near, $events ), 'Before the limit.' );
		$this->assertTrue( Projection::continues_after( $far, array() ), 'A calendar of posts has no limit.' );
		$this->assertFalse(
			Projection::continues_after( $far, $events ),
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
			Projection::continues_after( $far, $events ),
			'An event with one occurrence past the limit is still there to reach.'
		);
		$this->assertTrue(
			Projection::continues_after( $far, array( 'post_type' => Event::POST_TYPE ) ),
			'Without an occurrence clause to start from.'
		);
		$this->assertFalse(
			Projection::continues_after( $far, array_merge( $events, array( 'post_status' => 'future' ) ) ),
			'The calendar\'s own query decides, so an event it doesn\'t show doesn\'t count.'
		);

		$later = Date_Range::from_attributes(
			array( 'selectedDate' => $start->modify( '+1 month' )->format( 'Y-m-d' ) )
		);

		$this->assertFalse( Projection::continues_after( $later, $events ), 'Nothing comes after it.' );
	}

	/**
	 * An occurrence shows if its own days reach the calendar's, whenever it began.
	 *
	 * @since TBD
	 *
	 * @covers ::shows
	 *
	 * @return void
	 */
	public function test_shows(): void {
		$range      = $this->month( 2 );
		$projection = new Projection( $range );
		$date       = static fn( string $start, string $end ): Occurrence => new Occurrence(
			1,
			'x',
			$range->start->modify( $start ),
			$range->start->modify( $end )
		);
		$shows      = static fn( Occurrence $occurrence ): bool => Utility::invoke_hidden_method(
			$projection,
			'shows',
			array( $occurrence )
		);

		$this->assertTrue( $shows( $date( '+1 day', '+1 day +1 hour' ) ) );
		$this->assertTrue( $shows( $date( '-1 day', '+1 day' ) ), 'It began before the calendar and still runs.' );
		$this->assertTrue( $shows( $date( '+0 days', '+0 days' ) ), 'An occurrence without a length.' );
		$this->assertFalse( $shows( $date( '-1 day', '+0 days' ) ), 'It ended as the first day began.' );
		$this->assertFalse( $shows( $date( '-2 days', '-1 day' ) ) );
		$this->assertFalse( $shows( $date( '+2 months', '+2 months +1 hour' ) ), 'It begins after the last day.' );
	}

	/**
	 * More entries than a calendar shows are cut to the earliest, wherever they came from.
	 *
	 * @since TBD
	 *
	 * @covers ::within_limit
	 * @covers ::add_entries
	 *
	 * @return void
	 */
	public function test_within_limit(): void {
		$entry   = static fn( int $post_id, ?string $start ): array => array(
			'post_id'    => $post_id,
			'occurrence' => null === $start ? null : array( 'datetime_start_gmt' => $start ),
		);
		$entries = array(
			$entry( 3, '2030-01-25 10:00:00' ),
			$entry( 2, '2030-01-02 10:00:00' ),
			$entry( 1, '2030-01-02 10:00:00' ),
			$entry( 4, '2030-01-01 10:00:00' ),
		);
		$limit   = static fn(): int => 3;

		$this->assertSame(
			$entries,
			Utility::invoke_hidden_method( new Projection( $this->month( 1 ) ), 'within_limit', array( $entries ) ),
			'Within the limit, the order stays.'
		);

		add_filter( 'gatherpress_calendar_posts_per_page', $limit );

		$this->assertSame(
			array( $entries[3], $entries[2], $entries[1] ),
			Utility::invoke_hidden_method( new Projection( $this->month( 1 ) ), 'within_limit', array( $entries ) ),
			'Past it, the latest goes.'
		);
		$this->assertSame(
			array( $entry( 9, null ), $entries[3], $entries[2] ),
			Utility::invoke_hidden_method(
				new Projection( $this->month( 1 ) ),
				'within_limit',
				array( array_merge( $entries, array( $entry( 9, null ) ) ) )
			),
			'An entry without an occurrence sorts first.'
		);

		// An occurrence in the calendar's last week, from the index, gives way to the occurrences worked out before it.
		$post_id = $this->series( 'FREQ=DAILY' );
		$range   = $this->month( 2 );
		$late    = $entry( $post_id + 100, $range->end->modify( '-2 days' )->format( Event::DATETIME_FORMAT ) );
		$added   = ( new Projection( $range ) )->add_entries( array( $late ), $this->args() );

		remove_filter( 'gatherpress_calendar_posts_per_page', $limit );

		$this->assertCount( 3, $added );
		$this->assertSame( array( $post_id, $post_id, $post_id ), array_column( $added, 'post_id' ) );
	}

	/**
	 * Every repeating event is read, however many a calendar shows.
	 *
	 * @since TBD
	 *
	 * @covers ::series
	 *
	 * @return void
	 */
	public function test_series_reads_every_batch(): void {
		$post_ids = array();

		for ( $count = 0; $count <= Projection::BATCH; $count++ ) {
			$post_ids[] = $this->series();
		}

		$this->assertSame(
			$post_ids,
			Utility::invoke_hidden_method(
				new Projection( $this->month( 1 ) ),
				'series',
				array( $this->args( array( 'posts_per_page' => 2 ) ) )
			)
		);
	}
}
