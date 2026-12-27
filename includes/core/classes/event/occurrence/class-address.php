<?php
/**
 * The address of one occurrence of a repeating event.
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
 * Class Address.
 *
 * The key in an occurrence's URL is the date it has, so the URL of one that
 * moved shows its new date. Its recurrence ID, which its RSVPs, comments and
 * changes are kept by, stays the date its schedule gives it. The two differ only
 * for an occurrence that moved on its own.
 *
 * One that moved to another occurrence's date and time keeps its recurrence ID as its
 * address, since that date's URL is the other one's. The addresses an occurrence
 * had are kept, so links to them still lead to it.
 *
 * @since TBD
 */
final class Address {

	/**
	 * The post meta holding the dates an event's occurrences moved to, each with the occurrence's recurrence ID.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const META_KEY = 'gatherpress_occurrence_addresses';

	/**
	 * The key in an occurrence's URL.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The key: the date the occurrence moved to, or its recurrence ID.
	 */
	public static function of( int $post_id, string $recurrence_id ): string {
		$id    = strtolower( $recurrence_id );
		$moves = Move::of_occurrences( $post_id );

		// Read for every row of a list, so one that didn't move costs no more than this.
		if ( ! isset( $moves[ $id ] ) ) {
			return $recurrence_id;
		}

		$is_all_day  = Current::is_all_day_key( $recurrence_id );
		$keys        = array_map( static fn( array $dates ): string => self::key( $dates, $is_all_day ), $moves );
		$key         = $keys[ $id ];
		$occurrences = ( new Event( $post_id ) )->occurrences();
		// Moves of occurrences the schedule no longer has are kept, but have no URL.
		$sharing = array_filter(
			array_keys( $keys, $key, true ),
			static fn( int|string $other ): bool => null !== $occurrences->scheduled( strtoupper( (string) $other ) )
		);

		return 1 === count( $sharing ) && ! $occurrences->scheduled( $key ) ? $key : $recurrence_id;
	}

	/**
	 * An occurrence's URL: the event's link with the occurrence's address.
	 *
	 * @since TBD
	 *
	 * @param string     $permalink  The event's link.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The URL.
	 */
	public static function url( string $permalink, Occurrence $occurrence ): string {
		return Pages::url( $permalink, self::of( $occurrence->series_post_id, $occurrence->recurrence_id ) );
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
		$found       = $occurrences->find( $key );

		if ( $found ) {
			return $found;
		}

		$post_id = (int) ( $event->post->ID ?? 0 );

		$there = array_filter(
			$occurrences->moved(),
			static fn( Occurrence $moved ): bool =>
				Occurrences::recurrence_id( $moved->start, $moved->is_all_day ) === $key
		);

		// Two that moved to one date and time each keep their own address, as in `of()`.
		if ( 1 === count( $there ) ) {
			return reset( $there );
		}

		$id = self::remembered( $post_id )[ $key ] ?? $key;

		// A schedule change since can have given the occurrence a new recurrence ID.
		return $occurrences->find( $id )
			?? $occurrences->find( Aliases::get_instance()->follow( $post_id, $id ) ?? $id );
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
	 * Keep the date an occurrence moved to, so links with it still lead to the occurrence if it moves again.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, at its new date.
	 *
	 * @return void
	 */
	public static function remember( Occurrence $occurrence ): void {
		$post_id   = $occurrence->series_post_id;
		$key       = Occurrences::recurrence_id( $occurrence->start, $occurrence->is_all_day );
		$addresses = self::remembered( $post_id );

		// Another occurrence's own date never led to this one.
		if ( ! ( new Event( $post_id ) )->occurrences()->scheduled( $key ) ) {
			$addresses[ $key ] = $occurrence->recurrence_id;

			update_post_meta( $post_id, self::META_KEY, $addresses );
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
		$addresses = get_post_meta( $post_id, self::META_KEY, true );

		// Meta can be written by an import.
		return is_array( $addresses ) ? array_filter( $addresses, 'is_string' ) : array();
	}

	/**
	 * The key of the date an occurrence moved to.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $dates      The local `start` and `end`, as `Move::own()` gives them.
	 * @param bool                  $is_all_day Whether the occurrence is all day.
	 * @phpstan-param array{start: string, end: string} $dates
	 *
	 * @return string The key, `Ymd` for an all-day occurrence or `Ymd\THis`.
	 */
	private static function key( array $dates, bool $is_all_day ): string {
		return Occurrences::recurrence_id(
			new DateTimeImmutable( $dates['start'], new DateTimeZone( 'UTC' ) ),
			$is_all_day
		);
	}
}
