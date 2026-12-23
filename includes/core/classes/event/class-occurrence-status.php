<?php
/**
 * The status of one date of a repeating event.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use WP_Post;
use WP_Term;

/**
 * Class Occurrence_Status.
 *
 * A date can have a status of its own, such as canceled, stored as a term on
 * its override. A date without one follows its series, and every date of a
 * canceled series is canceled. `Status` reads the result for the date shown.
 *
 * @since TBD
 */
final class Occurrence_Status {

	/**
	 * The status an override sets for its date, such as canceled.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return string The status slug, or an empty string when the date follows its series: it sets none, or
	 *                the default one, which every override gets when it's created.
	 */
	public static function own( ?WP_Post $override ): string {
		$terms     = $override ? get_the_terms( $override, Event::TAXONOMY_STATUS ) : false;
		$post_type = (string) get_post_type( $override->post_parent ?? 0 );
		$defaults  = array( Status::default_slug(), Status::default_slug( $post_type ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! in_array( $term->slug, $defaults, true ) && Status::exists( $term->slug, $post_type ) ) {
				return $term->slug;
			}
		}

		return '';
	}

	/**
	 * The dates of a series with a published status of their own.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<string, string> Each date's status slug, by its recurrence ID in lowercase.
	 */
	public static function of_dates( int $series_id ): array {
		$overrides = Date_Overrides::get_instance()->published( $series_id );

		return array_filter( array_map( array( self::class, 'own' ), $overrides ) );
	}

	/**
	 * The status of a series itself, whichever of its dates is being shown.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return string The status slug.
	 */
	public static function of_series( int $series_id ): string {
		$current  = Current_Occurrence::get_instance();
		$previous = $current->replace( $series_id, array() );

		try {
			return ( new Status( $series_id ) )->get();
		} finally {
			$current->replace( $series_id, $previous );
		}
	}

	/**
	 * Set the status of an override's date.
	 *
	 * The date shows it once the override is published. Setting the default
	 * status, scheduled, has the date follow its series again.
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
			Date_Overrides::POST_TYPE !== $override->post_type
			|| ! Status::exists( $status, (string) get_post_type( $override->post_parent ) )
		) {
			return false;
		}

		Status::ensure_term( $status );

		// Terms don't change when the override was modified, which a calendar entry's sequence is read from.
		return ! is_wp_error( wp_set_object_terms( $override->ID, $status, Event::TAXONOMY_STATUS ) )
			&& ! is_wp_error( wp_update_post( array( 'ID' => $override->ID ), true ) );
	}

	/**
	 * The canceled dates, of every series, that can still be under way or to come.
	 *
	 * For a list query, which picks the date a series shows in SQL.
	 *
	 * @since TBD
	 *
	 * @return string[] Each date as its series' post ID, a colon and its recurrence ID.
	 */
	public static function canceled(): array {
		global $wpdb;

		$term = get_term_by( 'slug', Status::STATUS_CANCELED, Event::TAXONOMY_STATUS );

		if ( ! $term instanceof WP_Term ) {
			return array();
		}

		// The longest a date can last, with a day to spare for timezones.
		$since = gmdate( 'Ymd', time() - Rule::MAX_DURATION * MINUTE_IN_SECONDS - DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read with a list query, which isn't cached either.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT CONCAT( dates.post_parent, ':', UPPER( dates.post_name ) ) FROM %i AS dates
				INNER JOIN %i AS statuses ON statuses.object_id = dates.ID
				WHERE statuses.term_taxonomy_id = %d AND dates.post_type = %s AND dates.post_status = %s
				AND dates.post_name >= %s",
				$wpdb->posts,
				$wpdb->term_relationships,
				$term->term_taxonomy_id,
				Date_Overrides::POST_TYPE,
				Date_Overrides::STATUS,
				$since
			)
		);
	}
}
