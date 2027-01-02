<?php
/**
 * The status of one occurrence of a repeating event.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Waiting_List;
use WP_Post;

/**
 * Class Status.
 *
 * An occurrence can have a status of its own, such as canceled, stored as a term on
 * its override, and it wins over its series' status. One without it follows its
 * series. `Event\Status` reads the result for the occurrence shown.
 *
 * @since TBD
 */
final class Status {

	/**
	 * The override meta that says its default status was chosen.
	 *
	 * Every override gets the taxonomy's default term, scheduled, when it's created, so
	 * the term alone can't tell an occurrence set to it from one that follows its series.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const DEFAULT_CHOSEN_META_KEY = '_gatherpress_default_status_chosen';

	/**
	 * The status an override sets for its occurrence, such as canceled.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return string The status slug, or an empty string when the occurrence follows its series.
	 */
	public static function own( ?WP_Post $override ): string {
		$terms     = $override ? get_the_terms( $override, Event::TAXONOMY_STATUS ) : false;
		$post_type = (string) get_post_type( $override->post_parent ?? 0 );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$is_chosen = Event_Status::default_slug() !== $term->slug
				|| get_post_meta( (int) $override?->ID, self::DEFAULT_CHOSEN_META_KEY, true );

			if ( $is_chosen && Event_Status::exists( $term->slug, $post_type ) ) {
				return $term->slug;
			}
		}

		return '';
	}

	/**
	 * The occurrences of a series with a published status of their own.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, string> Each occurrence's status slug, by its recurrence ID in lowercase.
	 */
	public static function of_occurrences( int $series_id ): array {
		$overrides = Overrides::get_instance()->published( $series_id );

		return array_filter( array_map( array( self::class, 'own' ), $overrides ) );
	}

	/**
	 * The statuses an event's occurrences show in place of its own.
	 *
	 * None for an event that stopped repeating, whose overrides are only kept.
	 * `of_occurrences()` still has theirs, which tell what an occurrence was
	 * before the schedule changed.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, string> Each occurrence's status slug, by its recurrence ID in lowercase.
	 */
	public static function shown_by_occurrences( int $post_id ): array {
		return Overrides::repeats( $post_id ) ? self::of_occurrences( $post_id ) : array();
	}

	/**
	 * The status of a series itself, whichever of its occurrences is being shown.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return string The status slug.
	 */
	public static function of_series( int $series_id ): string {
		$current  = Current::get_instance();
		$previous = $current->replace( $series_id, array() );

		try {
			return ( new Event_Status( $series_id ) )->get();
		} finally {
			$current->replace( $series_id, $previous );
		}
	}

	/**
	 * Set the status of an override's occurrence.
	 *
	 * The occurrence shows it once the override is published, and free spots then
	 * fill from its waiting list if it's no longer canceled.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 * @param string  $status   The status slug, or an empty string to follow the series.
	 *
	 * @return bool True if the status was stored, or false for one the event's post type doesn't have.
	 */
	public static function set( WP_Post $override, string $status ): bool {
		if (
			Overrides::POST_TYPE !== $override->post_type
			|| ( '' !== $status && ! Event_Status::exists( $status, (string) get_post_type( $override->post_parent ) ) )
		) {
			return false;
		}

		$default = Event_Status::default_slug();
		$slug    = '' === $status ? $default : $status;

		Event_Status::ensure_term( $slug );

		if ( $default === $status ) {
			update_post_meta( $override->ID, self::DEFAULT_CHOSEN_META_KEY, '1' );
		} else {
			delete_post_meta( $override->ID, self::DEFAULT_CHOSEN_META_KEY );
		}

		// Terms don't change when the override was modified, which a calendar entry's sequence is read from.
		$is_stored = ! is_wp_error( wp_set_object_terms( $override->ID, $slug, Event::TAXONOMY_STATUS ) )
			&& ! is_wp_error( wp_update_post( array( 'ID' => $override->ID ), true ) );

		if ( $is_stored && Overrides::STATUS === $override->post_status ) {
			// The slug is the recurrence ID in lowercase.
			Waiting_List::get_instance()->process( $override->post_parent, strtoupper( $override->post_name ) );
		}

		return $is_stored;
	}
}
