<?php
/**
 * Which occurrences a list filtered by a venue shows.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WP_Query;
use WP_Tax_Query;
use WP_Term;

/**
 * Class Venue_Filter.
 *
 * A repeating event has the terms of every venue its rules use, so a query
 * for one of them finds the whole series. This leaves out the occurrences whose
 * rule has them at another venue. It follows the filters a list has to
 * match, whether on one venue or any of several. A venue that is only one way to
 * match, or that is excluded, still decides for the event as a whole.
 *
 * @since TBD
 */
final class Venue_Filter {

	/**
	 * The venues the list is filtered by: an occurrence is at one of each set's terms.
	 *
	 * @since TBD
	 * @var array<int, int[]>
	 */
	private readonly array $sets;

	/**
	 * The events that have a set's venues only for their rules, as keys, by the set's index, once read.
	 *
	 * @since TBD
	 * @var array<int, array<int, int>>
	 */
	private array $carrying = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param WP_Query|null $query The list's query, once it has parsed its terms, or null when it isn't known.
	 */
	public function __construct( ?WP_Query $query ) {
		$tax_query = $query->tax_query ?? null;
		$sets      = $tax_query instanceof WP_Tax_Query
			? self::sets_of( $tax_query->queries, Venues::taxonomies() )
			: array();
		// A venue that doesn't exist, alone, finds no events, so there is nothing to leave out.
		$this->sets = array_values( array_filter( $sets ) );
	}

	/**
	 * A condition on the occurrence index for the occurrences at the venues.
	 *
	 * @since TBD
	 *
	 * @param string $table The index's name or alias in the query.
	 *
	 * @return string The condition, starting with `AND`, or empty when the list isn't filtered by a venue.
	 */
	public function sql( string $table ): string {
		global $wpdb;

		$sql = '';

		foreach ( $this->sets as $term_ids ) {
			$sql .= $wpdb->prepare( ' AND %i.venue_term_id IN ( 0, ', $table ) . implode( ', ', $term_ids ) . ' )';

			// Without a venue in its rule, an occurrence is at the event's own, which isn't one of these for an event
			// that only carries them. A subquery, since a venue can have thousands of those.
			$sql .= $wpdb->prepare( ' AND NOT ( %i.venue_term_id = 0 AND %i.post_id IN ( ', $table, $table )
				. Venues::only_carrying_sql( $term_ids ) . ' ) )';
		}

		return $sql;
	}

	/**
	 * Whether an occurrence of an event the query finds is at the venues.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return bool True if it is, or the list isn't filtered by a venue.
	 */
	public function allows( Occurrence $occurrence ): bool {
		$term_id = $occurrence->venue;

		foreach ( $this->sets as $index => $term_ids ) {
			$is_there = 0 === $term_id
				? ! isset( $this->carrying( $index )[ $occurrence->series_post_id ] )
				: in_array( $term_id, $term_ids, true );

			if ( ! $is_there ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The events that have a set's venues only for their rules.
	 *
	 * @since TBD
	 *
	 * @param int $index The set's index.
	 *
	 * @return array<int, int> The events' post IDs, as the keys, since a calendar asks for each of its occurrences.
	 */
	private function carrying( int $index ): array {
		$this->carrying[ $index ] ??= array_flip( Venues::only_carrying( $this->sets[ $index ] ) );

		return $this->carrying[ $index ];
	}

	/**
	 * The sets of venues a group of term filters needs an event to match.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $group      The group, or a single filter.
	 * @param string[]                 $taxonomies The venue taxonomies.
	 *
	 * @return array<int, int[]> The term IDs of each set.
	 */
	private static function sets_of( array $group, array $taxonomies ): array {
		if ( isset( $group['taxonomy'] ) ) {
			return self::set_of( $group, $taxonomies );
		}

		$is_or    = 'OR' === strtoupper( (string) ( $group['relation'] ?? 'AND' ) );
		$children = array_map(
			static fn( array $child ): array => self::sets_of( $child, $taxonomies ),
			array_values( array_filter( $group, 'is_array' ) )
		);

		if ( ! $is_or || 2 > count( $children ) ) {
			return array_merge( ...$children );
		}

		// Any of them will do, so with one that isn't a filter by venue, which has no sets, nothing is left.
		$sets = array( array() );

		foreach ( $children as $child ) {
			$sets = self::either( $sets, $child );
		}

		return $sets;
	}

	/**
	 * The sets an occurrence is in when it is in all of one group's sets, or all of another's.
	 *
	 * That is at least one of each pair: `(A and B) or C` is `(A or C) and (B or C)`.
	 *
	 * @since TBD
	 *
	 * @param array<int, int[]> $one   The sets of one group.
	 * @param array<int, int[]> $other The sets of the other.
	 *
	 * @return array<int, int[]> The sets.
	 */
	private static function either( array $one, array $other ): array {
		$sets = array();

		foreach ( $one as $first ) {
			foreach ( $other as $second ) {
				$sets[] = array_values( array_unique( array_merge( $first, $second ) ) );
			}
		}

		return $sets;
	}

	/**
	 * The set of venues a single term filter needs an event to match.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $filter     The filter, as `WP_Tax_Query` keeps one.
	 * @param string[]                 $taxonomies The venue taxonomies.
	 *
	 * @return array<int, int[]> The term IDs, as the only set, or no sets when it isn't a filter by venue.
	 */
	private static function set_of( array $filter, array $taxonomies ): array {
		if (
			! in_array( $filter['taxonomy'], $taxonomies, true )
			|| 'IN' !== strtoupper( (string) ( $filter['operator'] ?? 'IN' ) )
		) {
			return array();
		}

		$ids = array();

		foreach ( (array) ( $filter['terms'] ?? array() ) as $value ) {
			$term = get_term_by( (string) ( $filter['field'] ?? 'term_id' ), $value, $filter['taxonomy'] );

			if ( ! $term instanceof WP_Term ) {
				continue;
			}

			// An online event stays online wherever a rule holds it, so its term says nothing about the venue.
			if ( ! Venue_Setup::get_instance()->is_venue_term_slug( $term->slug ) ) {
				return array();
			}

			$ids[] = $term->term_id;
		}

		// Without any, it's still a filter by venue, which one that is only one of several ways to match depends on.
		return array( $ids );
	}
}
