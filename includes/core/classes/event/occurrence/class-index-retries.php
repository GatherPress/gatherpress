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
	 * Start of the name of a listed event's option, which its post ID completes.
	 *
	 * An option per event, so requests that list different events at once
	 * don't overwrite each other. Each has `retries`, how many by cron have failed, and `threw`, whether its last
	 * failure was an error thrown rather than a query that failed.
	 *
	 * @since TBD
	 * @var string
	 */
	const OPTION_PREFIX = 'gatherpress_occurrence_index_retry_';

	/**
	 * Cron action that retries the listed events.
	 *
	 * @since TBD
	 * @var string
	 */
	const ACTION = 'gatherpress_event_occurrence_index_retry';

	/**
	 * How many retries of an event by cron can fail before the whole index is built again.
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
	 * The listed events, those with the fewest failed retries first, so events that keep failing don't hold up others.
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
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id',
				$wpdb->options,
				$wpdb->esc_like( self::OPTION_PREFIX ) . '%'
			)
		);
		$events = array();

		foreach ( $rows as $row ) {
			$events[ (int) substr( $row->option_name, strlen( self::OPTION_PREFIX ) ) ] = maybe_unserialize(
				$row->option_value
			);
		}

		uasort( $events, static fn( array $a, array $b ): int => $a['retries'] <=> $b['retries'] );

		return $events;
	}

	/**
	 * The listed events within the limit, which cron retries every `DELAY`. The daily run retries the others too.
	 *
	 * @since TBD
	 *
	 * @return array<int, array{retries: int, threw: bool}> The events, by post ID.
	 */
	public static function due(): array {
		return array_filter( self::all(), static fn( array $event ): bool => $event['retries'] < self::LIMIT );
	}

	/**
	 * List an event whose write failed, and schedule its retry.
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
		if ( ( self::all()[ $post_id ]['threw'] ?? null ) === $threw ) {
			return true;
		}

		$saved = self::save(
			$post_id,
			array(
				'retries' => 0,
				'threw'   => $threw,
			)
		);

		// Now rather than once the retry at the end of the request fails, which a request PHP stops never reaches.
		self::schedule();

		return $saved;
	}

	/**
	 * Schedule a retry while any listed event is within the limit.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( self::due() && ! wp_next_scheduled( self::ACTION ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::ACTION );
		}
	}

	/**
	 * Count a retry that failed.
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
		$event = self::all()[ $post_id ] ?? null;

		if ( null === $event ) {
			return true;
		}

		++$event['retries'];

		return self::save( $post_id, $event ) && ( $event['threw'] || $event['retries'] < self::LIMIT );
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
		delete_option( self::OPTION_PREFIX . $post_id );
	}

	/**
	 * Empty the list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public static function clear(): void {
		array_map( array( self::class, 'remove' ), array_keys( self::all() ) );
	}

	/**
	 * Save a listed event.
	 *
	 * @since TBD
	 *
	 * @param int                              $post_id The event's post ID.
	 * @param array{retries: int, threw: bool} $event   Its failed retries, and how it last failed.
	 *
	 * @return bool True if saved.
	 */
	private static function save( int $post_id, array $event ): bool {
		$option = self::OPTION_PREFIX . $post_id;

		// An update is compared with the cached copy, which another request may have changed since.
		wp_cache_delete( $option, 'options' );

		return update_option( $option, $event, false );
	}
}
