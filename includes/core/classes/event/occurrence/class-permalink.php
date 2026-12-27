<?php
/**
 * The URL of one occurrence of a repeating event.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;

/**
 * Class Permalink.
 *
 * The key in an occurrence's URL is the date it has, so the URL of one that
 * moved shows its new date. Its recurrence ID, which its RSVPs, comments and
 * changes are kept by, stays the date its schedule gives it. The two differ only
 * for an occurrence that moved on its own.
 *
 * A date's key belongs to the first occurrence that had it, as long as the
 * schedule has that one. So a link with it doesn't lead to another occurrence,
 * even once the first one moved on. One that moves to a date whose key is
 * another's keeps its recurrence ID in its URL.
 *
 * @since TBD
 */
final class Permalink {

	/**
	 * The post meta holding the dates an event's occurrences moved to, each with the occurrence's recurrence ID.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const META_KEY = 'gatherpress_occurrence_url_keys';

	/**
	 * The key in an occurrence's URL.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The key: the date the occurrence moved to, if that is its own, or its recurrence ID.
	 */
	public static function key( int $post_id, string $recurrence_id ): string {
		$id = strtolower( $recurrence_id );

		// Read for every row of a list, so one that didn't move costs no more than this.
		if ( ! isset( Move::of_occurrences( $post_id )[ $id ] ) ) {
			return $recurrence_id;
		}

		$occurrences = ( new Event( $post_id ) )->occurrences();
		$moved       = $occurrences->moved()[ $id ] ?? null;
		$key         = $moved ? self::key_for( $moved ) : $recurrence_id;
		$owner       = self::owner( $post_id, $key );

		// As `find()` reads it, so a page never redirects to a key that leads elsewhere.
		return $owner === $recurrence_id && ! $occurrences->find( $key ) ? $key : $recurrence_id;
	}

	/**
	 * An occurrence's URL: the event's link with the occurrence's key.
	 *
	 * @since TBD
	 *
	 * @param string     $permalink  The event's link.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The URL.
	 */
	public static function url( string $permalink, Occurrence $occurrence ): string {
		return Pages::url( $permalink, self::key( $occurrence->series_post_id, $occurrence->recurrence_id ) );
	}

	/**
	 * The occurrence a key names: by its recurrence ID, the date it moved to, or one it had moved to before.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The key from a URL.
	 *
	 * @return Occurrence|null The occurrence, or null if the key names none the event has.
	 */
	public static function find( Event $event, string $key ): ?Occurrence {
		$occurrences = $event->occurrences();
		$owner       = self::owner( (int) ( $event->post->ID ?? 0 ), $key );

		return $occurrences->find( $key ) ?? ( null === $owner ? null : $occurrences->find( $owner ) );
	}

	/**
	 * The recurrence ID of the occurrence that moved on its own to the date a key names, now or before.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The key from a URL.
	 *
	 * @return string|null The recurrence ID, which the event can have lost since, or null when none moved there.
	 */
	public static function owner( int $post_id, string $key ): ?string {
		return self::remembered( $post_id )[ $key ] ?? null;
	}

	/**
	 * The recurrence ID of the occurrence a key names.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The key from a URL.
	 *
	 * @return string The recurrence ID, or the key itself when it names none the event has.
	 */
	public static function id( int $post_id, string $key ): string {
		return '' === $key ? '' : self::find( new Event( $post_id ), $key )->recurrence_id ?? $key;
	}

	/**
	 * The local day a key names.
	 *
	 * @since TBD
	 *
	 * @param string $key A key, `Ymd` or `Ymd\THis`.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null for a malformed key or time.
	 */
	public static function day_of( string $key ): ?DateTimeImmutable {
		$utc    = new DateTimeZone( 'UTC' );
		$format = 8 === strlen( $key ) ? '!Ymd' : '!Ymd\THis';
		$moment = 1 === preg_match( '/^' . Pages::KEY_PATTERN . '$/', $key )
			? DateTimeImmutable::createFromFormat( $format, $key, $utc )
			: false;

		// A day or time that isn't one, such as T996099, rolls over, so it doesn't read back the same.
		if ( ! $moment || $moment->format( substr( $format, 1 ) ) !== $key ) {
			return null;
		}

		return $moment->setTime( 0, 0 );
	}

	/**
	 * Give an occurrence the key of the date it moved to, so links with it lead to the occurrence from now on.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, at its new date.
	 *
	 * @return void
	 */
	public static function remember( Occurrence $occurrence ): void {
		$post_id = $occurrence->series_post_id;
		$key     = self::key_for( $occurrence );

		// Another request can have kept one since this one read them.
		wp_cache_delete( $post_id, 'post_meta' );

		// Not a key that leads to an occurrence already, by its recurrence ID or as the first to move there.
		if ( ! self::find( new Event( $post_id ), $key ) ) {
			$keys         = self::remembered( $post_id );
			$keys[ $key ] = $occurrence->recurrence_id;

			update_post_meta( $post_id, self::META_KEY, $keys );
		}
	}

	/**
	 * Keep each key with its occurrence after a schedule change gave occurrences new recurrence IDs.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Each carried occurrence's old ID to its new one.
	 *
	 * @return void
	 */
	public static function carry( int $post_id, array $map ): void {
		$keys    = self::remembered( $post_id );
		$carried = array_map( static fn( string $id ): string => $map[ $id ] ?? $id, $keys );

		if ( $carried !== $keys ) {
			update_post_meta( $post_id, self::META_KEY, $carried );
		}

		// A change of timezone, or to all day, gives a moved occurrence another key.
		foreach ( ( new Event( $post_id ) )->occurrences()->moved() as $occurrence ) {
			self::remember( $occurrence );
		}
	}

	/**
	 * The dates an event's occurrences moved to, now or before.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int|string, string> Each occurrence's recurrence ID, by the key of the date it moved to.
	 */
	private static function remembered( int $post_id ): array {
		$url_keys = get_post_meta( $post_id, self::META_KEY, true );

		// Meta can be written by an import.
		return is_array( $url_keys ) ? array_filter( $url_keys, 'is_string' ) : array();
	}

	/**
	 * The key of the date an occurrence has.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The key, `Ymd` for an all-day occurrence or `Ymd\THis`.
	 */
	private static function key_for( Occurrence $occurrence ): string {
		return Occurrences::recurrence_id( $occurrence->start, $occurrence->is_all_day );
	}
}
