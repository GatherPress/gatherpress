<?php
/**
 * Keeps an occurrence's RSVP settings and online link in step with its RSVPs.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Meta;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Waiting_List;
use GatherPress\Core\Settings as Core_Settings;
use GatherPress\Core\Traits\Singleton;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Class Settings.
 *
 * Saves an occurrence's RSVP settings and online link, and resets an occurrence, while
 * holding its event's RSVP lock, so they can't change the capacity while
 * its waiting list is filled, and has `Rsvp\Waiting_List` fill the spots a
 * change frees.
 *
 * @since TBD
 */
final class Settings {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Whether an occurrence's setting is being written under the RSVP lock, so the write isn't wrapped again.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $writing_meta = false;

	/**
	 * Whether an occurrence is being reset under the RSVP lock, so the delete isn't wrapped again.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $resetting = false;

	/**
	 * The settings each occurrence's REST save sets back to its event's, by post ID and meta key.
	 *
	 * @since TBD
	 * @var array<int, array<string, true>>
	 */
	protected array $resets = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the saves of an occurrence's settings and its reset.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$post_type = Overrides::POST_TYPE;

		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'keep_meta_changes' ), 10, 2 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'forget_resets' ) );
		add_filter( 'add_post_metadata', array( $this, 'lock_meta_add' ), 10, 5 );
		add_filter( 'update_post_metadata', array( $this, 'lock_meta_update' ), 10, 5 );
		add_filter( 'delete_post_metadata', array( $this, 'lock_meta_delete' ), 10, 5 );
		add_filter( 'pre_delete_post', array( $this, 'lock_reset' ), 10, 3 );
	}

	/**
	 * Forget the settings a finished save marked, so no later write deletes them.
	 *
	 * Hooked to `rest_after_insert_gatherpress_override`.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The override.
	 *
	 * @return void
	 */
	public function forget_resets( WP_Post $post ): void {
		unset( $this->resets[ $post->ID ] );
	}

	/**
	 * Save only the RSVP settings and online link an occurrence sets differently from its event.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_override`, before the REST API saves
	 * the meta sent. The editor sends only the values the organizer changed.
	 * One set to the event's own value is marked, so its write deletes the
	 * occurrence's stored value instead, under the RSVP lock, and the occurrence then
	 * follows the event for it. Nothing is deleted before the save writes, so
	 * a save that fails leaves the occurrence's settings as they were. A stored value
	 * already equal to the sent one, which the REST API doesn't write again,
	 * is deleted here, which leaves the occurrence's settings in effect unchanged.
	 * A save an earlier filter refused changes nothing.
	 *
	 * @since TBD
	 *
	 * @param stdClass|WP_Error $prepared_post The override as the request would save it, or an earlier filter's error.
	 * @param WP_REST_Request   $request       The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The override to save, or the error, unchanged.
	 */
	public function keep_meta_changes( stdClass|WP_Error $prepared_post, WP_REST_Request $request ): stdClass|WP_Error {
		$post_id = is_wp_error( $prepared_post ) ? 0 : (int) ( $prepared_post->ID ?? 0 );
		$series  = $post_id ? Editor::series_of( get_post( $post_id ) ) : null;
		$meta    = $request['meta'];

		if ( ! $series || ! is_array( $meta ) ) {
			return $prepared_post;
		}

		foreach ( array_keys( Meta::get_instance()->get_event_only_meta() ) as $meta_key ) {
			$sent  = $meta[ $meta_key ] ?? null;
			$typed = is_scalar( $sent ) ? (string) self::typed( $meta_key, $sent ) : null;

			if ( null === $typed || (string) self::series_meta( $series, $meta_key ) !== $typed ) {
				continue;
			}

			if ( ! $this->has_only( $post_id, $meta_key, $typed ) ) {
				$this->resets[ $post_id ][ $meta_key ] = true;
				continue;
			}

			// Checked again once locked, as another save may have written the occurrence's value meanwhile.
			( new Lock( $series->ID ) )->run(
				fn(): bool => $this->has_only( $post_id, $meta_key, $typed )
					&& $this->reset_meta( $post_id, $meta_key ),
				static fn(): bool => false
			);
		}

		return $prepared_post;
	}

	/**
	 * Add an occurrence's RSVP setting or online link while holding its event's RSVP lock.
	 *
	 * Hooked to `add_post_metadata`. See `locked_meta_write()`.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check     Null to let the write go ahead, or its result.
	 * @param int    $object_id The post ID.
	 * @param string $meta_key  The meta key.
	 * @param mixed  $value     The value, unslashed.
	 * @param bool   $unique    Whether the key may have only one value.
	 *
	 * @return mixed The meta ID or false for a date's setting, or `$check`.
	 */
	public function lock_meta_add( mixed $check, int $object_id, string $meta_key, mixed $value, bool $unique ): mixed {
		return $this->locked_meta_write(
			$check,
			$object_id,
			$meta_key,
			static fn(): int|false => add_metadata( 'post', $object_id, $meta_key, wp_slash( $value ), $unique )
		);
	}

	/**
	 * Update an occurrence's RSVP setting or online link while holding its event's RSVP lock.
	 *
	 * Hooked to `update_post_metadata`. See `locked_meta_write()`.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check      Null to let the write go ahead, or its result.
	 * @param int    $object_id  The post ID.
	 * @param string $meta_key   The meta key.
	 * @param mixed  $value      The value, unslashed.
	 * @param mixed  $prev_value Optional. The value to update only rows of.
	 *
	 * @return mixed The meta ID, true or false for a date's setting, or `$check`.
	 */
	public function lock_meta_update(
		mixed $check,
		int $object_id,
		string $meta_key,
		mixed $value,
		mixed $prev_value = ''
	): mixed {
		return $this->locked_meta_write(
			$check,
			$object_id,
			$meta_key,
			static fn(): int|bool => update_metadata( 'post', $object_id, $meta_key, wp_slash( $value ), $prev_value )
		);
	}

	/**
	 * Delete an occurrence's RSVP setting or online link while holding its event's RSVP lock.
	 *
	 * Hooked to `delete_post_metadata`, such as for a REST save that sends `null`. See `locked_meta_write()`.
	 *
	 * @since TBD
	 *
	 * @param mixed  $check      Null to let the delete go ahead, or its result.
	 * @param int    $object_id  The post ID.
	 * @param string $meta_key   The meta key.
	 * @param mixed  $value      Optional. The value to delete only rows of, unslashed.
	 * @param bool   $delete_all Whether to delete the key from every post.
	 *
	 * @return mixed True or false for a date's setting, or `$check`.
	 */
	public function lock_meta_delete(
		mixed $check,
		int $object_id,
		string $meta_key,
		mixed $value = '',
		bool $delete_all = false
	): mixed {
		return $this->locked_meta_write(
			$check,
			$object_id,
			$meta_key,
			static fn(): bool => delete_metadata( 'post', $object_id, $meta_key, wp_slash( $value ), $delete_all )
		);
	}

	/**
	 * Delete an occurrence before its reset, while holding its event's RSVP lock, then fill the spots it freed.
	 *
	 * Hooked to `pre_delete_post`. Filling the waiting list reads the capacity
	 * under the same lock, so a reset can't change the capacity while spots
	 * are filled, and the spots the event's capacity frees are filled at once.
	 * While another request holds the lock past its timeout, the occurrence isn't
	 * deleted, and the REST API reports the error.
	 *
	 * @since TBD
	 *
	 * @param mixed   $check        Null to let the delete go ahead, or its result.
	 * @param WP_Post $post         The post to delete.
	 * @param bool    $force_delete Whether to skip the trash.
	 *
	 * @return mixed The deleted post or false for a date, or `$check`.
	 */
	public function lock_reset( mixed $check, WP_Post $post, bool $force_delete ): mixed {
		$series = null === $check && ! $this->resetting ? Editor::series_of( $post ) : null;

		if ( ! $series ) {
			return $check;
		}

		$reset = function () use ( $post, $force_delete, $series ): mixed {
			$this->resetting = true;

			try {
				$deleted = wp_delete_post( $post->ID, $force_delete );
			} finally {
				$this->resetting = false;
			}

			if ( $deleted ) {
				Waiting_List::get_instance()->process( $series->ID, strtoupper( $post->post_name ) );
			}

			return $deleted;
		};

		return ( new Lock( $series->ID ) )->run( $reset, static fn(): bool => false );
	}

	/**
	 * An event's value for one of the meta keys an occurrence can set, as the REST API sends it.
	 *
	 * Typed as `Meta::get_event_only_meta()` defines the key, so it compares
	 * with what the editor sends back.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $series   The event.
	 * @param string  $meta_key The meta key.
	 *
	 * @return mixed The event's value, or what it means when the event doesn't set it.
	 */
	public static function series_meta( WP_Post $series, string $meta_key ): mixed {
		// Unset, RSVP follows the RSVP mode, as Rsvp::is_enabled() reads it, not the key's registered default.
		if ( 'gatherpress_enable_rsvp' === $meta_key && ! metadata_exists( 'post', $series->ID, $meta_key ) ) {
			return 'per_event_disabled' === Core_Settings::get_instance()->get( 'rsvp_mode' ) ? 0 : 1;
		}

		return self::typed( $meta_key, get_post_meta( $series->ID, $meta_key, true ) );
	}

	/**
	 * A meta value as its registered type, so a stored and a sent value compare alike.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 * @param mixed  $value    The value.
	 *
	 * @return mixed The value, as an integer, boolean or string.
	 */
	public static function typed( string $meta_key, mixed $value ): mixed {
		$type = Meta::get_instance()->get_event_only_meta()[ $meta_key ]['type'] ?? 'string';

		return match ( $type ) {
			'integer' => (int) $value,
			'boolean' => (bool) $value,
			default   => is_scalar( $value ) ? (string) $value : '',
		};
	}

	/**
	 * Write or delete an occurrence's RSVP setting or online link while holding its event's RSVP lock.
	 *
	 * Filling the waiting list reads the capacity under the same lock, so a
	 * capacity saved meanwhile can't change the free spots while they are
	 * filled, and a capacity saved fills the spots it frees at once. A write
	 * `keep_meta_changes()` marked deletes the occurrence's value instead, and
	 * fails unless no value is left. When another request holds the lock past
	 * its timeout, the write fails, as an RSVP does, and the REST API reports
	 * the error, so the organizer can save again.
	 *
	 * @since TBD
	 *
	 * @param mixed    $check     Null to let the write go ahead, or its result.
	 * @param int      $object_id The post ID.
	 * @param string   $meta_key  The meta key.
	 * @param callable $operation The write, as it was asked for.
	 *
	 * @return mixed The write's result for a date's setting, or `$check`.
	 */
	private function locked_meta_write( mixed $check, int $object_id, string $meta_key, callable $operation ): mixed {
		$is_setting = isset( Meta::get_instance()->get_event_only_meta()[ $meta_key ] );
		$is_wrapped = null === $check && $is_setting && ! $this->writing_meta;
		$series     = $is_wrapped ? Editor::series_of( get_post( $object_id ) ) : null;

		if ( ! $series ) {
			return $check;
		}

		$write = function () use ( $object_id, $meta_key, $operation, $series ): mixed {
			$this->writing_meta = true;

			try {
				$result = empty( $this->resets[ $object_id ][ $meta_key ] )
					? $operation()
					: $this->reset_meta( $object_id, $meta_key );
			} finally {
				$this->writing_meta = false;
			}

			unset( $this->resets[ $object_id ][ $meta_key ] );

			if ( $result && 'gatherpress_capacity' === $meta_key ) {
				$post = get_post( $object_id );

				Waiting_List::get_instance()->process(
					$series->ID,
					strtoupper( (string) ( $post->post_name ?? '' ) )
				);
			}

			return $result;
		};

		return ( new Lock( $series->ID ) )->run( $write, static fn(): bool => false );
	}

	/**
	 * Whether an occurrence's own value of a setting, as stored now, is the given one alone.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The override's post ID.
	 * @param string $meta_key The meta key.
	 * @param string $value    The value, as a string.
	 *
	 * @return bool Whether it is the only value stored.
	 *
	 * @phpstan-impure
	 */
	private function has_only( int $post_id, string $meta_key, string $value ): bool {
		wp_cache_delete( $post_id, 'post_meta' );

		return array( $value ) === array_map( 'strval', get_post_meta( $post_id, $meta_key, false ) );
	}

	/**
	 * Delete an occurrence's own value of a setting, so it follows its event's.
	 *
	 * Runs under the event's RSVP lock, which every write of the setting
	 * takes, so the key-wide delete removes only the value just read.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The override's post ID.
	 * @param string $meta_key The meta key.
	 *
	 * @return bool Whether the occurrence has no value of its own left.
	 */
	private function reset_meta( int $post_id, string $meta_key ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		delete_post_meta( $post_id, $meta_key );

		return ! metadata_exists( 'post', $post_id, $meta_key );
	}
}
