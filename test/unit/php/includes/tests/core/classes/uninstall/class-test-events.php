<?php
/**
 * Unit tests for the event uninstall task.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Uninstall;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Repeat\Venues as Rule_Venues;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Uninstall\Events;
use GatherPress\Core\Uninstall\Preferences;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Events.
 *
 * @coversDefaultClass \GatherPress\Core\Uninstall\Events
 */
class Test_Events extends Base {

	/**
	 * Arms and resets the uninstall opt-ins.
	 */
	use Preferences_Fixture;

	/**
	 * Queries captured during a run.
	 *
	 * @since 0.36.0
	 * @var string[]
	 */
	protected array $captured = array();

	/**
	 * Reset the opt-in map between tests.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$this->reset_uninstall_preferences();
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->reset_uninstall_preferences();

		parent::tearDown();
	}

	/**
	 * Record every query, before the test harness rewrites it.
	 *
	 * `WP_UnitTestCase` filters `query` at the default priority to turn
	 * `DROP TABLE` into `DROP TEMPORARY TABLE`, so the real table is never
	 * dropped inside a test and the effect cannot be asserted. Capturing at
	 * priority 1 records what the task actually asked the database to do.
	 *
	 * @since 0.36.0
	 *
	 * @param string $query The query about to run.
	 *
	 * @return string The query, unchanged.
	 */
	public function capture_query( string $query ): string {
		$this->captured[] = $query;

		return $query;
	}

	/**
	 * Run the task with its queries captured.
	 *
	 * @since 0.36.0
	 *
	 * @return string[] The queries the task issued.
	 */
	protected function capture_run(): array {
		$this->captured = array();

		add_filter( 'query', array( $this, 'capture_query' ), 1 );
		( new Events() )->run();
		remove_filter( 'query', array( $this, 'capture_query' ), 1 );

		return $this->captured;
	}

	/**
	 * The drop statements among a set of captured queries.
	 *
	 * @since 0.36.0
	 *
	 * @param string[] $queries The captured queries.
	 *
	 * @return string[] The matching drop statements.
	 */
	protected function drop_statements( array $queries ): array {
		$table = Event::table();

		return array_values(
			array_filter(
				$queries,
				static function ( string $query ) use ( $table ): bool {
					return str_contains( $query, 'DROP TABLE' ) && str_contains( $query, $table );
				}
			)
		);
	}

	/**
	 * How many of the given post IDs are still in the posts table.
	 *
	 * Asserts against the rows, not through `get_post()`: the task deletes
	 * with SQL, so the object cache still holds the posts until
	 * `Setup::run()` flushes it at the end of a real uninstall.
	 *
	 * @since 0.36.0
	 *
	 * @param int ...$post_ids The post IDs to look for.
	 *
	 * @return int The number of rows found.
	 */
	protected function count_posts( int ...$post_ids ): int {
		global $wpdb;

		$found = 0;

		foreach ( $post_ids as $post_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows in a test.
			$found += (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $post_id )
			);
		}

