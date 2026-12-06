<?php
/**
 * Collects the markers for the Events Map block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Distance;
use GatherPress\Core\Event\Query;

/**
 * Class Events_Map.
 *
 * @since TBD
 */
final class Events_Map {

	/**
	 * Default number of events on the map.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const DEFAULT_NUMBER = 10;

	/**
	 * Maximum number of events on the map.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const MAX_NUMBER = 100;

	/**
	 * Default number of upcoming events looked at when sorting by distance.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const DEFAULT_POOL = 500;

	/**
	 * Parses a latitude and longitude pair.
	 *
	 * @since TBD
	 *
	 * @param mixed $latitude  Latitude.
	 * @param mixed $longitude Longitude.
	 *
	 * @return array{0: float, 1: float}|null Coordinates, or null when either is missing or out of range.
	 */
	public static function parse_coordinates( $latitude, $longitude ): ?array {
		if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) ) {
			return null;
		}

		$lat = (float) $latitude;
		$lng = (float) $longitude;

		if ( abs( $lat ) > 90 || abs( $lng ) > 180 ) {
			return null;
		}

		return array( $lat, $lng );
	}

	/**
	 * Gets the upcoming public events that have a location.
	 *
	 * With a default location the nearest events come first, otherwise the
	 * soonest ones do.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 *
	 * @return array<int, array<string, mixed>> Markers with `title`, `url`, `latitude`, `longitude`
	 *                                          and, with a default location, `distance` in kilometers.
	 */
	public static function get_markers( array $attributes ): array {
		$number = max( 1, min( self::MAX_NUMBER, (int) ( $attributes['numberOfEvents'] ?? self::DEFAULT_NUMBER ) ) );

		/**
		 * Filters how many upcoming events the Events Map block looks at.
		 *
		 * The events are sorted by distance in PHP, so a site with a very
		 * large number of events may want a lower value.
		 *
		 * @since TBD
		 *
		 * @param int $pool Number of upcoming events to look at. Default 500.
		 */
		$pool  = max( 1, (int) apply_filters( 'gatherpress_events_map_max_events', self::DEFAULT_POOL ) );
		$query = Query::get_instance()->get_events_list(
			array(
				'event_list_type' => 'upcoming',
				'number'          => $pool,
				'has_password'    => false,
			)
		);

		// The query returns IDs only.
		$ids = array_filter( $query->posts, 'is_int' );

		update_meta_cache( 'post', $ids );

		$markers = array();

		foreach ( $ids as $id ) {
			$coordinates = self::parse_coordinates(
				get_post_meta( $id, 'geo_latitude', true ),
				get_post_meta( $id, 'geo_longitude', true )
			);

			// An event whose venue is not public carries geo_public 0.
			if ( null === $coordinates || 1 !== (int) get_post_meta( $id, 'geo_public', true ) ) {
				continue;
			}

			$markers[] = array(
				'title'     => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' ),
				'url'       => (string) get_permalink( $id ),
				'latitude'  => $coordinates[0],
				'longitude' => $coordinates[1],
			);
		}

		$center = self::parse_coordinates( $attributes['latitude'] ?? '', $attributes['longitude'] ?? '' );

		if ( null !== $center ) {
			$markers = Distance::sort_markers( $markers, $center[0], $center[1] );
		}

		return array_slice( $markers, 0, $number );
	}
}
