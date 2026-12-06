<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Distance.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event\Distance;
use GatherPress\Tests\Base;

/**
 * Class Test_Distance.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Distance
 */
class Test_Distance extends Base {

	/**
	 * Same point is zero kilometers apart.
	 *
	 * @covers ::haversine
	 *
	 * @return void
	 */
	public function test_haversine_same_point(): void {
		$this->assertEqualsWithDelta( 0.0, Distance::haversine( 52.52, 13.405, 52.52, 13.405 ), 0.0001 );
	}

	/**
	 * Berlin to Paris is about 878 km.
	 *
	 * @covers ::haversine
	 *
	 * @return void
	 */
	public function test_haversine_known_distance(): void {
		$this->assertEqualsWithDelta( 878.0, Distance::haversine( 52.52, 13.405, 48.8566, 2.3522 ), 5.0 );
	}

	/**
	 * Markers sort nearest first and carry their distance.
	 *
	 * @covers ::sort_markers
	 *
	 * @return void
	 */
	public function test_sort_markers_nearest_first(): void {
		$markers = array(
			array(
				'title'     => 'Paris',
				'latitude'  => 48.8566,
				'longitude' => 2.3522,
			),
			array(
				'title'     => 'Potsdam',
				'latitude'  => 52.3906,
				'longitude' => 13.0645,
			),
		);

		$sorted = Distance::sort_markers( $markers, 52.52, 13.405 );

		$this->assertSame( 'Potsdam', $sorted[0]['title'] );
		$this->assertSame( 'Paris', $sorted[1]['title'] );
		$this->assertLessThan( $sorted[1]['distance'], $sorted[0]['distance'] );
	}

	/**
	 * No markers sort to no markers.
	 *
	 * @covers ::sort_markers
	 *
	 * @return void
	 */
	public function test_sort_markers_empty(): void {
		$this->assertSame( array(), Distance::sort_markers( array(), 0.0, 0.0 ) );
	}
}
