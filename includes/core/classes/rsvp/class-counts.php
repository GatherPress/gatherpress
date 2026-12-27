<?php
/**
 * Stores how many approved RSVPs each event and occurrence has.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Comment;

/**
 * Class Counts.
 *
 * Sorting events by RSVPs needs every event's count before it knows which come
 * first. A row in `{prefix}gatherpress_rsvp_counts` holds the approved RSVPs of
 * an event's occurrence, so the sort reads those rather than every RSVP.
 *
 * - RSVPs without a recorded occurrence are counted under an empty recurrence ID.
 *   They are for the event's first occurrence, whichever that is when the count is read.
 * - The first sort creates and fills the table, so a site that never sorts by
 *   RSVPs doesn't keep counts.
 * - The counts only cache what the RSVPs say. An event whose RSVPs change is
 *   counted again when the request ends, rather than adjusted, and counts that
 *   may be wrong are dropped, for the next sort to fill again.
 *
 * @since TBD
 */
final class Counts {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Table name format, filled with the site's table prefix.
	 *
	 * @since TBD
	 * @var string
	 */
	const TABLE_FORMAT = '%sgatherpress_rsvp_counts';

	/**
	 * Option holding `READY` once the current site's counts are filled, or a token while a request fills them.
	 *
	 * @since TBD
	 * @var string
	 */
	const STATE_OPTION = 'gatherpress_rsvp_counts_state';

	/**
	 * The state of filled counts: the table's schema version.
	 *
	 * @since TBD
	 * @var string
	 */
	const READY = '1';

	/**
	 * The most events to count again in one query.
	 *
	 * @since TBD
	 * @var int
	 */
	const BATCH_SIZE = 500;

