<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Index.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Occurrence\Index_Rows as Occurrence_Index_Rows;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Setup as Core_Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use RuntimeException;

/**
 * Class Test_Index.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Index
 */
class Test_Index extends Base {

	/**
	 * Start each test with an empty index and nothing waiting to rebuild, since both can outlive another test.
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
		delete_option( Occurrence_Index::BUILD_OPTION );
		delete_option( Occurrence_Index::LOCK_OPTION );
		Index_Retries::clear();
		wp_clear_scheduled_hook( Occurrence_Index::BUILD_ACTION );
		wp_clear_scheduled_hook( Index_Retries::ACTION );
		Utility::set_and_get_hidden_property( Occurrence_Index::get_instance(), 'pending', array() );
	}

	/**
	 * Build the index as cron does.
	 *
	 * @since TBD
	 *
	 * @param Occurrence_Index $index The index.
	 *
	 * @return void
	 */
	protected function build( Occurrence_Index $index ): void {
		$index->run_build();
	}

	/**
	 * Run a build, or its next batch, in a request, as where WP-Cron doesn't fire.
	 *
	 * @since TBD
	 *
	 * @param Occurrence_Index $index The index.
	 *
	 * @return void
	 */
	protected function build_overdue( Occurrence_Index $index ): void {
		wp_clear_scheduled_hook( Occurrence_Index::BUILD_ACTION );
		wp_schedule_single_event( time() - Occurrence_Index::BUILD_OVERDUE - 1, Occurrence_Index::BUILD_ACTION );
		$index->maybe_install();
	}

