<?php
/**
 * Notices when an occurrence of a repeating event moves.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Traits\Singleton;
use WP_Post;

/**
 * Class Move_Observer.
 *
 * An occurrence moves when its override's dates change, and when an override
 * that has some is published, switched to a draft or deleted. Whichever it
 * was, this compares the occurrence before and after, has its attendees told,
 * and marks the event modified, which its calendar entry's sequence is read from.
 *
 * @since TBD
 */
final class Move_Observer {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Each override's occurrence as it was before this request changed it, by the override's post ID.
	 *
	 * @since TBD
	 *
	 * @var array<int, Occurrence>
	 */
	private array $before = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the writes that can move an occurrence, before and after each.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'pre_post_update', array( $this, 'note' ) );
		add_action( 'before_delete_post', array( $this, 'note' ) );
		add_filter( 'add_post_metadata', array( $this, 'note_before_meta' ), 10, 3 );
		add_filter( 'update_post_metadata', array( $this, 'note_before_meta' ), 10, 3 );
		add_filter( 'delete_post_metadata', array( $this, 'note_before_meta' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'compare' ) );
		// An override without dates of its own has no meta to delete, so this drops what was noted for it.
		add_action( 'after_delete_post', array( $this, 'compare' ) );
		add_action( 'added_post_meta', array( $this, 'compare_after_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'compare_after_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'compare_after_meta' ), 10, 3 );
	}

	/**
	 * Note an override's occurrence before the override changes.
	 *
	 * Hooked to `pre_post_update` and `before_delete_post`.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public function note( int $post_id ): void {
		$occurrence = isset( $this->before[ $post_id ] ) ? null : Occurrences::of_override( get_post( $post_id ) );

		if ( $occurrence ) {
			$this->before[ $post_id ] = $occurrence;
		}
	}

	/**
	 * Note an override's occurrence before its dates are written.
	 *
	 * Hooked to `add_post_metadata`, `update_post_metadata` and `delete_post_metadata`.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check     Short-circuit value from earlier callbacks.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 *
	 * @return mixed The short-circuit value, unchanged.
	 */
	public function note_before_meta( mixed $check, int $object_id, string $meta_key ): mixed {
		if ( Move::META_KEY === $meta_key ) {
			$this->note( $object_id );
		}

		return $check;
	}

	/**
	 * Compare an override's occurrence once its dates are written.
	 *
	 * Hooked to `added_post_meta`, `updated_post_meta` and `deleted_post_meta`, which deleting an override fires too.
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
	public function compare_after_meta( mixed $meta_id, int $object_id, string $meta_key ): void {
		if ( Move::META_KEY === $meta_key ) {
			$this->compare( $object_id );
		}
	}

	/**
	 * Act on an occurrence that is at other dates than before its override changed.
	 *
	 * Hooked to `wp_after_insert_post` and `after_delete_post`. A schedule change that carries an
	 * occurrence along has its own handling, and what a deleted series'
	 * occurrences did no longer matters.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public function compare( int $post_id ): void {
		$before = $this->before[ $post_id ] ?? null;
		$post   = $before ? get_post( $post_id ) : null;

		unset( $this->before[ $post_id ] );

		$now = $post instanceof WP_Post ? Occurrences::of_override( $post ) : null;

		if (
			! $before
			|| ! $now
			|| $now->recurrence_id !== $before->recurrence_id
			|| $before->is_same_time( $now )
			|| doing_action( 'before_delete_post' )
		) {
			return;
		}

		$record = static function () use ( $post_id, $before, $now ): void {
			( new Permalink( new Event( $now->series_post_id ) ) )->remember( $now );
			Schedule_Notifier::get_instance()->record_move( $post_id, $before, $now );
		};

		// Waits for an email being queued, which would drop what this records. Recorded anyway if that takes long.
		( new Lock( $now->series_post_id, 'rules' ) )->run( $record, $record );

		// The entry can show another occurrence now, whose own changes are older, and a client ignores an entry
		// whose sequence dropped.
		self::mark_modified( $now->series_post_id );
		Scheduler::get_instance()->sync_later( $now->series_post_id );
	}

	/**
	 * Set when a series, or an override, was last modified to now.
	 *
	 * Saving the post instead would filter its content for the current user, who
	 * may not be allowed the HTML that someone else put there.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public static function mark_modified( int $post_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The post's cache is cleaned below.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $post_id )
		);

		clean_post_cache( $post_id );
	}
}
