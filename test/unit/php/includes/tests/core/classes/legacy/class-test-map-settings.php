<?php
/**
 * Class handles unit tests for GatherPress\Core\Legacy\Map_Settings.
 *
 * Remove in 0.39.0.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Legacy;

use GatherPress\Core\Legacy\Map_Settings;
use GatherPress\Core\Settings;
use GatherPress\Core\Settings\Network;
use GatherPress\Tests\Base;

/**
 * Class Test_Map_Settings.
 *
 * @coversDefaultClass \GatherPress\Core\Legacy\Map_Settings
 */
class Test_Map_Settings extends Base {

	/**
	 * The hooks are set up.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Map_Settings::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'option_' . Settings::OPTION_NAME,
				'priority' => 10,
				'callback' => array( $instance, 'read_old_keys' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'site_option_' . Settings::OPTION_NAME,
				'priority' => 10,
				'callback' => array( $instance, 'read_old_keys' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'site_option_' . Network::OPTION_NAME,
				'priority' => 10,
				'callback' => array( $instance, 'inherit_new_keys' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * A value saved only under its old key reads under its new key, and a value under the new key wins.
	 *
	 * @since TBD
	 *
	 * @covers ::read_old_keys
	 *
	 * @return void
	 */
	public function test_read_old_keys(): void {
		$instance = Map_Settings::get_instance();

		$this->assertSame( 'not-an-array', $instance->read_old_keys( 'not-an-array' ) );

		$settings = $instance->read_old_keys(
			array(
				'venue_map_zoom'   => 12,
				'venue_map_height' => '480',
				'map_height'       => '320',
				'venue_map_scale'  => 'contain',
				'map_scale'        => '',
			)
		);

		$this->assertSame( 12, $settings['map_zoom'], 'Failed to assert the old zoom reads under the new key.' );
		$this->assertSame( '320', $settings['map_height'], 'Failed to assert the new key wins.' );
		$this->assertSame( 'contain', $settings['map_scale'], 'Failed to assert an empty new value falls back.' );
		$this->assertArrayNotHasKey( 'map_type', $settings, 'Failed to assert unsaved settings stay unset.' );
	}

	/**
	 * Settings::get() reads a site's value saved under the old key.
	 *
	 * @since TBD
	 *
	 * @covers ::read_old_keys
	 *
	 * @return void
	 */
	public function test_settings_get_reads_old_key(): void {
		update_option( Settings::OPTION_NAME, array( 'venue_map_render_mode' => 'static' ) );

		$this->assertSame( 'static', Settings::get_instance()->get( 'map_render_mode' ) );

		delete_option( Settings::OPTION_NAME );
	}

	/**
	 * A network that lets sites inherit an old key lets them inherit its new key.
	 *
	 * @since TBD
	 *
	 * @covers ::inherit_new_keys
	 *
	 * @return void
	 */
	public function test_inherit_new_keys(): void {
		$instance = Map_Settings::get_instance();

		$this->assertSame( false, $instance->inherit_new_keys( false ) );
		$this->assertSame( array( 'enabled' => true ), $instance->inherit_new_keys( array( 'enabled' => true ) ) );

		$config = $instance->inherit_new_keys(
			array(
				'enabled'   => true,
				'inherited' => array( 'venue_map_zoom', 'venue_map_type', 'map_type', 'map_platform' ),
			)
		);

		$this->assertSame(
			array( 'venue_map_zoom', 'venue_map_type', 'map_type', 'map_platform', 'map_zoom' ),
			$config['inherited']
		);
	}
}
