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
 *
 * @phpstan-type Compared array{
 *     before: Occurrence[],
 *     after: Occurrence[],
 *     map: array<string, string>,
 *     through: ?Occurrence
 * }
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
		add_filter( 'gatherpress_event_rules_written', array( $this, 'carry' ), 10, 4 );
	}

	/**
	 * Carry an event's dates over the schedule change just written.
	 *
	 * Hooked to `gatherpress_event_rules_written`. Only a published event's
	 * old links are kept as aliases, but RSVPs follow their dates whatever
	 * the status, since an event taken back to draft keeps the RSVPs it had.
	 * Part of the write: false or a WP_Error undoes it, so dates and what's
	 * bound to them never come apart.
	 *
	 * @since TBD
	 *
	 * @param mixed       $carried  True so far, or why something couldn't follow.
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The rules before the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 *
	 * @return mixed True once the dates and what's bound to them followed, or why they couldn't.
	 */
	public function carry( mixed $carried, int $post_id, array $previous, ?string $from ): mixed {
		if ( false === $carried || is_wp_error( $carried ) ) {
			return $carried;
		}

		$event = new Event( $post_id );
		$dates = $event->occurrences();

		// A date past the end of the new list may still be on the schedule, so only one it doesn't have moves.
		$gone = static fn( Occurrence $date ): bool => null === $dates->find( $date->recurrence_id );
		$map  = $this->compare( $post_id, $previous, $event->rules()->all(), $from, $gone )['map'];

		$published = in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true );

		if ( $published && ! $this->remember( $post_id, $map ) ) {
			return false;
		}

		/**
		 * Filters whether what's bound to a repeating event's dates followed them over a schedule change.
		 *
		 * Part of the schedule's write, so false or a WP_Error undoes it.
		 *
		 * @since TBD
		 *
		 * @param true|WP_Error|false   $carried  True so far, or why something couldn't follow.
		 * @param int                   $post_id  The event post ID.
		 * @param array<string, string> $map      Each carried date's old ID to its new one. Empty when none moved.
		 * @param string|null           $previous The first date's ID before the change.
		 *
		 * @return true|WP_Error|false True once everything followed, or false or a WP_Error to undo the write.
		 */
		return apply_filters(
			'gatherpress_event_dates_carried',
			true,
			$post_id,
			$map,
			self::first_id( $previous, $post_id )
		);
	}

	/**
	 * Compare two schedules' upcoming dates, and pair the dates only the old one has with those only the new one has.
	 *
	 * What `carry()` does after a write, without writing, so the editor can
	 * show a change's dates before it is saved.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The schedule before the change.
	 * @param Rule[]      $next     The schedule after the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 * @param callable    $gone     Whether a date of the old schedule missing from the new list is gone from the
	 *                              new schedule too, given the date.
	 *
	 * @return array<string, mixed> The dates each schedule has from the change on, as `before` and `after`, each
	 *                              carried date's old ID to its new one, as `map`, and the last date both lists
	 *                              are complete to, as `through`, or null when neither schedule has dates its
	 *                              list lacks.
	 * @phpstan-return Compared
	 */
	public function compare( int $post_id, array $previous, array $next, ?string $from, callable $gone ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( 'now', $utc );
		$keep  = static fn( Occurrence $occurrence ): bool => $occurrence->start >= $start;

		// A change from a date takes that local date's dates, in any timezone.
		if ( null !== $from ) {
			$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );
			$start  = ( new DateTimeImmutable( $from, $utc ) )->modify( $offset );
			$keep   = static fn( Occurrence $date ): bool => $date->start->format( Rule::DATE_FORMAT ) >= $from;
		}

		$cut    = array(
			'before' => array(),
			'after'  => array(),
		);
		$before = self::upcoming( $previous, $post_id, $start, $keep, $cut['before'] );
		$after  = self::upcoming( $next, $post_id, $start, $keep, $cut['after'] );
		$last   = end( $before );
		$beyond = $last ? self::first_after( $previous, $post_id, $last->start ) : null;

		return array(
			'before'  => $before,
			'after'   => $after,
			'map'     => self::pair( $before, $after, $beyond, $gone ),
			'through' => self::through(
				array_merge( $before, $after ),
				array_filter(
					array(
						self::covered( $before, $previous, $post_id, $start, $cut['before'] ),
						self::covered( $after, $next, $post_id, $start, $cut['after'] ),
					)
				),
				$post_id
			),
		);
	}

	/**
	 * The last date two schedules' lists both hold in full, when either schedule goes on past its list.
	 *
	 * A list stops at `LIMIT` dates, and holds each rule's dates only
	 * `WINDOW` ahead, so a long schedule has dates the lists lack, and past
	 * the earliest such end the lists can't tell a date one schedule has
	 * from one it lacks.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]        $dates   Both schedules' dates.
	 * @param DateTimeImmutable[] $ends    The moment each list is complete to, from `covered()`, for each that
	 *                                     lacks dates its schedule has.
	 * @param int                 $post_id The event post ID.
	 *
	 * @return Occurrence|null The last listed date both lists are complete to. Without one, such as when a
	 *                         schedule's next date is past its window, the last whole day they are complete
	 *                         to, as an all-day date. Null when both lists hold every date their schedules have.
	 */
	protected static function through( array $dates, array $ends, int $post_id ): ?Occurrence {
		if ( ! $ends ) {
			return null;
		}

		$end  = min( $ends );
		$last = null;

		foreach ( $dates as $date ) {
			if ( $date->start <= $end && ( ! $last || $date->start > $last->start ) ) {
				$last = $date;
			}
		}

		// No listed date to name, so the day before the one the lists stop in, which they hold in full.
		$day = $end->setTime( 0, 0 )->modify( '-1 second' );

		return $last ?? new Occurrence( $post_id, Occurrences::recurrence_id( $day, true ), $day, $day, true );
	}

	/**
	 * The moment a schedule's list is complete to, when the schedule has dates the list lacks.
	 *
	 * The list lacks the dates after its last one, when it was cut short,
	 * a rule's dates after the last one read, when that rule alone reached
	 * `LIMIT`, and each rule's dates past that rule's own window. A rule's
	 * read can stop short of the list's end, since a date `upcoming()` then
	 * leaves out makes room for a later rule's. A rule's window can
	 * end before the list does, since a later rule's window starts later, and
	 * can hold no date at all, since a rule's dates can be further apart
	 * than the window is long.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]        $dates   The schedule's list, in start order.
	 * @param Rule[]              $rules   The schedule.
	 * @param int                 $post_id The event post ID.
	 * @param DateTimeImmutable   $start   The earliest start the list was read from.
	 * @param DateTimeImmutable[] $cut     The last date read of each rule that reached `LIMIT`, by the rule's
	 *                                     place in the schedule, from `upcoming()`.
	 *
	 * @return DateTimeImmutable|null The moment, or null when the list holds every date the schedule has.
	 */
	protected static function covered(
		array $dates,
		array $rules,
		int $post_id,
		DateTimeImmutable $start,
		array $cut = array()
	): ?DateTimeImmutable {
		$ends   = array();
		$last   = end( $dates );
		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		if ( $last && self::goes_on( $rules, $post_id, $last->start ) ) {
			$ends[] = $last->start;
		}

		foreach ( $rules as $index => $rule ) {
			// The last moment of the window `upcoming()` reads the rule's dates in, shown in the rule's timezone.
			$until = max( $start, $rule->starts_on->modify( $offset ) )->modify( self::WINDOW )->modify( '-1 second' );
			$stops = array_filter( array( $cut[ $index ] ?? null, $until->setTimezone( $rule->timezone ) ) );

			foreach ( $stops as $stop ) {
				if ( self::goes_on( array( $rule ), $post_id, $stop ) ) {
					$ends[] = $stop;
				}
			}
		}

		return $ends ? min( $ends ) : null;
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
	 * @return bool True once saved, or with nothing to save.
	 */
	protected function remember( int $post_id, array $map ): bool {
		if ( ! $map ) {
			return true;
		}

		$aliases = get_post_meta( $post_id, self::META_KEY, true );
		$aliases = is_array( $aliases ) ? $aliases : array();

		// An earlier alias to a date this change carried over follows it, so a lookup is one step.
		$aliases = array_map( static fn( string $to ): string => $map[ $to ] ?? $to, $aliases );
		// Replaced, not merged, so an all-day ID, a numeric key, keeps its key.
		$aliases = array_filter(
			array_replace( $aliases, $map ),
			static fn( string $to, string $key ): bool => $to !== $key,
			ARRAY_FILTER_USE_BOTH
		);

		// False also when nothing changed, so only a value that didn't stick is a failure.
		return false !== update_post_meta( $post_id, self::META_KEY, $aliases )
			|| get_post_meta( $post_id, self::META_KEY, true ) === $aliases;
	}

	/**
	 * Pair the dates only the old schedule has with those only the new one has.
	 *
	 * Each removed date carries over to the nearest added date that falls
	 * between the old schedule's dates on either side of it and that no other
	 * removed date took; a removed date without one keeps its RSVPs. So a
	 * schedule with fewer or more dates doesn't move RSVPs weeks away, and no
	 * date is carried onto one the old schedule had, even past the end of a
	 * list cut short.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $before The old schedule's dates, in start order.
	 * @param Occurrence[]    $after  The new schedule's dates, in start order.
	 * @param Occurrence|null $beyond The old schedule's first date after `$before`, if it has one.
	 * @param callable|null   $gone   Whether a date missing from `$after` is gone from the new schedule too.
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function pair(
		array $before,
		array $after,
		?Occurrence $beyond = null,
		?callable $gone = null
	): array {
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
		$dates    = array_values( $old );
		$position = array_flip( array_keys( $old ) );
		$old_only = array_filter( array_diff_key( $old, $new ), $gone ?? static fn(): bool => true );
		$new_only = array_values( array_diff_key( $new, $old ) );
		$map      = array();
		$taken    = array();

		foreach ( $old_only as $removed ) {
			$at    = $position[ $removed->recurrence_id ];
			$prior = $dates[ $at - 1 ] ?? null;
			$next  = $dates[ $at + 1 ] ?? $beyond;
			$match = self::nearest( $new_only, $taken, $removed, $prior, $next );

			if ( null !== $match ) {
				$taken[ $match ]                = true;
				$map[ $removed->recurrence_id ] = $new_only[ $match ]->recurrence_id;
			}
		}

		return $map;
	}

	/**
	 * The added date nearest a removed one, strictly between the removed date's old neighbors.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]     $added   The added dates, in start order.
	 * @param array<int, true> $taken   The added dates already carried onto, by index.
	 * @param Occurrence       $removed The removed date.
	 * @param Occurrence|null  $prior   The old schedule's date before it, if any.
	 * @param Occurrence|null  $next    The old schedule's date after it, if any.
	 * @phpstan-param list<Occurrence> $added
	 *
	 * @return int|null The added date's index, or null when none fits.
	 */
	protected static function nearest(
		array $added,
		array $taken,
		Occurrence $removed,
		?Occurrence $prior,
		?Occurrence $next
	): ?int {
		$match = null;
		$gap   = PHP_INT_MAX;

		foreach ( $added as $index => $date ) {
			// In start order, so every later date is past the next old one too.
			if ( $next && $date->start >= $next->start ) {
				break;
			}

			$distance = abs( $date->start->getTimestamp() - $removed->start->getTimestamp() );

			if ( ! isset( $taken[ $index ] ) && ( ! $prior || $date->start > $prior->start ) && $distance < $gap ) {
				$match = $index;
				$gap   = $distance;
			}
		}

		return $match;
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
	 * @param array             $cut     Filled with the last date read of each rule that reached `LIMIT`, by the
	 *                                   rule's place in the schedule, since the rule may have more.
	 * @phpstan-param array<array-key, DateTimeImmutable> $cut
	 *
	 * @return Occurrence[] The dates.
	 */
	protected static function upcoming(
		array $rules,
		int $post_id,
		DateTimeImmutable $start,
		callable $keep,
		array &$cut = array()
	): array {
		$dates  = array();
		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		foreach ( $rules as $index => $rule ) {
			// From the rule's own start when that's later, so a schedule years ahead is still compared.
			$from  = max( $start, $rule->starts_on->modify( $offset ) );
			$until = $from->modify( self::WINDOW );
			$found = $rule->starting( $from, $until, $post_id, Status::STATUS_SCHEDULED, self::LIMIT );
			$dates = array_merge( $dates, array_filter( $found, $keep ) );

			if ( self::LIMIT <= count( $found ) ) {
				$cut[ $index ] = end( $found )->start;
			}
		}

		usort( $dates, array( Occurrences::class, 'compare_start' ) );

		return array_slice( $dates, 0, self::LIMIT );
	}

	/**
	 * A schedule's first date after a moment.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $after   The moment.
	 *
	 * @return Occurrence|null The date, or null when the schedule has none later.
	 */
	protected static function first_after( array $rules, int $post_id, DateTimeImmutable $after ): ?Occurrence {
		$first = null;
		$from  = $after->modify( '+1 second' );

		foreach ( $rules as $rule ) {
			$until = $from->modify( self::WINDOW );
			$found = $rule->starting( $from, $until, $post_id, Status::STATUS_SCHEDULED, 1 )[0] ?? null;
			$first = $found && ( ! $first || $found->start < $first->start ) ? $found : $first;
		}

		return $first;
	}

	/**
	 * Whether a schedule has a date after a moment, however far off.
	 *
	 * `first_after()` looks only `WINDOW` ahead, which finds a later time on
	 * the same date but misses a schedule whose dates are further apart, such
	 * as one that repeats every six years. So each rule is also asked for its
	 * next date, which has no such limit.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $after   The moment.
	 *
	 * @return bool True when the schedule goes on.
	 */
	protected static function goes_on( array $rules, int $post_id, DateTimeImmutable $after ): bool {
		if ( self::first_after( $rules, $post_id, $after ) ) {
			return true;
		}

		foreach ( $rules as $rule ) {
			// The rule's dates are local ones at midnight UTC, so the day after the moment's local date.
			$local = $after->setTimezone( $rule->timezone )->format( Rule::DATE_FORMAT );
			$day   = ( new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' );

			if ( null !== $rule->next_date( $day ) ) {
				return true;
			}
		}

		return false;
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
