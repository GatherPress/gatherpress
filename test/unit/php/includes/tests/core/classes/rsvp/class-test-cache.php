<?php
/**
 * Unit tests for GatherPress\Core\Rsvp\Cache.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.35.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Rsvp\Cache;
use GatherPress\Tests\Base;

/**
 * Class Test_Cache.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Cache
 */
class Test_Cache extends Base {

	/**
	 * Set/get/delete round-trip, plus the non-array and empty guards on
	 * the read side.
	 *
	 * @covers ::get
	 * @covers ::set
	 * @covers ::delete
	 * @covers ::generation
	 * @covers ::cache_key
	 * @covers ::entry_key
	 *
	 * @return void
	 */
	public function test_round_trip_and_read_guards(): void {
		$post_id = 123456;

		$this->assertNull( Cache::get( $post_id ), 'A cold cache reads as null.' );

		Cache::set( $post_id, array( 'all' => array( 'count' => 2 ) ) );

		$this->assertSame(
			array( 'all' => array( 'count' => 2 ) ),
			Cache::get( $post_id ),
			'A stored array round-trips.'
		);

		Cache::delete( $post_id );

		$this->assertNull( Cache::get( $post_id ), 'Deleting empties the entry.' );

		Cache::set( $post_id, 'not-an-array' );
		$this->assertNull( Cache::get( $post_id ), 'Non-array values read as null.' );

		Cache::set( $post_id, array() );
		$this->assertNull( Cache::get( $post_id ), 'An empty array reads as null.' );

		Cache::delete( $post_id );
	}

	/**
	 * However often an event's RSVPs change, each occurrence keeps one entry in the options table.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::set
	 * @covers ::delete
	 * @covers ::entry_key
	 *
	 * @return void
	 */
	public function test_changes_leave_no_old_entries(): void {
		$post_id = 123458;

		for ( $change = 1; $change <= 5; $change++ ) {
			Cache::delete( $post_id );
			Cache::set( $post_id, array( 'all' => $change ) );
			Cache::set( $post_id, array( 'all' => $change ), '20990105T190000' );
		}

		$this->assertSame( 2, $this->count_entries( $post_id ), 'One entry for the event and one for the occurrence.' );
		$this->assertSame( array( 'all' => 5 ), Cache::get( $post_id ), 'The last list is the one kept.' );
		$this->assertSame( array( 'all' => 5 ), Cache::get( $post_id, '20990105T190000' ) );

		Cache::delete( $post_id );
	}

	/**
	 * A list built before the RSVPs changed doesn't replace one built since.
	 *
	 * @since TBD
	 *
	 * @covers ::set
	 * @covers ::get
	 *
	 * @return void
	 */
	public function test_older_list_does_not_replace_a_newer_one(): void {
		$post_id = 123459;
		$before  = Cache::generation( $post_id );

		Cache::delete( $post_id );
		Cache::set( $post_id, array( 'all' => 'new' ) );
		Cache::set( $post_id, array( 'all' => 'old' ), '', $before );

		$this->assertSame( array( 'all' => 'new' ), Cache::get( $post_id ) );

		Cache::delete( $post_id );
	}

	/**
	 * An entry counts only when it names the current generation and holds a list.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 *
	 * @return void
	 */
	public function test_get_refuses_an_entry_it_cannot_trust(): void {
		$post_id    = 123460;
		$generation = Cache::generation( $post_id );
		$key        = sprintf( Cache::ENTRY_KEY, $post_id, '' );

		// The RSVPs changed between the check in set() and its write.
		set_transient(
			$key,
			array(
				'generation' => 'older',
				'value'      => array( 'all' => 1 ),
			)
		);
		$this->assertNull( Cache::get( $post_id ), 'An entry of another generation.' );

		set_transient( $key, array( 'value' => array( 'all' => 1 ) ) );
		$this->assertNull( Cache::get( $post_id ), 'An entry without a generation.' );

		set_transient( $key, array( 'generation' => $generation ) );
		$this->assertNull( Cache::get( $post_id ), 'An entry without a value.' );

		delete_transient( $key );
		Cache::delete( $post_id );
	}

	/**
	 * Counts an event's entries in the options table, where a site without a persistent object cache keeps them.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return int The number of entries.
	 */
	private function count_entries( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counts the stored rows, which no API reports.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( sprintf( '_transient_gatherpress_rsvps_%d_', $post_id ) ) . '%'
			)
		);
	}
}