		return $found;
	}

	/**
	 * The task stays off until it is opted in to.
	 *
	 * @covers ::applies
	 *
	 * @return void
	 */
	public function test_does_not_apply_by_default(): void {
		$this->assertFalse(
			( new Events() )->applies(),
			'Removing events must wait for an explicit opt-in.'
		);
	}

	/**
	 * The task applies once its preference is on.
	 *
	 * @covers ::applies
	 *
	 * @return void
	 */
	public function test_applies_when_opted_in(): void {
		$this->arm_uninstall( Preferences::TASK_EVENTS );

		$this->assertTrue( ( new Events() )->applies(), 'The opt-in turns the task on.' );
	}

	/**
	 * The task reports that it writes past the object cache.
	 *
	 * @covers ::invalidates_cache
	 *
	 * @return void
	 */
	public function test_invalidates_cache(): void {
		$this->assertTrue(
			( new Events() )->invalidates_cache(),
			'A task that deletes rows with SQL has to tell the registry to flush.'
		);
	}

	/**
	 * The event post type is the one this task removes.
	 *
	 * @covers ::post_type
	 *
	 * @return void
	 */
	public function test_post_type_is_the_event_post_type(): void {
		$this->assertSame(
			Event::POST_TYPE,
			Utility::invoke_hidden_method( new Events(), 'post_type' ),
			'The task removes events and nothing else.'
		);
	}

	/**
	 * Events survive when the task was never opted in to.
	 *
	 * @covers ::applies
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_events_alone_without_opt_in(): void {
		$event_id = (int) self::factory()->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);

		$default_option = 'default_term_' . Event::TAXONOMY_STATUS;
		$term_id        = (int) self::factory()->term->create( array( 'taxonomy' => Event::TAXONOMY_STATUS ) );

		wp_set_object_terms( $event_id, array( $term_id ), Event::TAXONOMY_STATUS );
		update_option( $default_option, $term_id );

		$this->assertSame(
			array(),
			$this->drop_statements( $this->capture_run() ),
			'A task that was never opted in to must issue no drop at all.'
		);
		$this->assertSame(
			1,
			$this->count_posts( $event_id ),
			'A task that was never opted in to must remove nothing.'
		);

		clean_object_term_cache( $event_id, Event::POST_TYPE );

		$this->assertSame(
			array( $term_id ),
			wp_get_object_terms( $event_id, Event::TAXONOMY_STATUS, array( 'fields' => 'ids' ) ),
			'The event keeps its status.'
		);
		$this->assertSame(
			$term_id,
			(int) get_option( $default_option ),
			'The option naming the default status stays.'
		);
	}

	/**
	 * Events go with their meta, comments and revisions, and venues stay.
	 *
	 * @covers ::uninstall_site
	 * @covers ::remove_posts
	 *
	 * @return void
	 */
	public function test_removes_events_and_leaves_venues(): void {
		global $wpdb;

		$this->arm_uninstall( Preferences::TASK_EVENTS );

		$event_id = (int) self::factory()->post->create(
			array( 'post_type' => Event::POST_TYPE )
		);
		$venue_id = (int) self::factory()->post->create(
			array( 'post_type' => Venue::POST_TYPE )
		);

		$revision_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $event_id,
			)
		);

		$comment_id = (int) self::factory()->comment->create(
			array( 'comment_post_ID' => $event_id )
		);

		update_post_meta( $event_id, 'gatherpress_timezone', 'America/New_York' );
		update_post_meta( $revision_id, 'gatherpress_timezone', 'America/New_York' );
		update_comment_meta( $comment_id, 'gatherpress_custom_note', 'kept a seat' );

		( new Events() )->run();

		$this->assertSame(
			0,
			$this->count_posts( $event_id, $revision_id ),
			'The event and its revision are removed.'
		);
		$this->assertSame(
			1,
			$this->count_posts( $venue_id ),
			'Removing events must leave venues where they are.'
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$meta_rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN ( %d, %d )",
				$event_id,
				$revision_id
			)
		);

		$this->assertSame( 0, $meta_rows, 'Meta goes with the post and with its revisions.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$comment_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_ID = %d", $comment_id )
		);

		$this->assertSame( 0, $comment_rows, 'A comment on a deleted post would be corruption, so it goes too.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$comment_meta_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->commentmeta} WHERE comment_id = %d", $comment_id )
		);

		$this->assertSame( 0, $comment_meta_rows, 'Comment meta goes with the comment.' );
	}

	/**
	 * Each event's per-occurrence overrides go with it, meta included.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 * @covers ::remove_posts
	 *
	 * @return void
	 */
	public function test_removes_occurrence_overrides(): void {
		global $wpdb;

		$this->arm_uninstall( Preferences::TASK_EVENTS );

		$event_id    = (int) self::factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$override_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => Occurrence_Overrides::STATUS,
				'post_parent' => $event_id,
			)
		);

		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.com/live' );

		( new Events() )->run();

		$this->assertSame( 0, $this->count_posts( $override_id ), 'The override goes with its event.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$meta_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", $override_id )
		);

		$this->assertSame( 0, $meta_rows, 'And so does its meta.' );
	}

	/**
	 * The status terms go with the events, and so does core's record of the default one.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 * @covers \GatherPress\Core\Uninstall\Taxonomy_Cleanup::remove
	 *
	 * @return void
	 */
	public function test_removes_event_status_terms(): void {
		global $wpdb;

		$this->arm_uninstall( Preferences::TASK_EVENTS );

		$default_option = 'default_term_' . Event::TAXONOMY_STATUS;
		$event_id       = (int) self::factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$term_id        = (int) self::factory()->term->create( array( 'taxonomy' => Event::TAXONOMY_STATUS ) );
		$category_id    = (int) self::factory()->term->create( array( 'taxonomy' => 'category' ) );

		wp_set_object_terms( $event_id, array( $term_id ), Event::TAXONOMY_STATUS );
		update_option( $default_option, $term_id );

		( new Events() )->run();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$taxonomy_rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
				Event::TAXONOMY_STATUS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying which rows were deleted.
		$term_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT term_id FROM {$wpdb->terms} WHERE term_id IN ( %d, %d )",
				$term_id,
				$category_id
			)
		);

		$this->assertSame( 0, $taxonomy_rows, 'No status outlives the events it described.' );
		$this->assertSame( array( (string) $category_id ), $term_ids, 'The status term goes and the category stays.' );
		$this->assertFalse( get_option( $default_option ), 'The option naming the default status goes too.' );
	}

	/**
	 * The event date table and the occurrence index are dropped with the events.
	 *
	 * @covers ::uninstall_site
	 * @covers ::drop_table
	 *
	 * @return void
	 */
	public function test_drops_the_event_date_table(): void {
		$this->arm_uninstall( Preferences::TASK_EVENTS );
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$queries = $this->capture_run();
		$drops   = $this->drop_statements( $queries );

		$this->assertFalse( get_option( Occurrence_Index::SCHEMA_OPTION ), 'The dropped index is marked unbuilt.' );

		$this->assertCount( 1, $drops, 'Exactly one drop is issued for the event table.' );
		$this->assertStringContainsString(
			'IF EXISTS',
			$drops[0],
			'The drop tolerates a table that was already removed.'
		);
		$this->assertStringContainsString(
			Event::table(),
			$drops[0],
			'The drop names the event table for this site, not another one.'
		);
		$index = Occurrence_Index::table();

		$this->assertCount(
			1,
			array_filter(
				$queries,
				static fn( string $query ): bool => str_contains( $query, 'DROP TABLE IF EXISTS' )
					&& str_contains( $query, $index )
			),
			'One drop is issued for the occurrence index of this site.'
		);
	}

	/**
	 * A surviving taxonomy stops counting the events it lost.
	 *
	 * @covers ::uninstall_site
	 * @covers ::remove_posts
	 * @covers ::count_published_relationships
	 * @covers ::delete_term_relationships
	 * @covers ::decrement_term_counts
	 *
	 * @return void
	 */
	public function test_takes_removed_events_out_of_term_counts(): void {
		$this->arm_uninstall( Preferences::TASK_EVENTS );

		register_taxonomy_for_object_type( 'category', Event::POST_TYPE );

		$term_id = (int) self::factory()->term->create( array( 'taxonomy' => 'category' ) );

		$event_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$post_id  = (int) self::factory()->post->create( array( 'post_status' => 'publish' ) );

		wp_set_object_terms( $event_id, array( $term_id ), 'category' );
		wp_set_object_terms( $post_id, array( $term_id ), 'category' );

		$this->assertSame( 2, (int) get_term( $term_id, 'category' )->count, 'Both posts are counted to begin with.' );

		( new Events() )->run();

		clean_term_cache( array( $term_id ), 'category' );

		$this->assertSame(
			1,
			(int) get_term( $term_id, 'category' )->count,
			'A category that loses an event must stop counting it, or it reads high forever.'
		);
	}

	/**
	 * A draft event was never counted, so nothing is subtracted for it.
	 *
	 * @covers ::count_published_relationships
	 * @covers ::decrement_term_counts
	 *
	 * @return void
	 */
	public function test_leaves_counts_alone_for_unpublished_events(): void {
		$this->arm_uninstall( Preferences::TASK_EVENTS );

		register_taxonomy_for_object_type( 'category', Event::POST_TYPE );

		$term_id  = (int) self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$event_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$post_id  = (int) self::factory()->post->create( array( 'post_status' => 'publish' ) );

		wp_set_object_terms( $event_id, array( $term_id ), 'category' );
		wp_set_object_terms( $post_id, array( $term_id ), 'category' );

		$this->assertSame( 1, (int) get_term( $term_id, 'category' )->count, 'Only the published post is counted.' );

		( new Events() )->run();

		clean_term_cache( array( $term_id ), 'category' );

		$this->assertSame(
			1,
			(int) get_term( $term_id, 'category' )->count,
			'Subtracting a draft would push the count below what core stored.'
		);
	}

	/**
	 * The meta keys a post still has, read from the table since the task deletes with SQL.
	 *
	 * Leaves out the two keys WordPress adds to a post when it's published.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return string[] The meta keys, sorted.
	 */
	protected function stored_keys( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows in a test.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_key FROM {$wpdb->postmeta}
				WHERE post_id = %d AND meta_key NOT IN ( '_pingme', '_encloseme' )
				ORDER BY meta_key",
				$post_id
			)
		);
	}

	/**
	 * Every key GatherPress registers for events, or keeps for a whole series, is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::meta_keys
	 *
	 * @return void
	 */
	public function test_meta_keys_cover_the_registered_event_meta(): void {
		$expected = array_filter(
			array_merge(
				array_keys( get_registered_meta_keys( 'post', Event::POST_TYPE ) ),
				Occurrence_Overrides::SERIES_META,
				array( Rule_Venues::META_KEY )
			),
			static fn( string $key ): bool => str_contains( $key, 'gatherpress_' )
		);

		$this->assertContains( 'gatherpress_capacity', $expected, 'The event meta is registered.' );
		$this->assertSame(
			array(),
			// An occurrence's own dates are on its override, a post that is removed.
			array_values( array_diff( $expected, Events::meta_keys(), array( Move::META_KEY ) ) ),
			'A key added to events has to be added to the uninstall task too.'
		);
		$this->assertSame(
			array(),
			array_intersect( Events::meta_keys(), Geo_Sync::FIELDS ),
			'The shared location keys are not removed by name alone.'
		);
	}

	/**
	 * Another plugin's event stays, and loses only GatherPress's event meta.
	 *
	 * The post type isn't registered when the task runs, as in a real uninstall.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 * @covers ::remove_locations
	 * @covers \GatherPress\Core\Uninstall\Post_Type::remove_meta
	 *
	 * @return void
	 */
	public function test_removes_event_meta_from_other_plugins_posts(): void {
		register_post_type( 'unit_talk' );

		$this->arm_uninstall( Preferences::TASK_EVENTS );

		$talk_id = (int) self::factory()->post->create( array( 'post_type' => 'unit_talk' ) );
		$kept    = array( 'gatherpress_address', 'gatherpress_companion_note', 'talk_speaker' );

		foreach ( array_merge( Events::meta_keys(), Geo_Sync::FIELDS, $kept ) as $meta_key ) {
			add_post_meta( $talk_id, $meta_key, '1' );
		}

		// With a venue, its location goes too, which only works before its dates are removed.
		$term_id = (int) self::factory()->term->create( array( 'taxonomy' => Venue::TAXONOMY ) );
		wp_set_object_terms( $talk_id, array( $term_id ), Venue::TAXONOMY );

		unregister_post_type( 'unit_talk' );

		( new Events() )->run();

		$this->assertSame( 1, $this->count_posts( $talk_id ), 'The post belongs to the other plugin, so it stays.' );
		$this->assertSame(
			$kept,
			$this->stored_keys( $talk_id ),
			'Venue details, a companion plugin\'s meta and the other plugin\'s own meta stay.'
		);
	}

	/**
	 * Another plugin's event keeps its meta when events were not opted in to.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_other_plugins_event_meta_without_opt_in(): void {
		register_post_type( 'unit_talk' );

		$talk_id = (int) self::factory()->post->create( array( 'post_type' => 'unit_talk' ) );

		add_post_meta( $talk_id, 'gatherpress_capacity', 5 );

		unregister_post_type( 'unit_talk' );

		( new Events() )->run();

		$this->assertSame( array( 'gatherpress_capacity' ), $this->stored_keys( $talk_id ), 'Nothing is removed.' );
	}

	/**
	 * A location only goes from an event that copied it from a venue.
	 *
	 * @since TBD
	 *
	 * @covers ::remove_locations
	 *
	 * @return void
	 */
	public function test_remove_locations_only_from_events_with_a_venue(): void {
		register_post_type( 'unit_talk' );

		$term_id  = (int) self::factory()->term->create( array( 'taxonomy' => Venue::TAXONOMY ) );
		$category = (int) self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$ids      = array();

		foreach ( array( 'at_venue', 'no_venue', 'no_date' ) as $name ) {
			$ids[ $name ] = (int) self::factory()->post->create( array( 'post_type' => 'unit_talk' ) );

			foreach ( Geo_Sync::FIELDS as $geo_key ) {
				add_post_meta( $ids[ $name ], $geo_key, '1' );
			}
		}

		add_post_meta( $ids['at_venue'], 'gatherpress_datetime_start_gmt', '2030-01-01 10:00:00' );
		add_post_meta( $ids['no_venue'], 'gatherpress_datetime_start_gmt', '2030-01-01 10:00:00' );
		wp_set_object_terms( $ids['at_venue'], array( $term_id ), Venue::TAXONOMY );
		wp_set_object_terms( $ids['no_venue'], array( $category ), 'category' );
		wp_set_object_terms( $ids['no_date'], array( $term_id ), Venue::TAXONOMY );

		unregister_post_type( 'unit_talk' );

		Utility::invoke_hidden_method( new Events(), 'remove_locations' );

		$geo_keys = Geo_Sync::FIELDS;
		sort( $geo_keys );

		$this->assertSame(
			array( 'gatherpress_datetime_start_gmt' ),
			$this->stored_keys( $ids['at_venue'] ),
			'GatherPress copied this location from the venue.'
		);
		$this->assertSame(
			array( 'gatherpress_datetime_start_gmt', ...$geo_keys ),
			$this->stored_keys( $ids['no_venue'] ),
			'Without a venue, another plugin may have written the location.'
		);
		$this->assertSame(
			$geo_keys,
			$this->stored_keys( $ids['no_date'] ),
			'A post that is not a GatherPress event keeps its location.'
		);
	}

	/**
	 * The task names the preference that gates it.
	 *
	 * Invoked directly as well as through `applies()`, because xdebug does
	 * not trace a protected method called from the parent class.
	 *
	 * @covers ::preference
	 *
	 * @return void
	 */
	public function test_preference_names_its_task(): void {
		$this->assertSame(
			Preferences::TASK_EVENTS,
			Utility::invoke_hidden_method( new Events(), 'preference' ),
			'The task reads the opt-in for events and nothing else.'
		);
	}
}
