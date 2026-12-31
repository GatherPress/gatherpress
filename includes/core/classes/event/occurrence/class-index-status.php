<?php
/**
 * Keeps the occurrence index's statuses, and the dates of moved occurrences, current.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Traits\Singleton;
use WP_Post;

/**
 * Class Index_Status.
 *
 * Statuses are terms on an event, or on the override of an occurrence with its
 * own. Most occurrences have no post to hold a term, so the index keeps a copy
 * of the status each one shows, for queries. This says when the copy is out
 * of date and writes it. The terms stay the source of truth. An override can
 * also move its occurrence, which its row follows the same way.
 *
 * @since TBD
 */
final class Index_Status {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the changes that can give an occurrence another status or date.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'set_object_terms', array( $this, 'handle_terms_set' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( $this, 'handle_terms_removed' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_meta_change' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'handle_rename' ), 10, 3 );
		add_action( 'save_post_' . Overrides::POST_TYPE, array( $this, 'handle_override_change' ), 10, 2 );
		// Not `deleted_post`, which runs before the series' cached overrides are flushed.
		add_action( 'after_delete_post', array( $this, 'handle_override_change' ), 10, 2 );
	}

	/**
	 * Update the index when an event's or an override's status terms change.
	 *
	 * Hooked to `set_object_terms`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int               $object_id  The post ID.
	 * @param array<int|string> $terms      The terms as they were passed.
	 * @param array<int|string> $tt_ids     The term taxonomy IDs now set.
	 * @param string            $taxonomy   The taxonomy.
	 * @param bool              $append     Whether the terms were added to the ones already set.
	 * @param array<int|string> $old_tt_ids The term taxonomy IDs set before.
	 *
	 * @return void
	 */
	public function handle_terms_set(
		int $object_id,
		array $terms,
		array $tt_ids,
		string $taxonomy,
		bool $append,
		array $old_tt_ids
	): void {
		// Terms that were removed are handled as they are.
		if ( array_diff( array_map( 'intval', $tt_ids ), array_map( 'intval', $old_tt_ids ) ) ) {
			$this->handle_terms_removed( $object_id, $tt_ids, $taxonomy );
		}
	}

	/**
	 * Update the index when a status term is taken off an event or an override.
	 *
	 * Hooked to `deleted_term_relationships`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int               $object_id The post ID.
	 * @param array<int|string> $tt_ids    The term taxonomy IDs.
	 * @param string            $taxonomy  The taxonomy.
	 *
	 * @return void
	 */
	public function handle_terms_removed( int $object_id, array $tt_ids, string $taxonomy ): void {
		if ( Event::TAXONOMY_STATUS === $taxonomy ) {
			$this->refresh( get_post( $object_id ) );
		}
	}

	/**
	 * Update the index when an override's default status is chosen, or no longer is, or its dates change.
	 *
	 * Hooked to `added_post_meta`, `updated_post_meta` and `deleted_post_meta`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param mixed  $meta_id   The meta ID, or IDs when deleted. Required by the hook's signature.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 *
	 * @return void
	 */
	public function handle_meta_change( mixed $meta_id, int $object_id, string $meta_key ): void {
		if ( in_array( $meta_key, array( Status::DEFAULT_CHOSEN_META_KEY, Move::META_KEY ), true ) ) {
			$this->refresh( get_post( $object_id ) );
		}
	}

	/**
	 * Update the index when a schedule change carries an override to another occurrence.
	 *
	 * Hooked to `post_updated`. An occurrence that moved to an earlier date can have a
	 * past row, which a rebuild keeps, so the one it had goes here.
	 *
	 * @since TBD
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $after   The post now.
	 * @param WP_Post $before  The post as it was.
	 *
	 * @return void
	 */
	public function handle_rename( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( $after->post_name !== $before->post_name ) {
			$this->handle_override_change( $post_id, $before );
		}
	}

	/**
	 * Update the index when an override is published, switched to a draft, moved or deleted.
	 *
	 * Hooked to the override's `save_post` action and to `after_delete_post`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post.
	 *
	 * @return void
	 */
	public function handle_override_change( int $post_id, WP_Post $post ): void {
		if ( Overrides::POST_TYPE === $post->post_type ) {
			$this->refresh( $post );
		}
	}

	/**
	 * Update the index for an event, or for an override's event.
	 *
	 * Not while `Overrides::delete_for_series()` deletes a series' overrides, as
	 * the series' rows are deleted with it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $post The event or the override.
	 *
	 * @return void
	 */
	protected function refresh( ?WP_Post $post ): void {
		if ( ! $post || doing_action( 'before_delete_post' ) ) {
			return;
		}

		$event_id = Overrides::POST_TYPE === $post->post_type ? $post->post_parent : $post->ID;

		if ( post_type_supports( (string) get_post_type( $event_id ), Event::SUPPORT ) ) {
			// An override's slug is its occurrence's recurrence ID in lowercase.
			$keys = Overrides::POST_TYPE === $post->post_type ? array( strtoupper( $post->post_name ) ) : array();

			Index::get_instance()->refresh_statuses( $event_id, $keys );
		}
	}

	/**
	 * Write the status each of an event's occurrences shows to its rows.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True if written, including when nothing changed.
	 */
	public static function write( int $post_id ): bool {
		$own = array();

		foreach ( Status::shown_by_occurrences( $post_id ) as $key => $slug ) {
			// The key is the recurrence ID in lowercase.
			$own[ $slug ][] = strtoupper( (string) $key );
		}

		$others  = array_merge( ...array_values( $own ) );
		$written = self::update( $post_id, Status::of_series( $post_id ), $others, false );

		foreach ( $own as $slug => $keys ) {
			$written = self::update( $post_id, (string) $slug, $keys, true ) && $written;
		}

		return $written;
	}

	/**
	 * Set the status of an event's rows, for the given occurrences or for all but those.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string   $status  The status slug.
	 * @param string[] $keys    The occurrences' recurrence IDs.
	 * @param bool     $only    True to set only those occurrences, false to set every other one.
	 *
	 * @return bool True if written, including when nothing changed.
	 */
	private static function update( int $post_id, string $status, array $keys, bool $only ): bool {
		global $wpdb;

		$quoted = implode(
			', ',
			array_map( static fn( string $key ): string => $wpdb->prepare( '%s', $key ), $keys )
		);
		$which  = '' === $quoted ? '' : ' AND recurrence_id ' . ( $only ? 'IN' : 'NOT IN' ) . " ( {$quoted} )";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Writing a plugin-owned cache table; $which is prepared above.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s WHERE post_id = %d AND status <> %s',
				Index::table(),
				$status,
				$post_id,
				$status
			) . $which
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $updated;
	}

