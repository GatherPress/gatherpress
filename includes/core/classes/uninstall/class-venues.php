<?php
/**
 * Uninstall task that removes venue posts and the terms that shadow them.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Core\Uninstall;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Map\Map;
use GatherPress\Core\Venue\Meta;

/**
 * Class Venues.
 *
 * Removes the venue posts and everything that only exists because they do,
 * then removes the hidden taxonomy that shadows them.
 *
 * The taxonomy goes with the posts rather than on a switch of its own. It
 * holds one term per venue, kept in lockstep with the post by
 * `Shadow_Source`, so a term left behind after its venue is deleted names a
 * venue that no longer exists. The taxonomy's `online-event` sentinel term
 * is not a shadow of any post, but it belongs to the same venue subsystem
 * and goes at the same time.
 *
 * Posts of another plugin's venue post types stay, since they belong to that
 * plugin. Only the venue meta GatherPress stored on them goes.
 *
 * @since 0.36.0
 */
final class Venues extends Post_Type {

	/**
	 * The preference that gates this task.
	 *
	 * @since 0.36.0
	 *
	 * @return string The task key.
	 */
	protected function preference(): string {
		return Preferences::TASK_VENUES;
	}

	/**
	 * The post type this task removes.
	 *
	 * @since 0.36.0
	 *
	 * @return string The venue post type name.
	 */
	protected function post_type(): string {
		return Venue::POST_TYPE;
	}

	/**
	 * The meta keys that hold a venue's details, whatever its post type.
	 *
	 * Only posts whose type declares `gatherpress-venue-information` have them.
	 *
	 * @since TBD
	 *
	 * @return string[] The meta keys.
	 */
	public static function information_keys(): array {
		return array(
			...array_map(
				array( Utility::class, 'prefix_key' ),
				array( ...Meta::EDITOR_WRITABLE_FIELDS, ...Meta::STRUCTURED_ADDRESS_FIELDS )
			),
			Meta::MANUAL_COORDINATES_KEY,
		);
	}

	/**
	 * The meta keys the plugin writes against a venue, whatever its post type.
	 *
	 * The `geo_*` keys are left out, because other plugins use them too. See
	 * {@see self::remove_locations()}.
	 *
	 * @since TBD
	 *
	 * @return string[] The meta keys.
	 */
	public static function meta_keys(): array {
		return array(
			...self::information_keys(),
			'gatherpress_map_show',
			'gatherpress_map_zoom',
			'gatherpress_map_height',
			Map::META_KEY,
			Geo_Sync::CLEARED_COPIES_META_KEY,
		);
	}

	/**
	 * Remove the current site's venues and their shadow terms.
	 *
	 * @since 0.36.0
	 * @since TBD    Also removes the venue meta on other plugins' posts.
	 *
	 * @return void
	 */
	protected function uninstall_site(): void {
		$this->remove_posts();

		// The locations first, since the venue details are what identify them.
		$this->remove_locations();
		$this->remove_meta( self::meta_keys() );

		Taxonomy_Cleanup::remove( Venue::TAXONOMY );
	}

	/**
	 * Remove the location GatherPress derived for a venue that stays.
	 *
	 * The `geo_*` keys are a shared standard, so another plugin may have
	 * written them. They only go from a post that has GatherPress venue
	 * details, because GatherPress writes them from those details each time
	 * such a post is saved.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function remove_locations(): void {
		global $wpdb;

		foreach ( self::information_keys() as $information_key ) {
			foreach ( Geo_Sync::FIELDS as $geo_key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete on uninstall; not a read path.
				$wpdb->query(
					$wpdb->prepare(
						'DELETE pm FROM %i pm'
						. ' INNER JOIN %i own ON own.post_id = pm.post_id'
						. ' WHERE pm.meta_key = %s AND own.meta_key = %s',
						$wpdb->postmeta,
						$wpdb->postmeta,
						$geo_key,
						$information_key
					)
				);
			}
		}
	}
}
