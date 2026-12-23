<?php
/**
 * Uninstall task that removes event posts and the event date table.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Core\Uninstall;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;

/**
 * Class Events.
 *
 * Removes the event posts and everything that only exists because they do,
 * then removes the hidden taxonomy that holds their statuses and drops the
 * custom tables that hold their start and end times and the index of their
 * occurrences.
 *
 * The table goes with the posts rather than on a switch of its own. Every
 * row in it is keyed by `post_id`, so keeping the table after the posts are
 * gone leaves a row per deleted event pointing at nothing, and keeping the
 * posts after the table is gone leaves events with no dates.
 *
 * @since 0.36.0
 */
final class Events extends Post_Type {

	/**
	 * The preference that gates this task.
	 *
	 * @since 0.36.0
	 *
	 * @return string The task key.
	 */
	protected function preference(): string {
		return Preferences::TASK_EVENTS;
	}

	/**
	 * The post type this task removes.
	 *
	 * @since 0.36.0
	 *
	 * @return string The event post type name.
	 */
	protected function post_type(): string {
		return Event::POST_TYPE;
	}

	/**
	 * Remove the current site's events and their statuses, and drop its event date table.
	 *
	 * @since 0.36.0
	 * @since TBD    Also removes the events' per-occurrence overrides and status terms.
	 *
	 * @return void
	 */
	protected function uninstall_site(): void {
		$this->remove_posts();
		$this->remove_posts( Occurrence_Overrides::POST_TYPE );

		Taxonomy_Cleanup::remove( Event::TAXONOMY_STATUS );

		$this->drop_table();
	}

	/**
	 * Drop the current site's event date table and occurrence index.
	 *
	 * The table is per-site: it is named from `$wpdb->prefix`, which changes
	 * inside `switch_to_blog()`, so the drop belongs in the per-site pass and
	 * never in the network one.
	 *
	 * @since 0.36.0
	 * @since TBD    Also drops the occurrence index table and marks the index unbuilt.
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function drop_table(): void {
		global $wpdb;

		foreach ( array( Event::table(), Occurrence_Index::table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping a plugin-owned table on uninstall.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		// Without its table, the index is unbuilt, even if the Options task keeps the rest.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
	}
}
