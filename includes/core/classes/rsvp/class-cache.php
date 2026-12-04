<?php
/**
 * Manages RSVP caches.
 *
 * This class is responsible for caching RSVP information.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class of RSVP caches.
 *
 * This class is responsible for caching RSVP information.
 *
 * @since 0.35.0
 */
final class Cache {

	/**
	 * Cache key format for RSVPs.
	 *
	 * @since 0.35.0
	 *
	 * @var string $CACHE_KEY
	 */
	const CACHE_KEY = 'gatherpress_rsvp_%d';

	/**
	 * Lifetime of an RSVP cache entry, in seconds.
	 *
	 * @since 0.35.0
	 *
	 * @var int
	 */
	const CACHE_EXPIRATION = 15 * MINUTE_IN_SECONDS;

	/**
	 * Get the RSVP cache for an event by the event's WordPress post ID.
	 *
	 * Backed by a transient so the cache persists across requests on any
	 * site, and is transparently served from a persistent object cache
	 * (Redis / Memcached) when one is enabled.
	 *
	 * One transient holds an event's entries by date, so deleting it clears
	 * every date of a repeating event at once.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the date of a repeating event.
	 *
	 * @param int    $post_id       The WordPress post ID of the event.
	 * @param string $recurrence_id The date's recurrence ID, or empty for an event not kept per date.
	 *
	 * @return array<string, mixed>|null The cached RSVP data, or null when no valid cache exists.
	 */
	public static function get( int $post_id, string $recurrence_id = '' ): ?array {
		$value = self::entries( $post_id )[ $recurrence_id ] ?? null;

		return ( empty( $value ) || ! is_array( $value ) ) ? null : $value;
	}

	/**
	 * Set a GatherPress RSVP cache.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the date of a repeating event.
	 *
	 * @param int    $post_id       The WordPress post ID of the event.
	 * @param mixed  $value         The cache value to set.
	 * @param string $recurrence_id The date's recurrence ID, or empty for an event not kept per date.
	 *
	 * @return void
	 */
	public static function set( int $post_id, $value, string $recurrence_id = '' ): void {
		$entries                   = self::entries( $post_id );
		$entries[ $recurrence_id ] = $value;

		set_transient( self::cache_key( $post_id ), $entries, self::CACHE_EXPIRATION );
	}

	/**
	 * Delete an RSVP cache for an event.
	 *
	 * @since 0.35.0
	 *
	 * @param int $post_id The WordPress post ID of the event.
	 *
	 * @return void
	 */
	public static function delete( int $post_id ): void {
		delete_transient( self::cache_key( $post_id ) );
	}

	/**
	 * An event's cached entries, by date.
	 *
	 * A value stored before entries were kept by date reads as none.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The WordPress post ID of the event.
	 *
	 * @return array<string, mixed> The entries.
	 */
	private static function entries( int $post_id ): array {
		$entries = get_transient( self::cache_key( $post_id ) );

		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Get the cache key.
	 *
	 * @since 0.35.0
	 *
	 * @param mixed $post_id The WordPress post ID of the event.
	 *
	 * @return string The cache key for the given post ID.
	 */
	private static function cache_key( $post_id ): string {
		return sprintf( self::CACHE_KEY, $post_id );
	}
}
