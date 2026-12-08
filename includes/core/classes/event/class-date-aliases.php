<?php
/**
 * Keeps each date of a repeating event the same occurrence when its schedule changes.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Traits\Singleton;

/**
 * Carries a repeating event's dates over a schedule change.
 *
 * A date's ID is its local start, so a schedule change gives its dates new
 * IDs. After a change, dates both schedules have keep their IDs, and each
 * date only the old schedule had carries over, in order, to the next date
 * only the new schedule has. The old ID is kept as an alias of the new one,
 * so a bookmarked date's page still finds it, and the mapping is announced
 * so whatever is bound to a date, such as its RSVPs, can follow it.
 *
 * @since TBD
 */
final class Date_Aliases {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The post meta holding an event's aliases, old ID to current ID.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const META_KEY = 'gatherpress_date_aliases';

	/**
	 * The most dates of each schedule compared.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const LIMIT = 1000;

	/**
	 * How far ahead of the change, or of a later rule's start, dates are compared.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const WINDOW = '+5 years';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Follow schedule changes.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'gatherpress_event_rules_written', array( $this, 'carry' ), 10, 3 );
	}

	/**
	 * Carry a published event's dates over the schedule change just written.
	 *
	 * Hooked to `gatherpress_event_rules_written`. A draft's dates were never
	 * public, so nothing can be bound to them.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The rules before the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 *
	 * @return void
	 */
	public function carry( int $post_id, array $previous, ?string $from ): void {
		if ( ! in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true ) ) {
			return;
		}

		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( 'now', $utc );
		$keep  = static fn( Occurrence $occurrence ): bool => $occurrence->start >= $start;

		// A change from a date takes that local date's dates, in any timezone.
		if ( null !== $from ) {
			$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );
			$start  = ( new DateTimeImmutable( $from, $utc ) )->modify( $offset );
			$keep   = static fn( Occurrence $date ): bool => $date->start->format( Rule::DATE_FORMAT ) >= $from;
		}

		$map = self::pair(
			self::upcoming( $previous, $post_id, $start, $keep ),
			self::upcoming( ( new Event( $post_id ) )->rules()->all(), $post_id, $start, $keep )
		);

		$this->remember( $post_id, $map );

		/**
		 * Fires after a repeating event's dates are carried over a schedule change.
		 *
		 * @since TBD
		 *
		 * @param int                   $post_id  The event post ID.
		 * @param array<string, string> $map      Each carried date's old ID to its new one. Empty when none moved.
		 * @param string|null           $previous The first date's ID before the change.
		 */
		do_action( 'gatherpress_event_dates_carried', $post_id, $map, self::first_id( $previous, $post_id ) );
	}

	/**
	 * A date ID's current ID, if a schedule change carried it over.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The date ID.
	 *
	 * @return string|null The current ID, or null if the ID was never carried over.
	 */
	public function follow( int $post_id, string $key ): ?string {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );

		return is_array( $aliases ) && is_string( $aliases[ $key ] ?? null ) ? $aliases[ $key ] : null;
	}

	/**
	 * Save a change's mapping with the event's earlier aliases, so each points at a current ID.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Old IDs to new ones.
	 *
	 * @return void
	 */
	protected function remember( int $post_id, array $map ): void {
		if ( ! $map ) {
			return;
		}

		$aliases = get_post_meta( $post_id, self::META_KEY, true );
		$aliases = is_array( $aliases ) ? $aliases : array();

		// An earlier alias to a date this change carried over follows it, so a lookup is one step.
		$aliases = array_map( static fn( string $to ): string => $map[ $to ] ?? $to, $aliases );
		$aliases = array_filter(
			array_merge( $aliases, $map ),
			static fn( string $to, string $key ): bool => $to !== $key,
			ARRAY_FILTER_USE_BOTH
		);

		update_post_meta( $post_id, self::META_KEY, $aliases );
	}

	/**
	 * Pair the dates only the old schedule has with those only the new one has, in order.
	 *
	 * A removed date carries over only to an added date before the next
	 * removed one, and pairing stops at the first that isn't, so a schedule
	 * with fewer dates doesn't move RSVPs weeks later.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $before The old schedule's dates, in start order.
	 * @param Occurrence[] $after  The new schedule's dates, in start order.
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function pair( array $before, array $after ): array {
		$by_id    = static function ( array $dates ): array {
			$ids = array();

			// Each ID once, at its first date, in start order.
			foreach ( $dates as $date ) {
				$ids[ $date->recurrence_id ] ??= $date;
			}

			return $ids;
		};
		$old      = $by_id( $before );
		$new      = $by_id( $after );
		$old_only = array_values( array_diff_key( $old, $new ) );
		$new_only = array_values( array_diff_key( $new, $old ) );
		$map      = array();

		foreach ( $old_only as $index => $removed ) {
			$added = $new_only[ $index ] ?? null;
			$next  = $old_only[ $index + 1 ] ?? null;

			if ( ! $added || ( $next && $added->start >= $next->start ) ) {
				break;
			}

			$map[ $removed->recurrence_id ] = $added->recurrence_id;
		}

		return $map;
	}

	/**
	 * A schedule's dates from a moment, in start order.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $start   The earliest start to read from.
	 * @param callable          $keep    Which dates count, given each.
	 *
	 * @return Occurrence[] The dates.
	 */
	protected static function upcoming( array $rules, int $post_id, DateTimeImmutable $start, callable $keep ): array {
		$dates = array();

		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		foreach ( $rules as $rule ) {
			// From the rule's own start when that's later, so a schedule years ahead is still compared.
			$from  = max( $start, $rule->starts_on->modify( $offset ) );
			$until = $from->modify( self::WINDOW );
			$found = $rule->starting( $from, $until, $post_id, Status::STATUS_SCHEDULED, self::LIMIT );
			$dates = array_merge( $dates, array_filter( $found, $keep ) );
		}

		usort( $dates, array( Occurrences::class, 'compare_start' ) );

		return array_slice( $dates, 0, self::LIMIT );
	}

	/**
	 * A schedule's first date's ID.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $rules   The schedule.
	 * @param int    $post_id The event post ID.
	 *
	 * @return string|null The ID, or null without rules.
	 */
	protected static function first_id( array $rules, int $post_id ): ?string {
		$first = null;

		foreach ( $rules as $rule ) {
			$date  = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );
			$first = null === $first || $date->start < $first->start ? $date : $first;
		}

		return $first?->recurrence_id;
	}
}
