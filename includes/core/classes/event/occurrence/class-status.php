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
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status as Event_Status;
use WP_Post;
use WP_Term;

/**
 * Class Status.
 *
 * An occurrence can have a status of its own, such as canceled, stored as a term on
 * its override. One without it follows its series, and every occurrence of a
 * canceled series is canceled. `Event\Status` reads the result for the occurrence shown.
 *
 * @since TBD
 */
final class Status {

	/**
	 * The status an override sets for its occurrence, such as canceled.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return string The status slug, or an empty string when the occurrence follows its series: it sets none, or
	 *                the default one, which every override gets when it's created.
	 */
	public static function own( ?WP_Post $override ): string {
		$terms     = $override ? get_the_terms( $override, Event::TAXONOMY_STATUS ) : false;
		$post_type = (string) get_post_type( $override->post_parent ?? 0 );
		$defaults  = array( Event_Status::default_slug(), Event_Status::default_slug( $post_type ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! in_array( $term->slug, $defaults, true ) && Event_Status::exists( $term->slug, $post_type ) ) {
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
	 * The occurrence shows it once the override is published. Setting the default
	 * status, scheduled, has the occurrence follow its series again.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 * @param string  $status   The status slug.
	 *
	 * @return bool True if the status was stored, or false for one the event's post type doesn't have.
	 */
	public static function set( WP_Post $override, string $status ): bool {
		if (
			Overrides::POST_TYPE !== $override->post_type
			|| ! Event_Status::exists( $status, (string) get_post_type( $override->post_parent ) )
		) {
			return false;
		}

		Event_Status::ensure_term( $status );

		// Terms don't change when the override was modified, which a calendar entry's sequence is read from.
		return ! is_wp_error( wp_set_object_terms( $override->ID, $status, Event::TAXONOMY_STATUS ) )
			&& ! is_wp_error( wp_update_post( array( 'ID' => $override->ID ), true ) );
	}

	/**
	 * The canceled occurrences, of every series, that can still be under way or to come.
	 *
	 * Not those of a canceled series, which are all alike.
	 *
	 * For a list query, which picks the occurrence a series shows in SQL.
	 *
	 * @since TBD
	 *
	 * @return string[] Each occurrence as its series' post ID, a colon and its recurrence ID.
	 */
	public static function canceled(): array {
		global $wpdb;

		$term = get_term_by( 'slug', Event_Status::STATUS_CANCELED, Event::TAXONOMY_STATUS );

		if ( ! $term instanceof WP_Term ) {
			return array();
		}

		// The longest an occurrence can last, with a day to spare for timezones.
		$since = gmdate( 'Ymd', time() - Rule::MAX_DURATION * MINUTE_IN_SECONDS - DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read with a list query, which isn't cached either.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT CONCAT( overrides.post_parent, ':', UPPER( overrides.post_name ) ) FROM %i AS overrides
				INNER JOIN %i AS statuses ON statuses.object_id = overrides.ID
				LEFT JOIN %i AS series ON series.object_id = overrides.post_parent AND series.term_taxonomy_id = %d
				WHERE series.object_id IS NULL AND statuses.term_taxonomy_id = %d
				AND overrides.post_type = %s AND overrides.post_status = %s AND overrides.post_name >= %s",
				$wpdb->posts,
				$wpdb->term_relationships,
				$wpdb->term_relationships,
				$term->term_taxonomy_id,
				$term->term_taxonomy_id,
				Overrides::POST_TYPE,
				Overrides::STATUS,
				$since
			)
		);
	}
}
