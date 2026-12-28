<?php
/**
 * Class handles unit tests for GatherPress\Core\Map\Options.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Map;

use GatherPress\Core\Map\Carto;
use GatherPress\Core\Map\Dimensions;
use GatherPress\Core\Map\Manager;
use GatherPress\Core\Map\Options;
use GatherPress\Core\Map\Provider\Base as Base_Provider;
use GatherPress\Core\Map\Provider\Google;
use GatherPress\Core\Map\Provider\OSM;
use GatherPress\Core\Venue\Map\Map;
use GatherPress\Tests\Base;
use ReflectionClass;

/**
 * Class Test_Options.
 *
 * @coversDefaultClass \GatherPress\Core\Map\Options
 */
class Test_Options extends Base {

	/**
	 * Aspect ratios parse with a slash or a colon; anything else, or a zero side, doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::parse_aspect_ratio
	 *
	 * @return void
	 */
	public function test_parse_aspect_ratio(): void {
		$this->assertSame( 2.0, Options::parse_aspect_ratio( '2/1' ) );
		$this->assertSame( 0.75, Options::parse_aspect_ratio( ' 3 : 4 ' ) );
		$this->assertNull( Options::parse_aspect_ratio( '0/9' ) );
		$this->assertNull( Options::parse_aspect_ratio( '16/0' ) );
		$this->assertNull( Options::parse_aspect_ratio( 'wide' ) );
	}

	/**
	 * The venue static map orchestrator keeps the constants, as the options' values.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_venue_map_keeps_the_constants(): void {
		$this->assertSame( Options::ZOOM_MAX, Map::ZOOM_MAX );
		$this->assertSame( Options::DEFAULT_ASPECT_RATIO, Map::DEFAULT_ASPECT_RATIO );
		$this->assertSame( Options::SUPPORTED_DENSITIES, Map::SUPPORTED_DENSITIES );
	}

	/**
	 * The moved classes keep their former names, in any case, until 0.39.0, with a notice.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_former_class_names_are_deprecated(): void {
		$moved = array(
			'GatherPress\Core\Venue\Map\Carto'           => Carto::class,
			'GatherPress\Core\Venue\Map\Dimensions'      => Dimensions::class,
			'GatherPress\Core\Venue\Map\Manager'         => Manager::class,
			'GatherPress\Core\Venue\Map\Provider\Base'   => Base_Provider::class,
			'GatherPress\Core\Venue\Map\Provider\Google' => Google::class,
			'GatherPress\Core\Venue\Map\Provider\OSM'    => OSM::class,
		);

		foreach ( array_keys( $moved ) as $former ) {
			$this->setExpectedDeprecated( $former );
		}

		// The first reference to each uses other casing, as class names are
		// case-insensitive; this test is the only place that names them.
		foreach ( $moved as $former => $current ) {
			$this->assertTrue( class_exists( strtolower( $former ) ), $former );
			$this->assertSame( $current, ( new ReflectionClass( $former ) )->getName() );
		}

		// A provider written against the former base class is still a provider.
		$this->assertTrue( is_a( OSM::class, 'GatherPress\Core\Venue\Map\Provider\Base', true ) );
	}
}
