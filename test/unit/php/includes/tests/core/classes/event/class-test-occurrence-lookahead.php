<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence_Lookahead.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence_Index;
use GatherPress\Core\Event\Occurrence_Lookahead;
use GatherPress\Core\Event\Query;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Query;

/**
 * Class Test_Occurrence_Lookahead.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence_Lookahead
 */
class Test_Occurrence_Lookahead extends Base {

	/**
	 * Start each test with an empty, ready index, nothing noted and time to index every series in one view.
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
		delete_option( Occurrence_Lookahead::THROUGH_OPTION );
		add_filter( 'gatherpress_event_occurrence_index_browse_budget', array( $this, 'an_hour' ) );
	}

	/**
	 * A budget no test runs out of.
	 *
	 * @since TBD
	 *
	 * @return int The seconds.
	 */
	public function an_hour(): int {
		return HOUR_IN_SECONDS;
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Lookahead::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'pre_get_posts',
				'priority' => 11,
				'callback' => array( $instance, 'prepare_query' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * A local date some days from now.
	 *
	 * @since TBD
	 *
	 * @param int $days Days from today.
	 *
	 * @return DateTimeImmutable The date in New York.
	 */
	protected function soon( int $days ): DateTimeImmutable {
		return new DateTimeImmutable( sprintf( 'today +%d days', $days ), new DateTimeZone( 'America/New_York' ) );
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
	 * A weekly rule row.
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
				'starts_on' => '2026-01-05',
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'America/New_York',
				'duration'  => 90,
			),
			$changes
		);
	}

