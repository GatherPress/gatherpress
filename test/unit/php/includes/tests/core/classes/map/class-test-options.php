<?php
/**
 * Class handles unit tests for GatherPress\Core\Map\Options.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Map;

use GatherPress\Core\Map\Options;
use GatherPress\Core\Venue\Map\Map;
use GatherPress\Tests\Base;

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
}