	/**
	 * SQL for the status an event without one of its own shows, by its post type.
	 *
	 * For a build's copy of every event, in a query with the posts table as `p`.
	 *
	 * @since TBD
	 *
	 * @return string A prepared expression, empty text for a post that isn't an event.
	 */
	public static function default_sql(): string {
		global $wpdb;

		$when = '';

		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$when .= $wpdb->prepare( ' WHEN %s THEN %s', $post_type, Event_Status::default_slug( $post_type ) );
		}

		// A `CASE` needs at least one `WHEN`.
		return '' === $when ? "''" : "CASE p.post_type{$when} ELSE '' END";
	}

	/**
	 * Write every event's own status to its rows, a statement per status rather than per event.
	 *
	 * For a build, which copies every event in at once with its default status
	 * from `default_sql()`, so an event without a status of its own is left as
	 * it is. Events with rules are then rebuilt one by one, with their
	 * occurrences' own statuses.
	 *
	 * @since TBD
	 *
	 * @return bool True if every status was written.
	 */
	public static function write_all(): bool {
		global $wpdb;

		$written = true;

		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$slugs = Event_Status::slugs( $post_type );

			// An event with several shows the first `Event_Status::get_all()` lists, so they are written in reverse.
			usort(
				$slugs,
				static fn( string $a, string $b ): int => array( Event_Status::priority( $a ), strcmp( $b, $a ) )
					<=> array( Event_Status::priority( $b ), 0 )
			);

			foreach ( $slugs as $slug ) {
				$with_status = $wpdb->prepare(
					'SELECT r.object_id FROM %i r
					INNER JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.taxonomy = %s
					INNER JOIN %i t ON t.term_id = x.term_id AND t.slug = %s
					INNER JOIN %i p ON p.ID = r.object_id AND p.post_type = %s',
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					Event::TAXONOMY_STATUS,
					$wpdb->terms,
					$slug,
					$wpdb->posts,
					$post_type
				);
				$written     = self::update_events( $slug, $with_status ) && $written;
			}
		}

		return $written;
	}

	/**
	 * Set the status of every row of the events a query finds.
	 *
	 * @since TBD
	 *
	 * @param string $status The status slug.
	 * @param string $events A prepared `SELECT` of the events' post IDs.
	 *
	 * @return bool True if written, including when nothing changed.
	 */
	private static function update_events( string $status, string $events ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Building a plugin-owned cache table; $events is prepared by the caller.
		$updated = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET status = %s WHERE status <> %s', Index::table(), $status, $status )
				. " AND post_id IN ( {$events} )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $updated;
	}
}
