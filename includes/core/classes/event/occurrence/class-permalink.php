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

use GatherPress\Core\Event;

/**
 * Class Permalink.
 *
 * An occurrence's URL key is the date it has, so the URL of one that moved
 * shows its new date. Its recurrence ID, which its RSVPs, comments and changes
 * are kept by, stays the date its schedule gives it. The two differ only for an
 * occurrence that moved on its own.
 *
 * A date's URL key belongs to the first occurrence that had it, as long as the
 * schedule has that one. So a link with it doesn't lead to another occurrence,
 * even once the first one moved on. One that moves to a date whose URL key
 * is another's keeps its recurrence ID in its URL.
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
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event, which has to have a post for its URL keys to be found.
	 */
	public function __construct( private readonly Event $event ) {}

	/**
	 * An occurrence's URL key.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The URL key: the date the occurrence moved to, if that is its own, or its recurrence ID.
	 */
	public function key( string $recurrence_id ): string {
		$id       = strtolower( $recurrence_id );
		$override = Overrides::get_instance()->find( $this->post_id(), $recurrence_id );

		// Read for every row of a list, so one that didn't move costs no more than this.
		if ( ! $override || ! ( new Move( $override ) )->own() ) {
			return $recurrence_id;
		}

		$occurrences = $this->event->occurrences();
		$moved       = $occurrences->moved()[ $id ] ?? null;
		$key         = $moved ? $this->key_for( $moved ) : $recurrence_id;
		$owner       = $this->remembered()[ $key ] ?? null;

		// As `find()` reads it, so a page never redirects to a key that leads elsewhere.
		return $owner === $recurrence_id && ! $occurrences->find( $key ) ? $key : $recurrence_id;
	}

	/**
	 * An occurrence's URL: the event's link with the occurrence's URL key.
	 *
	 * @since TBD
	 *
	 * @param string     $permalink  The event's link.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The URL.
	 */
	public function url( string $permalink, Occurrence $occurrence ): string {
		return Pages::url( $permalink, $this->key( $occurrence->recurrence_id ) );
	}

	/**
	 * The occurrence a URL key names: by its recurrence ID, the date it moved to, or one it had moved to before.
	 *
	 * @since TBD
	 *
	 * @param string $key The URL key.
	 *
	 * @return Occurrence|null The occurrence, or null if the key names none the event has.
	 */
	public function find( string $key ): ?Occurrence {
		$occurrences = $this->event->occurrences();
		$owner       = $this->remembered()[ $key ] ?? null;

		return $occurrences->find( $key ) ?? ( null === $owner ? null : $occurrences->find( $owner ) );
	}

	/**
	 * The recurrence ID of the occurrence a URL key names.
	 *
	 * @since TBD
	 *
	 * @param string $key The URL key.
	 *
	 * @return string The recurrence ID, or the key itself when it names none the event has.
	 */
	public function id( string $key ): string {
		return '' === $key ? '' : $this->find( $key )->recurrence_id ?? $key;
	}

	/**
	 * Give an occurrence the URL key of the date it moved to, so links with it lead to the occurrence from now on.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, at its new date.
	 *
	 * @return void
	 */
	public function remember( Occurrence $occurrence ): void {
		$post_id = $this->post_id();
		$key     = $this->key_for( $occurrence );

		// Another request can have kept one since this one read them.
		wp_cache_delete( $post_id, 'post_meta' );

		// Not a key that leads to an occurrence already, by its recurrence ID or as the first to move there.
		if ( ! $this->find( $key ) ) {
			$keys         = $this->remembered();
			$keys[ $key ] = $occurrence->recurrence_id;

			update_post_meta( $post_id, self::META_KEY, $keys );
		}
	}

	/**
	 * Keep each URL key with its occurrence after a schedule change gave occurrences new recurrence IDs.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $map Each carried occurrence's old recurrence ID to its new one.
	 *
	 * @return void
	 */
	public function carry( array $map ): void {
		$keys    = $this->remembered();
		$carried = array_map( static fn( string $id ): string => $map[ $id ] ?? $id, $keys );

		if ( $carried !== $keys ) {
			update_post_meta( $this->post_id(), self::META_KEY, $carried );
		}

		// A change of timezone, or to all day, gives a moved occurrence another URL key.
		foreach ( $this->event->occurrences()->moved() as $occurrence ) {
			$this->remember( $occurrence );
		}
	}

	/**
	 * The event's post ID.
	 *
	 * @since TBD
	 *
	 * @return int The ID, or 0 without an event.
	 */
	private function post_id(): int {
		return $this->event->post->ID ?? 0;
	}

	/**
	 * The dates the event's occurrences moved to, now or before.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, string> Each occurrence's recurrence ID, by the URL key of the date it moved to.
	 */
	private function remembered(): array {
		$url_keys = get_post_meta( $this->post_id(), self::META_KEY, true );

		// Meta can be written by an import.
		return is_array( $url_keys ) ? array_filter( $url_keys, 'is_string' ) : array();
	}

	/**
	 * The URL key of the date an occurrence has.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The URL key, `Ymd` for an all-day occurrence or `Ymd\THis`.
	 */
	private function key_for( Occurrence $occurrence ): string {
		return Occurrences::recurrence_id( $occurrence->start, $occurrence->is_all_day );
	}
}
