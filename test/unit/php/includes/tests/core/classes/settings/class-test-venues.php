<?php
/**
 * Class handles unit tests for GatherPress\Core\Settings\Venues.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Settings;

use GatherPress\Core\Geocoding;
use GatherPress\Core\Settings\Venues;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Venues.
 *
 * @coversDefaultClass \GatherPress\Core\Settings\Venues
 */
class Test_Venues extends Base {

	/**
	 * Coverage for get_slug method.
	 *
	 * @covers ::get_slug
	 *
	 * @return void
	 */
	public function test_get_slug(): void {
		$instance = Venues::get_instance();
		$slug     = Utility::invoke_hidden_method( $instance, 'get_slug' );

		$this->assertSame( 'venues_settings', $slug, 'Failed to assert slug is venues_settings.' );
	}

	/**
	 * Coverage for get_name method.
	 *
	 * @covers ::get_name
	 *
	 * @return void
	 */
	public function test_get_name(): void {
		$instance = Venues::get_instance();
		$name     = Utility::invoke_hidden_method( $instance, 'get_name' );

		$this->assertSame( 'Venues', $name, 'Failed to assert name is Venues.' );
	}

	/**
	 * Coverage for get_priority method.
	 *
	 * @covers ::get_priority
	 *
	 * @return void
	 */
	public function test_get_priority(): void {
		$instance = Venues::get_instance();
		$priority = Utility::invoke_hidden_method( $instance, 'get_priority' );

		$this->assertEquals( 1, $priority, 'Failed to assert correct priority.' );
	}

	/**
	 * Coverage for get_sections method.
	 *
	 * @covers ::get_sections
	 *
	 * @return void
	 */
	public function test_get_sections(): void {
		$instance = Venues::get_instance();

		$section = Utility::invoke_hidden_method( $instance, 'get_sections' );
		$this->assertArrayNotHasKey( 'maps', $section, 'Failed to assert the map settings moved to the Maps page.' );

		// Geocoding (#1267): Photon URL + country filter.
		$this->assertSame(
			'Geocoding',
			$section['geocoding']['name'],
			'Failed to assert geocoding section name is Geocoding.'
		);
		$this->assertArrayHasKey(
			'geocoding_provider_url',
			$section['geocoding']['options'],
			'Failed to assert geocoding_provider_url option is present.'
		);
		$this->assertSame(
			Geocoding::PHOTON_API_URL,
			$section['geocoding']['options']['geocoding_provider_url']['field']['options']['default'],
			'Failed to assert geocoding_provider_url defaults to the public Photon API URL.'
		);
		$this->assertArrayHasKey(
			'geocoding_country_filter',
			$section['geocoding']['options'],
			'Failed to assert geocoding_country_filter option is present.'
		);
		$this->assertSame(
			'text',
			$section['geocoding']['options']['geocoding_country_filter']['field']['type'],
			'Failed to assert geocoding_country_filter uses text field.'
		);
	}
}
