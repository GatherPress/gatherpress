<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Move_Observer.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Move_Observer;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Move_Observer.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Move_Observer
 */
class Test_Move_Observer extends Base {

	use Move_Fixture;

	/**
	 * The occurrence the tests move.
	 *
	 * @since TBD
	 * @var string
	 */
	const SECOND = '20990112T190000';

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
		$instance = Move_Observer::get_instance();
		$hooks    = array();

		foreach (
			array(
				array( 'action', 'pre_post_update', 'note' ),
				array( 'action', 'before_delete_post', 'note' ),
				array( 'filter', 'add_post_metadata', 'note_before_meta' ),
				array( 'filter', 'update_post_metadata', 'note_before_meta' ),
				array( 'filter', 'delete_post_metadata', 'note_before_meta' ),
				array( 'action', 'wp_after_insert_post', 'compare' ),
				array( 'action', 'after_delete_post', 'compare' ),
				array( 'action', 'added_post_meta', 'compare_after_meta' ),
				array( 'action', 'updated_post_meta', 'compare_after_meta' ),
				array( 'action', 'deleted_post_meta', 'compare_after_meta' ),
			) as list( $type, $name, $method )
		) {
			$hooks[] = array(
				'type'     => $type,
				'name'     => $name,
				'priority' => 10,
				'callback' => array( $instance, $method ),
			);
		}

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Whether a callback marks an event modified, as moving an occurrence does.
	 *
	 * @since TBD
	 *
	 * @param int      $series The event post ID.
	 * @param callable $change The callback.
	 *
	 * @return bool True when it does.
	 */
	private function touches( int $series, callable $change ): bool {
		global $wpdb;

		$long_ago = '2000-01-01 00:00:00';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Saving the post would change it otherwise.
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $long_ago ), array( 'ID' => $series ) );
		clean_post_cache( $series );
		$change();

		return get_post( $series )->post_modified_gmt > $long_ago;
	}

	/**
	 * Every way an occurrence moves marks its event modified, and other writes don't.
	 *
	 * @since TBD
	 *
	 * @covers ::note
	 * @covers ::note_before_meta
	 * @covers ::compare
	 * @covers ::compare_after_meta
	 *
	 * @return void
	 */
	public function test_moves_are_noticed(): void {
		$series   = $this->mondays();
		$override = Overrides::get_instance()->save( $series, self::SECOND );
		$status   = static fn( string $status ): int => wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => $status,
			)
		);
		$move     = fn( string $day ) => $this->move( $series, self::SECOND, "{$day} 19:00:00", "{$day} 20:00:00" );

		$this->assertTrue( $this->touches( $series, static fn() => $move( '2099-01-13' ) ), 'Moved.' );
		$this->assertTrue( $this->touches( $series, static fn() => $move( '2099-01-14' ) ), 'Moved again.' );
		$this->assertFalse( $this->touches( $series, static fn() => $move( '2099-01-14' ) ), 'The same date.' );
		$this->assertFalse(
			$this->touches( $series, static fn() => update_post_meta( $override, 'gatherpress_capacity', 5 ) ),
			'Other meta.'
		);
		$this->assertTrue( $this->touches( $series, static fn() => $status( Overrides::DRAFT ) ), 'Unpublished.' );
		$this->assertFalse( $this->touches( $series, static fn() => $move( '2099-01-15' ) ), 'In a draft.' );
		$this->assertTrue( $this->touches( $series, static fn() => $status( Overrides::STATUS ) ), 'Published.' );
		$this->assertTrue(
			$this->touches( $series, fn() => $this->move( $series, self::SECOND, null ) ),
			'Put back.'
		);

		wp_delete_post( $override, true );
		$this->assertArrayNotHasKey(
			$override,
			Utility::get_hidden_property( Move_Observer::get_instance(), 'before' ),
			'Nothing is left to compare.'
		);
	}

	/**
	 * Resetting a moved occurrence tells its attendees, and deleting its event tells nobody.
	 *
	 * @since TBD
	 *
	 * @covers ::note
	 * @covers ::compare
	 *
	 * @return void
	 */
	public function test_deleting(): void {
		$this->extend_index_horizon();

		foreach ( array( false, true ) as $whole_event ) {
			$series   = $this->mondays();
			$override = $this->move( $series, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );

			( new \GatherPress\Core\Rsvp( $series, self::SECOND ) )->save( 'going@example.test', 'attending' );
			wp_clear_scheduled_hook( Schedule_Notifier::JOB_HOOK, array( $series ) );
			wp_delete_post( $whole_event ? $series : $override->ID, true );

			$this->assertSame(
				! $whole_event,
				(bool) wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $series ) )
			);
		}

		$this->assertNull( get_post( $series ), 'The event is gone.' );
	}

	/**
	 * Moving an occurrence leaves the event's content alone, even HTML the organizer couldn't save.
	 *
	 * @since TBD
	 *
	 * @covers ::compare
	 * @covers ::mark_modified
	 *
	 * @return void
	 */
	public function test_move_keeps_the_content(): void {
		global $wpdb;

		$series  = $this->mondays();
		$content = '<p>Stream</p><iframe src="https://example.org/"></iframe>';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Saving the post would change it otherwise.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $series ) );
		clean_post_cache( $series );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'author' ) ) );
		kses_init_filters();
		$this->move( $series, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );
		kses_remove_filters();

		$this->assertSame( $content, get_post( $series )->post_content );
	}
}
