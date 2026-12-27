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

use GatherPress\Core\Blocks\Rsvp_Form\Schema_Source;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Change;
use GatherPress\Core\Event\Occurrence\Aliases;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Permalink;
use GatherPress\Core\Event\Occurrence\Titles;
use GatherPress\Core\Event\Reminder;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Repeat\Venues as Rule_Venues;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Venue;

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
 * Posts of another plugin's event post types stay, since they belong to that
 * plugin. Only the event meta GatherPress stored on them goes.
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
	 * The meta keys the plugin writes against an event, whatever its post type.
	 *
	 * The RSVP form's fields are also stored on any other post with an RSVP Form
	 * block, such as a page. They go from there too, since they are no use
	 * without the events.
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
			'gatherpress_datetime',
			'gatherpress_datetime_start',
			'gatherpress_datetime_start_gmt',
			'gatherpress_datetime_end',
			'gatherpress_datetime_end_gmt',
			'gatherpress_timezone',
			'gatherpress_is_all_day',
			'gatherpress_show_timezone',
			'gatherpress_enable_rsvp',
			'gatherpress_guest_limit',
			'gatherpress_enable_anonymous_rsvp',
			'gatherpress_enable_open_rsvp',
			'gatherpress_capacity',
			'gatherpress_online_event_link',
			Rsvp::OPENS_BEFORE_META,
			Rsvp::CLOSES_BEFORE_META,
			Rules::META_KEY,
			Rule_Venues::META_KEY,
			Permalink::META_KEY,
			Aliases::META_KEY,
			Titles::META_KEY,
			Change::META_KEY,
			Reminder::SENT_META_KEY,
			Reminder::SENT_OCCURRENCES_META_KEY,
			Schedule_Change::PENDING_META,
			Schedule_Change::UNSENT_META,
			Schema_Source::SCHEMAS_KEY,
		);
	}

	/**
	 * Remove the current site's events and their statuses, and drop its event date table.
	 *
	 * @since 0.36.0
	 * @since TBD    Also removes the events' per-occurrence overrides and status terms,
	 *               and the event meta on other plugins' posts.
	 *
	 * @return void
	 */
	protected function uninstall_site(): void {
		$this->remove_posts();
		$this->remove_posts( Occurrence_Overrides::POST_TYPE );

		// The locations first, since the event meta is what identifies them.
		$this->remove_locations();
		$this->remove_meta( self::meta_keys() );

		Taxonomy_Cleanup::remove( Event::TAXONOMY_STATUS );

		$this->drop_table();
	}

	/**
	 * Remove the location GatherPress copied from a venue to an event that stays.
	 *
	 * The `geo_*` keys are a shared standard, so another plugin may have
	 * written them. They only go from a post that has a GatherPress date and
	 * a term in the venue taxonomy, because GatherPress keeps the location of
	 * such an event itself. An event whose venues are another plugin's post
	 * type is tagged in a taxonomy that can't be recognized here, so it keeps
	 * its location.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function remove_locations(): void {
		global $wpdb;

		foreach ( Geo_Sync::FIELDS as $geo_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete on uninstall; not a read path.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE pm FROM %i pm'
					. ' INNER JOIN %i own ON own.post_id = pm.post_id'
					. ' INNER JOIN %i tr ON tr.object_id = pm.post_id'
					. ' INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id'
					. ' WHERE pm.meta_key = %s AND own.meta_key = %s AND tt.taxonomy = %s',
					$wpdb->postmeta,
					$wpdb->postmeta,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$geo_key,
					Scheduler::START_META_KEY,
					Venue::TAXONOMY
				)
			);
		}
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
