<?php
/**
 * Keeps a date's RSVP settings and online link in step with its RSVPs.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Class Date_Settings.
 *
 * Saves a date's RSVP settings and online link, and resets a date, while
 * holding its event's RSVP lock, so they can't change the capacity while
 * its waiting list is filled, and fills the spots a change, or publishing a
 * date's draft, frees.
 *
 * @since TBD
 */
final class Date_Settings {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The scheduled action that fills a date's freed spots from its waiting list, when a save couldn't.
	 *
	 * @since TBD
	 * @var string
	 */
	const FILL_ACTION = 'gatherpress_fill_date_waiting_list';

	/**
	 * Whether a date's setting is being written under the RSVP lock, so the write isn't wrapped again.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $writing_meta = false;

	/**
	 * Whether a date is being reset under the RSVP lock, so the delete isn't wrapped again.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $resetting = false;

	/**
	 * The settings each date's REST save sets back to its event's, by post ID and meta key.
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
	 * Register the saves of a date's settings, its reset and the retried fill.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$post_type = Date_Overrides::POST_TYPE;

		add_filter( "rest_pre_insert_{$post_type}", array( $this, 'keep_meta_changes' ), 10, 2 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'forget_resets' ) );
		add_filter( 'add_post_metadata', array( $this, 'lock_meta_add' ), 10, 5 );
		add_filter( 'update_post_metadata', array( $this, 'lock_meta_update' ), 10, 5 );
		add_filter( 'delete_post_metadata', array( $this, 'lock_meta_delete' ), 10, 5 );
		add_filter( 'pre_delete_post', array( $this, 'lock_reset' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'fill_on_publish' ), 10, 4 );
		add_action( self::FILL_ACTION, array( $this, 'fill_freed_spots' ), 10, 2 );
	}

	/**
	 * Fill a date's free spots from its waiting list once its override is published.
	 *
	 * Hooked to `wp_after_insert_post`, which a REST save fires after it
	 * writes the meta, so the fill reads the capacity the save leaves. A
	 * draft's capacity isn't shown, so the write that saved it filled
	 * nothing, and the editor's Publish sends no capacity it left unchanged.
	 * Only an existing override that changes to the published status,
	 * `inherit`, fills. A new override, or one moved with its date by
	 * `Date_Overrides::carry()`, changes no capacity the date shows, and
	 * switching to a draft moves no one down.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int          $post_id     The post ID.
	 * @param WP_Post      $post        The post, as saved.
	 * @param bool         $update      Whether an existing post was updated.
	 * @param WP_Post|null $post_before The post before the save, or null for a new one.
	 *
	 * @return void
	 */
	public function fill_on_publish( int $post_id, WP_Post $post, bool $update, ?WP_Post $post_before ): void {
		$is_published = $post_before
			&& Date_Overrides::STATUS !== $post_before->post_status
			&& Date_Overrides::STATUS === $post->post_status;
		$series       = $is_published ? Date_Editor::series_of( $post ) : null;

		if ( ! $series ) {
			return;
		}

		// The slug is the recurrence ID in lowercase.
		$this->fill_freed_spots( $series->ID, strtoupper( $post->post_name ) );
	}

