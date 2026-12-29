<?php
/**
 * Lists the events whose rows in the occurrence index have to be written again.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Index_Retries.
 *
 * An event is listed when a write of its rows fails, so that one event is
 * retried rather than the whole index built again. `Index` decides when an
 * event is listed and retried. This is the list itself.
 *
 * @since TBD
 */
final class Index_Retries {

	/**
	 * Option holding the listed events, by post ID.
	 *
	 * Each has `retries`, how many have failed, and `threw`, whether its last
	 * failure was an error thrown rather than a query that failed.
	 *
	 * @since TBD
	 * @var string
	 */
	const OPTION = 'gatherpress_occurrence_index_retries';

	/**
	 * Cron action that retries the listed events.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACTION = 'gatherpress_event_occurrence_index_retry';

	/**
	 * How many retries of an event can fail before the whole index is built again.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT = 5;

	/**
	 * Seconds between retries, until an event reaches the limit.
	 *
	 * @since TBD
	 * @var int
	 */
	const DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * The listed events, the one retried longest ago first.
	 *
	 * Read from the database, since other requests list events too.
	 *
	 * @since TBD
	 *
	 * @return array<int, array{retries: int, threw: bool}> The events, by post ID.
	 */
	public static function all(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Another request may have changed it since this one cached its options.
		$stored = $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION )
		);
		$events = maybe_unserialize( (string) $stored );

		return is_array( $events ) ? $events : array();
	}

	/**
	 * List an event whose write failed.
	 *
	 * Its failed retries are kept if it is listed already, unless they failed
	 * the other way: errors thrown don't count toward the limit for queries.
	 *
	 * @since TBD
	 *
	 * @param int  $post_id The event's post ID.
	 * @param bool $threw   Whether an error was thrown, rather than a query failing.
	 *
	 * @return bool True if it is listed.
	 */
	public static function add( int $post_id, bool $threw ): bool {
		$events = self::all();

		if ( ( $events[ $post_id ]['threw'] ?? null ) === $threw ) {
			return true;
		}

		$events[ $post_id ] = array(
			'retries' => 0,
			'threw'   => $threw,
		);

		return self::save( $events );
	}

	/**
	 * Count a retry that failed, and schedule the next while the event is within the limit.
	 *
	 * An event whose retries throw stays listed past the limit, for the daily
	 * run to retry: that is a plugin's error, and building the index again
	 * would only meet it again.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True if it will be retried or isn't listed, false if the whole index has to be built again.
	 */
	public static function count_failure( int $post_id ): bool {
		$events = self::all();
		$event  = $events[ $post_id ] ?? null;

		if ( null === $event ) {
			return true;
		}

		++$event['retries'];

		// Moved to the end, so events that keep failing don't hold up the others.
		unset( $events[ $post_id ] );
		$events[ $post_id ] = $event;

		$within = $event['retries'] < self::LIMIT;

		if ( ! self::save( $events ) || ( ! $within && ! $event['threw'] ) ) {
			return false;
		}

		if ( $within && ! wp_next_scheduled( self::ACTION ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::ACTION );
		}

		return true;
	}

	/**
	 * Take an event off the list.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	public static function remove( int $post_id ): void {
		$events = self::all();

		unset( $events[ $post_id ] );
		self::save( $events );
	}

	/**
	 * Empty the list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Save the list.
	 *
	 * @since TBD
	 *
	 * @param array<int, array{retries: int, threw: bool}> $events The events, by post ID.
	 *
	 * @return bool True if saved.
	 */
	private static function save( array $events ): bool {
		// An update is compared with the cached copy, which another request may have changed since.
		wp_cache_delete( self::OPTION, 'options' );

		return $events ? update_option( self::OPTION, $events, false ) : delete_option( self::OPTION );
	}
}
