<?php
/**
 * Class handles unit tests for the status and past-horizon columns of the occurrence index.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Occurrence\Index_Rows as Occurrence_Index_Rows;
use GatherPress\Core\Event\Occurrence\Index_Status as Occurrence_Index_Status;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Index_Status.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Index_Status
 */
class Test_Index_Status extends Base {

	/**
	 * Start each test with an empty index that is ready.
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
	}

	/**
	 * Unregister a test's post type, which WordPress keeps between tests, even when an assertion failed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( post_type_exists( 'unit_test_event' ) ) {
			unregister_post_type( 'unit_test_event' );
		}

		// A failed write leaves its event here, and the index outlives the test.
		Utility::set_and_get_hidden_property( Occurrence_Index::get_instance(), 'pending', array() );

		parent::tear_down();
	}

	/**
	 * A published weekly event that started two weeks ago, indexed a month ahead.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
		add_filter( 'gatherpress_event_occurrence_index_horizon', array( $this, 'one_month' ) );

		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '-2 weeks +1 day' ) ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '12:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		return $post_id;
	}

	/**
	 * A horizon of one month.
	 *
	 * @since TBD
	 *
	 * @return int The months.
	 */
	public function one_month(): int {
		return 1;
	}

	/**
	 * The status each of an event's rows holds, by recurrence ID, earliest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id      The event's post ID.
	 * @param int $past_horizon 1 for the row past the horizon, 0 for the others.
	 *
	 * @return array<string, string> The statuses.
	 */
	protected function statuses( int $post_id, int $past_horizon = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT recurrence_id, status FROM %i WHERE post_id = %d AND past_horizon = %d ORDER BY recurrence_id',
				Occurrence_Index::table(),
				$post_id,
				$past_horizon
			),
			ARRAY_A
		);

		return array_column( $rows, 'status', 'recurrence_id' );
	}

	/**
	 * Create an occurrence's override.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The occurrence.
	 * @param string $status        Optional. A status of its own.
	 *
	 * @return int The override's post ID.
	 */
	protected function override( int $post_id, string $recurrence_id, string $status = '' ): int {
		$override_id = Occurrence_Overrides::get_instance()->save( $post_id, $recurrence_id );

		$this->assertIsInt( $override_id );

		if ( '' !== $status ) {
			$this->assertTrue( Occurrence_Status::set( get_post( $override_id ), $status ) );
		}

		return $override_id;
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
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Index_Status::get_instance();
		$hooks    = array();

		foreach (
			array(
				'set_object_terms'           => 'handle_terms_set',
				'deleted_term_relationships' => 'handle_terms_removed',
				'added_post_meta'            => 'handle_meta_change',
				'updated_post_meta'          => 'handle_meta_change',
				'deleted_post_meta'          => 'handle_meta_change',
				'save_post_' . Occurrence_Overrides::POST_TYPE => 'handle_override_change',
				'after_delete_post'          => 'handle_override_change',
				'post_updated'               => 'handle_rename',
			) as $name => $method
		) {
			$hooks[] = array(
				'type'     => 'action',
				'name'     => $name,
				'priority' => 10,
				'callback' => array( $instance, $method ),
			);
		}

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Rows follow the event's status, and an occurrence's own through every change to its override.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_terms_set
	 * @covers ::handle_terms_removed
	 * @covers ::handle_meta_change
	 * @covers ::handle_override_change
	 * @covers ::refresh
	 * @covers ::write
	 * @covers ::update
	 * @covers \GatherPress\Core\Event\Occurrence\Index::refresh_statuses
	 *
	 * @return void
	 */
	public function test_rows_follow_statuses(): void {
		$series = $this->series();
		$keys   = array_keys( $this->statuses( $series ) );

		$this->assertGreaterThan( 5, count( $keys ) );

		$expect = function ( string $status, array $own, string $message ) use ( $series, $keys ): void {
			$this->assertSame(
				array_merge( array_fill_keys( $keys, $status ), $own ),
				$this->statuses( $series ),
				$message
			);
		};

		$expect( 'scheduled', array(), 'As built.' );

		wp_cache_set( 'last_changed', 'before', 'posts' );
		( new Event_Status( $series ) )->set( 'postponed' );
		$expect( 'postponed', array(), 'Past rows too.' );
		$this->assertNotSame( 'before', wp_cache_get( 'last_changed', 'posts' ), 'Cached lists are dropped.' );

		$override = $this->override( $series, $keys[3], 'canceled' );
		$expect( 'postponed', array( $keys[3] => 'canceled' ), 'One canceled.' );

		( new Event_Status( $series ) )->set( 'tentative' );
		$expect( 'tentative', array( $keys[3] => 'canceled' ), 'It keeps its own.' );

		Occurrence_Status::set( get_post( $override ), 'scheduled' );
		$expect( 'tentative', array( $keys[3] => 'scheduled' ), 'Its own, though it is the default.' );

		Occurrence_Status::set( get_post( $override ), '' );
		$expect( 'tentative', array(), 'It follows its event again.' );

		update_post_meta( $override, Occurrence_Status::DEFAULT_CHOSEN_META_KEY, true );
		$expect( 'tentative', array( $keys[3] => 'scheduled' ), 'The choice alone.' );
		delete_post_meta( $override, Occurrence_Status::DEFAULT_CHOSEN_META_KEY );
		$expect( 'tentative', array(), 'And without it.' );

		Occurrence_Status::set( get_post( $override ), 'canceled' );
		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => Occurrence_Overrides::DRAFT,
			)
		);
		$expect( 'tentative', array(), 'A draft changes nothing.' );
		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => Occurrence_Overrides::STATUS,
			)
		);
		$expect( 'tentative', array( $keys[3] => 'canceled' ), 'Published again.' );

		wp_delete_post( $override, true );
		$expect( 'tentative', array(), 'Its override deleted.' );

		wp_remove_object_terms( $series, 'tentative', Event::TAXONOMY_STATUS );
		$expect( 'scheduled', array(), 'Without a status, the default.' );
	}

	/**
	 * An event that stopped repeating has its own status in its row, not the one its first occurrence had.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers \GatherPress\Core\Event\Occurrence\Status::shown_by_occurrences
	 *
	 * @return void
	 */
	public function test_row_of_an_event_that_stopped_repeating(): void {
		add_filter( 'gatherpress_event_occurrence_index_horizon', array( $this, 'one_month' ) );

		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rules  = array(
			array(
				'starts_on' => gmdate( 'Y-m-d', strtotime( '+2 days' ) ),
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '12:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
		);

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( $rules ) );

		$first = (string) array_key_first( $this->statuses( $series ) );

		$this->override( $series, $first, 'canceled' );
		$this->assertSame( 'canceled', $this->statuses( $series )[ $first ] );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array() ) );
		Occurrence_Index::get_instance()->rebuild( $series );
		$this->assertSame( array( $first => 'scheduled' ), $this->statuses( $series ), 'Its own status.' );

		( new Event_Status( $series ) )->set( 'postponed' );
		$this->assertSame( array( $first => 'postponed' ), $this->statuses( $series ), 'Its new status.' );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( $rules ) );
		Occurrence_Index::get_instance()->rebuild( $series );
		$this->assertSame( 'canceled', $this->statuses( $series )[ $first ], 'Once it repeats again.' );
	}

	/**
	 * Changes that can't affect a status leave the rows alone.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_terms_set
	 * @covers ::handle_terms_removed
	 * @covers ::handle_meta_change
	 * @covers ::handle_override_change
	 * @covers ::refresh
	 * @covers \GatherPress\Core\Event\Occurrence\Index::refresh_statuses
	 *
	 * @return void
	 */
	public function test_other_changes_write_nothing(): void {
		$instance = Occurrence_Index_Status::get_instance();
		$series   = $this->series();
		$post     = $this->factory()->post->create_and_get();
		$writes   = 0;
		$count    = static function ( string $query ) use ( &$writes ): string {
			$writes += str_starts_with( $query, 'UPDATE `' . Occurrence_Index::table() ) ? 1 : 0;

			return $query;
		};

		add_filter( 'query', $count );

		$instance->handle_terms_set( $series, array(), array( 5 ), Event::TAXONOMY_STATUS, false, array( '5' ) );
		$instance->handle_terms_set( $series, array(), array( 5 ), 'category', false, array() );
		$instance->handle_terms_removed( $series, array( 5 ), 'category' );
		$instance->handle_meta_change( 1, $series, 'another_key' );
		$instance->handle_override_change( $post->ID, $post );
		Utility::invoke_hidden_method( $instance, 'refresh', array( $post ) );
		Utility::invoke_hidden_method( $instance, 'refresh', array( null ) );
		$this->assertSame( 0, $writes );

		$instance->handle_terms_set( $series, array(), array( 5 ), Event::TAXONOMY_STATUS, false, array() );
		$this->assertSame( 1, $writes, 'One statement when no occurrence has its own.' );

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$instance->handle_terms_removed( $series, array( 5 ), Event::TAXONOMY_STATUS );
		$this->assertSame( 1, $writes, 'Nothing is written before the index exists.' );
	}

	/**
	 * Deleting a series doesn't refresh its rows for each override deleted with it.
	 *
	 * @since TBD
	 *
	 * @covers ::refresh
	 *
	 * @return void
	 */
	public function test_deleting_a_series_skips_its_overrides(): void {
		$series = $this->series();
		$keys   = array_slice( array_keys( $this->statuses( $series ) ), 0, 5 );
		$writes = 0;

		foreach ( $keys as $key ) {
			$this->override( $series, $key, 'canceled' );
		}

		add_filter(
			'query',
			static function ( string $query ) use ( &$writes ): string {
				$writes += str_starts_with( $query, 'UPDATE `' . Occurrence_Index::table() ) ? 1 : 0;

				return $query;
			}
		);
		wp_delete_post( $series, true );

		$this->assertLessThanOrEqual( 1, $writes, "At most the series' own status being removed." );
		$this->assertSame( array(), $this->statuses( $series ) );
		$this->assertSame( array(), $this->statuses( $series, 1 ) );
	}

	/**
	 * A status change adds the occurrences the horizon has reached since the last daily run.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index::refresh_statuses
	 *
	 * @return void
	 */
	public function test_status_change_brings_rows_up_to_the_horizon(): void {
		$series = $this->series();
		$all    = array_keys( $this->statuses( $series ) );
		$last   = end( $all );

		// As if the daily run hadn't reached the last one yet.
		( new Occurrence_Index_Rows( $series ) )->delete( new DateTimeImmutable( $last, new DateTimeZone( 'UTC' ) ) );
		$this->assertNotContains( $last, array_keys( $this->statuses( $series ) ) );

		foreach ( array_slice( $all, 0, -1 ) as $key ) {
			if ( $key > gmdate( 'Ymd\THis' ) ) {
				$this->override( $series, $key, 'canceled' );
			}
		}

		$this->assertSame( $last, ( new Event( $series ) )->occurrences()->primary()->recurrence_id );
		$this->assertSame( 'scheduled', $this->statuses( $series )[ $last ] ?? null, 'Its own row, not a later one.' );
		$this->assertArrayNotHasKey( $last, $this->statuses( $series, 1 ) );
	}

	/**
	 * A rebuild and the daily run write every row's status, including those they leave in place.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index::rebuild_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index::extend_rows
	 *
	 * @return void
	 */
	public function test_rebuild_and_daily_run_correct_statuses(): void {
		global $wpdb;

		$series   = $this->series();
		$index    = Occurrence_Index::get_instance();
		$expected = $this->statuses( $series );
		$last     = array_key_last( $expected );
		$spoil    = static fn() => $wpdb->update( // phpcs:ignore WordPress.DB
			Occurrence_Index::table(),
			array( 'status' => 'removed' ),
			array( 'post_id' => $series )
		);

		$this->assertLessThan( gmdate( 'Ymd' ), array_key_first( $expected ), 'It has a past row, which is kept.' );

		$spoil();
		$index->rebuild( $series );
		$this->assertSame( $expected, $this->statuses( $series ), 'A rebuild.' );

		// As if a status changed between reading the last occurrence and storing it.
		$outdated = static fn( array $occurrences ): array => array_map(
			static fn( $occurrence ) => $occurrence->with_status( 'canceled' ),
			$occurrences
		);

		$spoil();
		( new Occurrence_Index_Rows( $series ) )->delete( new DateTimeImmutable( $last, new DateTimeZone( 'UTC' ) ) );
		add_filter( 'gatherpress_event_occurrences', $outdated );
		$index->extend();
		remove_filter( 'gatherpress_event_occurrences', $outdated );
		$this->assertSame( $expected, $this->statuses( $series ), 'The daily run.' );
	}

	/**
	 * Of two statuses with the same priority, a build and an event's own status pick the same one.
	 *
	 * @since TBD
	 *
	 * @covers ::write_all
	 * @covers \GatherPress\Core\Event\Status::get_all
	 *
	 * @return void
	 */
	public function test_equal_priorities(): void {
		$tied = static function ( array $statuses ): array {
			// The names sort the other way around from the slugs, as terms come back by name.
			$statuses['aa-tied'] = array(
				'label'    => 'Zulu',
				'priority' => 60,
			);
			$statuses['zz-tied'] = array(
				'label'    => 'Alpha',
				'priority' => 60,
			);

			// PHP compares these as numbers unless told otherwise, and slugs are text.
			foreach ( array( '2', '10' ) as $slug ) {
				$statuses[ $slug ] = array(
					'label'    => 'Tied ' . $slug,
					'priority' => 70,
				);
			}

			return $statuses;
		};

		add_filter( 'gatherpress_event_statuses', $tied );

		foreach (
			array(
				'aa-tied' => 'Zulu',
				'zz-tied' => 'Alpha',
				'2'       => 'Tied 2',
				'10'      => 'Tied 10',
			) as $slug => $name
		) {
			wp_insert_term( $name, Event::TAXONOMY_STATUS, array( 'slug' => (string) $slug ) );
		}

		$series = $this->series();

		wp_set_object_terms( $series, array( 'zz-tied', 'aa-tied' ), Event::TAXONOMY_STATUS );

		$this->assertSame( array( 'aa-tied', 'zz-tied' ), ( new Event_Status( $series ) )->get_all() );
		$this->assertSame( array( 'aa-tied' ), array_values( array_unique( $this->statuses( $series ) ) ) );
		$this->assertTrue( Occurrence_Index_Status::write_all() );
		$this->assertSame( array( 'aa-tied' ), array_values( array_unique( $this->statuses( $series ) ) ), 'A build.' );

		wp_set_object_terms( $series, array( '2', '10' ), Event::TAXONOMY_STATUS );

		$this->assertSame( array( '10', '2' ), ( new Event_Status( $series ) )->get_all() );
		$this->assertTrue( Occurrence_Index_Status::write_all() );
		$this->assertSame( array( '10' ), array_values( array_unique( $this->statuses( $series ) ) ), 'As text.' );
	}

	/**
	 * A failed write has the index built again.
	 *
	 * @since TBD
	 *
	 * @covers ::write
	 * @covers ::update
	 * @covers \GatherPress\Core\Event\Occurrence\Index::refresh_statuses
	 *
	 * @return void
	 */
	public function test_failed_write(): void {
		$series = $this->series();
		$keys   = array_keys( $this->statuses( $series ) );
		$index  = Occurrence_Index::get_instance();

		$this->override( $series, $keys[3], 'canceled' );

		$only  = fn() => Utility::invoke_hidden_method(
			Occurrence_Index_Status::get_instance(),
			'update',
			array( $series, 'postponed', array( $keys[3] ), true )
		);
		$write = static fn() => Occurrence_Index_Status::write( $series );

		$this->assertTrue( $only() );
		$this->assertSame( 'postponed', $this->statuses( $series )[ $keys[3] ] );
		$this->assertTrue( $write() );
		$this->assertSame( 'canceled', $this->statuses( $series )[ $keys[3] ] );
		$this->assertFalse( $this->while_broken( 'SET status', $only ) );
		$this->assertFalse( $this->while_broken( 'NOT IN', $write ), 'The first fails and the second works.' );
		$this->assertFalse( $this->while_broken( ' AND recurrence_id IN', $write ), 'The other way around.' );
		$this->assertTrue( $index->is_ready() );

		$this->while_broken( 'SET status', static fn() => $index->refresh_statuses( $series ) );
		$this->assertTrue( $index->is_ready(), 'Other events are still listed from it.' );
		$this->assertArrayHasKey( $series, Index_Retries::all(), 'This one is retried.' );
	}

	/**
	 * A build gives every event its status, the one with the highest priority when it has several.
	 *
	 * @since TBD
	 *
	 * @covers ::write_all
	 * @covers ::update_events
	 * @covers \GatherPress\Core\Event\Occurrence\Index::copy_events
	 *
	 * @return void
	 */
	public function test_build_writes_statuses(): void {
		$expected = array();

		foreach (
			array(
				'canceled'  => array( 'canceled' ),
				'postponed' => array( 'tentative', 'postponed' ),
				'scheduled' => array(),
			) as $shown => $terms
		) {
			$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

			( new Event( $post_id ) )->save_datetimes(
				array(
					'datetime_start' => '2099-01-05 10:00:00',
					'datetime_end'   => '2099-01-05 11:00:00',
					'timezone'       => 'UTC',
				)
			);
			// Terms are created with their names and slugs when first set.
			foreach ( $terms as $slug ) {
				( new Event_Status( $post_id ) )->set( $slug );
			}
			wp_set_object_terms( $post_id, $terms, Event::TAXONOMY_STATUS );

			$expected[ $post_id ] = $shown;
		}

		$index  = Occurrence_Index::get_instance();
		$series = $this->series();
		$keys   = array_keys( $this->statuses( $series ) );

		$this->override( $series, $keys[4], 'canceled' );
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		$index->run_build();
		$this->assertTrue( $index->is_ready() );

		foreach ( $expected as $post_id => $shown ) {
			$this->assertSame( array( $shown ), array_values( $this->statuses( $post_id ) ) );
			$this->assertSame( $shown, ( new Event_Status( $post_id ) )->get() );
		}

		$this->assertSame( 'canceled', $this->statuses( $series )[ $keys[4] ], 'An occurrence keeps its own.' );
		$this->assertSame( 'scheduled', $this->statuses( $series )[ $keys[3] ] );
		$this->assertFalse(
			$this->while_broken( 'AND post_id IN', static fn() => Occurrence_Index_Status::write_all() )
		);
		$this->assertTrue( Occurrence_Index_Status::write_all() );
		$this->assertTrue(
			Utility::invoke_hidden_method(
				Occurrence_Index_Status::get_instance(),
				'update_events',
				array( 'tentative', 'SELECT ' . (int) $series )
			)
		);
		$this->assertSame( array( 'tentative' ), array_values( array_unique( $this->statuses( $series ) ) ) );
	}

	/**
	 * A build copies each event in with its post type's default status, and rewrites only those with their own.
	 *
	 * @since TBD
	 *
	 * @covers ::default_sql
	 * @covers ::write_all
	 * @covers \GatherPress\Core\Event\Occurrence\Index::copy_events
	 *
	 * @return void
	 */
	public function test_build_copies_default_statuses(): void {
		global $wpdb;

		$index    = Occurrence_Index::get_instance();
		$statuses = static function ( array $statuses, string $post_type ): array {
			// The first status offered is the default.
			return 'unit_test_event' === $post_type
				? array_merge( array( 'tentative' => $statuses['tentative'] ), $statuses )
				: $statuses;
		};

		register_post_type( 'unit_test_event', array( 'supports' => array( 'title', Event::SUPPORT ) ) );
		add_filter( 'gatherpress_event_statuses', $statuses, 10, 2 );

		$events = array();

		foreach (
			array(
				'default'  => Event::POST_TYPE,
				'canceled' => Event::POST_TYPE,
				'other'    => 'unit_test_event',
				'not_one'  => 'post',
			) as $name => $post_type
		) {
			$events[ $name ] = $this->factory()->post->create( array( 'post_type' => $post_type ) );

			// Written directly, as only an event's dates can be saved.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->replace(
				Event::table(),
				array(
					'post_id'            => $events[ $name ],
					'datetime_start'     => '2099-01-05 10:00:00',
					'datetime_start_gmt' => '2099-01-05 10:00:00',
					'datetime_end'       => '2099-01-05 11:00:00',
					'datetime_end_gmt'   => '2099-01-05 11:00:00',
					'timezone'           => 'UTC',
				)
			);
		}

		// Without a status of their own, as an event from before statuses has none.
		wp_set_object_terms( $events['default'], array(), Event::TAXONOMY_STATUS );
		wp_set_object_terms( $events['other'], array(), Event::TAXONOMY_STATUS );
		( new Event_Status( $events['canceled'] ) )->set( 'canceled' );

		$shown = fn(): array => array_map(
			fn( int $post_id ): array => array_values( $this->statuses( $post_id ) ),
			$events
		);
		$copy  = static fn() => Utility::invoke_hidden_method( $index, 'copy_events' );

		// Setting the events up may have indexed them, and the copy leaves rows that exist alone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Index::table() ) ) );
		$this->assertFalse( $this->while_broken( 'AND post_id IN', $copy ), 'The statuses after the copy failed.' );
		$this->assertSame(
			array(
				'default'  => array( 'scheduled' ),
				'canceled' => array( 'scheduled' ),
				'other'    => array( 'tentative' ),
				'not_one'  => array( '' ),
			),
			$shown(),
			'The copy alone.'
		);

		$updates = array();
		$watch   = static function ( string $query ) use ( &$updates ): string {
			if ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, Occurrence_Index::table() ) ) {
				$updates[] = $query;
			}

			return $query;
		};

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		add_filter( 'query', $watch );
		$index->run_build();
		remove_filter( 'query', $watch );

		$this->assertTrue( $index->is_ready() );
		$this->assertSame(
			array(
				'default'  => array( 'scheduled' ),
				'canceled' => array( 'canceled' ),
				'other'    => array( 'tentative' ),
				'not_one'  => array( '' ),
			),
			$shown(),
			'The whole build.'
		);
		$this->assertNotEmpty( $updates );

		// On purpose for every update of the index, so a build never goes back to writing each row twice.
		foreach ( $updates as $update ) {
			$this->assertStringContainsString( $wpdb->term_relationships, $update, 'Only events with a status term.' );
		}
	}

	/**
	 * Without any event post type, every post has an empty status.
	 *
	 * @since TBD
	 *
	 * @covers ::default_sql
	 *
	 * @return void
	 */
	public function test_default_sql_without_event_post_types(): void {
		$post_types = get_post_types_by_support( Event::SUPPORT );

		$this->assertStringStartsWith( 'CASE p.post_type WHEN ', Occurrence_Index_Status::default_sql() );

		foreach ( $post_types as $post_type ) {
			remove_post_type_support( $post_type, Event::SUPPORT );
		}

		$sql = Occurrence_Index_Status::default_sql();

		foreach ( $post_types as $post_type ) {
			add_post_type_support( $post_type, Event::SUPPORT );
		}

		$this->assertSame( "''", $sql );
	}

	/**
	 * The next occurrence going ahead is stored past the horizon only while every one left within it is canceled.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_past_horizon
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete_past_horizon
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert
	 * @covers \GatherPress\Core\Event\Occurrence\Index::rebuild_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index::extend_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::last_start
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active_from
	 *
	 * @return void
	 */
	public function test_past_horizon_row(): void {
		$series   = $this->series();
		$index    = Occurrence_Index::get_instance();
		$upcoming = array_values(
			array_filter(
				array_keys( $this->statuses( $series ) ),
				static fn( string $key ): bool => $key > gmdate( 'Ymd\THis' )
			)
		);
		$last     = array_pop( $upcoming );

		foreach ( $upcoming as $key ) {
			$this->override( $series, $key, 'canceled' );
		}

		$this->assertSame( array(), $this->statuses( $series, 1 ), 'One within the horizon goes ahead.' );

		$override = $this->override( $series, $last, 'canceled' );
		$next     = ( new DateTimeImmutable( $last ) )->modify( '+1 week' )->format( 'Ymd\THis' );

		$this->assertSame( array( $next => 'scheduled' ), $this->statuses( $series, 1 ) );
		$this->assertSame( $next, ( new Event( $series ) )->occurrences()->primary()->recurrence_id );

		$index->rebuild( $series );
		$this->assertSame( array( $next ), array_keys( $this->statuses( $series, 1 ) ), 'Kept by a rebuild.' );

		$index->extend();
		$this->assertSame( array( $next ), array_keys( $this->statuses( $series, 1 ) ), 'Kept by the daily run.' );
		$this->assertArrayNotHasKey( $next, $this->statuses( $series ) );

		$this->override( $series, $next, 'canceled' );
		$after = ( new DateTimeImmutable( $next ) )->modify( '+1 week' )->format( 'Ymd\THis' );
		$this->assertSame( array( $after ), array_keys( $this->statuses( $series, 1 ) ), 'The one after it.' );

		remove_filter( 'gatherpress_event_occurrence_index_horizon', array( $this, 'one_month' ) );
		$index->extend();
		$this->assertSame( array(), $this->statuses( $series, 1 ), 'The horizon reached it.' );
		$this->assertSame( 'scheduled', $this->statuses( $series )[ $after ], 'It has a row like any other.' );
		$this->assertSame( 'canceled', $this->statuses( $series )[ $next ] );

		add_filter( 'gatherpress_event_occurrence_index_horizon', array( $this, 'one_month' ) );
		$index->extend();
		$this->assertSame( array( $after ), array_keys( $this->statuses( $series, 1 ) ), 'A shorter horizon again.' );

		Occurrence_Status::set( get_post( $override ), '' );
		$this->assertSame( array(), $this->statuses( $series, 1 ), 'One within the horizon is back on.' );

		( new Event_Status( $series ) )->set( 'canceled' );
		$this->assertSame( array(), $this->statuses( $series, 1 ), 'None goes ahead at all.' );
	}

	/**
	 * The row past the horizon is stored before the last occurrence going ahead ends.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_past_horizon
	 *
	 * @return void
	 */
	public function test_past_horizon_row_is_stored_ahead_of_time(): void {
		$series = $this->series();
		$keys   = array_values(
			array_filter(
				array_keys( $this->statuses( $series ) ),
				static fn( string $key ): bool => $key > gmdate( 'Ymd\THis' )
			)
		);

		// The first of them, tomorrow, goes ahead.
		foreach ( array_slice( $keys, 1 ) as $key ) {
			$this->override( $series, $key, 'canceled' );
		}

		$this->assertCount( 1, $this->statuses( $series, 1 ) );
		$this->assertSame( $keys[0], ( new Event( $series ) )->occurrences()->primary()->recurrence_id );
	}

	/**
	 * Failures to read or write the row past the horizon are reported, and an event without rules needs none.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::insert_past_horizon
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete_past_horizon
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active_from
	 *
	 * @return void
	 */
	public function test_past_horizon_row_failures(): void {
		$series = $this->series();
		$event  = new Event( $series );
		$end    = new DateTimeImmutable( '+1 month', new DateTimeZone( 'UTC' ) );
		$insert = static fn() => ( new Occurrence_Index_Rows( $event->post->ID ) )->insert_past_horizon( $end );
		$single = new Event( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$this->assertFalse( $this->while_broken( 'AS canceled', $insert ), 'A failed read.' );
		$this->assertFalse(
			$this->while_broken(
				'past_horizon = 1',
				static fn() => ( new Occurrence_Index_Rows( $series ) )->delete_past_horizon()
			),
			'A failed delete.'
		);
		$this->assertTrue( ( new Occurrence_Index_Rows( $series ) )->delete_past_horizon() );
		$this->assertTrue( ( new Occurrence_Index_Rows( $single->post->ID ) )->insert_past_horizon( $end ) );
		$this->assertNull( $single->occurrences()->next_active_from( $end ) );
		$this->assertGreaterThanOrEqual( $end, $event->occurrences()->next_active_from( $end )->end );
	}

	/**
	 * Each of an event's rows' local dates, by recurrence ID.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return array<string, string> The GMT starts.
	 */
	private function starts( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT recurrence_id, datetime_start_gmt FROM %i WHERE post_id = %d AND past_horizon = 0',
				Occurrence_Index::table(),
				$post_id
			),
			ARRAY_A
		);

		return array_column( $rows, 'datetime_start_gmt', 'recurrence_id' );
	}

	/**
	 * A moved occurrence has one row, at its new date, through a rebuild, a move past the horizon and back.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_meta_change
	 * @covers ::handle_override_change
	 * @covers ::refresh
	 * @covers \GatherPress\Core\Event\Occurrence\Index::refresh_statuses
	 * @covers \GatherPress\Core\Event\Occurrence\Index::extend_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index::rebuild_rows
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::place_moved
	 * @covers \GatherPress\Core\Event\Occurrence\Index::rows_end
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete_occurrences
	 *
	 * @return void
	 */
	public function test_rows_follow_moves(): void {
		$series = $this->series();
		$before = $this->starts( $series );
		$key    = array_keys( $before )[2];
		$move   = function ( ?string $when ) use ( $series, $key ): void {
			$dates = null === $when ? null : array(
				'start' => gmdate( 'Y-m-d 10:00:00', strtotime( $when ) ),
				'end'   => gmdate( 'Y-m-d 11:00:00', strtotime( $when ) ),
			);

			$this->assertTrue( ( new Move( get_post( $this->override( $series, $key ) ) ) )->set( $dates ) );
		};

		// Before the last week, after it, and among those to come.
		foreach ( array( '-3 weeks', '+3 days', '-2 days' ) as $when ) {
			$move( $when );

			$expected = array_merge( $before, array( $key => gmdate( 'Y-m-d 10:00:00', strtotime( $when ) ) ) );

			$this->assertEqualsCanonicalizing( $expected, $this->starts( $series ), $when );

			Occurrence_Index::get_instance()->rebuild( $series );
			$this->assertEquals( $expected, $this->starts( $series ), "Rebuilt: {$when}" );
		}

		$move( '+6 months' );
		$this->assertArrayNotHasKey( $key, $this->starts( $series ), 'Past the horizon.' );

		$move( null );
		$this->assertEquals( $before, $this->starts( $series ), 'Back on schedule.' );

		$move( '+3 days' );
		Occurrence_Overrides::get_instance()->delete( $series, $key );
		$this->assertEquals( $before, $this->starts( $series ), 'Reset.' );
	}

	/**
	 * A moved occurrence that a schedule change carries along leaves no row under its old recurrence ID.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rename
	 *
	 * @return void
	 */
	public function test_rename_leaves_no_row(): void {
		$series   = $this->series();
		$keys     = array_keys( $this->starts( $series ) );
		$override = $this->override( $series, $keys[3] );

		// A row the schedule no longer makes, as an occurrence moved to a past date leaves.
		$gone = '20000101T000000';

		( new Occurrence_Index_Rows( $series ) )->insert(
			array( ( new Event( $series ) )->occurrences()->find( $keys[0] ) )
		);
		$this->rename_row( $series, $keys[0], $gone );

		$after             = get_post( $override );
		$before            = clone $after;
		$before->post_name = strtolower( $gone );
		$instance          = Occurrence_Index_Status::get_instance();

		$instance->handle_rename( $override, $after, $after );
		$this->assertArrayHasKey( $gone, $this->starts( $series ), 'The same name.' );

		$instance->handle_rename( $override, $after, $before );
		$this->assertArrayNotHasKey( $gone, $this->starts( $series ) );
	}

	/**
	 * Give one of an event's rows another recurrence ID.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event's post ID.
	 * @param string $from    The row's recurrence ID.
	 * @param string $to      The new one.
	 *
	 * @return void
	 */
	private function rename_row( int $post_id, string $from, string $to ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Occurrence_Index::table(),
			array( 'recurrence_id' => $to ),
			array(
				'post_id'       => $post_id,
				'recurrence_id' => $from,
			)
		);
	}

	/**
	 * A failed write of a moved occurrence's row is reported, and nothing moved needs no write.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::place_moved
	 * @covers \GatherPress\Core\Event\Occurrence\Index_Rows::delete_occurrences
	 *
	 * @return void
	 */
	public function test_failed_move(): void {
		$series = $this->series();
		$place  = static fn(): bool => ( new Occurrence_Index_Rows( $series ) )->place_moved(
			new DateTimeImmutable( '+1 month' ),
			array( '20000101T000000' )
		);

		$this->assertTrue( ( new Occurrence_Index_Rows( $series ) )->delete_occurrences( array() ) );
		$this->assertTrue( $place() );
		$this->assertFalse( $this->while_broken( 'AND recurrence_id IN', $place ) );
	}
}
