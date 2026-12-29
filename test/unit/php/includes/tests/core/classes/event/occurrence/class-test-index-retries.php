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
	 * @covers ::remove
	 * @covers ::clear
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_list(): void {
		$this->assertSame( array(), Index_Retries::all() );
		$this->assertTrue( Index_Retries::add( 7, true ) );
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
		$this->assertFalse( get_option( Index_Retries::OPTION ), 'An empty list leaves no option.' );

		Index_Retries::add( 9, false );
		Index_Retries::clear();
		$this->assertSame( array(), Index_Retries::all() );
	}

	/**
	 * An event another request lists is kept when this one, whose cache doesn't have it, lists its own.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_list_of_another_request_is_kept(): void {
		global $wpdb;

		Index_Retries::add( 7, false );
		get_option( Index_Retries::OPTION );

		$events    = Index_Retries::all();
		$events[8] = $events[7];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $events ) ),
			array( 'option_name' => Index_Retries::OPTION )
		);

		Index_Retries::add( 9, false );

		$this->assertSame( array( 7, 8, 9 ), array_keys( Index_Retries::all() ) );
	}

	/**
	 * Failed retries schedule the next until the limit, which only failed queries run into.
	 *
	 * @since TBD
	 *
	 * @covers ::count_failure
	 *
	 * @return void
	 */
	public function test_count_failure(): void {
		$this->assertTrue( Index_Retries::count_failure( 7 ), 'Not listed.' );
		$this->assertFalse( wp_next_scheduled( Index_Retries::ACTION ) );

		Index_Retries::add( 7, false );
		Index_Retries::add( 8, true );

		$this->assertTrue( Index_Retries::count_failure( 7 ) );
		$this->assertEqualsWithDelta(
			time() + Index_Retries::DELAY,
			wp_next_scheduled( Index_Retries::ACTION ),
			5,
			'The next retry is scheduled.'
		);
		$this->assertSame( array( 8, 7 ), array_keys( Index_Retries::all() ), 'The others come first.' );

		for ( $i = 2; $i < Index_Retries::LIMIT; $i++ ) {
			$this->assertTrue( Index_Retries::count_failure( 7 ) );
		}

		$this->assertFalse( Index_Retries::count_failure( 7 ), 'The limit.' );

		for ( $i = 1; $i < Index_Retries::LIMIT; $i++ ) {
			Index_Retries::count_failure( 8 );
		}

		wp_clear_scheduled_hook( Index_Retries::ACTION );

		$this->assertTrue( Index_Retries::count_failure( 8 ), 'An event that throws stays listed.' );
		$this->assertFalse( wp_next_scheduled( Index_Retries::ACTION ), 'It is left to the daily run.' );

		$old = static fn( mixed $value, mixed $old_value ): mixed => $old_value;

		add_filter( 'pre_update_option_' . Index_Retries::OPTION, $old, 10, 2 );
		$this->assertFalse( Index_Retries::count_failure( 8 ), 'A count that could not be saved.' );
		remove_filter( 'pre_update_option_' . Index_Retries::OPTION, $old );
	}
}