	/**
	 * Events whose RSVPs changed in this request, by site ID.
	 *
	 * @since TBD
	 * @var array<int, array<int, true>>
	 */
	protected array $pending = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hooks that keep the counts current.
	 *
	 * `Occurrence_Link` and `Schedule_Change` write without these hooks, and call `mark()`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'wp_insert_comment', array( $this, 'handle_comment' ), 10, 2 );
		add_action( 'deleted_comment', array( $this, 'handle_comment' ), 10, 2 );
		add_action( 'transition_comment_status', array( $this, 'handle_status_change' ), 10, 3 );
		add_filter( 'wp_update_comment_data', array( $this, 'handle_update' ), 10, 2 );
		add_action( 'trashed_post_comments', array( $this, 'mark' ) );
		add_action( 'untrashed_post_comments', array( $this, 'mark' ) );
		add_action( 'shutdown', array( $this, 'update_pending' ) );
	}

	/**
	 * The current site's table.
	 *
	 * @since TBD
	 *
	 * @return string The table name.
	 */
	public static function table(): string {
		global $wpdb;

		return sprintf( self::TABLE_FORMAT, $wpdb->prefix );
	}

	/**
	 * Whether the current site's counts are filled.
	 *
	 * @since TBD
	 *
	 * @return bool True once filled.
	 */
	public function is_ready(): bool {
		return self::READY === $this->state();
	}

	/**
	 * What a query reads the counts from: the table, or the RSVPs themselves when the table can't be filled.
	 *
	 * @since TBD
	 *
	 * @return string SQL with `post_id`, `recurrence_id` and `approved` columns, to give an alias.
	 */
	public function source(): string {
		global $wpdb;

		$this->update_pending();

		return $this->is_ready() || $this->fill()
			? $wpdb->prepare( '%i', self::table() )
			: '( ' . $this->select_sql() . ' )';
	}

	/**
	 * Count every event's RSVPs.
	 *
	 * The state is saved before the RSVPs are read, so a request that changes
	 * one meanwhile sees it, waits for the lock, and counts its event again.
	 * A count that failed removes the state, so these counts aren't used.
	 *
	 * @since TBD
	 *
	 * @param bool $again Optional. Whether to count again when the counts are filled already.
	 *
	 * @return bool True once filled.
	 */
	public function fill( bool $again = false ): bool {
		return (bool) $this->lock()->run(
			function () use ( $again ): bool {
				global $wpdb;

				// Another request may have filled them while this one waited.
				if ( ! $again && $this->is_ready() ) {
					return true;
				}

				$token = wp_generate_uuid4();

				$this->invalidate();
				add_option( self::STATE_OPTION, $token, '', false );
				$this->create_table();

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Filling a plugin-owned cache table.
				$filled = false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) )
					&& $this->insert()
					&& 1 === $wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
							$wpdb->options,
							self::READY,
							self::STATE_OPTION,
							$token
						)
					);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				wp_cache_delete( self::STATE_OPTION, 'options' );

				if ( ! $filled ) {
					$this->invalidate();
				}

				return $filled;
			}
		);
	}

	/**
	 * Stop using the counts, so the next sort fills them again.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function invalidate(): void {
		delete_option( self::STATE_OPTION );
	}

	/**
	 * Note an event whose RSVPs changed, to count again when the request ends.
	 *
	 * Hooked to `trashed_post_comments` and `untrashed_post_comments`, since
	 * those change every comment of a post at once.
	 *
	 * @since TBD
	 *
	 * @param int|string $post_id The event post ID.
	 *
	 * @return void
	 */
	public function mark( int|string $post_id ): void {
		$this->pending[ get_current_blog_id() ][ (int) $post_id ] = true;
	}

	/**
	 * Note the event of an RSVP that was added or deleted.
	 *
	 * Hooked to `wp_insert_comment` and `deleted_comment`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int|string $comment_id The comment ID. Required by the hooks' signature.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @return void
	 */
	public function handle_comment( int|string $comment_id, WP_Comment $comment ): void {
		if ( Rsvp::is_comment_type( $comment ) ) {
			$this->mark( $comment->comment_post_ID );
		}
	}

	/**
	 * Note the event of an RSVP whose approval changed, including one trashed or marked as spam.
	 *
	 * Hooked to `transition_comment_status`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int|string $new_status The new status. Required by the hook's signature.
	 * @param int|string $old_status The old status. Required by the hook's signature.
	 * @param WP_Comment $comment    The comment.
	 *
	 * @return void
	 */
	public function handle_status_change(
		int|string $new_status,
		int|string $old_status,
		WP_Comment $comment
	): void {
		$this->handle_comment( $comment->comment_ID, $comment );
	}

	/**
	 * Note both events of a comment that is moved to another post, or that becomes an RSVP or stops being one.
	 *
	 * Hooked to `wp_update_comment_data`, the only place WordPress gives a comment as it was.
	 *
	 * @since TBD
	 *
	 * @param mixed                $data    The comment's new data, or an error that stops the update.
	 * @param array<string, mixed> $comment The comment as it was.
	 *
	 * @return mixed The data, unchanged.
	 */
	public function handle_update( mixed $data, array $comment ): mixed {
		$updated = is_array( $data ) ? $data + $comment : $comment;
		$types   = array( $comment['comment_type'] ?? '', $updated['comment_type'] ?? '' );

		if ( in_array( Rsvp::COMMENT_TYPE, $types, true ) ) {
			$this->mark( $comment['comment_post_ID'] ?? 0 );
			$this->mark( $updated['comment_post_ID'] ?? 0 );
		}

		return $data;
	}

	/**
	 * Count the RSVPs of the events noted again.
	 *
	 * Hooked to `shutdown`, so a request that changes many RSVPs of an event counts them once.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function update_pending(): void {
		$pending       = $this->pending;
		$this->pending = array();

		foreach ( $pending as $site_id => $post_ids ) {
			// The RSVP may have been changed inside switch_to_blog().
			$switched = get_current_blog_id() !== $site_id;

			if ( $switched ) {
				switch_to_blog( $site_id );
			}

			$this->update( array_keys( $post_ids ) );

			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Count events' RSVPs again.
	 *
	 * Without a state, a request that fills the counts from now on reads the
	 * RSVPs as they are, so there is nothing to do.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The event post IDs.
	 *
	 * @return void
	 */
	protected function update( array $post_ids ): void {
		if ( null === $this->state() ) {
			return;
		}

		$updated = $this->lock()->run(
			function () use ( $post_ids ): bool {
				$written = true;

				foreach ( array_chunk( $post_ids, self::BATCH_SIZE ) as $batch ) {
					$written = $written && $this->delete( $batch ) && $this->insert( $batch );
				}

				return $written;
			}
		);

		if ( ! $updated ) {
			$this->invalidate();
		}

		// The sort's SQL doesn't name the counts, so a cached list would still be found.
		wp_cache_set_posts_last_changed();
	}

	/**
	 * The lock that one request at a time writes the site's counts under.
	 *
	 * @since TBD
	 *
	 * @return Lock The lock.
	 */
	protected function lock(): Lock {
		return new Lock( 0, 'rsvp_counts' );
	}

	/**
	 * The state of the current site's counts, read from its row since another request may have just changed it.
	 *
	 * @since TBD
	 *
	 * @return string|null `READY`, the token of the request filling them, or null without counts.
	 */
	protected function state(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		return $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::STATE_OPTION )
		);
	}

	/**
	 * Create or update the current site's table.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function create_table(): void {
		global $wpdb;

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
					post_id bigint(20) unsigned NOT NULL,
					recurrence_id varchar(16) NOT NULL default '',
					approved bigint(20) unsigned NOT NULL,
					PRIMARY KEY  (post_id,recurrence_id)
				) {$charset_collate};";

		// Loading WordPress core file for dbDelta function, not importing a class.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // NOSONAR.

		dbDelta( $sql );
	}

	/**
	 * Remove events' counts.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids The event post IDs, at least one.
	 *
	 * @return bool True once removed.
	 */
	protected function delete( array $post_ids ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Writing a plugin-owned table. Both pieces are prepared.
		return false !== $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i', self::table() ) . ' WHERE ' . $this->in_sql( 'post_id', $post_ids )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Store the counts of events that have none stored.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids Optional. The event post IDs. Defaults to every event.
	 *
	 * @return bool True once stored.
	 */
	protected function insert( array $post_ids = array() ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Writing a plugin-owned table. Both pieces are prepared.
		return false !== $wpdb->query(
			$wpdb->prepare( 'INSERT INTO %i (post_id, recurrence_id, approved) ', self::table() )
			. $this->select_sql( $post_ids )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * SQL counting the approved RSVPs of each event and occurrence.
	 *
	 * @since TBD
	 *
	 * @param int[] $post_ids Optional. The event post IDs. Defaults to every event.
	 *
	 * @return string The query.
	 */
	protected function select_sql( array $post_ids = array() ): string {
		global $wpdb;

		$occurrence = "''";
		$join       = '';

		if ( Occurrence_Link::get_instance()->is_ready() ) {
			$occurrence = "COALESCE( l.recurrence_id, '' )";
			$join       = $wpdb->prepare(
				' LEFT JOIN %i AS l ON l.comment_id = c.comment_ID AND l.series_post_id = c.comment_post_ID',
				Occurrence_Link::table()
			);
		}

		return "SELECT c.comment_post_ID AS post_id, {$occurrence} AS recurrence_id, COUNT(*) AS approved"
			. $wpdb->prepare( ' FROM %i AS c', $wpdb->comments )
			. $join
			. $wpdb->prepare( " WHERE c.comment_type = %s AND c.comment_approved = '1'", Rsvp::COMMENT_TYPE )
			. ( $post_ids ? ' AND ' . $this->in_sql( 'c.comment_post_ID', $post_ids ) : '' )
			. " GROUP BY c.comment_post_ID, {$occurrence}";
	}

	/**
	 * SQL limiting a column to some IDs.
	 *
	 * @since TBD
	 *
	 * @param string $column The column.
	 * @param int[]  $ids    The IDs, at least one.
	 *
	 * @return string The condition.
	 */
	protected function in_sql( string $column, array $ids ): string {
		return sprintf( '%s IN ( %s )', $column, implode( ', ', array_map( 'intval', $ids ) ) );
	}
}
