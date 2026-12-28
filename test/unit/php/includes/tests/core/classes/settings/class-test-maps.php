<?php
/**
 * Class handles unit tests for GatherPress\Core\Settings\Maps.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Settings;

use GatherPress\Core\Settings\Maps;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Maps.
 *
 * @coversDefaultClass \GatherPress\Core\Settings\Maps
 */
class Test_Maps extends Base {

	/**
	 * Coverage for get_slug method.
	 *
	 * @since TBD
	 *
	 * @covers ::get_slug
	 *
	 * @return void
	 */
	public function test_get_slug(): void {
		$slug = Utility::invoke_hidden_method( Maps::get_instance(), 'get_slug' );

		$this->assertSame( 'maps_settings', $slug, 'Failed to assert slug is maps_settings.' );
	}

	/**
	 * Coverage for get_name method.
	 *
	 * @since TBD
	 *
	 * @covers ::get_name
	 *
	 * @return void
	 */
	public function test_get_name(): void {
		$name = Utility::invoke_hidden_method( Maps::get_instance(), 'get_name' );

		$this->assertSame( 'Maps', $name, 'Failed to assert name is Maps.' );
	}

	/**
	 * Coverage for get_priority method.
	 *
	 * @since TBD
	 *
	 * @covers ::get_priority
	 *
	 * @return void
	 */
	public function test_get_priority(): void {
		$priority = Utility::invoke_hidden_method( Maps::get_instance(), 'get_priority' );

		$this->assertSame( 2, $priority, 'Failed to assert the Maps page comes right after Venues.' );
	}

	/**
	 * Coverage for get_sections method.
	 *
	 * @since TBD
	 *
	 * @covers ::get_sections
	 *
	 * @return void
	 */
	public function test_get_sections(): void {
		$section = Utility::invoke_hidden_method( Maps::get_instance(), 'get_sections' );

		$this->assertSame(
			'Maps',
			$section['maps']['name'],
			'Failed to assert name is Maps.'
		);
		$this->assertArrayHasKey(
			'map_platform',
			$section['maps']['options'],
			'Failed to assert map_platform option is present.'
		);
		$this->assertSame(
			'osm',
			$section['maps']['options']['map_platform']['field']['options']['default'],
			'Failed to assert map_platform defaults to osm.'
		);
		$this->assertArrayHasKey(
			'google_maps_api_key',
			$section['maps']['options'],
			'Failed to assert google_maps_api_key option is present.'
		);
		$this->assertSame(
			'text',
			$section['maps']['options']['google_maps_api_key']['field']['type'],
			'Failed to assert google_maps_api_key uses text field.'
		);

		// Block-default settings feed the Map block.json defaults
		// via Blocks\Map::apply_block_attribute_defaults().
		foreach ( array(
			'map_render_mode' => 'interactive',
			'map_zoom'        => 16,
			'map_height'      => '',
			'map_scale'       => 'cover',
			'map_type'        => 'roadmap',
		) as $key => $expected ) {
			$this->assertArrayHasKey(
				$key,
				$section['maps']['options'],
				sprintf( 'Failed to assert %s option is present.', $key )
			);
			$this->assertSame(
				$expected,
				$section['maps']['options'][ $key ]['field']['options']['default'],
				sprintf( 'Failed to assert default value for %s.', $key )
			);
		}

		$this->assertSame(
			array( 'daily', 'weekly', 'never' ),
			array_keys( $section['maps']['options']['static_map_cleanup']['field']['options']['items'] ),
			'Failed to assert the cleanup frequency choices.'
		);
		$this->assertSame(
			'weekly',
			$section['maps']['options']['static_map_cleanup']['field']['options']['default'],
			'Failed to assert the cleanup runs weekly by default.'
		);

		// Default Map Type only affects Google Maps rendering, so it is gated
		// behind the Google platform via show_if (#1760).
		$this->assertSame(
			array( 'map_platform' => 'google' ),
			$section['maps']['options']['map_type']['show_if'],
			'Failed to assert Default Map Type is gated to the Google platform.'
		);

		// Custom tile URL / attribution (#1267): optional, gated to OSM.
		foreach ( array( 'custom_map_tile_url', 'custom_map_tile_attribution' ) as $key ) {
			$this->assertArrayHasKey(
				$key,
				$section['maps']['options'],
				sprintf( 'Failed to assert %s option is present.', $key )
			);
			$this->assertSame(
				'text',
				$section['maps']['options'][ $key ]['field']['type'],
				sprintf( 'Failed to assert %s uses text field.', $key )
			);
			$this->assertSame(
				array( 'map_platform' => 'osm' ),
				$section['maps']['options'][ $key ]['show_if'],
				sprintf( 'Failed to assert %s is gated to the OSM platform.', $key )
			);
		}
	}
}