	/**
	 * A published weekly series that started two weeks ago.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
		$post_id = $this->event( 'publish' );

		( new Event( $post_id ) )->rules()->replace(
			array( $this->row( array( 'starts_on' => $this->soon( -14 )->format( 'Y-m-d' ) ) ) )
		);

		return $post_id;
	}

	/**
	 * An event's index rows, earliest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, array<string, string>> The rows.
	 */
	protected function rows( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE post_id = %d ORDER BY datetime_start_gmt',
				Occurrence_Index::table(),
				$post_id
			),
			ARRAY_A
		);
	}

	/**
	 * An event's index keys, earliest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The keys.
	 */
	protected function keys( int $post_id ): array {
		return array_column( $this->rows( $post_id ), 'recurrence_id' );
	}

	/**
	 * The start of an event's last row.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return DateTimeImmutable The start, in UTC.
	 */
	protected function last( int $post_id ): DateTimeImmutable {
		$rows = $this->rows( $post_id );

		return new DateTimeImmutable( (string) end( $rows )['datetime_start_gmt'], new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Run a callback while queries containing some text fail.
	 *
	 * @since TBD
	 *
	 * @param string   $needle   Text in the queries to break.
	 * @param callable $callback The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	protected function while_broken( string $needle, callable $callback ): mixed {
		global $wpdb;

		$break      = static fn( string $query ): string => str_contains( $query, $needle ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );
		$result = $callback();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		return $result;
	}

	/**
	 * Run a callback while the queries a check picks fail.
	 *
	 * @since TBD
	 *
	 * @param callable $fails    Whether a query fails, given the query.
	 * @param callable $callback The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	protected function while_failing( callable $fails, callable $callback ): mixed {
		global $wpdb;

		$break      = static fn( string $query ): string => $fails( $query ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );
		$result = $callback();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		return $result;
	}

	/**
	 * A view past the horizon indexes every published series' dates that far ahead, once, and the daily run drops them.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::extend_all
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend_rows
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend
	 * @covers \GatherPress\Core\Event\Occurrence_Index::repeating
	 *
	 * @return void
	 */
	public function test_extend_through(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$series    = $this->series();
		$draft     = $this->event();

		( new Event( $draft ) )->rules()->replace(
			array( $this->row( array( 'starts_on' => $this->soon( -14 )->format( 'Y-m-d' ) ) ) )
		);

		$full       = $this->keys( $series );
		$draft_keys = $this->keys( $draft );
		$horizon    = $index->horizon();
		$until      = $horizon->modify( '+3 months' );

		$this->assertLessThan( $horizon, $this->last( $series ), 'The rows start out ending at the horizon.' );

		wp_cache_set( 'last_changed', 'before', 'posts' );
		$lookahead->extend_through( $until );

		$keys = $this->keys( $series );

		$this->assertSame( $full, array_slice( $keys, 0, count( $full ) ), 'Earlier rows stay.' );
		$this->assertGreaterThanOrEqual( count( $full ) + 12, count( $keys ), 'About 13 more weeks are indexed.' );
		$this->assertLessThan( $until, $this->last( $series ), 'No date at or past the moment asked for.' );
		$this->assertGreaterThanOrEqual( $until->modify( '-7 days' ), $this->last( $series ), 'Up to a week before.' );
		$this->assertSame( $draft_keys, $this->keys( $draft ), 'A draft is skipped.' );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'How far ahead is noted.'
		);
		$this->assertNotSame( 'before', wp_cache_get( 'last_changed', 'posts' ), 'Cached queries see the new dates.' );

		$reads = 0;
		$count = static function ( array $occurrences ) use ( &$reads ): array {
			++$reads;

			return $occurrences;
		};

		add_filter( 'gatherpress_event_occurrences', $count );
		$lookahead->extend_through( $until );
		$lookahead->extend_through( $until->modify( '-1 month' ) );
		$lookahead->extend_through( $horizon->modify( '-1 day' ) );
		remove_filter( 'gatherpress_event_occurrences', $count );

		$this->assertSame( 0, $reads, 'Nothing is read again for a range already indexed.' );

		$further = $until->modify( '+1 month' );

		$lookahead->extend_through( $further );

		$this->assertGreaterThan( count( $keys ), count( $this->keys( $series ) ), 'A view further ahead adds more.' );
		$this->assertSame(
			$further->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'The note moves on.'
		);

		$index->extend();

		$this->assertSame( $full, $this->keys( $series ), 'The daily run drops the dates past the horizon.' );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'And the note, so a view adds them.' );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$lookahead->extend_through( $until );

		$this->assertSame( $full, $this->keys( $series ), 'Nothing is written before the index is ready.' );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ) );
	}

	/**
	 * A view far ahead indexes dates only as far as the browse limit.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::browse_limit
	 *
	 * @return void
	 */
	public function test_extend_through_stops_at_the_browse_limit(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$series    = $this->series();
		$months    = static fn(): int => 14;

		add_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );
		$limit = $lookahead->browse_limit();
		$lookahead->extend_through( $limit->modify( '+10 years' ) );
		remove_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );

		$this->assertLessThan( $limit, $this->last( $series ), 'No date past the limit.' );
		$this->assertGreaterThanOrEqual( $limit->modify( '-7 days' ), $this->last( $series ), 'Up to a week before.' );
		$this->assertSame(
			$limit->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'The limit is noted.'
		);
	}

	/**
	 * The browse limit defaults to 60 months, can be changed, and is never before the horizon.
	 *
	 * @since TBD
	 *
	 * @covers ::browse_limit
	 *
	 * @return void
	 */
	public function test_browse_limit(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$today     = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
		$day       = static fn( DateTimeImmutable $moment ): string => $moment->format( 'Y-m-d' );

		$this->assertEquals( $today->modify( '+60 months' ), $lookahead->browse_limit(), 'From the start of the day.' );

		$months = static fn(): int => 24;

		add_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );
		$this->assertEquals( $today->modify( '+24 months' ), $lookahead->browse_limit() );
		remove_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );

		$months = static fn(): int => 0;

		add_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );
		$this->assertSame( $day( $index->horizon() ), $day( $lookahead->browse_limit() ), 'Never before the horizon.' );
		remove_filter( 'gatherpress_event_occurrence_index_browse_limit', $months );
	}

	/**
	 * A view past the horizon notes nothing if the series can't be listed, and a failed write marks the index unready.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::extend_all
	 *
	 * @return void
	 */
	public function test_extend_through_failures(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$series    = $this->series();
		$until     = $index->horizon()->modify( '+3 months' );
		$keys      = $this->keys( $series );

		$this->while_broken( 'ORDER BY e.post_id LIMIT', static fn() => $lookahead->extend_through( $until ) );

		$this->assertSame( $keys, $this->keys( $series ), 'Nothing is added when the series can\'t be listed.' );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'Nor noted.' );
		$this->assertTrue( $index->is_ready(), 'A failed read leaves the index as it was.' );

		$this->while_broken( 'INSERT IGNORE INTO', static fn() => $lookahead->extend_through( $until ) );

		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'A failed write is not noted.' );
		$this->assertFalse( $index->is_ready(), 'It marks the index unready.' );
	}

	/**
	 * A series without rows is rebuilt, then indexed as far ahead as the view reaches.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend_rows
	 *
	 * @return void
	 */
	public function test_extend_through_rebuilds_a_series_without_rows(): void {
		global $wpdb;

		$index  = Occurrence_Index::get_instance();
		$series = $this->series();
		$until  = $index->horizon()->modify( '+3 months' );
		$keys   = $this->keys( $series );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Occurrence_Index::table(), array( 'post_id' => $series ) );
		Occurrence_Lookahead::get_instance()->extend_through( $until );

		$this->assertSame( $keys, array_slice( $this->keys( $series ), 0, count( $keys ) ), 'From its first date.' );
		$this->assertGreaterThan( $index->horizon(), $this->last( $series ), 'Its dates reach past the horizon.' );
		$this->assertLessThan( $until, $this->last( $series ) );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Occurrence_Index::table(), array( 'post_id' => $series ) );

		$this->assertTrue( $index->extend_rows( $series ), 'Without a moment, the rebuild alone.' );
		$this->assertLessThan( $index->horizon(), $this->last( $series ) );

		$draft = $this->event();

		$this->assertTrue( $index->extend_rows( $draft, $until ), 'An event without dates has nothing to extend.' );
		$this->assertSame( array(), $this->rows( $draft ) );
	}

	/**
	 * Every batch of series is indexed, and a later batch that can't be listed keeps what came before.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::extend_all
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend
	 * @covers \GatherPress\Core\Event\Occurrence_Index::repeating
	 *
	 * @return void
	 */
	public function test_extend_through_batches(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+3 months' );
		$series    = array();

		for ( $i = 0; $i <= Occurrence_Index::BATCH_SIZE; $i++ ) {
			$series[] = $this->series();
		}

		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( end( $series ) ), 'The series in the second batch too.' );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);

		// A batch after the first can't be listed.
		$later = static fn( string $query ): bool => str_contains( $query, 'ORDER BY e.post_id LIMIT' )
			&& ! str_contains( $query, 'e.post_id > 0' );
		// The daily run, both batches, trims the rows back to the horizon.
		$trim = static function () use ( $index, $series ): void {
			$index->extend();
			$index->extend( $series[ Occurrence_Index::BATCH_SIZE - 1 ] );
		};

		$trim();
		wp_cache_set( 'last_changed', 'before', 'posts' );
		$this->while_failing( $later, static fn() => $lookahead->extend_through( $until ) );

		$this->assertGreaterThan( $horizon, $this->last( $series[0] ), 'The first batch is indexed.' );
		$this->assertLessThan( $horizon, $this->last( end( $series ) ), 'The second isn\'t.' );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'So nothing is noted.' );
		$this->assertNotSame( 'before', wp_cache_get( 'last_changed', 'posts' ), 'Cached queries see the new dates.' );
		$this->assertTrue( $index->is_ready() );

		// A write in the first batch fails, then the second can't be listed.
		$trim();
		$this->while_failing(
			static fn( string $query ): bool => $later( $query ) || str_contains( $query, 'INSERT IGNORE INTO' ),
			static fn() => $lookahead->extend_through( $until )
		);

		$this->assertFalse( $index->is_ready(), 'The failed write marks the index unready.' );
	}

	/**
	 * A last batch that is exactly full is followed by an empty one, and every series is indexed.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_all
	 *
	 * @return void
	 */
	public function test_extend_through_full_last_batch(): void {
		$index  = Occurrence_Index::get_instance();
		$until  = $index->horizon()->modify( '+3 months' );
		$series = array();

		for ( $i = 0; $i < Occurrence_Index::BATCH_SIZE; $i++ ) {
			$series[] = $this->series();
		}

		Occurrence_Lookahead::get_instance()->extend_through( $until );

		$this->assertGreaterThan( $index->horizon(), $this->last( end( $series ) ) );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);
	}

	/**
	 * A view that runs out of time notes the series it stopped after, and later views carry on from there.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::extend_all
	 * @covers ::read_note
	 * @covers ::claim
	 *
	 * @return void
	 */
	public function test_extend_through_stops_when_the_budget_runs_out(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+3 months' );
		$noted     = $until->format( Event::DATETIME_FORMAT );
		$series    = array( $this->series(), $this->series(), $this->series() );

		add_filter( 'gatherpress_event_occurrence_index_browse_budget', '__return_zero', 11 );
		wp_cache_set( 'last_changed', 'before', 'posts' );
		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $series[0] ), 'One series is indexed even with no time.' );
		$this->assertLessThan( $horizon, $this->last( $series[1] ), 'The view stops before the next.' );
		$this->assertSame(
			$noted . '|' . $series[0],
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'The series it stopped after is noted.'
		);
		$this->assertNotSame( 'before', wp_cache_get( 'last_changed', 'posts' ), 'Cached queries see the new dates.' );

		// A nearer view carries the walk on to where it was going.
		$lookahead->extend_through( $horizon->modify( '+1 month' ) );

		$this->assertGreaterThan( $until->modify( '-7 days' ), $this->last( $series[1] ), 'As far as the first view.' );
		$this->assertLessThan( $horizon, $this->last( $series[2] ) );
		$this->assertSame( $noted . '|' . $series[1], get_option( Occurrence_Lookahead::THROUGH_OPTION ) );

		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $series[2] ) );
		$this->assertSame( $noted, get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'The last view finishes.' );

		// A view further ahead than a walk that stopped starts again, since no series is indexed that far.
		$further = $until->modify( '+3 months' );

		update_option( Occurrence_Lookahead::THROUGH_OPTION, $noted . '|' . $series[1], false );
		$lookahead->extend_through( $further );

		$this->assertGreaterThan( $until, $this->last( $series[0] ), 'From the first series.' );
		$this->assertLessThan( $until, $this->last( $series[1] ) );
		$this->assertSame(
			$further->format( Event::DATETIME_FORMAT ) . '|' . $series[0],
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);
	}

	/**
	 * A walk carried on after the browse limit was lowered stops at the new limit, and keeps its place.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::walk
	 *
	 * @return void
	 */
	public function test_extend_through_carries_on_no_further_than_the_browse_limit(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = Occurrence_Index::get_instance()->horizon();
		$first     = $this->series();
		$second    = $this->series();
		$third     = $this->series();

		// A walk to six months past the horizon stopped after the first series, then the limit became 14 months.
		update_option(
			Occurrence_Lookahead::THROUGH_OPTION,
			$horizon->modify( '+6 months' )->format( Event::DATETIME_FORMAT ) . '|' . $first,
			false
		);
		add_filter( 'gatherpress_event_occurrence_index_browse_limit', static fn(): int => 14 );
		add_filter( 'gatherpress_event_occurrence_index_browse_budget', '__return_zero', 11 );

		$limit = $lookahead->browse_limit();

		$lookahead->extend_through( $horizon->modify( '+1 month' ) );

		$this->assertGreaterThan( $horizon, $this->last( $second ), 'The walk carries on after the first series.' );
		$this->assertLessThan( $limit, $this->last( $second ), 'But no further than the limit now allows.' );
		$this->assertLessThan( $horizon, $this->last( $third ) );
		$this->assertSame(
			$limit->format( Event::DATETIME_FORMAT ) . '|' . $second,
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'The limit is what it notes.'
		);
	}

	/**
	 * A view doesn't carry on from a note that a trim deleted, or another view claimed, after it was read.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::claim
	 *
	 * @return void
	 */
	public function test_extend_through_carries_on_only_from_a_note_still_stored(): void {
		global $wpdb;

		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = Occurrence_Index::get_instance()->horizon();
		$until     = $horizon->modify( '+3 months' );
		$first     = $this->series();
		$second    = $this->series();
		$trimmed   = false;
		// The daily run deletes the note just before this view claims it.
		$trim = static function ( string $query ) use ( $wpdb, &$trimmed ): string {
			$claiming = str_starts_with( $query, 'UPDATE' )
				&& str_contains( $query, Occurrence_Lookahead::THROUGH_OPTION );

			if ( ! $trimmed && $claiming ) {
				$trimmed = true;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $wpdb->options, array( 'option_name' => Occurrence_Lookahead::THROUGH_OPTION ) );
			}

			return $query;
		};

		update_option(
			Occurrence_Lookahead::THROUGH_OPTION,
			$until->format( Event::DATETIME_FORMAT ) . '|' . $first,
			false
		);
		add_filter( 'query', $trim );
		$lookahead->extend_through( $until );
		remove_filter( 'query', $trim );

		$this->assertTrue( $trimmed );
		$this->assertLessThan( $horizon, $this->last( $second ), 'Nothing is indexed from where the note stopped.' );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'And nothing is noted.' );

		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $first ), 'The next view starts from the first series.' );
		$this->assertGreaterThan( $horizon, $this->last( $second ) );
	}

	/**
	 * The note reads as a moment, with the series a walk stopped after if it did, and a claim reads as nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::read_note
	 *
	 * @return void
	 */
	public function test_read_note(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$read      = static fn( string $stored ): array => Utility::invoke_hidden_method(
			$lookahead,
			'read_note',
			array( $stored )
		);

		$this->assertSame( array( '2030-01-02 03:04:05', null ), $read( '2030-01-02 03:04:05' ), 'A finished walk.' );
		$this->assertSame( array( '2030-01-02 03:04:05', 12 ), $read( '2030-01-02 03:04:05|12' ), 'One that stopped.' );
		$this->assertSame( array( '', null ), $read( wp_generate_uuid4() ), 'A claim.' );
		$this->assertSame( array( '', null ), $read( '' ), 'No note.' );
	}

	/**
	 * A claim is stored outright for a new walk, and only over the note it read for one that carries on.
	 *
	 * @since TBD
	 *
	 * @covers ::claim
	 *
	 * @return void
	 */
	public function test_claim(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$claim     = static fn( string $stored, bool $resume ): ?string => Utility::invoke_hidden_method(
			$lookahead,
			'claim',
			array( $stored, $resume )
		);
		$note      = '2030-01-02 03:04:05|12';

		$new = $claim( '', false );

		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}$/', (string) $new, 'When, and a token.' );
		$this->assertSame( $new, get_option( Occurrence_Lookahead::THROUGH_OPTION ) );

		$this->assertNull( $claim( $note, true ), 'The note it read is no longer stored.' );
		$this->assertSame( $new, get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'So what is stored stays.' );

		update_option( Occurrence_Lookahead::THROUGH_OPTION, $note, false );

		$carried = $claim( $note, true );

		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}$/', (string) $carried );
		$this->assertSame( $carried, get_option( Occurrence_Lookahead::THROUGH_OPTION ) );

		// A persistent object cache still holds a note whose row another request deleted.
		delete_option( Occurrence_Lookahead::THROUGH_OPTION );
		wp_cache_set( Occurrence_Lookahead::THROUGH_OPTION, $note, 'options' );

		$fresh = $claim( '', false );

		$this->assertSame(
			$fresh,
			Occurrence_Index::get_instance()->stored( Occurrence_Lookahead::THROUGH_OPTION ),
			'The claim is stored all the same.'
		);
	}

	/**
	 * A claim keeps other views from walking for its budget and a margin, and a note or an old claim doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::is_claimed
	 *
	 * @return void
	 */
	public function test_is_claimed(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$claimed   = static fn( string $stored ): bool => Utility::invoke_hidden_method(
			$lookahead,
			'is_claimed',
			array( $stored )
		);
		$token     = wp_generate_uuid4();
		$margin    = HOUR_IN_SECONDS + Occurrence_Lookahead::CLAIM_SECONDS;

		$this->assertTrue( $claimed( time() . ':' . $token ), 'A walk that just started.' );
		$this->assertTrue( $claimed( ( time() - $margin + 60 ) . ':' . $token ), 'One still within its time.' );
		$this->assertFalse( $claimed( ( time() - $margin - 60 ) . ':' . $token ), 'One that died.' );
		$this->assertFalse( $claimed( $token ), 'A token without a time.' );
		$this->assertFalse( $claimed( '2030-01-02 03:04:05' ), 'A note.' );
		$this->assertFalse( $claimed( '2030-01-02 03:04:05|12' ), 'A note of a walk that stopped.' );
		$this->assertFalse( $claimed( '' ), 'Nothing.' );
	}

	/**
	 * A view leaves a walk that is running to finish, takes over from one that died, and trusts the row over a cache.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers ::walk
	 * @covers ::is_claimed
	 *
	 * @return void
	 */
	public function test_extend_through_leaves_a_running_walk_alone(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+3 months' );
		$series    = $this->series();
		$running   = time() . ':' . wp_generate_uuid4();

		update_option( Occurrence_Lookahead::THROUGH_OPTION, $running, false );
		wp_cache_set( 'last_changed', 'before', 'posts' );
		$lookahead->extend_through( $until );

		$this->assertLessThan( $horizon, $this->last( $series ), 'Nothing is indexed while another view is.' );
		$this->assertSame( $running, get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'Its claim stays.' );
		$this->assertSame( 'before', wp_cache_get( 'last_changed', 'posts' ) );

		$died = ( time() - DAY_IN_SECONDS ) . ':' . wp_generate_uuid4();

		update_option( Occurrence_Lookahead::THROUGH_OPTION, $died, false );
		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $series ), 'A claim left by a walk that died is replaced.' );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);

		// The daily run trims the rows and deletes the note, but a persistent object cache still holds it.
		$index->extend();
		wp_cache_set( Occurrence_Lookahead::THROUGH_OPTION, $until->format( Event::DATETIME_FORMAT ), 'options' );
		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $series ), 'The note is read from its row.' );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			$index->stored( Occurrence_Lookahead::THROUGH_OPTION )
		);
	}

	/**
	 * Each way a walk ends, called directly: xdebug doesn't trace these lines through `extend_through()`.
	 *
	 * @since TBD
	 *
	 * @covers ::walk
	 *
	 * @return void
	 */
	public function test_walk(): void {
		global $wpdb;

		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+3 months' );
		$noted     = $until->format( Event::DATETIME_FORMAT );
		$series    = $this->series();
		$walk      = static fn() => Utility::invoke_hidden_method( $lookahead, 'walk', array( $index, $until ) );
		$stored    = static fn() => $index->stored( Occurrence_Lookahead::THROUGH_OPTION );

		$this->while_broken( 'ORDER BY e.post_id LIMIT', $walk );

		$this->assertNull( $stored(), 'A walk that couldn\'t list the series leaves no claim.' );

		// The note to carry on from is deleted just before the walk claims it.
		$trimmed = false;
		$trim    = static function ( string $query ) use ( $wpdb, &$trimmed ): string {
			$claiming = str_starts_with( $query, 'UPDATE' )
				&& str_contains( $query, Occurrence_Lookahead::THROUGH_OPTION );

			if ( ! $trimmed && $claiming ) {
				$trimmed = true;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $wpdb->options, array( 'option_name' => Occurrence_Lookahead::THROUGH_OPTION ) );
			}

			return $query;
		};

		update_option( Occurrence_Lookahead::THROUGH_OPTION, $noted . '|0', false );
		add_filter( 'query', $trim );
		$walk();
		remove_filter( 'query', $trim );

		$this->assertTrue( $trimmed );
		$this->assertLessThan( $horizon, $this->last( $series ), 'Without its note, the walk doesn\'t start.' );

		$walk();

		$this->assertGreaterThan( $horizon, $this->last( $series ) );
		$this->assertSame( $noted, $stored(), 'A finished walk is noted.' );

		$walk();

		$this->assertSame( $noted, $stored(), 'And not walked again.' );

		$index->extend();
		$this->while_broken( 'INSERT IGNORE INTO', $walk );

		$this->assertFalse( $index->is_ready(), 'A failed write marks the index unready.' );
		$this->assertNull( $stored() );
	}

	/**
	 * A view within the horizon doesn't read the note, and a finished build leaves no note or claim behind.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers \GatherPress\Core\Event\Occurrence_Index::build_batch
	 *
	 * @return void
	 */
	public function test_extend_through_within_the_horizon_and_after_a_build(): void {
		$index = Occurrence_Index::get_instance();
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads ): string {
			$reads += (int) str_contains( $query, Occurrence_Lookahead::THROUGH_OPTION );

			return $query;
		};

		add_filter( 'query', $count );
		Occurrence_Lookahead::get_instance()->extend_through( $index->horizon()->modify( '-1 month' ) );
		remove_filter( 'query', $count );

		$this->assertSame( 0, $reads, 'An ordinary view costs no read.' );

		update_option( Occurrence_Lookahead::THROUGH_OPTION, time() . ':' . wp_generate_uuid4(), false );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		$index->build_batch();

		$this->assertTrue( $index->is_ready() );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'The build cleared the rows.' );
	}

	/**
	 * The walk starts after a given series, and reports where it stopped, whether it wrote, and a failed listing.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_all
	 *
	 * @return void
	 */
	public function test_extend_all(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+3 months' );
		$series    = array( $this->series(), $this->series(), $this->series() );
		$walk      = static fn( int $after ): array => Utility::invoke_hidden_method(
			$lookahead,
			'extend_all',
			array( $index, $until, $after )
		);

		$this->assertSame( array( true, null ), $walk( $series[1] ), 'With time, the walk reaches the last series.' );
		$this->assertLessThan( $horizon, $this->last( $series[1] ), 'Starting after the one given.' );
		$this->assertGreaterThan( $horizon, $this->last( $series[2] ) );

		add_filter( 'gatherpress_event_occurrence_index_browse_budget', '__return_zero', 11 );

		$this->assertSame( array( true, $series[0] ), $walk( 0 ), 'Without, it stops after one.' );
		$this->assertSame( array( true, null ), $walk( $series[2] ), 'Nothing left to index is a finished walk.' );
		$this->assertSame(
			array( false, $series[1] ),
			$this->while_broken( 'INSERT IGNORE INTO', static fn() => $walk( $series[0] ) ),
			'A failed write is reported with where it stopped.'
		);
		$this->assertSame(
			array( null, null ),
			$this->while_broken( 'ORDER BY e.post_id LIMIT', static fn() => $walk( 0 ) ),
			'So is a listing that failed.'
		);
	}

	/**
	 * The budget defaults to one second, can be changed, and is never negative.
	 *
	 * @since TBD
	 *
	 * @covers ::budget
	 *
	 * @return void
	 */
	public function test_budget(): void {
		$lookahead = Occurrence_Lookahead::get_instance();

		$this->assertSame( (float) HOUR_IN_SECONDS, $lookahead->budget(), 'A filtered budget.' );

		remove_filter( 'gatherpress_event_occurrence_index_browse_budget', array( $this, 'an_hour' ) );

		$this->assertSame( 1.0, $lookahead->budget(), 'The default.' );

		add_filter( 'gatherpress_event_occurrence_index_browse_budget', static fn(): float => 0.25 );
		$this->assertSame( 0.25, $lookahead->budget(), 'Part of a second.' );

		add_filter( 'gatherpress_event_occurrence_index_browse_budget', static fn(): int => -5, 11 );
		$this->assertSame( 0.0, $lookahead->budget(), 'Never negative.' );
	}

	/**
	 * A view nearer than an earlier one keeps the rows the earlier one added.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend_rows
	 *
	 * @return void
	 */
	public function test_a_nearer_view_keeps_further_rows(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$series    = $this->series();
		$horizon   = Occurrence_Index::get_instance()->horizon();

		$lookahead->extend_through( $horizon->modify( '+6 months' ) );
		$far = $this->last( $series );

		// As after an event is saved.
		delete_option( Occurrence_Lookahead::THROUGH_OPTION );
		$lookahead->extend_through( $horizon->modify( '+2 months' ) );

		$this->assertEquals( $far, $this->last( $series ), 'Only the daily run trims.' );
		$this->assertSame(
			$horizon->modify( '+2 months' )->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);
	}

	/**
	 * Rows trimmed while a view is indexing leave nothing noted, and a claim left behind notes nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers \GatherPress\Core\Event\Occurrence_Index::rebuild
	 *
	 * @return void
	 */
	public function test_extend_through_notes_nothing_over_trimmed_rows(): void {
		$index     = Occurrence_Index::get_instance();
		$lookahead = Occurrence_Lookahead::get_instance();
		$first     = $this->series();
		$second    = $this->series();
		$horizon   = $index->horizon();
		$until     = $horizon->modify( '+6 months' );
		$saved     = false;

		// Another request saves the first series while this one reaches the second.
		$save = static function ( string $query ) use ( $index, $first, $second, &$saved ): string {
			$reaches = str_contains( $query, 'MAX( datetime_start_gmt )' ) && str_ends_with( $query, ' = ' . $second );

			if ( ! $saved && $reaches ) {
				$saved = true;
				$index->rebuild( $first );
			}

			return $query;
		};

		add_filter( 'query', $save );
		$lookahead->extend_through( $until );
		remove_filter( 'query', $save );

		$this->assertTrue( $saved );
		$this->assertLessThan( $horizon, $this->last( $first ), 'The save trimmed the first series.' );
		$this->assertGreaterThan( $horizon, $this->last( $second ) );
		$this->assertFalse( get_option( Occurrence_Lookahead::THROUGH_OPTION ), 'So nothing is noted.' );

		update_option( Occurrence_Lookahead::THROUGH_OPTION, wp_generate_uuid4(), false );
		$lookahead->extend_through( $until );

		$this->assertGreaterThan( $horizon, $this->last( $first ), 'A claim left behind isn\'t read as a note.' );
		$this->assertSame(
			$until->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION )
		);
	}

	/**
	 * A view indexing a series without rows keeps the rows another view added further ahead meanwhile.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 * @covers \GatherPress\Core\Event\Occurrence_Index::extend_rows
	 *
	 * @return void
	 */
	public function test_a_view_indexing_a_series_without_rows_keeps_another_views_rows(): void {
		global $wpdb;

		$lookahead = Occurrence_Lookahead::get_instance();
		$series    = $this->series();
		$horizon   = Occurrence_Index::get_instance()->horizon();
		$further   = $horizon->modify( '+6 months' );
		$state     = 'waiting';
		// Once this view has found no rows, another view indexes further ahead before this one writes.
		$other = static function ( string $query ) use ( $lookahead, $series, $further, &$state ): string {
			$table = Occurrence_Index::table();

			if ( 'waiting' === $state && str_contains( $query, 'MAX( datetime_start_gmt )' ) ) {
				$state = str_ends_with( $query, ' = ' . $series ) ? 'found' : $state;
			} elseif (
				'found' === $state
				&& str_contains( $query, $table )
				&& 1 === preg_match( '/^\s*(DELETE|INSERT)/', $query )
			) {
				$state = 'done';
				// This view's claim is gone, as after a trim, or the other view would leave it to finish.
				delete_option( Occurrence_Lookahead::THROUGH_OPTION );
				$lookahead->extend_through( $further );
			}

			return $query;
		};

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Occurrence_Index::table(), array( 'post_id' => $series ) );
		add_filter( 'query', $other );
		$lookahead->extend_through( $horizon->modify( '+2 months' ) );
		remove_filter( 'query', $other );

		$this->assertSame( 'done', $state );
		$this->assertGreaterThan(
			$horizon->modify( '+5 months' ),
			$this->last( $series ),
			'The other view\'s rows stay.'
		);
		$this->assertSame(
			$further->format( Event::DATETIME_FORMAT ),
			get_option( Occurrence_Lookahead::THROUGH_OPTION ),
			'And its note is true.'
		);
	}

	/**
	 * A claim replaced after the walk, by a trim then another view, isn't overwritten by this view's note.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_through
	 *
	 * @return void
	 */
	public function test_extend_through_keeps_a_later_claim(): void {
		global $wpdb;

		$this->series();

		$until    = Occurrence_Index::get_instance()->horizon()->modify( '+3 months' );
		$replaced = false;
		// Another view's claim lands just before this view writes its note.
		$replace = static function ( string $query ) use ( $wpdb, &$replaced ): string {
			$noting = str_starts_with( $query, 'UPDATE' )
				&& str_contains( $query, Occurrence_Lookahead::THROUGH_OPTION );

			if ( ! $replaced && $noting ) {
				$replaced = true;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => 'another-claim' ),
					array( 'option_name' => Occurrence_Lookahead::THROUGH_OPTION )
				);
			}

			return $query;
		};

		add_filter( 'query', $replace );
		Occurrence_Lookahead::get_instance()->extend_through( $until );
		remove_filter( 'query', $replace );

		$this->assertTrue( $replaced );
		$this->assertSame( 'another-claim', get_option( Occurrence_Lookahead::THROUGH_OPTION ) );
	}

	/**
	 * A query's date window, or the admin list's month, reaches past the horizon and indexes that far ahead.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_query
	 * @covers ::is_admin_event_list
	 *
	 * @return void
	 */
	public function test_prepare_query(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$far       = Occurrence_Index::get_instance()->horizon()->modify( '+3 months' );
		$noted     = static fn() => get_option( Occurrence_Lookahead::THROUGH_OPTION );
		$query     = static function ( array $vars ): WP_Query {
			$query = new WP_Query();

			foreach ( $vars as $name => $value ) {
				$query->set( $name, $value );
			}

			return $query;
		};
		$window    = static fn( string $column ): array => array(
			Query::EVENT_DATE_WINDOW_PARAM => array(
				'start'  => null,
				'end'    => $far->format( 'Y-m-d 23:59:59' ),
				'column' => $column,
			),
		);

		$lookahead->prepare_query( $query( array() ) );
		$lookahead->prepare_query( $query( array( Query::EVENT_DATE_WINDOW_PARAM => array( 'end' => null ) ) ) );
		$lookahead->prepare_query( $query( array( Query::EVENT_DATE_WINDOW_PARAM => array( 'end' => 'Not a day' ) ) ) );
		$lookahead->prepare_query( $query( array( Query::EVENT_DATE_QUERY_PARAM => array( '202901' ) ) ) );

		$this->assertFalse( $noted(), 'A query with no end, or one that can\'t be read, adds nothing.' );

		$lookahead->prepare_query( $query( $window( 'datetime_start_gmt' ) ) );

		// The window's end is inclusive, so the index reaches a second past it.
		$this->assertSame( $far->modify( '+1 day' )->format( 'Y-m-d 00:00:00' ), $noted(), 'A GMT end is read as is.' );

		delete_option( Occurrence_Lookahead::THROUGH_OPTION );
		$lookahead->prepare_query( $query( $window( 'datetime_start' ) ) );

		$this->assertSame(
			$far->modify( '+1 day' )->format( 'Y-m-d 14:00:00' ),
			$noted(),
			'A local end allows for the widest timezone offset.'
		);

		delete_option( Occurrence_Lookahead::THROUGH_OPTION );
		$month = array(
			'post_type'                   => Event::POST_TYPE,
			Query::EVENT_DATE_QUERY_PARAM => $far->format( 'Ym' ),
		);

		$lookahead->prepare_query( $query( $month ) );

		$this->assertFalse( $noted(), 'Outside the admin, anyone can send the month, so it adds nothing.' );

		set_current_screen( 'edit-' . Event::POST_TYPE );
		$lookahead->prepare_query( $query( array_merge( $month, array( 'post_type' => 'post' ) ) ) );

		$this->assertFalse( $noted(), 'Nor on another post type\'s list.' );

		$lookahead->prepare_query(
			$query( array_merge( $month, array( Query::EVENT_DATE_QUERY_PARAM => array( $far->format( 'Ym' ) ) ) ) )
		);

		$this->assertFalse( $noted(), 'Nor a month that isn\'t one value.' );

		set_current_screen( 'dashboard' );
		$lookahead->prepare_query( $query( $month ) );

		$this->assertFalse( $noted(), 'Nor on an admin screen that isn\'t a list.' );

		set_current_screen( 'edit-post' );
		$lookahead->prepare_query( $query( array_merge( $month, array( 'post_type' => 'post' ) ) ) );

		$this->assertFalse( $noted(), 'Nor on the list of a post type without event dates.' );

		set_current_screen( 'edit-' . Event::POST_TYPE );
		$lookahead->prepare_query( $query( $month ) );
		set_current_screen( 'front' );

		$this->assertSame(
			$far->modify( 'last day of this month' )->modify( '+1 day' )->format( 'Y-m-d 14:00:00' ),
			$noted(),
			'The admin list\'s month is read as local.'
		);
	}

	/**
	 * Only the admin's list of an event post type, querying that post type, is the admin event list.
	 *
	 * @since TBD
	 *
	 * @covers ::is_admin_event_list
	 *
	 * @return void
	 */
	public function test_is_admin_event_list(): void {
		$lookahead = Occurrence_Lookahead::get_instance();
		$is_list   = static function ( string $post_type ) use ( $lookahead ): bool {
			$query = new WP_Query();

			$query->set( 'post_type', $post_type );

			return Utility::invoke_hidden_method( $lookahead, 'is_admin_event_list', array( $query ) );
		};

		$this->assertFalse( $is_list( Event::POST_TYPE ), 'Not outside the admin.' );

		set_current_screen( 'dashboard' );
		$this->assertFalse( $is_list( Event::POST_TYPE ), 'Not on a screen that isn\'t a list.' );

		set_current_screen( 'edit-post' );
		$this->assertFalse( $is_list( 'post' ), 'Not on the list of a post type without event dates.' );

		set_current_screen( 'edit-' . Event::POST_TYPE );
		$this->assertFalse( $is_list( 'post' ), 'Not for a query of another post type.' );
		$this->assertTrue( $is_list( Event::POST_TYPE ) );

		set_current_screen( 'front' );
	}
}
