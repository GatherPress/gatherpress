<?php
/**
 * Uninstall task that removes RSVP records.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Core\Uninstall;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Counts;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Flag\Base as Flag;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Status;

/**
 * Class Rsvps.
 *
 * Removes the comment rows the plugin stores RSVPs in, the comment meta the
 * custom fields write, and the three taxonomies that classify them: the
 * response status, the identity provider, and the yes/no flags.
 *
 * Runs when RSVPs were opted in to, and also whenever events were, because
 * an RSVP whose event has been deleted is an orphan rather than data anyone
 * kept on purpose. The settings screen hides the RSVP choice once events
 * are selected for that reason.
 *
 * @since 0.36.0
 */
final class Rsvps extends Base {

	/**
	 * The taxonomies this task owns.
	 *
	 * All three are registered against comments rather than posts.
	 *
	 * @since 0.36.0
	 *
	 * @return string[] The taxonomy names.
	 */
	public static function taxonomies(): array {
		return array(
			Status::TAXONOMY,
			Provider::TAXONOMY,
			Flag::TAXONOMY,
		);
	}

	/**
	 * This task deletes rows with SQL.
	 *
	 * @since 0.36.0
	 *
	 * @return bool Always true.
	 */
	public function invalidates_cache(): bool {
		return true;
	}

	/**
	 * The preference that gates this task.
	 *
	 * @since 0.36.0
	 *
	 * @return string The task key.
	 */
	protected function preference(): string {
		return Preferences::TASK_RSVPS;
	}

	/**
	 * Whether RSVPs are being removed from this site.
	 *
	 * True when the administrator opted in directly, and true when events
	 * are going: every RSVP on a deleted event would otherwise be left
	 * pointing at a post that no longer exists.
	 *
	 * @since 0.36.0
	 *
	 * @return bool True when the task should run.
	 */
	public function applies(): bool {
		return parent::applies() || Preferences::is_enabled( Preferences::TASK_EVENTS );
	}

	/**
	 * Whether RSVPs are being removed at the network level.
	 *
	 * @since 0.36.0
	 *
	 * @return bool True when the network cleanup should run.
	 */
	public function applies_to_network(): bool {
		return parent::applies_to_network()
			|| Preferences::is_enabled_for_network( Preferences::TASK_EVENTS );
	}

	/**
	 * Remove the current site's RSVPs and everything hanging off them.
	 *
	 * Ordered so each statement can still find its rows: the comment counts
	 * are corrected and the comment meta cleared while the comment rows they
	 * are selected through still exist, and the comments themselves go next.
	 * The taxonomies are scoped by taxonomy name, so they can go last.
	 *
	 * @since 0.36.0
	 * @since TBD    Also removes the rows linking RSVPs to occurrences, and the external ID and count tables.
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function uninstall_site(): void {
		global $wpdb;

		$this->decrement_comment_counts();

		// Comment meta, including the `gatherpress_custom_*` custom fields.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete on uninstall; not a read path.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE cm FROM %i cm'
				. ' INNER JOIN %i c ON c.comment_ID = cm.comment_id'
				. ' WHERE c.comment_type = %s',
				$wpdb->commentmeta,
				$wpdb->comments,
				Rsvp::COMMENT_TYPE
			)
		);

		// The comments themselves.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete on uninstall; not a read path.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE comment_type = %s',
				$wpdb->comments,
				Rsvp::COMMENT_TYPE
			)
		);

		foreach ( self::taxonomies() as $taxonomy ) {
			Taxonomy_Cleanup::remove( $taxonomy );
		}

		$this->remove_occurrence_links();
		$this->remove_external_ids();
		$this->remove_counts();
	}

	/**
	 * Drop the table of RSVP counts.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function remove_counts(): void {
		global $wpdb;

		// First, so counts whose table can't be dropped aren't used.
		delete_option( Counts::STATE_OPTION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping a plugin-owned table on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Counts::table() ) );
	}

	/**
	 * Drop the table of external IDs, which holds rows for RSVPs only.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function remove_external_ids(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping a plugin-owned table on uninstall.
		if ( false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', External_Id::table() ) ) ) {
			delete_option( External_Id::SCHEMA_OPTION );
			delete_transient( External_Id::INSTALL_FAILED_TRANSIENT );
		}
	}

	/**
	 * Remove the rows linking RSVPs to occurrences, and the table once nothing else uses it.
	 *
	 * Runs after the RSVP comments are gone. The table can also hold rows for
	 * other comments, such as the Recurring Events plugin's per-occurrence
	 * discussion, so only rows whose comment no longer exists are deleted, and
	 * the table is dropped only when that leaves it empty.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function remove_occurrence_links(): void {
		global $wpdb;

		$table = Occurrence_Link::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for a plugin-owned table on uninstall.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete on uninstall; not a read path.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE l FROM %i l LEFT JOIN %i c ON c.comment_ID = l.comment_id WHERE c.comment_ID IS NULL',
				$table,
				$wpdb->comments
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking what's left on uninstall.
		$left = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );

		// Only a count that worked proves the table empty; a failed one returns null.
		if ( '0' !== $left ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping a plugin-owned table on uninstall.
		if ( false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) ) {
			delete_option( Occurrence_Link::SCHEMA_OPTION );
			delete_transient( Occurrence_Link::INSTALL_FAILED_TRANSIENT );
		}
	}

	/**
	 * Take the RSVPs back out of their posts' comment counts.
	 *
	 * `posts.comment_count` counts approved comments of every type, so an
	 * RSVP adds to it. Deleting the comment rows in SQL does not maintain
	 * the column, and this task runs on its own when someone removes RSVPs
	 * but keeps their events, so the posts that survive would otherwise
	 * report comments they no longer have.
	 *
	 * Runs before the comments are deleted, while the rows to subtract can
	 * still be counted, and clamps at zero in case the stored count was
	 * already low.
	 *
	 * @since 0.36.0
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @return void
	 */
	protected function decrement_comment_counts(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall bookkeeping; not a read path.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i AS p'
				. ' INNER JOIN ('
				. ' SELECT comment_post_ID AS post_id, COUNT(*) AS total FROM %i'
				. ' WHERE comment_type = %s AND comment_approved = %s'
				. ' GROUP BY comment_post_ID ) AS rsvps ON rsvps.post_id = p.ID'
				. ' SET p.comment_count = GREATEST( p.comment_count - rsvps.total, 0 )',
				$wpdb->posts,
				$wpdb->comments,
				Rsvp::COMMENT_TYPE,
				'1'
			)
		);
	}
}
