<?php
/**
 * Schedules the background jobs of a schedule change again after the plugin was off.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Job;

/**
 * Class Schedule_Jobs.
 *
 * WP-Cron drops a job that comes due while the plugin is off, since nothing is
 * there to run it. What the job was to do is still saved with the event and
 * its RSVPs, so activation schedules a new one from that.
 *
 * The post types aren't registered yet while the plugin is being activated. So
 * every event with work left gets its job, and the job checks whether the
 * event is one it can work on.
 *
 * @since TBD
 */
final class Schedule_Jobs {

	/**
	 * Schedule the jobs of every event on the current site that has work left, but no job.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function resume(): void {
		$change_job = Schedule_Change_Job::get_instance();
		$notifier   = Schedule_Notifier::get_instance();

		foreach ( $this->events_with_rsvps_to_change() as $post_id ) {
			if ( ! $change_job->is_scheduled( $post_id ) ) {
				$change_job->carry_on( $post_id );
			}
		}

		foreach ( $this->events_with_attendees_to_tell() as $post_id ) {
			if ( false === wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) ) {
				$notifier->schedule( $post_id );
			}
		}
	}

	/**
	 * The events with RSVPs still to be moved or canceled, or whose attendees are still to be emailed about that.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return int[] The post IDs.
	 */
	private function events_with_rsvps_to_change(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs once, on activation.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i WHERE meta_key IN ( %s, %s )',
				$wpdb->postmeta,
				Schedule_Change::PENDING_META,
				Schedule_Change::UNSENT_META
			)
		);

		return array_map( 'intval', $post_ids );
	}

	/**
	 * The events with RSVPs whose date changed since their attendees last heard of it.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return int[] The post IDs.
	 */
	private function events_with_attendees_to_tell(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs once, on activation.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT c.comment_post_ID FROM %i AS c
				INNER JOIN %i AS m ON m.comment_id = c.comment_ID
				WHERE m.meta_key = %s',
				$wpdb->comments,
				$wpdb->commentmeta,
				Schedule_Notifier::HEARD_META_KEY
			)
		);

		return array_map( 'intval', $post_ids );
	}
}
