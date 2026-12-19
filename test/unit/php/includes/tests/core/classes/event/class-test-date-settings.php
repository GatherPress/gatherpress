<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Date_Settings.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event\Date_Overrides;
use GatherPress\Core\Event\Date_Settings;
use GatherPress\Tests\Base;

/**
 * Class Test_Date_Settings.
 *
 * The saves, resets and fills themselves are tested with the date's editor, in Test_Date_Editor.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Date_Settings
 */
class Test_Date_Settings extends Base {

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Date_Settings::get_instance();
		$type     = Date_Overrides::POST_TYPE;
		$hooks    = array(
			array( 'filter', "rest_pre_insert_{$type}", 10, 'keep_meta_changes' ),
			array( 'action', "rest_after_insert_{$type}", 10, 'forget_resets' ),
			array( 'filter', 'add_post_metadata', 10, 'lock_meta_add' ),
			array( 'filter', 'update_post_metadata', 10, 'lock_meta_update' ),
			array( 'filter', 'delete_post_metadata', 10, 'lock_meta_delete' ),
			array( 'filter', 'pre_delete_post', 10, 'lock_reset' ),
			array( 'action', 'wp_after_insert_post', 10, 'fill_on_publish' ),
			array( 'action', Date_Settings::FILL_ACTION, 10, 'fill_freed_spots' ),
		);

		$this->assert_hooks(
			array_map(
				static fn( array $hook ): array => array(
					'type'     => $hook[0],
					'name'     => $hook[1],
					'priority' => $hook[2],
					'callback' => array( $instance, $hook[3] ),
				),
				$hooks
			),
			$instance
		);
	}
}
