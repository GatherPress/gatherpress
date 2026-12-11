<?php
/**
 * Collects the markers of a Venue Map that shows the events of a Query Loop.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Venue\Venue;
use WP_Block;
use WP_Post;
use WP_Query;

/**
 * Class Venue_Map.
 *
 * @since TBD
 */
final class Venue_Map {

	/**
	 * Gets the markers for the posts on the current page of the surrounding Query Loop.
	 *
	 * Posts at the same location share one marker, so no pin hides another.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block A block with the Query Loop context.
	 *
	 * @return list<array{latitude: float, longitude: float, label: string, events: list<array<string, string>>}>
	 */
	public static function get_markers( WP_Block $block ): array {
		$markers = array();

		foreach ( self::get_post_ids( $block ) as $post_id ) {
			// An event copies its venue's location lazily, so bring it up to date first.
			if ( post_type_supports( (string) get_post_type( $post_id ), Venue::ASSIGNMENT_SUPPORT ) ) {
				Geo_Sync::get_instance()->maybe_refresh( $post_id );
			}

			$latitude  = get_post_meta( $post_id, 'geo_latitude', true );
			$longitude = get_post_meta( $post_id, 'geo_longitude', true );

			// geo_public is 0 when the event or its venue is not public. Other posts may be
			// geotagged by another tool, so a locked post is skipped on its own too.
			if ( post_password_required( $post_id )
				|| ! is_numeric( $latitude )
				|| ! is_numeric( $longitude )
				|| 1 !== (int) get_post_meta( $post_id, 'geo_public', true )
			) {
				continue;
			}

			$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' );
			$key   = (float) $latitude . ',' . (float) $longitude;

			$markers[ $key ] ??= array(
				'latitude'  => (float) $latitude,
				'longitude' => (float) $longitude,
				'label'     => $title,
				'events'    => array(),
			);

			$markers[ $key ]['events'][] = array(
				'title' => $title,
				'url'   => (string) get_permalink( $post_id ),
			);
		}

		// The label names the pin for screen readers, so it says when the pin holds more events.
		foreach ( $markers as $key => $marker ) {
			$more = count( $marker['events'] ) - 1;

			if ( $more ) {
				$markers[ $key ]['label'] = sprintf(
					/* translators: 1: title of an event, 2: number of other events at the same location. */
					_n( '%1$s and %2$s more event', '%1$s and %2$s more events', $more, 'gatherpress' ),
					$marker['label'],
					number_format_i18n( $more )
				);
			}
		}

		return array_values( $markers );
	}

	/**
	 * Gets the IDs of the posts the post template of the Query Loop lists.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block A block with the Query Loop context.
	 *
	 * @return int[] Post IDs, each once, however many dates a repeating event has.
	 */
	private static function get_post_ids( WP_Block $block ): array {
		global $wp_query;

		if ( ! empty( $block->context['query']['inherit'] ) ) {
			$posts = $wp_query->posts;
		} else {
			$page  = Query_Builder::get_requested_page( $block->context['queryId'] ?? null );
			$query = new WP_Query( build_query_vars_from_query_block( $block, $page ) );
			$posts = $query->posts;
		}

		$ids = array();

		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids[ $post->ID ] = $post->ID;
			}
		}

		return array_values( $ids );
	}
}
