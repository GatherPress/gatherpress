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

		$this->assertNull( ( new Cache( $post_id ) )->get(), 'A cold cache reads as null.' );

		( new Cache( $post_id ) )->set( array( 'all' => array( 'count' => 2 ) ) );

		$this->assertSame(
			array( 'all' => array( 'count' => 2 ) ),
			( new Cache( $post_id ) )->get(),
			'A stored array round-trips.'
		);

		( new Cache( $post_id ) )->delete();

		$this->assertNull( ( new Cache( $post_id ) )->get(), 'Deleting empties the entry.' );

		( new Cache( $post_id ) )->set( 'not-an-array' );
		$this->assertNull( ( new Cache( $post_id ) )->get(), 'Non-array values read as null.' );

		( new Cache( $post_id ) )->set( array() );
		$this->assertNull( ( new Cache( $post_id ) )->get(), 'An empty array reads as null.' );

		( new Cache( $post_id ) )->delete();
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
			( new Cache( $post_id ) )->delete();
			( new Cache( $post_id ) )->set( array( 'all' => $change ) );
			( new Cache( $post_id ) )->set( array( 'all' => $change ), '20990105T190000' );
		}

		$this->assertSame( 2, $this->count_entries( $post_id ), 'One entry for the event and one for the occurrence.' );
		$this->assertSame( array( 'all' => 5 ), ( new Cache( $post_id ) )->get(), 'The last list is the one kept.' );
		$this->assertSame( array( 'all' => 5 ), ( new Cache( $post_id ) )->get( '20990105T190000' ) );

		( new Cache( $post_id ) )->delete();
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
		$before  = ( new Cache( $post_id ) )->generation();

		( new Cache( $post_id ) )->delete();
		( new Cache( $post_id ) )->set( array( 'all' => 'new' ) );
		( new Cache( $post_id ) )->set( array( 'all' => 'old' ), '', $before );

		$this->assertSame( array( 'all' => 'new' ), ( new Cache( $post_id ) )->get() );

		( new Cache( $post_id ) )->delete();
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
		$generation = ( new Cache( $post_id ) )->generation();
		$key        = sprintf( Cache::ENTRY_KEY, $post_id, '' );

		// The RSVPs changed between the check in set() and its write.
		set_transient(
			$key,
			array(
				'generation' => 'older',
				'value'      => array( 'all' => 1 ),
			)
		);
		$this->assertNull( ( new Cache( $post_id ) )->get(), 'An entry of another generation.' );

		set_transient( $key, array( 'value' => array( 'all' => 1 ) ) );
		$this->assertNull( ( new Cache( $post_id ) )->get(), 'An entry without a generation.' );

		set_transient( $key, array( 'generation' => $generation ) );
		$this->assertNull( ( new Cache( $post_id ) )->get(), 'An entry without a value.' );

		delete_transient( $key );
		( new Cache( $post_id ) )->delete();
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
