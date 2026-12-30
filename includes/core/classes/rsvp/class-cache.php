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
	 * Transient key format for an event's cache generation.
	 *
	 * @since 0.35.0
	 * @since TBD    Holds the event's generation, which each occurrence's entry names.
	 *
	 * @var string $CACHE_KEY
	 */
	const CACHE_KEY = 'gatherpress_rsvp_%d';

	/**
	 * Transient key format for one occurrence's entry: the event and the occurrence.
	 *
	 * The generation is in the entry rather than in its key, so a new entry
	 * replaces the last one. Nothing reads an entry whose key is no longer
	 * used, and an expired transient that nothing reads stays in the options
	 * table until WordPress's daily cleanup.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const ENTRY_KEY = 'gatherpress_rsvps_%d_%s';

	/**
	 * Lifetime of an RSVP cache entry, in seconds.
	 *
	 * @since 0.35.0
	 *
	 * @var int
	 */
	const CACHE_EXPIRATION = 15 * MINUTE_IN_SECONDS;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The WordPress post ID of the event.
	 */
	public function __construct( private readonly int $post_id ) {}

	/**
	 * Get the RSVP cache for the event.
	 *
	 * Backed by a transient so the cache persists across requests on any
	 * site, and is transparently served from a persistent object cache
	 * (Redis / Memcached) when one is enabled.
	 *
	 * Each occurrence of a repeating event has its own entry, which names the
	 * generation it was built in. Only an entry of the event's current
	 * generation counts, so `delete()` clears every occurrence at once by starting
	 * a new one.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the occurrence of a repeating event, and is called on the event's cache.
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID, or empty for an event not kept per occurrence.
	 *
	 * @return array<string, mixed>|null The cached RSVP data, or null when no valid cache exists.
	 */
	public function get( string $recurrence_id = '' ): ?array {
		$entry      = get_transient( $this->entry_key( $recurrence_id ) );
		$is_current = is_array( $entry ) && $this->generation() === ( $entry['generation'] ?? null );
		$value      = $is_current ? $entry['value'] ?? null : null;

		return ( empty( $value ) || ! is_array( $value ) ) ? null : $value;
	}

	/**
	 * Set a GatherPress RSVP cache.
	 *
	 * Pass the generation read before the value was built, so a value built
	 * from RSVPs that this request changed meanwhile isn't stored. The check is
	 * best-effort across requests: the generation is usually read from this
	 * request's memory, so a change made by another request can go unseen, and
	 * the older value can replace an entry built since. That costs a rebuild,
	 * not a stale list, because the entry names the old generation and `get()`
	 * doesn't return it.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the occurrence of a repeating event, and the generation the value was built in. Called on the
	 *               event's cache.
	 *
	 * @param mixed       $value         The cache value to set.
	 * @param string      $recurrence_id The occurrence's recurrence ID, or empty for an event not kept per occurrence.
	 * @param string|null $generation    The generation the value was built in, or null for the current one.
	 *
	 * @return void
	 */
	public function set( $value, string $recurrence_id = '', ?string $generation = null ): void {
		$current      = $this->generation();
		$generation ??= $current;

		if ( $generation !== $current ) {
			return;
		}

		set_transient(
			$this->entry_key( $recurrence_id ),
			array(
				'generation' => $generation,
				'value'      => $value,
			),
			self::CACHE_EXPIRATION
		);
	}

	/**
	 * Delete an RSVP cache for the event, every occurrence of it.
	 *
	 * @since 0.35.0
	 * @since TBD    Starts a new generation, so no occurrence's entry counts until it is built again. Called on the
	 *               event's cache.
	 *
	 * @return void
	 */
	public function delete(): void {
		delete_transient( $this->cache_key() );
	}

	/**
	 * The event's cache generation, started if it has none.
	 *
	 * @since TBD
	 *
	 * @return string The generation.
	 */
	public function generation(): string {
		$generation = get_transient( $this->cache_key() );

		// A value stored before entries were kept by occurrence isn't a generation.
		if ( ! is_string( $generation ) || '' === $generation ) {
			$generation = wp_generate_password( 12, false );

			set_transient( $this->cache_key(), $generation, self::CACHE_EXPIRATION );
		}

		return $generation;
	}

	/**
	 * Get the cache key.
	 *
	 * @since 0.35.0
	 *
	 * @return string The event's cache key.
	 */
	private function cache_key(): string {
		return sprintf( self::CACHE_KEY, $this->post_id );
	}

	/**
	 * One occurrence's entry key.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID, or empty.
	 *
	 * @return string The key.
	 */
	private function entry_key( string $recurrence_id ): string {
		return sprintf( self::ENTRY_KEY, $this->post_id, $recurrence_id );
	}
}
