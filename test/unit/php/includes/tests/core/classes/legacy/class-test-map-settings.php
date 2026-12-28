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
	 * Clears the network config cache, a static that WordPress doesn't reset between tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Network::flush_config_cache();

		parent::tear_down();
	}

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
			array(
				'type'     => 'filter',
				'name'     => 'pre_update_option_' . Settings::OPTION_NAME,
				'priority' => 10,
				'callback' => array( $instance, 'drop_old_keys' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'pre_update_site_option_' . Settings::OPTION_NAME,
				'priority' => 10,
				'callback' => array( $instance, 'drop_old_keys' ),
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
		$this->store_old_settings( array( 'venue_map_render_mode' => 'static' ) );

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
		$this->assertSame(
			array( 'inherited' => 'venue_map_zoom' ),
			$instance->inherit_new_keys( array( 'inherited' => 'venue_map_zoom' ) )
		);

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

	/**
	 * Saving drops the old keys, so a setting reset to its default stays reset.
	 *
	 * @since TBD
	 *
	 * @covers ::drop_old_keys
	 *
	 * @return void
	 */
	public function test_drop_old_keys(): void {
		$instance = Map_Settings::get_instance();
		$settings = Settings::get_instance();

		$this->assertSame( 'not-an-array', $instance->drop_old_keys( 'not-an-array' ) );

		$this->store_old_settings(
			array(
				'venue_map_zoom'   => 12,
				'venue_map_height' => 480,
			)
		);

		$this->assertSame( 12, $settings->get( 'map_zoom' ) );
		$this->assertSame( 480, $settings->get( 'map_height' ) );

		// The Maps page saves zoom back to its default and clears the height.
		$save = $settings->sanitize_page_settings(
			array(
				'map_zoom'   => 'number',
				'map_height' => 'number',
			)
		);

		update_option(
			Settings::OPTION_NAME,
			$save(
				array(
					'map_zoom'   => $settings->get_flat_default( 'map_zoom' ),
					'map_height' => '',
				)
			)
		);

		$this->assertSame( $settings->get_flat_default( 'map_zoom' ), $settings->get( 'map_zoom' ) );
		$this->assertSame( '', $settings->get( 'map_height' ) );

		remove_filter( 'option_' . Settings::OPTION_NAME, array( $instance, 'read_old_keys' ) );
		$this->assertSame( array(), get_option( Settings::OPTION_NAME ) );
		add_filter( 'option_' . Settings::OPTION_NAME, array( $instance, 'read_old_keys' ) );

		delete_option( Settings::OPTION_NAME );
	}

	/**
	 * Settings under their old keys are renamed, and a new key that's present wins, even empty.
	 *
	 * @since TBD
	 *
	 * @covers ::rename_old_keys
	 *
	 * @return void
	 */
	public function test_rename_old_keys(): void {
		$this->assertSame(
			array(
				'map_platform' => 'osm',
				'map_scale'    => 'fill',
				'map_height'   => '',
				'map_zoom'     => 12,
			),
			Map_Settings::rename_old_keys(
				array(
					'map_platform'     => 'osm',
					'venue_map_zoom'   => 12,
					'venue_map_scale'  => 'contain',
					'map_scale'        => 'fill',
					'venue_map_height' => 480,
					'map_height'       => '',
				)
			)
		);
	}

	/**
	 * An export saved before the rename imports under the new keys.
	 *
	 * @since TBD
	 *
	 * @covers ::rename_old_keys
	 *
	 * @return void
	 */
	public function test_import_renames_old_keys(): void {
		$settings = Settings::get_instance();
		$data     = array(
			'settings' => array(
				'venue_map_zoom'   => 12,
				'venue_map_height' => 480,
				'map_height'       => '',
			),
		);

		$this->assertSame( array(), $settings->validate_import( $data )['unknown'] );

		$result = $settings->import_settings( $data );

		$this->assertEqualsCanonicalizing( array( 'map_zoom', 'map_height' ), $result['imported'] );
		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( 12, $settings->get( 'map_zoom' ) );
		$this->assertSame( '', $settings->get( 'map_height' ), 'Failed to assert an explicit Auto height wins.' );

		delete_option( Settings::OPTION_NAME );
	}

	/**
	 * An export from a site that hasn't saved since the rename names the settings only by their new keys.
	 *
	 * @since TBD
	 *
	 * @covers ::rename_old_keys
	 *
	 * @return void
	 */
	public function test_export_uses_new_keys(): void {
		$this->store_old_settings( array( 'venue_map_zoom' => 15 ) );

		$this->assertSame( array( 'map_zoom' => 15 ), Settings::get_instance()->export_settings()['settings'] );
	}

	/**
	 * On multisite, saving the network's settings drops the old keys.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::drop_old_keys
	 *
	 * @return void
	 */
	public function test_network_save_drops_old_keys(): void {
		$this->store_old_settings( array( 'venue_map_zoom' => 12 ), 'network' );

		update_site_option( Settings::OPTION_NAME, get_site_option( Settings::OPTION_NAME ) );

		$saved = get_site_option( Settings::OPTION_NAME );

		$this->assertSame( 12, $saved['map_zoom'] );
		$this->assertArrayNotHasKey( 'venue_map_zoom', $saved );
	}

	/**
	 * On multisite, a network value inherited under its old key is read under its new key.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::read_old_keys
	 * @covers ::inherit_new_keys
	 *
	 * @return void
	 */
	public function test_network_inherited_old_key(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires multisite.' );
		}

		$this->store_old_settings( array( 'venue_map_zoom' => 12 ), 'network' );
		update_site_option(
			Network::OPTION_NAME,
			array(
				'enabled'   => true,
				'inherited' => array( 'venue_map_zoom' ),
			)
		);
		update_option( Settings::OPTION_NAME, array( 'map_zoom' => 7 ) );
		Network::flush_config_cache();

		$this->assertSame( 12, Settings::get_instance()->get( 'map_zoom' ) );
	}

	/**
	 * Stores settings as a release before the rename saved them, old keys included.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param string               $scope    'blog' or 'network'.
	 *
	 * @return void
	 */
	private function store_old_settings( array $settings, string $scope = 'blog' ): void {
		$instance   = Map_Settings::get_instance();
		$prefix     = 'network' === $scope ? 'pre_update_site_option_' : 'pre_update_option_';
		$hook       = $prefix . Settings::OPTION_NAME;
		$registered = false !== has_filter( $hook, array( $instance, 'drop_old_keys' ) );

		remove_filter( $hook, array( $instance, 'drop_old_keys' ) );

		if ( 'network' === $scope ) {
			update_site_option( Settings::OPTION_NAME, $settings );
		} else {
			update_option( Settings::OPTION_NAME, $settings );
		}

		if ( $registered ) {
			add_filter( $hook, array( $instance, 'drop_old_keys' ) );
		}
	}
}
