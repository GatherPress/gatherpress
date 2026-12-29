<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Index_Retries.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Tests\Base;

/**
 * Class Test_Index_Retries.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Index_Retries
 */
class Test_Index_Retries extends Base {

	/**
	 * Start each test with an empty list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Index_Retries::clear();
		wp_clear_scheduled_hook( Index_Retries::ACTION );
	}

	/**
	 * An event is listed once, keeps its failed retries, and starts again when it fails the other way.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::add
	 * @covers ::schedule
	 * @covers ::remove
	 * @covers ::clear
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_list(): void {
		$this->assertSame( array(), Index_Retries::all() );
		$this->assertTrue( Index_Retries::add( 7, true ) );
		$this->assertEqualsWithDelta(
			time() + Index_Retries::DELAY,
			wp_next_scheduled( Index_Retries::ACTION ),
			5,
			'Its retry is scheduled.'
		);
		$this->assertTrue( Index_Retries::add( 8, false ) );

		Index_Retries::count_failure( 7 );

		$this->assertTrue( Index_Retries::add( 7, true ), 'Listed already.' );
		$this->assertSame( 1, Index_Retries::all()[7]['retries'], 'Its retries are kept.' );

		Index_Retries::add( 7, false );

		$this->assertSame(
			array(
				'retries' => 0,
				'threw'   => false,
			),
			Index_Retries::all()[7],
			"Errors thrown don't count toward the limit for queries."
		);

		Index_Retries::remove( 7 );
		$this->assertSame( array( 8 ), array_keys( Index_Retries::all() ) );
		Index_Retries::remove( 8 );
		$this->assertFalse( get_option( Index_Retries::OPTION_PREFIX . '8' ), 'No option is left.' );

		Index_Retries::add( 9, false );
		Index_Retries::clear();
		$this->assertSame( array(), Index_Retries::all() );
	}

	/**
	 * An event another request lists at the same moment is kept when this one lists or takes off its own.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::add
	 * @covers ::remove
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_list_of_another_request_is_kept(): void {
		Index_Retries::add( 7, false );

		// As if another request listed event 8 after this one read the list.
		$other = static function ( mixed $value ): mixed {
			remove_all_filters( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . '9' );
			Index_Retries::add( 8, false );

			return $value;
		};

		add_filter( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . '9', $other );
		Index_Retries::add( 9, false );
		$this->assertSame( array( 7, 8, 9 ), $this->listed() );

		$again = static function (): void {
			Index_Retries::add( 10, false );
		};

		add_action( 'delete_option_' . Index_Retries::OPTION_PREFIX . '7', $again );
		Index_Retries::remove( 7 );
		$this->assertSame( array( 8, 9, 10 ), $this->listed() );
	}

	/**
	 * The listed events' post IDs, lowest first.
	 *
	 * @since TBD
	 *
	 * @return int[] The post IDs.
	 */
	protected function listed(): array {
		$post_ids = array_keys( Index_Retries::all() );

		sort( $post_ids );

		return $post_ids;
	}

	/**
	 * Retries are scheduled while an event is within the limit, which only failed queries run into.
	 *
	 * @since TBD
	 *
	 * @covers ::count_failure
	 * @covers ::due
	 * @covers ::schedule
	 *
	 * @return void
	 */
	public function test_count_failure(): void {
		$this->assertTrue( Index_Retries::count_failure( 7 ), 'Not listed.' );
		Index_Retries::schedule();
		$this->assertFalse( wp_next_scheduled( Index_Retries::ACTION ), 'Nothing to retry.' );

		Index_Retries::add( 7, false );
		Index_Retries::add( 8, true );

		$this->assertTrue( Index_Retries::count_failure( 7 ) );
		$this->assertSame( array( 8, 7 ), array_keys( Index_Retries::all() ), 'The others come first.' );

		for ( $i = 2; $i < Index_Retries::LIMIT; $i++ ) {
			$this->assertTrue( Index_Retries::count_failure( 7 ) );
		}

		$this->assertFalse( Index_Retries::count_failure( 7 ), 'The limit.' );
		$this->assertSame( array( 8 ), array_keys( Index_Retries::due() ), 'Left to the daily run.' );

		for ( $i = 1; $i < Index_Retries::LIMIT; $i++ ) {
			Index_Retries::count_failure( 8 );
		}

		wp_clear_scheduled_hook( Index_Retries::ACTION );
		Index_Retries::schedule();
		$this->assertIsInt( wp_next_scheduled( Index_Retries::ACTION ), 'One retry left.' );
		wp_clear_scheduled_hook( Index_Retries::ACTION );

		$this->assertTrue( Index_Retries::count_failure( 8 ), 'An event that throws stays listed.' );
		Index_Retries::schedule();
		$this->assertFalse( wp_next_scheduled( Index_Retries::ACTION ), 'It is left to the daily run.' );

		$old = static fn( mixed $value, mixed $old_value ): mixed => $old_value;

		add_filter( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . '8', $old, 10, 2 );
		$this->assertFalse( Index_Retries::count_failure( 8 ), 'A count that could not be saved.' );
		remove_filter( 'pre_update_option_' . Index_Retries::OPTION_PREFIX . '8', $old );
	}
}
