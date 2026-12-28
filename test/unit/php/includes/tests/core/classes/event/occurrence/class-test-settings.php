<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Settings.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Settings as Occurrence_Settings;
use GatherPress\Tests\Base;

/**
 * Class Test_Settings.
 *
 * The saves and resets themselves are tested with the occurrence's editor, in Test_Editor.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Settings
 */
class Test_Settings extends Base {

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
		$instance = Occurrence_Settings::get_instance();
		$type     = Occurrence_Overrides::POST_TYPE;
		$hooks    = array(
			array( 'filter', "rest_pre_insert_{$type}", 10, 'keep_meta_changes' ),
			array( 'action', "rest_after_insert_{$type}", 10, 'forget_resets' ),
			array( 'filter', 'add_post_metadata', 10, 'lock_meta_add' ),
			array( 'filter', 'update_post_metadata', 10, 'lock_meta_update' ),
			array( 'filter', 'delete_post_metadata', 10, 'lock_meta_delete' ),
			array( 'filter', 'pre_delete_post', 10, 'lock_reset' ),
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
