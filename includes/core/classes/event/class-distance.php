<?php
/**
 * Distance helpers for events with coordinates.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Distance.
 *
 * @since TBD
 */
final class Distance {

	/**
	 * Mean Earth radius in kilometers.
	 *
	 * @since TBD
	 *
	 * @var float
	 */
	const EARTH_RADIUS_KM = 6371.0088;

	/**
	 * Great-circle distance between two points, in kilometers.
	 *
	 * @since TBD
	 *
	 * @param float $lat_a Latitude of the first point.
	 * @param float $lng_a Longitude of the first point.
	 * @param float $lat_b Latitude of the second point.
	 * @param float $lng_b Longitude of the second point.
	 *
	 * @return float Distance in kilometers.
	 */
	public static function haversine( float $lat_a, float $lng_a, float $lat_b, float $lng_b ): float {
		$delta_lat = deg2rad( $lat_b - $lat_a );
		$delta_lng = deg2rad( $lng_b - $lng_a );
		$a         = sin( $delta_lat / 2 ) ** 2
			+ cos( deg2rad( $lat_a ) ) * cos( deg2rad( $lat_b ) ) * sin( $delta_lng / 2 ) ** 2;

		return self::EARTH_RADIUS_KM * 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
	}

	/**
	 * Sorts markers by distance from a point, nearest first.
	 *
	 * The sort is stable, so markers at the same distance keep their order.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $markers Markers with `latitude` and `longitude` floats.
	 * @param float                            $lat     Latitude of the point.
	 * @param float                            $lng     Longitude of the point.
	 *
	 * @return array<int, array<string, mixed>> The markers, each with a `distance` in kilometers.
	 */
	public static function sort_markers( array $markers, float $lat, float $lng ): array {
		foreach ( $markers as $index => $marker ) {
			$markers[ $index ]['distance'] = self::haversine(
				$lat,
				$lng,
				(float) $marker['latitude'],
				(float) $marker['longitude']
			);
		}

		usort(
			$markers,
			static fn( array $a, array $b ): int => $a['distance'] <=> $b['distance']
		);

		return $markers;
	}
}
