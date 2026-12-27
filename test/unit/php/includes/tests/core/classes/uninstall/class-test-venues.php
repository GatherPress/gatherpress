<?php
/**
 * Unit tests for the venue uninstall task.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Uninstall;

use GatherPress\Core\Event;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Uninstall\Preferences;
use GatherPress\Core\Uninstall\Venues;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Venues.
 *
 * @coversDefaultClass \GatherPress\Core\Uninstall\Venues
 */
class Test_Venues extends Base {

	/**
	 * Arms and resets the uninstall opt-ins.
	 */
	use Preferences_Fixture;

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
	 * How many rows the venue taxonomy still has.
	 *
	 * @since 0.36.0
	 *
	 * @return int The number of term_taxonomy rows.
	 */
	protected function count_taxonomy_rows(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", Venue::TAXONOMY )
		);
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
			( new Venues() )->applies(),
			'Removing venues must wait for an explicit opt-in.'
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
		$this->arm_uninstall( Preferences::TASK_VENUES );

		$this->assertTrue( ( new Venues() )->applies(), 'The opt-in turns the task on.' );
	}

	/**
	 * The venue post type is the one this task removes.
	 *
	 * @covers ::post_type
	 *
	 * @return void
	 */
	public function test_post_type_is_the_venue_post_type(): void {
		$this->assertSame(
			Venue::POST_TYPE,
			Utility::invoke_hidden_method( new Venues(), 'post_type' ),
			'The task removes venues and nothing else.'
		);
	}

	/**
	 * Venues survive when the task was never opted in to.
	 *
	 * @covers ::applies
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_venues_alone_without_opt_in(): void {
		global $wpdb;

		$venue_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		( new Venues() )->run();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying the row survived.
		$rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $venue_id )
		);

		$this->assertSame( 1, $rows, 'A task that was never opted in to must remove nothing.' );
		$this->assertGreaterThan(
			0,
			$this->count_taxonomy_rows(),
			'The shadow term for the published venue is still there.'
		);
	}

	/**
	 * Venues go, events stay, and the shadow taxonomy goes with the venues.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_venues_and_their_shadow_terms(): void {
		global $wpdb;

		$this->arm_uninstall( Preferences::TASK_VENUES );

		$venue_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_name'   => 'the-hall',
			)
		);
		$event_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		$term = get_term_by( 'slug', '_the-hall', Venue::TAXONOMY );

		$this->assertInstanceOf(
			\WP_Term::class,
			$term,
			'Publishing a venue creates the term that shadows it.'
		);

		wp_set_object_terms( $event_id, array( $term->term_id ), Venue::TAXONOMY );

		( new Venues() )->run();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$venue_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $venue_id )
		);

		$this->assertSame( 0, $venue_rows, 'The venue is removed.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying the row survived.
		$event_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $event_id )
		);

		$this->assertSame( 1, $event_rows, 'Removing venues must leave events where they are.' );
		$this->assertSame(
			0,
			$this->count_taxonomy_rows(),
			'A term naming a venue that no longer exists is an orphan, so the taxonomy goes with the posts.'
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$relationship_rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = %d", $event_id )
		);

		$this->assertSame(
			0,
			$relationship_rows,
			'The event stops being tagged with a venue that is gone.'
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
	 * Every key GatherPress registers for venues is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::meta_keys
	 * @covers ::information_keys
	 *
	 * @return void
	 */
	public function test_meta_keys_cover_the_registered_venue_meta(): void {
		$expected = array_filter(
			array_keys( get_registered_meta_keys( 'post', Venue::POST_TYPE ) ),
			static fn( string $key ): bool => str_contains( $key, 'gatherpress_' )
		);

		$this->assertContains( 'gatherpress_address', $expected, 'The venue meta is registered.' );
		$this->assertSame(
			array(),
			array_values( array_diff( $expected, Venues::meta_keys() ) ),
			'A key added to venues has to be added to the uninstall task too.'
		);
		$this->assertContains(
			'gatherpress_country_code',
			Venues::information_keys(),
			'The address parts are details.'
		);
		$this->assertNotContains( 'gatherpress_map_zoom', Venues::information_keys(), 'The map display is not.' );
		$this->assertSame(
			array(),
			array_intersect( Venues::meta_keys(), Geo_Sync::FIELDS ),
			'The shared location keys are not removed by name alone.'
		);
	}

	/**
	 * Another plugin's venue and its revisions stay, and lose only GatherPress's venue meta.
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
	public function test_removes_venue_meta_from_other_plugins_posts(): void {
		global $wpdb;

		register_post_type( 'unit_hall' );

		$this->arm_uninstall( Preferences::TASK_VENUES );

		$hall_id     = (int) self::factory()->post->create( array( 'post_type' => 'unit_hall' ) );
		$revision_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $hall_id,
			)
		);
		$kept        = array( 'gatherpress_capacity', 'gatherpress_companion_note', 'hall_owner' );

		foreach ( array_merge( Venues::meta_keys(), Geo_Sync::FIELDS, $kept ) as $meta_key ) {
			add_post_meta( $hall_id, $meta_key, '1' );
		}

		// Not `add_post_meta()`, which writes a revision's meta to its parent.
		add_metadata( 'post', $revision_id, 'gatherpress_address', '1 Main St' );

		unregister_post_type( 'unit_hall' );

		( new Venues() )->run();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying the rows survived.
		$rows = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ( %d, %d )", $hall_id, $revision_id )
		);

		$this->assertSame( 2, $rows, 'The posts belong to the other plugin, so they stay.' );
		$this->assertSame(
			$kept,
			$this->stored_keys( $hall_id ),
			'Event meta, a companion plugin\'s meta and the other plugin\'s own meta stay.'
		);
		$this->assertSame( array(), $this->stored_keys( $revision_id ), 'A revision loses its copy of the address.' );
	}

	/**
	 * Another plugin's venue keeps its meta when venues were not opted in to.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_other_plugins_venue_meta_without_opt_in(): void {
		register_post_type( 'unit_hall' );

		$hall_id = (int) self::factory()->post->create( array( 'post_type' => 'unit_hall' ) );

		add_post_meta( $hall_id, 'gatherpress_address', '1 Main St' );

		unregister_post_type( 'unit_hall' );

		( new Venues() )->run();

		$this->assertSame( array( 'gatherpress_address' ), $this->stored_keys( $hall_id ), 'Nothing is removed.' );
	}

	/**
	 * A location only goes from a post with GatherPress venue details.
	 *
	 * @since TBD
	 *
	 * @covers ::remove_locations
	 *
	 * @return void
	 */
	public function test_remove_locations_only_from_venues(): void {
		register_post_type( 'unit_hall' );

		$hall_id = (int) self::factory()->post->create( array( 'post_type' => 'unit_hall' ) );
		$post_id = (int) self::factory()->post->create();

		foreach ( Geo_Sync::FIELDS as $geo_key ) {
			add_post_meta( $hall_id, $geo_key, '1' );
			add_post_meta( $post_id, $geo_key, '1' );
		}

		add_post_meta( $hall_id, 'gatherpress_city', 'Montclair' );

		unregister_post_type( 'unit_hall' );

		Utility::invoke_hidden_method( new Venues(), 'remove_locations' );

		$geo_keys = Geo_Sync::FIELDS;
		sort( $geo_keys );

		$this->assertSame(
			array( 'gatherpress_city' ),
			$this->stored_keys( $hall_id ),
			'GatherPress derived this location from the venue details.'
		);
		$this->assertSame(
			$geo_keys,
			$this->stored_keys( $post_id ),
			'Another plugin wrote this location, so it stays.'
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
			Preferences::TASK_VENUES,
			Utility::invoke_hidden_method( new Venues(), 'preference' ),
			'The task reads the opt-in for venues and nothing else.'
		);
	}
}