	/**
	 * Forget the settings a finished save marked, so no later write deletes them.
	 *
	 * Hooked to `rest_after_insert_gatherpress_date`.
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
	 * Save only the RSVP settings and online link a date sets differently from its event.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_date`, before the REST API saves
	 * the meta sent. The editor sends only the values the organizer changed.
	 * One set to the event's own value is marked, so its write deletes the
	 * date's stored value instead, under the RSVP lock, and the date then
	 * follows the event for it. Nothing is deleted before the save writes, so
	 * a save that fails leaves the date's settings as they were. A stored value
	 * already equal to the sent one, which the REST API doesn't write again,
	 * is deleted here, which leaves the date's settings in effect unchanged.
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
		$series  = $post_id ? Date_Editor::series_of( get_post( $post_id ) ) : null;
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

			// Checked again once locked, as another save may have written the date's value meanwhile.
			( new Lock( $series->ID ) )->run(
				fn(): bool => $this->has_only( $post_id, $meta_key, $typed )
					&& $this->reset_meta( $post_id, $meta_key ),
				static fn(): bool => false
			);
		}

		return $prepared_post;
	}

	/**
	 * Add a date's RSVP setting or online link while holding its event's RSVP lock.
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
	 * Update a date's RSVP setting or online link while holding its event's RSVP lock.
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
	 * Delete a date's RSVP setting or online link while holding its event's RSVP lock.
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
	 * Delete a date before its reset, while holding its event's RSVP lock, then fill the spots it freed.
	 *
	 * Hooked to `pre_delete_post`. Filling the waiting list reads the capacity
	 * under the same lock, so a reset can't change the capacity while spots
	 * are filled, and the spots the event's capacity frees are filled at once.
	 * While another request holds the lock past its timeout, the date isn't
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
		$series = null === $check && ! $this->resetting ? Date_Editor::series_of( $post ) : null;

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
				$this->fill_freed_spots( $series->ID, strtoupper( $post->post_name ) );
			}

			return $deleted;
		};

		return ( new Lock( $series->ID ) )->run( $reset, static fn(): bool => false );
	}

	/**
	 * Fill a date's free spots from its waiting list, as an event's save does for its dates.
	 *
	 * A date that has ended, or that the schedule no longer has, keeps its
	 * waiting list. When another request holds the event's RSVP lock, the
	 * fill is scheduled to run again a minute later, through `FILL_ACTION`.
	 *
	 * @since TBD
	 *
	 * @param int    $series_id     The event's post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 *
	 * @return void
	 */
	public function fill_freed_spots( int $series_id, string $recurrence_id ): void {
		if ( ! post_type_supports( (string) get_post_type( $series_id ), Rsvp::SUPPORT ) ) {
			return;
		}

		$date = ( new Event( $series_id ) )->occurrences()->find( $recurrence_id );

		if ( ! $date || $date->end <= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) {
			return;
		}

		( new Rsvp( $series_id, $recurrence_id ) )->check_waiting_list(
			static fn(): bool => (bool) wp_schedule_single_event(
				time() + MINUTE_IN_SECONDS,
				self::FILL_ACTION,
				array( $series_id, $recurrence_id )
			)
		);
	}

	/**
	 * An event's value for one of the meta keys a date can set, as the REST API sends it.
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
			return 'per_event_disabled' === Settings::get_instance()->get( 'rsvp_mode' ) ? 0 : 1;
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
	 * Write or delete a date's RSVP setting or online link while holding its event's RSVP lock.
	 *
	 * Filling the waiting list reads the capacity under the same lock, so a
	 * capacity saved meanwhile can't change the free spots while they are
	 * filled, and a capacity saved fills the spots it frees at once. A write
	 * `keep_meta_changes()` marked deletes the date's value instead, and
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
		$series     = $is_wrapped ? Date_Editor::series_of( get_post( $object_id ) ) : null;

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

				$this->fill_freed_spots( $series->ID, strtoupper( (string) ( $post->post_name ?? '' ) ) );
			}

			return $result;
		};

		return ( new Lock( $series->ID ) )->run( $write, static fn(): bool => false );
	}

	/**
	 * Whether a date's own value of a setting, as stored now, is the given one alone.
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
	 * Delete a date's own value of a setting, so it follows its event's.
	 *
	 * Runs under the event's RSVP lock, which every write of the setting
	 * takes, so the key-wide delete removes only the value just read.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The override's post ID.
	 * @param string $meta_key The meta key.
	 *
	 * @return bool Whether the date has no value of its own left.
	 */
	private function reset_meta( int $post_id, string $meta_key ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		delete_post_meta( $post_id, $meta_key );

		return ! metadata_exists( 'post', $post_id, $meta_key );
	}
}