	/**
	 * Create published events whose rules start past the horizon, so each has one row.
	 *
	 * @since TBD
	 *
	 * @param int $count How many.
	 *
	 * @return int[] Their post IDs, in order.
	 */
	protected function series( int $count ): array {
		$post_ids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$post_id = $this->event( 'publish' );

			( new Event( $post_id ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-05' ) ) ) );
			$post_ids[] = $post_id;
		}

		return $post_ids;
	}

	/**
	 * A local date some days from now, inside the horizon.
	 *
	 * @since TBD
	 *
	 * @param int $days Days from today.
	 *
	 * @return DateTimeImmutable The occurrence in New York.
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
	 * The index's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Index::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'wp_loaded',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_install' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_loaded',
				'priority' => 11,
				'callback' => array( $instance, 'schedule_extend' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'gatherpress_event_datetimes_saved',
				'priority' => 10,
				'callback' => array( $instance, 'rebuild' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_post',
				'priority' => 10,
				'callback' => array( $instance, 'delete' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'added_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'updated_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'delete_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_bulk_delete' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'shutdown',
				'priority' => 10,
				'callback' => array( $instance, 'rebuild_pending' ),
			),
			array(
				'type'     => 'action',
				'name'     => Occurrence_Index::CRON_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'run_extend' ),
			),
			array(
				'type'     => 'action',
				'name'     => Occurrence_Index::BUILD_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'run_build' ),
			),
			array(
				'type'     => 'action',
				'name'     => Index_Retries::ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'retry_failed' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The table is named from the site's prefix.
	 *
	 * @since TBD
	 *
	 * @covers ::table
	 *
	 * @return void
	 */
	public function test_table(): void {
		global $wpdb;

		$this->assertSame( $wpdb->prefix . 'gatherpress_occurrence_index', Occurrence_Index::table() );
	}

	/**
	 * Delete an event's rows from a moment on.
	 *
	 * @since TBD
	 *
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $from    The moment.
	 *
	 * @return void
	 */
	protected function delete_from( int $post_id, DateTimeImmutable $from ): void {
		( new Occurrence_Index_Rows( $post_id ) )->delete( $from->setTimezone( new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * A build copies existing events in and expands the series, then nothing happens until the schema changes.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::run_build
	 * @covers ::start_build
	 * @covers ::build_batch
	 * @covers ::is_ready
	 * @covers ::create_table
	 * @covers ::copy_events
	 * @covers ::repeating
	 * @covers ::rebuild_all
	 * @covers ::lock
	 *
	 * @return void
	 */
	public function test_maybe_install(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->assertFalse( $index->is_ready() );

		$timed   = $this->event( 'publish' );
		$all_day = $this->event( 'publish' );
		$series  = $this->event();
		$running = $this->event();
		$started = $this->soon( -21 );

		$this->save_dates( $timed, '2026-12-11 20:00:00', '2026-12-11 22:00:00' );
		update_post_meta( $all_day, 'gatherpress_is_all_day', true );
		$this->save_dates( $all_day, '2026-12-12 00:00:00', '2026-12-12 23:59:59' );

		$imported = $this->event( 'publish' );

		$this->save_dates( $imported, '2026-12-13 00:00:00', '2026-12-13 23:59:59' );
		// As an importer writes it, past the meta's sanitizing.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $imported,
				'meta_key'   => 'gatherpress_is_all_day',
				'meta_value' => 'true',
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		( new Event( $series ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-05' ) ) ) );
		$weekly = array( $this->row( array( 'starts_on' => $started->format( 'Y-m-d' ) ) ) );

		( new Event( $running ) )->rules()->replace( $weekly );
		wp_update_post(
			array(
				'ID'          => $running,
				'post_status' => 'publish',
			)
		);

		// Nothing is indexed until the index is built.
		$this->assertSame( array(), $this->rows( $timed ) );

		$ready_while_expanding = array();
		$watch                 = static function ( array $occurrences ) use ( $index, &$ready_while_expanding ): array {
			$ready_while_expanding[] = $index->is_ready();

			return $occurrences;
		};

		add_filter( 'gatherpress_event_occurrences', $watch );
		$this->build( $index );
		remove_filter( 'gatherpress_event_occurrences', $watch );

		$this->assertNotEmpty( $ready_while_expanding );
		$this->assertNotContains( true, $ready_while_expanding, 'Not ready until every series is expanded.' );

		$this->assertTrue( $index->is_ready(), 'Ready after one run.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'Nothing left for cron.' );
		$this->assertSame(
			array(
				'post_id'            => (string) $timed,
				'recurrence_id'      => '20261211T200000',
				'datetime_start'     => '2026-12-11 20:00:00',
				'datetime_start_gmt' => '2026-12-12 01:00:00',
				'datetime_end'       => '2026-12-11 22:00:00',
				'datetime_end_gmt'   => '2026-12-12 03:00:00',
				'timezone'           => 'America/New_York',
				'status'             => 'scheduled',
				'past_horizon'       => '0',
				'venue_term_id'      => '0',
			),
			$this->rows( $timed )[0]
		);
		$this->assertSame( array( '20261212' ), $this->keys( $all_day ), 'An all-day recurrence ID has no time.' );
		$this->assertSame( array( '20261213' ), $this->keys( $imported ), 'An imported all-day flag counts too.' );
		$this->assertSame( array( '20990105T190000' ), $this->keys( $series ), 'A first occurrence past the horizon.' );

		$keys = $this->keys( $running );

		$this->assertSame(
			array(
				$started->format( 'Ymd' ) . 'T190000',
				$started->modify( '+7 days' )->format( 'Ymd' ) . 'T190000',
				$started->modify( '+14 days' )->format( 'Ymd' ) . 'T190000',
			),
			array_slice( $keys, 0, 3 ),
			'A series that started is expanded from its first occurrence, past occurrences included.'
		);
		$this->assertGreaterThanOrEqual( 55, count( $keys ), 'Three past weeks and a year ahead.' );
		$this->assertFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'The lock is released.' );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'The build is done.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Index::table() ) );
		$index->maybe_install();
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'No build for a ready index.' );
		$this->build( $index );

		$this->assertSame( array(), $this->rows( $timed ), 'A built index is not built again.' );
	}

	/**
	 * Saving an event's occurrences rebuilds its rows, and an event with rules gets a row per occurrence up to the
	 * horizon.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::rebuild_from
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_between
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert
	 * @covers ::utc
	 *
	 * @return void
	 */
	public function test_rebuild(): void {
		$one_off = $this->event( 'publish' );

		$this->save_dates( $one_off, '2026-12-11 20:00:00', '2026-12-11 22:00:00' );
		$this->save_dates( $one_off, '2026-12-18 20:00:00', '2026-12-18 22:00:00' );

		$this->assertSame(
			array( '20261218T200000' ),
			$this->keys( $one_off ),
			'A new occurrence replaces the old row.'
		);

		$far = $this->event( 'publish' );

		$this->save_dates( $far, '2040-06-01 20:00:00', '2040-06-01 22:00:00' );

		$this->assertSame( array( '20400601T200000' ), $this->keys( $far ), 'Indexed past the horizon.' );

		$weekly   = $this->event();
		$tomorrow = new DateTimeImmutable( 'tomorrow', new DateTimeZone( 'America/New_York' ) );

		$rows = array( $this->row( array( 'starts_on' => $tomorrow->format( 'Y-m-d' ) ) ) );

		( new Event( $weekly ) )->rules()->replace( $rows );

		$keys = $this->keys( $weekly );

		$this->assertSame( $tomorrow->format( 'Ymd' ) . 'T190000', $keys[0] );
		$this->assertGreaterThanOrEqual( 52, count( $keys ), 'A year of weekly occurrences.' );
		$this->assertLessThanOrEqual( 54, count( $keys ), 'Nothing past the horizon.' );
		$this->assertSame(
			count( $keys ),
			count( array_unique( $keys ) ),
			'Each occurrence once, though months overlap.'
		);
	}

	/**
	 * A published event with rules keeps its past rows when rebuilt.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::rebuild_from
	 * @covers ::delete
	 *
	 * @return void
	 */
	public function test_rebuild_keeps_the_past_of_a_published_series(): void {
		global $wpdb;

		$post_id = $this->event();

		( new Event( $post_id ) )->rules()->replace( array( $this->row() ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$past = count( $this->rows( $post_id ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Occurrence_Index::table(),
			array( 'timezone' => 'Marked' ),
			array(
				'post_id'       => $post_id,
				'recurrence_id' => '20260105T190000',
			)
		);
		Occurrence_Index::get_instance()->rebuild( $post_id );

		$this->assertSame( 'Marked', $this->rows( $post_id )[0]['timezone'], 'A past row is left as it was.' );
		$this->assertSame(
			$past,
			count( $this->rows( $post_id ) ),
			'Occurrences from today on are rebuilt, not doubled.'
		);
	}

	/**
	 * A rebuild does nothing before the index exists, and clears the rows of a post that isn't an event.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 *
	 * @return void
	 */
	public function test_rebuild_edges(): void {
		$index   = Occurrence_Index::get_instance();
		$post_id = $this->event( 'publish' );

		$this->save_dates( $post_id, '2026-12-11 20:00:00', '2026-12-11 22:00:00' );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->save_dates( $post_id, '2026-12-18 20:00:00', '2026-12-18 22:00:00' );

		$this->assertSame( array( '20261211T200000' ), $this->keys( $post_id ), 'Not rebuilt before it is built.' );

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		set_post_type( $post_id, 'post' );
		$index->rebuild( $post_id );

		$this->assertSame( array(), $this->rows( $post_id ), 'A post that is no longer an event has no rows.' );
	}

	/**
	 * Rule meta written outside a rule write, such as by an import, rebuilds at shutdown.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rule_meta_change
	 * @covers ::rebuild_pending
	 *
	 * @return void
	 */
	public function test_rule_meta_written_directly(): void {
		$index   = Occurrence_Index::get_instance();
		$post_id = $this->event();

		$start = $this->soon( 7 );

		$this->save_dates( $post_id, $start->format( 'Y-m-d' ) . ' 19:00:00', $start->format( 'Y-m-d' ) . ' 20:30:00' );
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) );
		add_post_meta( $post_id, 'gatherpress_other', 'x' );

		$this->assertCount( 1, $this->keys( $post_id ), 'Not rebuilt until shutdown.' );
		$this->assertSame(
			array( get_current_blog_id() => array( $post_id => true ) ),
			Utility::get_hidden_property( $index, 'pending' ),
			'Only the rule key marks the event, under its site.'
		);

		$index->rebuild_pending();

		$second = $start->modify( '+7 days' )->format( 'Ymd' ) . 'T190000';

		$this->assertSame( $second, $this->keys( $post_id )[1], 'The rule is expanded.' );
		$this->assertSame( array(), Utility::get_hidden_property( $index, 'pending' ) );
	}

	/**
	 * The daily run adds a published series' occurrences after its last row, and leaves drafts and the trash alone.
	 *
	 * @since TBD
	 *
	 * @covers ::extend
	 * @covers ::extend_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::last_start
	 * @covers ::rows_end
	 *
	 * @return void
	 */
	public function test_extend(): void {
		global $wpdb;

		$index   = Occurrence_Index::get_instance();
		$series  = $this->event( 'publish' );
		$draft   = $this->event();
		$trashed = $this->event( 'trash' );
		$start   = $this->soon( -14 );
		$weekly  = array( $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) );

		( new Event( $series ) )->rules()->replace( $weekly );
		( new Event( $draft ) )->rules()->replace( $weekly );
		( new Event( $trashed ) )->rules()->replace( $weekly );

		$full = $this->keys( $series );

		// As if the horizon was a month when they were indexed, and a past row was marked.
		$this->delete_from( $series, $this->soon( 30 ) );
		$this->delete_from( $draft, $this->soon( 30 ) );
		$this->delete_from( $trashed, $this->soon( 30 ) );
		$draft_keys   = $this->keys( $draft );
		$trashed_keys = $this->keys( $trashed );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Occurrence_Index::table(),
			array( 'timezone' => 'Marked' ),
			array(
				'post_id'       => $series,
				'recurrence_id' => $start->format( 'Ymd' ) . 'T190000',
			)
		);

		wp_cache_set( 'last_changed', 'before', 'posts' );
		$index->extend();

		$this->assertSame( $full, $this->keys( $series ), 'Every occurrence up to the horizon is back.' );
		$this->assertNotSame(
			'before',
			wp_cache_get( 'last_changed', 'posts' ),
			'Cached queries see the new occurrences.'
		);
		$this->assertSame( 'Marked', $this->rows( $series )[0]['timezone'], 'Earlier rows are left as they were.' );
		$this->assertSame( $draft_keys, $this->keys( $draft ), 'A draft is skipped.' );
		$this->assertSame( $trashed_keys, $this->keys( $trashed ), 'A trashed event is skipped.' );

		$month = static fn(): int => 1;

		add_filter( 'gatherpress_event_occurrence_index_horizon', $month );
		$index->extend();
		remove_filter( 'gatherpress_event_occurrence_index_horizon', $month );

		$this->assertLessThan( count( $full ), count( $this->keys( $series ) ), 'A shorter horizon drops rows.' );
		$this->assertLessThanOrEqual( 7, count( $this->keys( $series ) ), 'Two past weeks and a month ahead.' );

		$index->delete( $series );
		$index->extend();

		$this->assertSame( $full, $this->keys( $series ), 'A series without rows is rebuilt.' );

		$index->delete( $series );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->extend();

		$this->assertSame( array(), $this->rows( $series ), 'Nothing is written before the index exists.' );
	}

	/**
	 * A scheduled event's rows move forward with the horizon, since calendars can show it (#3202).
	 *
	 * @since TBD
	 *
	 * @covers ::extend
	 * @covers ::repeating
	 * @covers ::extend_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::last_start
	 * @covers ::rows_end
	 *
	 * @return void
	 */
	public function test_extend_scheduled_event(): void {
		$post_id = $this->event();
		$start   = $this->soon( 1 );

		( new Event( $post_id ) )->rules()->replace(
			array( $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) )
		);

		$date = gmdate( 'Y-m-d H:i:s', time() + 120 * DAY_IN_SECONDS );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_status'   => 'future',
				'post_date'     => $date,
				'post_date_gmt' => $date,
				'edit_date'     => true,
			)
		);

		$full = $this->keys( $post_id );

		// As if the horizon was a month when it was indexed.
		$this->delete_from( $post_id, $this->soon( 30 ) );
		$this->assertGreaterThan( count( $this->keys( $post_id ) ), count( $full ), 'Later occurrences are missing.' );

		Occurrence_Index::get_instance()->extend();

		$this->assertSame( 'future', get_post_status( $post_id ) );
		$this->assertSame( $full, $this->keys( $post_id ), 'Every occurrence up to the horizon is back.' );
	}

	/**
	 * The build and the daily run each work through events a batch at a time.
	 *
	 * @since TBD
	 *
	 * @covers ::build_batch
	 * @covers ::extend
	 * @covers ::repeating
	 *
	 * @return void
	 */
	public function test_batches(): void {
		$index    = Occurrence_Index::get_instance();
		$post_ids = $this->series( Occurrence_Index::BATCH_SIZE + 1 );
		$last     = $post_ids[ Occurrence_Index::BATCH_SIZE - 1 ];

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
		$index->extend();

		$this->assertIsInt(
			wp_next_scheduled( Occurrence_Index::CRON_ACTION, array( $last ) ),
			'A full daily batch schedules the next, after its last event.'
		);
		$note = get_option( 'gatherpress_occurrence_index_extend_state' );

		$this->assertSame( $last, $note['after'], 'Noting where it starts.' );
		$this->assertEqualsWithDelta( time(), $note['since'], 5, 'And when.' );

		$index->delete( end( $post_ids ) );
		$index->extend( $last );

		$this->assertSame(
			array( '20990105T190000' ),
			$this->keys( end( $post_ids ) ),
			'The next batch starts after it.'
		);
		$this->assertSame( array(), get_option( Occurrence_Index::EXTEND_OPTION ), 'The last batch leaves no note.' );
		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION, array( $last ) );

		// Where cron is late, a request runs one batch, and a full one leaves the rest to cron.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->build_overdue( $index );

		$this->assertSame(
			(string) $last,
			get_option( 'gatherpress_occurrence_index_build_cursor' ),
			'A full batch moves the cursor.'
		);
		$this->assertIsInt( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'And schedules the next batch.' );
		$this->assertFalse( $index->is_ready() );

		$index->build_batch();

		$this->assertTrue( $index->is_ready(), 'The last batch publishes the index.' );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ) );

		// Exactly a batch of series is ready after one batch, with no empty one left to cron.
		$index->delete( end( $post_ids ) );
		wp_delete_post( end( $post_ids ), true );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->build_overdue( $index );

		$this->assertTrue( $index->is_ready(), 'A full last batch.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ) );
	}

	/**
	 * One cron run works through every batch it has time for, rather than waiting for a run per batch.
	 *
	 * @since TBD
	 *
	 * @covers ::run_build
	 * @covers ::run_extend
	 * @covers ::run_batches
	 * @covers ::build_batch
	 *
	 * @return void
	 */
	public function test_cron_run_goes_on(): void {
		$index    = Occurrence_Index::get_instance();
		$post_ids = $this->series( Occurrence_Index::BATCH_SIZE + 1 );
		$last     = end( $post_ids );
		$next     = array( $post_ids[ Occurrence_Index::BATCH_SIZE - 1 ] );

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
		$index->delete( $last );
		$index->run_extend();

		$this->assertSame( array( '20990105T190000' ), $this->keys( $last ), 'The daily run reached the last event.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::CRON_ACTION, $next ), 'Nothing left for cron.' );
		$this->assertSame( array(), get_option( Occurrence_Index::EXTEND_OPTION ), 'Nor for a page view.' );

		$index->delete( $last );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		$index->run_build();

		$this->assertTrue( $index->is_ready(), 'The build is done.' );
		$this->assertSame( array( '20990105T190000' ), $this->keys( $last ), 'With the last event in it.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'No empty run follows.' );

		// Another request's build is left to it, rather than tried again until the time is up.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		add_option( Occurrence_Index::LOCK_OPTION, (string) time(), '', false );

		$start = microtime( true );

		$index->run_build();

		$this->assertLessThan( Occurrence_Index::TIME_LIMIT / 2, microtime( true ) - $start );
		$this->assertSame( '0', get_option( Occurrence_Index::BUILD_OPTION ), 'Untouched.' );
	}

	/**
	 * An event another request schedules during a run is still scheduled after the run's next batch.
	 *
	 * @since TBD
	 *
	 * @covers ::run_batches
	 *
	 * @return void
	 */
	public function test_cron_run_keeps_other_events(): void {
		global $wpdb;

		$runs  = 0;
		$batch = static function () use ( $wpdb, &$runs ): bool {
			++$runs;
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'gatherpress_test_batch', array( $runs ) );

			if ( 1 === $runs ) {
				$cron = _get_cron_array();

				$cron[ time() + DAY_IN_SECONDS ]['gatherpress_test_other'] = array(
					md5( maybe_serialize( array() ) ) => array(
						'schedule' => false,
						'args'     => array(),
					),
				);

				// Straight to the database, as another request would, so this one's cache doesn't know.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$wpdb->options,
					array( 'option_value' => maybe_serialize( $cron ) ),
					array( 'option_name' => 'cron' )
				);
			}

			return 2 > $runs;
		};

		Utility::invoke_hidden_method(
			Occurrence_Index::get_instance(),
			'run_batches',
			array( $batch, microtime( true ) + 60 )
		);
		wp_cache_flush_runtime();

		$this->assertSame( 2, $runs );
		$this->assertIsInt( wp_next_scheduled( 'gatherpress_test_batch', array( 2 ) ), 'The second batch wrote.' );
		$this->assertIsInt( wp_next_scheduled( 'gatherpress_test_other' ), "The other request's event is kept." );
	}

	/**
	 * A run starts no batch once its time is up, and one that is stopped leaves its batch scheduled.
	 *
	 * @since TBD
	 *
	 * @covers ::run_batches
	 * @covers ::run_extend
	 *
	 * @return void
	 */
	public function test_cron_run_cut_short(): void {
		$index = Occurrence_Index::get_instance();
		$runs  = 0;
		$batch = static function () use ( &$runs ): bool {
			return ++$runs < 3;
		};

		Utility::invoke_hidden_method( $index, 'run_batches', array( $batch, microtime( true ) - 1 ) );
		$this->assertSame( 1, $runs, 'Out of time.' );

		Utility::invoke_hidden_method( $index, 'run_batches', array( $batch, microtime( true ) + 60 ) );
		$this->assertSame( 3, $runs, 'Until none is left.' );

		$post_ids = $this->series( Occurrence_Index::BATCH_SIZE + 1 );
		$next     = $post_ids[ Occurrence_Index::BATCH_SIZE - 1 ];
		$stop     = static function ( mixed $value ) use ( $next ): mixed {
			// The second batch starts by clearing the note the first one left.
			if ( ( get_option( Occurrence_Index::EXTEND_OPTION )['after'] ?? 0 ) === $next ) {
				throw new RuntimeException( 'Stopped.' );
			}

			return $value;
		};

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
		add_filter( 'pre_update_option_' . Occurrence_Index::EXTEND_OPTION, $stop );

		try {
			$index->run_extend();
			$this->fail( 'The second batch did not start.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Stopped.', $error->getMessage() );
		} finally {
			remove_filter( 'pre_update_option_' . Occurrence_Index::EXTEND_OPTION, $stop );
		}

		$this->assertIsInt(
			wp_next_scheduled( Occurrence_Index::CRON_ACTION, array( $next ) ),
			'Cron still has the batch that was stopped.'
		);
		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION, array( $next ) );
	}

	/**
	 * A build's next batch runs on a page view when WP-Cron hasn't run it, and a lost one is scheduled again.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::start_build
	 * @covers ::is_locked
	 * @covers ::build_batch
	 *
	 * @return void
	 */
	public function test_resume_build(): void {
		$index = Occurrence_Index::get_instance();

		// With no events, a build would have nothing to leave to cron.
		$this->series( 1 );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->build_batch();

		$this->assertFalse( $index->is_ready(), 'No build, no batch.' );

		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		add_option( Occurrence_Index::LOCK_OPTION, (string) time(), '', false );
		$index->maybe_install();

		$this->assertSame( '0', get_option( Occurrence_Index::BUILD_OPTION ), 'Not while one holds the lock.' );

		$index->build_batch();

		$this->assertSame( '0', get_option( Occurrence_Index::BUILD_OPTION ), 'A batch waits for the lock.' );

		// A batch cron hasn't reached yet is left to it.
		delete_option( Occurrence_Index::LOCK_OPTION );
		wp_schedule_single_event( time(), Occurrence_Index::BUILD_ACTION );
		$index->maybe_install();

		$this->assertSame( '0', get_option( Occurrence_Index::BUILD_OPTION ), 'Left to cron.' );

		// One cron hasn't run, as where it never fires, runs on a page view.
		$this->build_overdue( $index );

		$this->assertTrue( $index->is_ready(), 'Overdue.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'Not run again by cron.' );

		// A lost batch, behind a lock left by a run that stopped, goes back to cron.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		$stopped = time() - Occurrence_Index::LOCK_TIMEOUT - 1;

		add_option( Occurrence_Index::LOCK_OPTION, (string) $stopped, '', false );
		$index->maybe_install();

		$this->assertFalse( $index->is_ready(), 'No viewer waits for it.' );
		$this->assertIsInt( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'Scheduled again.' );

		$this->build( $index );

		$this->assertTrue( $index->is_ready(), 'Lost.' );
	}

	/**
	 * A page view leaves a full build to cron, and starts it only once cron is overdue.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::start_build
	 * @covers ::has_events
	 * @covers ::run_build
	 *
	 * @return void
	 */
	public function test_page_views_leave_a_build_to_cron(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->series( 1 )[0];
		$rows   = $this->rows( $series );
		$writes = array();
		$watch  = static function ( string $query ) use ( &$writes ): string {
			$write = 1 === preg_match( '/^\s*(INSERT|DELETE|UPDATE|CREATE)/', $query );

			if ( $write && str_contains( $query, Occurrence_Index::table() ) ) {
				$writes[] = $query;
			}

			return $query;
		};

		$index->invalidate();
		add_filter( 'query', $watch );
		$index->maybe_install();
		$index->maybe_install();
		remove_filter( 'query', $watch );

		$this->assertSame( array(), $writes, 'The index is neither emptied nor filled.' );
		$this->assertSame( $rows, $this->rows( $series ) );
		$this->assertFalse( $index->is_ready() );
		$this->assertIsInt( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'The build is scheduled.' );

		$this->build_overdue( $index );
		$this->assertTrue( $index->is_ready(), 'Built in the request once cron is overdue.' );

		// Where nothing can be scheduled, cron would never run it.
		$index->invalidate();
		add_filter( 'pre_schedule_event', '__return_false' );
		$index->maybe_install();
		remove_filter( 'pre_schedule_event', '__return_false' );
		$this->assertTrue( $index->is_ready(), 'Built in the request when it cannot be scheduled.' );
	}

	/**
	 * A site without events, such as a new one, has its index ready at once, with nothing to wait for.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::has_events
	 *
	 * @return void
	 */
	public function test_site_without_events_is_ready_at_once(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Event::table() ) );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'has_events' ) );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->maybe_install();

		$this->assertTrue( $index->is_ready() );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ) );

		$this->series( 1 );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'has_events' ) );
	}

	/**
	 * The daily run, or its next batch, runs on a later page view when WP-Cron hasn't run it in an hour.
	 *
	 * @since TBD
	 *
	 * @covers ::schedule_extend
	 * @covers ::extend
	 * @covers ::maybe_install
	 *
	 * @return void
	 */
	public function test_resume_extend(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->event( 'publish' );
		$weekly = $this->row( array( 'starts_on' => $this->soon( -14 )->format( 'Y-m-d' ) ) );

		( new Event( $series ) )->rules()->replace( array( $weekly ) );

		$full    = $this->keys( $series );
		$trimmed = function () use ( $series ): void {
			// As if the horizon was a month when the series was indexed.
			$this->delete_from( $series, $this->soon( 30 ) );
		};
		$note    = static fn( array $note ) => update_option( Occurrence_Index::EXTEND_OPTION, $note, true );
		$noted   = static fn() => get_option( Occurrence_Index::EXTEND_OPTION );
		$daily   = static function ( int $due ): void {
			wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
			wp_schedule_event( $due, 'daily', Occurrence_Index::CRON_ACTION );
		};
		$overdue = time() - Occurrence_Index::EXTEND_OVERDUE - 1;
		$seen    = time() - Occurrence_Index::BUILD_OVERDUE - 1;
		$args    = array( $series - 1 );
		$batch   = array(
			'after' => $series - 1,
			'since' => $overdue,
		);

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		delete_option( Occurrence_Index::EXTEND_OPTION );
		$trimmed();

		// A daily run less than an hour late is left to cron, and the note is made, so reads cost no query.
		$daily( time() - Occurrence_Index::EXTEND_OVERDUE + 60 );
		$index->schedule_extend();

		$this->assertNotSame( $full, $this->keys( $series ), 'Left to cron.' );
		$this->assertSame( array(), $noted(), 'An empty note.' );

		// An hour late, the first page view only notes it, as cron spawns after it.
		$daily( $overdue );
		$index->schedule_extend();

		$this->assertNotSame( $full, $this->keys( $series ), 'Noted, not run.' );
		$this->assertArrayHasKey( 'seen', $noted() );

		$index->schedule_extend();
		$this->assertNotSame( $full, $this->keys( $series ), 'Still left to cron right after.' );

		// A failed unschedule runs nothing, so page views don't run it every time.
		$note( array( 'seen' => $seen ) );
		add_filter( 'pre_clear_scheduled_hook', '__return_false' );
		$index->schedule_extend();
		remove_filter( 'pre_clear_scheduled_hook', '__return_false' );

		$this->assertNotSame( $full, $this->keys( $series ), 'Not run when it stays scheduled.' );

		// Still late a while later, it runs. Two daily events, from two first requests, become one a day out.
		wp_schedule_event( $overdue - 60, 'daily', Occurrence_Index::CRON_ACTION );
		$index->schedule_extend();

		$scheduled = array_filter(
			_get_cron_array(),
			static fn( array $hooks ): bool => isset( $hooks[ Occurrence_Index::CRON_ACTION ] )
		);
		$event     = wp_get_scheduled_event( Occurrence_Index::CRON_ACTION );

		$this->assertSame( $full, $this->keys( $series ), 'Run.' );
		$this->assertCount( 1, $scheduled, 'One daily event.' );
		$this->assertSame( 'daily', $event->schedule, 'Still daily.' );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - 60, $event->timestamp, 'Not run again for a day.' );
		$this->assertSame( array(), $noted(), 'Done.' );

		// A next batch less than an hour old is left to cron, even with the daily run late.
		$trimmed();
		$daily( $overdue );
		wp_schedule_single_event( time(), Occurrence_Index::CRON_ACTION, $args );
		$note( array_merge( $batch, array( 'since' => time() ) ) );
		$index->schedule_extend();

		$this->assertNotSame( $full, $this->keys( $series ), 'The batch is left to cron.' );
		$this->assertArrayNotHasKey( 'seen', $noted(), 'And not noted.' );

		// Late, it is noted first, keeping where it starts.
		$note( $batch );
		$index->schedule_extend();

		$this->assertNotSame( $full, $this->keys( $series ), 'The late batch is noted.' );
		$this->assertSame( $batch, array_diff_key( $noted(), array( 'seen' => true ) ), 'Where it starts is kept.' );
		$this->assertArrayHasKey( 'seen', $noted() );

		// Then run, leaving the daily run, late as it is, to itself.
		$note( array_merge( $batch, array( 'seen' => $seen ) ) );
		$index->schedule_extend();

		$this->assertSame( $full, $this->keys( $series ), 'The late batch is run.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::CRON_ACTION, $args ), 'And not left to cron.' );
		$this->assertSame( $overdue, wp_next_scheduled( Occurrence_Index::CRON_ACTION ), 'The daily run unmoved.' );

		// A batch whose cron event was lost runs the same way.
		$trimmed();
		$note( array_merge( $batch, array( 'seen' => $seen ) ) );
		$index->schedule_extend();

		$this->assertSame( $full, $this->keys( $series ), 'The lost batch.' );

		// A run on an index it can't write to leaves nothing for page views to retry.
		$note( array_merge( $batch, array( 'seen' => $seen ) ) );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->extend( $series - 1 );

		$this->assertSame( array(), $noted(), 'No retry.' );

		// A build starts with no run in progress.
		$note( $batch );
		$this->build( $index );

		$this->assertSame( array(), $noted(), 'A build clears it.' );

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
	}

	/**
	 * The daily run is scheduled once the index exists, and only once.
	 *
	 * @since TBD
	 *
	 * @covers ::schedule_extend
	 *
	 * @return void
	 */
	public function test_schedule_extend(): void {
		$index = Occurrence_Index::get_instance();

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->schedule_extend();

		$this->assertFalse( wp_next_scheduled( Occurrence_Index::CRON_ACTION ), 'Not before the index exists.' );

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		$index->schedule_extend();
		$scheduled = wp_next_scheduled( Occurrence_Index::CRON_ACTION );
		$index->schedule_extend();

		$this->assertIsInt( $scheduled );
		$this->assertSame( $scheduled, wp_next_scheduled( Occurrence_Index::CRON_ACTION ), 'Scheduled once.' );
		$this->assertSame( array(), get_option( Occurrence_Index::EXTEND_OPTION ), 'Its note is there.' );

		wp_clear_scheduled_hook( Occurrence_Index::CRON_ACTION );
	}

	/**
	 * Deleting an event deletes its rows, a moment limits a delete to rows from then on, and other posts are skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::delete
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete
	 *
	 * @return void
	 */
	public function test_delete(): void {
		global $wpdb;

		$post_id = $this->event();

		$start = $this->soon( 7 );

		$rows = array( $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) );

		( new Event( $post_id ) )->rules()->replace( $rows );
		$this->delete_from( $post_id, $start->modify( '+8 days' ) );

		$this->assertSame(
			array( $start->format( 'Ymd' ) . 'T190000', $start->modify( '+7 days' )->format( 'Ymd' ) . 'T190000' ),
			$this->keys( $post_id )
		);

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		wp_delete_post( $post_id, true );

		$this->assertSame( array(), $this->rows( $post_id ), 'Deleting the event deletes its rows.' );

		$page = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$row  = array(
			'post_id'            => $page,
			'recurrence_id'      => '20261211T200000',
			'datetime_start'     => '2026-12-11 20:00:00',
			'datetime_start_gmt' => '2026-12-12 01:00:00',
			'datetime_end'       => '2026-12-11 22:00:00',
			'datetime_end_gmt'   => '2026-12-12 03:00:00',
			'timezone'           => 'America/New_York',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( Occurrence_Index::table(), $row );
		wp_delete_post( $page, true );

		$this->assertCount( 1, $this->rows( $page ), 'A post without event dates runs no delete.' );
	}

	/**
	 * The daily run reads a series that ended once, rather than a month at a time up to the horizon.
	 *
	 * @since TBD
	 *
	 * @covers ::extend_rows
	 *
	 * @return void
	 */
	public function test_extend_skips_an_ended_series(): void {
		$post_id = $this->event( 'publish' );
		$reads   = 0;
		$count   = static function ( array $occurrences ) use ( &$reads ): array {
			++$reads;

			return $occurrences;
		};
		$ended   = $this->row(
			array(
				'starts_on' => $this->soon( -21 )->format( 'Y-m-d' ),
				'ends_on'   => $this->soon( -14 )->format( 'Y-m-d' ),
			)
		);

		( new Event( $post_id ) )->rules()->replace( array( $ended ) );

		$keys = $this->keys( $post_id );

		add_filter( 'gatherpress_event_occurrences', $count );
		Occurrence_Index::get_instance()->extend();
		remove_filter( 'gatherpress_event_occurrences', $count );

		$this->assertCount( 2, $keys );
		$this->assertSame( $keys, $this->keys( $post_id ), 'Nothing is added.' );
		$this->assertSame( 1, $reads, 'One read, not one a month.' );
	}

	/**
	 * The horizon defaults to 12 months from now or a given moment, and can be changed, but not below one.
	 *
	 * @since TBD
	 *
	 * @covers ::horizon
	 *
	 * @return void
	 */
	public function test_horizon(): void {
		$index = Occurrence_Index::get_instance();
		$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		$this->assertSame( $now->modify( '+12 months' )->format( 'Y-m-d' ), $index->horizon()->format( 'Y-m-d' ) );

		$months = static fn(): int => 0;

		add_filter( 'gatherpress_event_occurrence_index_horizon', $months );

		$this->assertSame( $now->modify( '+1 months' )->format( 'Y-m-d' ), $index->horizon()->format( 'Y-m-d' ) );

		remove_filter( 'gatherpress_event_occurrence_index_horizon', $months );

		$from = new DateTimeImmutable( '2099-01-04 10:00:00', new DateTimeZone( 'UTC' ) );

		$this->assertSame( '2100-01-04 10:00:00', $index->horizon( $from )->format( 'Y-m-d H:i:s' ), 'From a moment.' );
	}

	/**
	 * A build already running elsewhere is left alone, and one abandoned is taken over.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::lock
	 *
	 * @return void
	 */
	public function test_install_lock(): void {
		$index = Occurrence_Index::get_instance();

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		add_option( Occurrence_Index::LOCK_OPTION, (string) time(), '', false );
		$index->maybe_install();

		$this->assertFalse( $index->is_ready(), 'Another request holds the lock.' );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'No copy started.' );
		$this->assertFalse( wp_next_scheduled( Occurrence_Index::BUILD_ACTION ), 'No batch scheduled.' );

		update_option( Occurrence_Index::LOCK_OPTION, (string) ( time() - Occurrence_Index::LOCK_TIMEOUT - 1 ), false );
		$this->build( $index );

		$this->assertTrue( $index->is_ready(), 'An abandoned lock is taken over.' );
		$this->assertFalse( get_option( Occurrence_Index::LOCK_OPTION ) );
	}

	/**
	 * A lock row another request wrote is seen though this request's cache lists the option as missing.
	 *
	 * @since TBD
	 *
	 * @covers ::lock
	 * @covers ::stored
	 * @covers ::is_writable
	 *
	 * @return void
	 */
	public function test_lock_read_past_the_cache(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		delete_option( Occurrence_Index::LOCK_OPTION );
		get_option( Occurrence_Index::LOCK_OPTION );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Occurrence_Index::LOCK_OPTION,
				'option_value' => (string) time(),
				'autoload'     => 'no',
			)
		);

		$this->assertFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'The cache still lists it as missing.' );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'lock' ), 'Held by the other request.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'is_writable' ), 'Saves write during its build.' );

		delete_option( Occurrence_Index::LOCK_OPTION );
		$lock = fn() => Utility::invoke_hidden_method( $index, 'lock' );

		$this->assertFalse(
			$this->while_broken( 'INSERT IGNORE INTO `' . $wpdb->options . '`', $lock ),
			'A lock that could not be written is not taken.'
		);
		$this->assertNull( Utility::invoke_hidden_method( $index, 'stored', array( Occurrence_Index::LOCK_OPTION ) ) );
	}

	/**
	 * A published series fills a gap left while the cron didn't run.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::rebuild_from
	 *
	 * @return void
	 */
	public function test_rebuild_fills_a_gap(): void {
		$index   = Occurrence_Index::get_instance();
		$post_id = $this->event();
		$start   = $this->soon( -28 );

		$weekly = array( $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) );

		( new Event( $post_id ) )->rules()->replace( $weekly );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$full = $this->keys( $post_id );

		// As if indexing stopped two weeks ago.
		$this->delete_from( $post_id, $start->modify( '+8 days' ) );
		$index->rebuild( $post_id );

		$this->assertSame( $full, $this->keys( $post_id ), 'Every occurrence from the last indexed one on is back.' );
	}

	/**
	 * A daily rule with several showtimes stays under the read cap, a month at a time.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_between
	 *
	 * @return void
	 */
	public function test_many_showtimes(): void {
		$post_id = $this->event();
		$rows    = array(
			$this->row(
				array(
					'starts_on' => $this->soon( 1 )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '09:00', '13:00', '19:00' ),
				)
			),
		);

		( new Event( $post_id ) )->rules()->replace( $rows );

		$this->assertGreaterThanOrEqual( 1080, count( $this->keys( $post_id ) ), 'Three a day for a year.' );
	}

	/**
	 * A month with more occurrences than the read cap is read in pieces, so none are lost.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_between
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::next_cursor
	 *
	 * @return void
	 */
	public function test_more_occurrences_than_the_cap(): void {
		$post_id = $this->event();
		$times   = array();

		for ( $minutes = 0; $minutes < 1440; $minutes += 30 ) {
			$times[] = sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
		}

		$one_month = static fn(): int => 1;

		add_filter( 'gatherpress_event_rule_max_times', static fn(): int => 48 );
		add_filter( 'gatherpress_event_occurrence_index_horizon', $one_month );
		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->row(
					array(
						'starts_on' => $this->soon( 1 )->format( 'Y-m-d' ),
						'rrule'     => 'FREQ=DAILY',
						'times'     => $times,
						'duration'  => 20,
					)
				),
			)
		);
		remove_filter( 'gatherpress_event_occurrence_index_horizon', $one_month );

		$this->assertGreaterThanOrEqual( 48 * 27, count( $this->keys( $post_id ) ), '48 a day for about a month.' );
	}

	/**
	 * Long occurrences that overlap more than the cap still index every start, with none skipped.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_between
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::next_cursor
	 *
	 * @return void
	 */
	public function test_long_overlapping_occurrences(): void {
		$index   = Occurrence_Index::get_instance();
		$post_id = $this->event();
		$times   = array();

		for ( $minutes = 0; $minutes < 1440; $minutes += 30 ) {
			$times[] = sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
		}

		$one_month = static fn(): int => 1;

		add_filter( 'gatherpress_event_rule_max_times', static fn(): int => 48 );
		add_filter( 'gatherpress_event_occurrence_index_horizon', $one_month );

		// The horizon moves with the clock, so it is read on both sides of the rebuild that used it.
		$before = $index->horizon();

		// 30-day occurrences, 48 a day, so about 1,440 overlap any moment.
		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->row(
					array(
						'starts_on' => $this->soon( 1 )->format( 'Y-m-d' ),
						'rrule'     => 'FREQ=DAILY',
						'times'     => $times,
						'duration'  => 30 * 1440,
						'timezone'  => 'UTC',
					)
				),
			)
		);

		$after = $index->horizon();

		remove_filter( 'gatherpress_event_occurrence_index_horizon', $one_month );

		$starts = array_map(
			static fn( array $row ): int => strtotime( $row['datetime_start_gmt'] . ' UTC' ),
			$this->rows( $post_id )
		);
		$gap    = static fn( int $a, int $b ): int => $b - $a;
		$gaps   = array_unique( array_map( $gap, array_slice( $starts, 0, -1 ), array_slice( $starts, 1 ) ) );

		$first = new DateTimeImmutable( $this->soon( 1 )->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );

		$this->assertSame( $first->getTimestamp(), $starts[0], 'From the first occurrence, midnight UTC.' );
		$this->assertSame( array( 1800 ), array_values( $gaps ), 'Every half hour, with none skipped.' );
		$last = new DateTimeImmutable( '@' . end( $starts ) );

		$this->assertGreaterThanOrEqual( $before->modify( '-30 minutes' ), $last, 'Up to the horizon.' );
		// Compared with its microseconds: an occurrence starting in the horizon's own second is before it.
		$this->assertLessThan( $after, $last, 'Not past it.' );
	}

	/**
	 * A series whose first occurrence is past the horizon has that occurrence and no other.
	 *
	 * @since TBD
	 *
	 * @covers ::rows_end
	 * @covers ::extend_rows
	 *
	 * @return void
	 */
	public function test_first_occurrence_past_the_horizon(): void {
		$post_id = $this->event( 'publish' );
		$daily   = $this->row(
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=DAILY',
			)
		);

		( new Event( $post_id ) )->rules()->replace( array( $daily ) );

		$this->assertSame( array( '20990105T190000' ), $this->keys( $post_id ) );

		Occurrence_Index::get_instance()->extend();

		$this->assertSame( array( '20990105T190000' ), $this->keys( $post_id ), 'The daily run adds none.' );
	}

	/**
	 * A failed rule pass leaves the index unready, like a failed copy.
	 *
	 * @since TBD
	 *
	 * @covers ::build_batch
	 * @covers ::rebuild_all
	 *
	 * @return void
	 */
	public function test_install_after_a_failed_rule_pass(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->event();

		( new Event( $series ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-05' ) ) ) );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->while_broken( 'VALUES (' . $series . ',', fn() => $this->build( $index ) );

		$this->assertFalse( $index->is_ready() );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'The build ends.' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertNotFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'Its lock waits out the timeout.' );
	}

	/**
	 * An event saved while another request builds the index keeps its rows current.
	 *
	 * Before any build, nothing is written.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::rebuild_rows
	 * @covers ::is_writable
	 *
	 * @return void
	 */
	public function test_rebuild_during_another_build(): void {
		$index   = Occurrence_Index::get_instance();
		$post_id = $this->event( 'publish' );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->save_dates( $post_id, '2026-12-11 20:00:00', '2026-12-11 22:00:00' );

		$this->assertSame( array(), $this->rows( $post_id ), 'No build, no rows.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'rebuild_rows', array( $post_id ) ) );

		// Another request holds the build lock.
		add_option( Occurrence_Index::LOCK_OPTION, (string) time(), '', false );
		$this->save_dates( $post_id, '2026-12-18 20:00:00', '2026-12-18 22:00:00' );

		$this->assertSame( array( '20261218T200000' ), $this->keys( $post_id ) );
		$this->assertFalse( $index->is_ready() );

		// Between batches, with no lock held.
		delete_option( Occurrence_Index::LOCK_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		$this->save_dates( $post_id, '2026-12-25 20:00:00', '2026-12-25 22:00:00' );

		$this->assertSame( array( '20261225T200000' ), $this->keys( $post_id ) );
	}

	/**
	 * A failed write of one event's rows lists that event for a retry, and leaves the index ready.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::delete
	 * @covers ::extend
	 * @covers ::refresh_statuses
	 * @covers ::attempt
	 *
	 * @return void
	 */
	public function test_failed_write_is_kept_to_its_event(): void {
		$index  = Occurrence_Index::get_instance();
		$weekly = array( $this->row( array( 'starts_on' => $this->soon( -14 )->format( 'Y-m-d' ) ) ) );
		$series = $this->event( 'publish' );
		$other  = $this->event( 'publish' );

		( new Event( $series ) )->rules()->replace( $weekly );
		( new Event( $other ) )->rules()->replace( $weekly );

		$full  = $this->rows( $series );
		$rows  = $this->rows( $other );
		$table = '`' . Occurrence_Index::table() . '`';
		$cases = array(
			'rebuild, deleting'  => array( 'DELETE FROM ' . $table, fn() => $index->rebuild( $series ) ),
			'rebuild, inserting' => array( 'INSERT IGNORE INTO ' . $table, fn() => $index->rebuild( $series ) ),
			'delete'             => array( 'DELETE FROM ' . $table, fn() => $index->delete( $series ) ),
			'statuses'           => array( 'SET status', fn() => $index->refresh_statuses( $series ) ),
			'extend'             => array(
				'VALUES (' . $series . ',',
				function () use ( $index, $series ): void {
					// A month of rows left, so the daily run has occurrences to add.
					$this->delete_from( $series, $this->soon( 30 ) );
					$index->extend();
				},
			),
		);

		foreach ( $cases as $name => $case ) {
			$this->while_broken( $case[0], $case[1] );

			$this->assertTrue( $index->is_ready(), $name . ' failing leaves the index ready.' );
			$this->assertSame(
				array(
					$series => array(
						'retries' => 0,
						'threw'   => false,
					),
				),
				Index_Retries::all(),
				$name . ' failing lists the event.'
			);
			$this->assertSame( $rows, $this->rows( $other ), $name . ' failing leaves other events alone.' );

			// As the request ends.
			$index->rebuild_pending();

			$this->assertSame( array(), Index_Retries::all(), $name . ' is retried.' );
			$this->assertSame( $full, $this->rows( $series ), $name . ' is put right.' );
		}
	}

	/**
	 * A plugin's filter that throws for one event stops neither its save nor the index, and is logged.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::attempt
	 * @covers ::retry_failed
	 *
	 * @return void
	 */
	public function test_throwing_filter_is_kept_to_its_event(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->series( 1 )[0];
		$rows   = $this->rows( $series );
		$log    = (string) wp_tempnam( 'gatherpress-index' );
		$throw  = static function (): array {
			throw new RuntimeException( 'The expansion failed.' );
		};

		// phpcs:disable WordPress.PHP.IniSet.Risky -- Put back below.
		$logged_to = (string) ini_set( 'error_log', $log );
		add_filter( 'gatherpress_event_occurrences', $throw );

		try {
			do_action( 'gatherpress_event_datetimes_saved', $series );

			// More often than a query may fail, since building the index again would not help.
			for ( $i = 0; $i <= Index_Retries::LIMIT; $i++ ) {
				$index->retry_failed();
			}
		} finally {
			remove_filter( 'gatherpress_event_occurrences', $throw );
			ini_set( 'error_log', $logged_to );
			// phpcs:enable WordPress.PHP.IniSet.Risky
			$contents = implode( '', (array) file( $log ) );
			wp_delete_file( $log );
		}

		$this->assertStringContainsString( 'event ' . $series, $contents );
		$this->assertStringContainsString( 'The expansion failed.', $contents );
		$this->assertTrue( $index->is_ready() );
		$this->assertTrue( Index_Retries::all()[ $series ]['threw'], 'Still listed.' );

		$index->retry_failed();
		$this->assertArrayHasKey( $series, Index_Retries::all(), 'Past the limit, left to the daily run.' );
		$index->run_extend();

		$this->assertSame( array(), Index_Retries::all() );
		$this->assertSame( $rows, $this->rows( $series ), 'Right again once the filter works.' );
	}

	/**
	 * A build goes on past an event whose filter throws, and is published with that event listed for a retry.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild_all
	 * @covers ::build_batch
	 * @covers ::run_build
	 *
	 * @return void
	 */
	public function test_build_goes_on_past_a_throwing_filter(): void {
		$index            = Occurrence_Index::get_instance();
		list( $bad, $ok ) = $this->series( 2 );
		$rows             = array( $this->rows( $bad ), $this->rows( $ok ) );
		$throw            = static function ( array $occurrences, int $post_id ) use ( $bad ): array {
			if ( $bad === $post_id ) {
				throw new RuntimeException( 'The expansion failed.' );
			}

			return $occurrences;
		};

		$index->invalidate();
		// phpcs:disable WordPress.PHP.IniSet.Risky -- Keeps the logged error out of the output, and is put back below.
		$logged_to = (string) ini_set( 'error_log', '/dev/null' );
		add_filter( 'gatherpress_event_occurrences', $throw, 10, 2 );

		try {
			$this->build( $index );
		} finally {
			remove_filter( 'gatherpress_event_occurrences', $throw );
			ini_set( 'error_log', $logged_to );
			// phpcs:enable WordPress.PHP.IniSet.Risky
		}

		$this->assertTrue( $index->is_ready(), 'Published.' );
		$this->assertSame( $rows[1], $this->rows( $ok ), 'The event after it is indexed.' );
		$this->assertSame( array( $bad ), array_keys( Index_Retries::all() ) );

		$index->retry_failed();

		$this->assertSame( $rows[0], $this->rows( $bad ), 'Right again once the filter works.' );
		$this->assertSame( array(), Index_Retries::all() );
	}

	/**
	 * A retry writes an event's past rows again too, since any of them can be missing.
	 *
	 * @since TBD
	 *
	 * @covers ::rebuild
	 * @covers ::rebuild_rows
	 * @covers ::retry_failed
	 * @covers ::extend
	 *
	 * @return void
	 */
	public function test_retry_writes_past_rows_again(): void {
		global $wpdb;

		$index  = Occurrence_Index::get_instance();
		$series = $this->event( 'publish' );
		$weekly = $this->row( array( 'starts_on' => $this->soon( -21 )->format( 'Y-m-d' ) ) );

		( new Event( $series ) )->rules()->replace( array( $weekly ) );

		$full = $this->keys( $series );
		$lose = static function () use ( $wpdb, $series, $full ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete(
				Occurrence_Index::table(),
				array(
					'post_id'       => $series,
					'recurrence_id' => $full[0],
				)
			);
		};

		$lose();
		$index->rebuild( $series );
		$this->assertNotContains( $full[0], $this->keys( $series ), 'A save keeps past rows as they are.' );

		Index_Retries::add( $series, false );
		$changed = wp_cache_get_last_changed( 'posts' );
		$index->retry_failed();
		$this->assertSame( $full, $this->keys( $series ) );
		$this->assertNotSame( $changed, wp_cache_get_last_changed( 'posts' ), 'Cached lists are read again.' );

		// The daily run retries too, but not each of its batches.
		$lose();
		Index_Retries::add( $series, false );
		$index->extend( $series );
		$this->assertArrayHasKey( $series, Index_Retries::all() );
		$index->run_extend();
		$this->assertSame( $full, $this->keys( $series ) );
		$this->assertSame( array(), Index_Retries::all() );
	}

	/**
	 * Events past a full batch of retries are scheduled for the next run, and none once all are written.
	 *
	 * @since TBD
	 *
	 * @covers ::retry
	 * @covers ::retry_failed
	 *
	 * @return void
	 */
	public function test_retries_go_on_past_a_batch(): void {
		$index = Occurrence_Index::get_instance();

		// Events deleted since, which only have rows to delete.
		for ( $i = 0; $i <= Occurrence_Index::BATCH_SIZE; $i++ ) {
			Index_Retries::add( 900000 + $i, false );
		}

		// As WP-Cron does before it runs the event.
		wp_clear_scheduled_hook( Index_Retries::ACTION );
		$index->retry_failed();

		$this->assertCount( 1, Index_Retries::all() );
		$this->assertIsInt( wp_next_scheduled( Index_Retries::ACTION ), 'The one left is scheduled.' );

		wp_clear_scheduled_hook( Index_Retries::ACTION );
		$index->retry_failed();

		$this->assertSame( array(), Index_Retries::all() );
		$this->assertFalse( wp_next_scheduled( Index_Retries::ACTION ) );
	}

	/**
	 * Deleting an event before the index is built, when its table may not exist, runs no query on it.
	 *
	 * @since TBD
	 *
	 * @covers ::delete
	 *
	 * @return void
	 */
	public function test_delete_before_the_index_is_built(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->series( 1 )[0];

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->while_broken( 'DELETE FROM `' . Occurrence_Index::table() . '`', fn() => $index->delete( $series ) );

		$this->assertSame( array(), Index_Retries::all(), 'No delete to fail.' );
	}

	/**
	 * An event whose retries keep failing, or that can't be listed, has the whole index built again.
	 *
	 * @since TBD
	 *
	 * @covers ::retry_failed
	 * @covers ::retry
	 * @covers ::attempt
	 * @covers ::invalidate
	 * @covers ::start_build
	 *
	 * @return void
	 */
	public function test_failing_past_the_limit_invalidates(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->series( 1 )[0];
		$table  = 'DELETE FROM `' . Occurrence_Index::table() . '`';

		$this->while_broken( $table, fn() => $index->rebuild( $series ) );

		for ( $i = 1; $i < Index_Retries::LIMIT; $i++ ) {
			$this->while_broken( $table, array( $index, 'retry_failed' ) );
			$this->assertTrue( $index->is_ready(), 'Within the limit.' );
			$this->assertSame(
				array(),
				Utility::get_hidden_property( $index, 'pending' )[ get_current_blog_id() ],
				'Not retried again in the same request.'
			);
		}

		$this->while_broken( $table, array( $index, 'retry_failed' ) );
		$this->assertFalse( $index->is_ready() );
		$this->assertNotEmpty( get_option( Occurrence_Index::STALE_OPTION ) );

		$this->build( $index );
		$this->assertTrue( $index->is_ready() );
		$this->assertSame( array(), Index_Retries::all(), 'A build starts the list again.' );

		// Without the list, nothing would retry the event.
		add_filter( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . $series, '__return_false' );
		$this->while_broken( $table, fn() => $index->rebuild( $series ) );
		remove_filter( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . $series, '__return_false' );
		$this->assertFalse( $index->is_ready() );
	}

	/**
	 * A build starts from an empty index, so rows from before it don't survive.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::clear
	 *
	 * @return void
	 */
	public function test_build_starts_empty(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Occurrence_Index::table(),
			array(
				'post_id'            => 999999,
				'recurrence_id'      => '20261211T200000',
				'datetime_start'     => '2026-12-11 20:00:00',
				'datetime_start_gmt' => '2026-12-12 01:00:00',
				'datetime_end'       => '2026-12-11 22:00:00',
				'datetime_end_gmt'   => '2026-12-12 03:00:00',
				'timezone'           => 'America/New_York',
			)
		);
		$index->invalidate();
		$this->build( $index );

		$this->assertTrue( $index->is_ready() );
		$this->assertSame( array(), $this->rows( 999999 ), 'A stale row is gone.' );
		$this->assertSame( '', get_option( Occurrence_Index::STALE_OPTION ), 'The build cleared the stale flag.' );
	}

	/**
	 * Checking a built index costs no query in a new request, even without a persistent object cache.
	 *
	 * @since TBD
	 *
	 * @covers ::is_ready
	 * @covers ::maybe_install
	 * @covers ::invalidate
	 *
	 * @return void
	 */
	public function test_is_ready_makes_no_query(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		$index->invalidate();
		$this->build( $index );

		// As a new request starts: nothing cached but the autoloaded options.
		wp_cache_flush();
		wp_load_alloptions();
		$queries = $wpdb->num_queries;

		$this->assertTrue( $index->is_ready() );
		$this->assertSame( $queries, $wpdb->num_queries, 'A healthy index is checked without a query.' );

		$index->invalidate();
		wp_cache_flush();

		$this->assertFalse( $index->is_ready(), 'A failed write still marks it unready.' );
	}

	/**
	 * A build clears a flag another request set after this one cached the empty one.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 *
	 * @return void
	 */
	public function test_build_clears_flag_set_by_another_request(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();

		update_option( Occurrence_Index::STALE_OPTION, '', true );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		// Past this request's options cache, as another request writes it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => (string) time() ),
			array( 'option_name' => Occurrence_Index::STALE_OPTION )
		);
		$this->assertSame( '', get_option( Occurrence_Index::STALE_OPTION ), 'This request has not seen the flag.' );

		$this->build( $index );

		$this->assertTrue( $index->is_ready(), 'The build cleared the flag and published.' );
	}

	/**
	 * A build doesn't publish when a write fails elsewhere while it runs.
	 *
	 * @since TBD
	 *
	 * @covers ::build_batch
	 * @covers ::went_stale
	 *
	 * @return void
	 */
	public function test_build_not_published_when_stale_meanwhile(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->event();

		( new Event( $series ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-05' ) ) ) );

		// As if another request's write failed during the rule pass.
		$fail_elsewhere = static function ( array $occurrences ): array {
			update_option( Occurrence_Index::STALE_OPTION, (string) time(), true );

			return $occurrences;
		};

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		add_filter( 'gatherpress_event_occurrences', $fail_elsewhere );
		$this->build( $index );
		remove_filter( 'gatherpress_event_occurrences', $fail_elsewhere );

		$this->assertFalse( $index->is_ready() );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'The build ends.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'went_stale' ) );
		update_option( Occurrence_Index::STALE_OPTION, '', true );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'went_stale' ), 'An empty flag is not stale.' );
		delete_option( Occurrence_Index::STALE_OPTION );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'went_stale' ), 'Nor is a missing one.' );
		// The failed build keeps its lock until the timeout.
		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'clear' ), 'Not without the lock.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'clear' ) );
		$clear = fn() => Utility::invoke_hidden_method( $index, 'clear' );

		$this->assertFalse( $this->while_broken( 'DELETE FROM', $clear ) );
	}

	/**
	 * A write that fails just before a build publishes still leaves the index unready.
	 *
	 * @since TBD
	 *
	 * @covers ::is_ready
	 * @covers ::maybe_install
	 * @covers ::build_batch
	 * @covers ::invalidate
	 *
	 * @return void
	 */
	public function test_failed_write_racing_the_publish(): void {
		$index = Occurrence_Index::get_instance();

		// As if another request's write failed after the build's last check, just before it publishes.
		$fail_first = static function ( mixed $value ) use ( $index ): mixed {
			$index->invalidate();

			return $value;
		};

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		add_filter( 'pre_update_option_' . Occurrence_Index::SCHEMA_OPTION, $fail_first );
		$this->build( $index );
		remove_filter( 'pre_update_option_' . Occurrence_Index::SCHEMA_OPTION, $fail_first );

		$this->assertSame(
			Occurrence_Index::SCHEMA_VERSION,
			get_option( Occurrence_Index::SCHEMA_OPTION ),
			'The build published.'
		);
		$this->assertFalse( $index->is_ready(), 'The stale flag keeps it unready.' );

		// The retry build: unready throughout, and still unready if it stops partway.
		$series = $this->event();

		( new Event( $series ) )->rules()->replace( array( $this->row( array( 'starts_on' => '2099-01-05' ) ) ) );

		$ready_during = array();
		$stop         = static function ( string $option ) use ( $index, &$ready_during ): void {
			// The last batch deletes the cursor just before it publishes.
			if ( Occurrence_Index::BUILD_OPTION === $option ) {
				$ready_during[] = $index->is_ready();

				throw new RuntimeException( 'The request stopped.' );
			}
		};

		add_action( 'delete_option', $stop );

		try {
			$this->build( $index );
		} catch ( RuntimeException $stopped ) {
			unset( $stopped );
		}

		remove_action( 'delete_option', $stop );

		$this->assertSame( array( false ), $ready_during, 'Unready during the retry build.' );
		$this->assertFalse( $index->is_ready(), 'Unready after it stopped.' );
		// The lock is written straight to the table, past this request's options cache.
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertNotFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'Its lock waits out the timeout.' );

		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->build( $index );

		$this->assertTrue( $index->is_ready(), 'A build that finishes clears the flag and publishes.' );
	}

	/**
	 * A failed copy leaves the index unready and keeps the lock, so the next try waits out the timeout.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::copy_events
	 *
	 * @return void
	 */
	public function test_install_after_a_failed_copy(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();
		$break = static fn( string $query ): string => str_contains( $query, 'SELECT e.post_id' ) ? 'NOT SQL' : $query;

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		delete_option( Occurrence_Index::LOCK_OPTION );
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );
		$this->build( $index );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );

		$this->assertFalse( $index->is_ready() );
		$this->assertNotFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'The lock stays until it times out.' );
		$this->assertFalse( Utility::get_hidden_property( $index, 'building' ) );
	}

	/**
	 * The helpers, called directly for each of their paths.
	 *
	 * @since TBD
	 *
	 * @covers ::lock
	 * @covers ::copy_events
	 * @covers ::rebuild_all
	 * @covers ::rows_end
	 * @covers ::rebuild_from
	 * @covers ::rebuild_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_between
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::next_cursor
	 * @covers ::utc
	 *
	 * @return void
	 */
	public function test_helpers(): void {
		$index = Occurrence_Index::get_instance();

		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ), 'A free lock.' );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'lock' ), 'A held lock.' );
		update_option( Occurrence_Index::LOCK_OPTION, (string) ( time() - Occurrence_Index::LOCK_TIMEOUT - 1 ), false );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ), 'An abandoned lock.' );
		delete_option( Occurrence_Index::LOCK_OPTION );

		$this->assertTrue( Utility::invoke_hidden_method( $index, 'copy_events' ), 'Nothing to copy is still a copy.' );
		$copy = fn() => Utility::invoke_hidden_method( $index, 'copy_events' );

		$this->assertFalse( $this->while_broken( 'SELECT e.post_id', $copy ), 'A failed copy.' );

		$draft  = $this->event();
		$series = $this->event( 'publish' );

		$this->assertNull( Utility::invoke_hidden_method( $index, 'rebuild_from', array( new Event( $draft ) ) ) );
		$this->assertNull(
			Utility::invoke_hidden_method( $index, 'rebuild_from', array( new Event( $series ) ) ),
			'No rules.'
		);

		( new Event( $series ) )->rules()->replace(
			array( $this->row( array( 'starts_on' => $this->soon( 1 )->format( 'Y-m-d' ) ) ) )
		);
		$index->delete( $series );

		$this->assertNull(
			Utility::invoke_hidden_method( $index, 'rebuild_from', array( new Event( $series ) ) ),
			'Not indexed yet.'
		);

		$this->assertTrue( Utility::invoke_hidden_method( $index, 'rebuild_all', array( array( $series ) ) ) );
		$this->assertEquals(
			$index->horizon()->format( 'Y-m-d' ),
			Utility::invoke_hidden_method( $index, 'rows_end', array( new Event( 0 ) ) )->format( 'Y-m-d' ),
			'Without saved dates, rows end at the horizon.'
		);

		$this->assertEquals(
			$this->utc_today(),
			Utility::invoke_hidden_method( $index, 'rebuild_from', array( new Event( $series ) ) ),
			'From today once indexed ahead.'
		);

		$this->assertTrue( ( new Occurrence_Index_Rows( $series ) )->insert( array() ) );
		$utc   = Utility::invoke_hidden_method( $index, 'utc', array( '2026-12-01 10:00:00' ) );
		$later = $utc->modify( '+1 day' );

		$this->assertSame( 'UTC', $utc->getTimezone()->getName() );
		$this->assertSame(
			$later,
			( new Occurrence_Index_Rows( $series ) )->next_cursor( array(), $utc, $later ),
			'A short batch moves to the range end.'
		);

		$event = new Event( $series );
		$first = $event->occurrences()->in_range( $this->soon( 1 ), $this->soon( 9 ) )[0];
		$full  = array_fill( 0, Occurrences::MAX_OCCURRENCES, $first );
		$start = $first->start->setTimezone( new DateTimeZone( 'UTC' ) );

		$this->assertEquals(
			$start,
			( new Occurrence_Index_Rows( $series ) )->next_cursor( $full, $start->modify( '-1 day' ), $later ),
			'A full batch continues from its last occurrence.'
		);
		$end = $start->modify( '+1 day' );

		$this->assertSame(
			$end,
			( new Occurrence_Index_Rows( $series ) )->next_cursor( $full, $start, $end ),
			"A full batch that can't move forward moves to the range's end."
		);

		$index->delete( $series );
		$this->assertTrue(
			( new Occurrence_Index_Rows( $series ) )->insert_between( $this->soon( 1 ), $this->soon( 9 ) )
		);
		$this->assertCount( 2, $this->keys( $series ), 'Two weekly occurrences in eight days.' );

		$gone = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		wp_delete_post( $gone, true );
		$this->assertTrue(
			( new Occurrence_Index_Rows( $gone ) )->insert_between( $this->soon( 1 ), $this->soon( 9 ) ),
			'An event that is gone has nothing to write.'
		);
		$this->assertSame( array(), $this->keys( $gone ) );

		$index->delete( $series );
		$this->assertTrue( ( new Occurrence_Index_Rows( $series ) )->insert( array( $first ) ) );
		$this->assertSame( array( $first->recurrence_id ), $this->keys( $series ), 'One row written.' );

		$insert_rows = fn() => ( new Occurrence_Index_Rows( $series ) )->insert( array( $first ) );
		$delete_rows = fn() => ( new Occurrence_Index_Rows( $series ) )->delete();
		$rebuild     = fn() => Utility::invoke_hidden_method( $index, 'rebuild_rows', array( $series ) );

		$this->assertFalse( $this->while_broken( 'INSERT IGNORE INTO', $insert_rows ), 'A failed insert.' );
		$this->assertFalse( $this->while_broken( 'DELETE FROM', $delete_rows ), 'A failed delete.' );
		$this->assertFalse( $this->while_broken( 'DELETE FROM', $rebuild ), 'A rebuild whose delete failed.' );
		$this->assertTrue( ( new Occurrence_Index_Rows( $series ) )->delete() );
	}

	/**
	 * Deleting every rule at once rebuilds each former series from its saved date at shutdown.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rule_meta_bulk_delete
	 * @covers ::handle_rule_meta_change
	 *
	 * @return void
	 */
	public function test_rule_meta_deleted_for_every_post(): void {
		$index  = Occurrence_Index::get_instance();
		$series = $this->event( 'publish' );
		$start  = $this->soon( 7 );

		( new Event( $series ) )->rules()->replace(
			array( $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) )
		);
		$this->assertGreaterThan( 1, count( $this->keys( $series ) ) );
		Utility::set_and_get_hidden_property( $index, 'pending', array() );

		$index->handle_rule_meta_bulk_delete( array( 1 ), $series, Rules::META_KEY );
		$index->handle_rule_meta_bulk_delete( array( 1 ), 0, 'gatherpress_other' );
		$index->handle_rule_meta_bulk_delete( array(), 0, Rules::META_KEY );
		$index->handle_rule_meta_change( array(), 0, Rules::META_KEY );

		$this->assertSame(
			array(),
			Utility::get_hidden_property( $index, 'pending' ),
			'Only a delete across every post.'
		);

		delete_post_meta_by_key( Rules::META_KEY );

		$this->assertSame(
			array( get_current_blog_id() => array( $series => true ) ),
			Utility::get_hidden_property( $index, 'pending' ),
			'The series is queued, and post 0 is not.'
		);

		$index->rebuild_pending();

		$this->assertSame(
			array( $start->format( 'Ymd' ) . 'T190000' ),
			$this->keys( $series ),
			'Only its saved date is left.'
		);
	}

	/**
	 * Of two requests taking over an abandoned lock, only the one that replaces the value it read gets it.
	 *
	 * @since TBD
	 *
	 * @covers ::lock
	 * @covers ::unlock
	 *
	 * @return void
	 */
	public function test_lock_takeover_and_release_are_owned(): void {
		global $wpdb;

		$index  = Occurrence_Index::get_instance();
		$raced  = false;
		$other  = static function () use ( $wpdb ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => 'other' ),
				array( 'option_name' => Occurrence_Index::LOCK_OPTION )
			);
		};
		$race   = static function ( string $query ) use ( &$raced, $other ): string {
			$locking = str_starts_with( $query, 'UPDATE' ) && str_contains( $query, Occurrence_Index::LOCK_OPTION );

			if ( ! $raced && $locking ) {
				$raced = true;
				$other();
			}

			return $query;
		};
		$stored = fn() => Utility::invoke_hidden_method( $index, 'stored', array( Occurrence_Index::LOCK_OPTION ) );

		update_option( Occurrence_Index::LOCK_OPTION, (string) ( time() - Occurrence_Index::LOCK_TIMEOUT - 1 ), false );
		add_filter( 'query', $race );
		$taken = Utility::invoke_hidden_method( $index, 'lock' );
		remove_filter( 'query', $race );

		$this->assertFalse( $taken, 'Another request replaced it first.' );
		$this->assertSame( 'other', $stored() );

		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ) );
		$other();
		Utility::invoke_hidden_method( $index, 'unlock' );

		$this->assertSame( 'other', $stored(), 'A lock this request lost stays with its new holder.' );

		delete_option( Occurrence_Index::LOCK_OPTION );
		$index->build_batch();

		$this->assertNull( $stored(), 'A batch with no build releases the lock it took.' );
	}

	/**
	 * A request that lost its lock to a takeover neither empties the index nor moves or publishes the build.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_install
	 * @covers ::build_batch
	 * @covers ::holds_lock
	 * @covers ::clear
	 *
	 * @return void
	 */
	public function test_lost_lock_writes_nothing(): void {
		global $wpdb;

		$index  = Occurrence_Index::get_instance();
		$series = $this->series( 1 )[0];
		$rows   = $this->rows( $series );
		$take   = static function () use ( $wpdb ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => 'other' ),
				array( 'option_name' => Occurrence_Index::LOCK_OPTION )
			);
		};
		$taken  = static function ( array $occurrences ) use ( $take ): array {
			$take();

			return $occurrences;
		};

		$index->invalidate();
		add_action( 'delete_option_' . Occurrence_Index::STALE_OPTION, $take );
		$this->build( $index );
		remove_action( 'delete_option_' . Occurrence_Index::STALE_OPTION, $take );

		$this->assertSame( $rows, $this->rows( $series ), 'The index is not emptied.' );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'No build starts.' );

		delete_option( Occurrence_Index::LOCK_OPTION );
		update_option( Occurrence_Index::BUILD_OPTION, '0', false );
		add_filter( 'gatherpress_event_occurrences', $taken );
		$index->build_batch();
		remove_filter( 'gatherpress_event_occurrences', $taken );

		$this->assertSame( '0', get_option( Occurrence_Index::BUILD_OPTION ), 'The cursor is left to the new holder.' );
		$this->assertFalse( $index->is_ready(), 'The build is not published.' );

		// Taken over after the request last checked its lock, just before it empties the index.
		$table   = Occurrence_Index::table();
		$late    = static function ( string $query ) use ( $take, $table ): string {
			if ( str_starts_with( $query, 'DELETE FROM `' . $table . '` WHERE EXISTS' ) ) {
				$take();
			}

			return $query;
		};
		$cleared = static fn(): bool => Utility::invoke_hidden_method( $index, 'clear' );

		delete_option( Occurrence_Index::LOCK_OPTION );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ) );
		add_filter( 'query', $late );
		$this->assertFalse( $cleared(), 'A takeover before the delete stops it.' );
		remove_filter( 'query', $late );

		$this->assertSame( $rows, $this->rows( $series ), 'The index is not emptied.' );
	}

	/**
	 * Checking the lock renews it, so a lock about to expire can't be taken between the check and the write.
	 *
	 * @since TBD
	 *
	 * @covers ::holds_lock
	 * @covers ::lock_value
	 *
	 * @return void
	 */
	public function test_holding_the_lock_renews_it(): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();
		$old   = sprintf( '%d:mine', time() - Occurrence_Index::LOCK_TIMEOUT + 1 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Occurrence_Index::LOCK_OPTION,
				'option_value' => $old,
				'autoload'     => 'no',
			)
		);
		Utility::set_and_get_hidden_property( $index, 'lock_token', $old );

		$this->assertTrue( Utility::invoke_hidden_method( $index, 'holds_lock' ) );
		$held = Utility::invoke_hidden_method( $index, 'stored', array( Occurrence_Index::LOCK_OPTION ) );

		$this->assertLessThan( 2, time() - (int) $held, 'The lock is fresh again.' );

		// A second after the old lock would have expired, another request can't take it.
		$this->assertFalse( Utility::invoke_hidden_method( Occurrence_Index::get_instance(), 'lock' ) );

		Utility::set_and_get_hidden_property( $index, 'lock_token', $old );

		$this->assertFalse( Utility::invoke_hidden_method( $index, 'holds_lock' ), 'A token it no longer holds.' );
	}

	/**
	 * A failed lookup of events with rules neither publishes a build nor changes the index in the daily run.
	 *
	 * @since TBD
	 *
	 * @covers ::repeating
	 * @covers ::build_batch
	 * @covers ::extend
	 *
	 * @return void
	 */
	public function test_failed_series_lookup(): void {
		$index = Occurrence_Index::get_instance();

		$this->series( 1 );
		$this->while_broken( 'SELECT e.post_id FROM', array( $index, 'extend' ) );

		$this->assertTrue( $index->is_ready(), 'The daily run changes nothing.' );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$this->while_broken( 'SELECT e.post_id FROM', fn() => $this->build( $index ) );

		$this->assertFalse( $index->is_ready(), 'The build is not published.' );
		$this->assertFalse( get_option( Occurrence_Index::BUILD_OPTION ), 'The build ends.' );
	}

	/**
	 * The helpers for retries and for starting a build, called directly for each of their paths.
	 *
	 * @since TBD
	 *
	 * @covers ::attempt
	 * @covers ::start_build
	 * @covers ::is_locked
	 *
	 * @return void
	 */
	public function test_retry_and_build_helpers(): void {
		$index   = Occurrence_Index::get_instance();
		$series  = $this->series( 1 )[0];
		$attempt = static fn( bool $written ): bool => Utility::invoke_hidden_method(
			$index,
			'attempt',
			array( $series, static fn(): bool => $written )
		);
		$table   = 'DELETE FROM `' . Occurrence_Index::table() . '`';

		$this->assertTrue( $attempt( true ) );
		$this->assertSame( array(), Index_Retries::all() );
		$this->assertFalse( $attempt( false ) );
		$this->assertArrayHasKey( $series, Index_Retries::all() );

		$this->while_broken( $table, array( $index, 'rebuild_pending' ) );
		$this->assertSame( 0, Index_Retries::all()[ $series ]['retries'], 'The end of a request is not counted.' );
		$this->while_broken( $table, array( $index, 'retry_failed' ) );
		$this->assertSame( 1, Index_Retries::all()[ $series ]['retries'] );
		$index->retry_failed();
		$this->assertSame( array(), Index_Retries::all() );

		$this->assertFalse( Utility::invoke_hidden_method( $index, 'is_locked' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'start_build' ), 'Started.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'start_build' ), 'Under way.' );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'lock' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $index, 'is_locked' ) );
		delete_option( Occurrence_Index::BUILD_OPTION );
		$this->assertFalse( Utility::invoke_hidden_method( $index, 'start_build' ), 'Another request builds.' );
	}

	/**
	 * A rule delete whose events can't be found marks the index unready.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rule_meta_bulk_delete
	 *
	 * @return void
	 */
	public function test_unknown_events_invalidate(): void {
		$index  = Occurrence_Index::get_instance();
		$lookup = fn() => $index->handle_rule_meta_bulk_delete( array( 1 ), 0, Rules::META_KEY );

		$this->while_broken( 'SELECT DISTINCT post_id FROM', $lookup );

		$this->assertFalse( $index->is_ready() );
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
	 * Midnight today, in UTC.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The moment.
	 */
	protected function utc_today(): DateTimeImmutable {
		return new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A rebuild queued inside switch_to_blog() runs on the site the meta was written on.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::handle_rule_meta_change
	 * @covers ::rebuild_pending
	 *
	 * @return void
	 */
	public function test_pending_rebuild_on_another_site(): void {
		$index   = Occurrence_Index::get_instance();
		$site_id = $this->factory()->blog->create();
		$start   = $this->soon( 7 );

		switch_to_blog( $site_id );
		// The plugin isn't network-active here, so the new site's tables are created as activation would.
		Utility::invoke_hidden_method( Core_Setup::get_instance(), 'create_tables' );
		$this->build( $index );

		$post_id = $this->event();

		$this->save_dates( $post_id, $start->format( 'Y-m-d' ) . ' 19:00:00', $start->format( 'Y-m-d' ) . ' 20:30:00' );
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $post_id, Rules::META_KEY, $this->row( array( 'starts_on' => $start->format( 'Y-m-d' ) ) ) );
		restore_current_blog();

		$index->rebuild_pending();
		switch_to_blog( $site_id );
		$keys = $this->keys( $post_id );
		restore_current_blog();

		$second = $start->modify( '+7 days' )->format( 'Ymd' ) . 'T190000';

		$this->assertSame( $second, $keys[1], 'Rebuilt on its own site.' );
	}
}
