<?php
/**
 * Keeps each occurrence of a repeating event the same occurrence when its schedule changes.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Traits\Singleton;

/**
 * Carries a repeating event's occurrences over a schedule change.
 *
 * An occurrence's ID is its local start, so a schedule change gives its occurrences new
 * IDs. After a change, occurrences both schedules have keep their IDs, and each
 * occurrence only the old schedule had carries over, in order, to the next occurrence
 * only the new schedule has. The old ID is kept as an alias of the new one,
 * so a bookmarked occurrence's page still finds it, and the mapping is announced
 * so whatever is bound to an occurrence, such as its RSVPs, can follow it.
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
final class Aliases {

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
	const META_KEY = 'gatherpress_occurrence_aliases';

	/**
	 * The most occurrences of each schedule compared.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const LIMIT = 1000;

	/**
	 * How far ahead of the change, or of a later rule's start, occurrences are compared.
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
	 * Carry an event's occurrences over the schedule change just written.
	 *
	 * Hooked to `gatherpress_event_rules_written`. Only a published event's
	 * old links are kept as aliases, but RSVPs follow their occurrences whatever
	 * the status, since an event taken back to draft keeps the RSVPs it had.
	 * Part of the write: false or a WP_Error undoes it, so occurrences and what's
	 * bound to them never come apart.
	 *
	 * @since TBD
	 *
	 * @param mixed       $carried  True so far, or why something couldn't follow.
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The rules before the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 *
	 * @return mixed True once the occurrences and what's bound to them followed, or why they couldn't.
	 */
	public function carry( mixed $carried, int $post_id, array $previous, ?string $from ): mixed {
		if ( false === $carried || is_wp_error( $carried ) ) {
			return $carried;
		}

		$event       = new Event( $post_id );
		$occurrences = $event->occurrences();

		// An occurrence past the end of the new list may still be on the schedule, so only one it doesn't have moves.
		$gone = static fn( Occurrence $occurrence ): bool => null === $occurrences->find( $occurrence->recurrence_id );
		$map  = $this->compare( $post_id, $previous, $event->rules()->all(), $from, $gone )['map'];

		$published = in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true );

		if ( $published && ! $this->remember( $post_id, $map ) ) {
			return false;
		}

		/**
		 * Filters whether what's bound to a repeating event's occurrences followed them over a schedule change.
		 *
		 * Part of the schedule's write, so false or a WP_Error undoes it.
		 *
		 * @since TBD
		 *
		 * @param true|WP_Error|false   $carried  True so far, or why something couldn't follow.
		 * @param int                   $post_id  The event post ID.
		 * @param array<string, string> $map      Each carried occurrence's old ID to its new one. Empty when none
		 *                                        moved.
		 * @param string|null           $previous The first occurrence's ID before the change.
		 *
		 * @return true|WP_Error|false True once everything followed, or false or a WP_Error to undo the write.
		 */
		return apply_filters(
			'gatherpress_event_occurrences_carried',
			true,
			$post_id,
			$map,
			self::first_id( $previous, $post_id )
		);
	}

	/**
	 * Compare two schedules' upcoming occurrences, and pair the occurrences only the old one has with those only the
	 * new one has.
	 *
	 * What `carry()` does after a write, without writing, so the editor can
	 * show a change's occurrences before it is saved.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The schedule before the change.
	 * @param Rule[]      $next     The schedule after the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 * @param callable    $gone     Whether an occurrence of the old schedule missing from the new list is gone from the
	 *                              new schedule too, given the occurrence.
	 *
	 * @return array<string, mixed> The occurrences each schedule has from the change on, as `before` and `after`, each
	 *                              carried occurrence's old ID to its new one, as `map`, and the last occurrence both
	 *                              lists are complete to, as `through`, or null when neither schedule has occurrences
	 *                              its list lacks.
	 * @phpstan-return Compared
	 */
	public function compare( int $post_id, array $previous, array $next, ?string $from, callable $gone ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( 'now', $utc );
		$keep  = static fn( Occurrence $occurrence ): bool => $occurrence->start >= $start;

		// A change from a date takes that local date's occurrences, in any timezone.
		if ( null !== $from ) {
			$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );
			$start  = ( new DateTimeImmutable( $from, $utc ) )->modify( $offset );
			$keep   = static fn( Occurrence $occurrence ): bool =>
			$occurrence->start->format( Rule::DATE_FORMAT ) >= $from;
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
	 * The last occurrence two schedules' lists both hold in full, when either schedule goes on past its list.
	 *
	 * A list stops at `LIMIT` occurrences, and holds each rule's occurrences only
	 * `WINDOW` ahead, so a long schedule has occurrences the lists lack, and past
	 * the earliest such end the lists can't tell an occurrence one schedule has
	 * from one it lacks.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]        $occurrences   Both schedules' occurrences.
	 * @param DateTimeImmutable[] $ends    The moment each list is complete to, from `covered()`, for each that
	 *                                     lacks occurrences its schedule has.
	 * @param int                 $post_id The event post ID.
	 *
	 * @return Occurrence|null The last listed occurrence both lists are complete to. Without one, such as when a
	 *                         schedule's next occurrence is past its window, the last whole day they are complete
	 *                         to, as an all-day occurrence. Null when both lists hold every occurrence their schedules
	 *                         have.
	 */
	protected static function through( array $occurrences, array $ends, int $post_id ): ?Occurrence {
		if ( ! $ends ) {
			return null;
		}

		$end  = min( $ends );
		$last = null;

		foreach ( $occurrences as $occurrence ) {
			if ( $occurrence->start <= $end && ( ! $last || $occurrence->start > $last->start ) ) {
				$last = $occurrence;
			}
		}

		// No listed occurrence to name, so the day before the one the lists stop in, which they hold in full.
		$day = $end->setTime( 0, 0 )->modify( '-1 second' );

		return $last ?? new Occurrence( $post_id, Occurrences::recurrence_id( $day, true ), $day, $day, true );
	}

	/**
	 * The moment a schedule's list is complete to, when the schedule has occurrences the list lacks.
	 *
	 * The list lacks the occurrences after its last one, when it was cut short,
	 * a rule's occurrences after the last one read, when that rule alone reached
	 * `LIMIT`, and each rule's occurrences past that rule's own window. A rule's
	 * read can stop short of the list's end, since an occurrence `upcoming()` then
	 * leaves out makes room for a later rule's. A rule's window can
	 * end before the list does, since a later rule's window starts later, and
	 * can hold no occurrence at all, since a rule's occurrences can be further apart
	 * than the window is long.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]        $occurrences   The schedule's list, in start order.
	 * @param Rule[]              $rules   The schedule.
	 * @param int                 $post_id The event post ID.
	 * @param DateTimeImmutable   $start   The earliest start the list was read from.
	 * @param DateTimeImmutable[] $cut     The last occurrence read of each rule that reached `LIMIT`, by the rule's
	 *                                     place in the schedule, from `upcoming()`.
	 *
	 * @return DateTimeImmutable|null The moment, or null when the list holds every occurrence the schedule has.
	 */
	protected static function covered(
		array $occurrences,
		array $rules,
		int $post_id,
		DateTimeImmutable $start,
		array $cut = array()
	): ?DateTimeImmutable {
		$ends   = array();
		$last   = end( $occurrences );
		$offset = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		if ( $last && self::goes_on( $rules, $post_id, $last->start ) ) {
			$ends[] = $last->start;
		}

		foreach ( $rules as $index => $rule ) {
			// The last moment of the window `upcoming()` reads the rule's occurrences in, shown in the rule's timezone.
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
	 * An occurrence ID's current ID, if a schedule change carried it over.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The occurrence ID.
	 *
	 * @return string|null The current ID, or null if the ID was never carried over.
	 */
	public function follow( int $post_id, string $key ): ?string {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );

		return is_array( $aliases ) && is_string( $aliases[ $key ] ?? null ) ? $aliases[ $key ] : null;
	}

	/**
	 * The current ID of the occurrence a schedule change moved from a day, for a URL that names just the day.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $day     The day, as `Ymd`.
	 *
	 * @return string|null The current ID, or null when none moved from the day, or several did to different ones.
	 */
	public function follow_day( int $post_id, string $day ): ?string {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );
		$targets = array();

		// An all-day ID is a numeric key, which PHP makes an int.
		foreach ( is_array( $aliases ) ? $aliases : array() as $key => $to ) {
			if ( is_string( $to ) && str_starts_with( (string) $key, $day . 'T' ) ) {
				$targets[ $to ] = $to;
			}
		}

		// Two aliases can have one target, when an occurrence moved more than once.
		return 1 === count( $targets ) ? (string) reset( $targets ) : null;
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

		// An earlier alias to an occurrence this change carried over follows it, so a lookup is one step.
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
	 * Pair the occurrences only the old schedule has with those only the new one has.
	 *
	 * Each removed occurrence carries over to the nearest added occurrence that falls
	 * between the old schedule's occurrences on either side of it and that no other
	 * removed occurrence took; a removed occurrence without one keeps its RSVPs. So a
	 * schedule with fewer or more occurrences doesn't move RSVPs weeks away, and no
	 * occurrence is carried onto one the old schedule had, even past the end of a
	 * list cut short.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $before The old schedule's occurrences, in start order.
	 * @param Occurrence[]    $after  The new schedule's occurrences, in start order.
	 * @param Occurrence|null $beyond The old schedule's first occurrence after `$before`, if it has one.
	 * @param callable|null   $gone   Whether an occurrence missing from `$after` is gone from the new schedule too.
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function pair(
		array $before,
		array $after,
		?Occurrence $beyond = null,
		?callable $gone = null
	): array {
		$by_id       = static function ( array $occurrences ): array {
			$ids = array();

			// Each ID once, at its first occurrence, in start order.
			foreach ( $occurrences as $occurrence ) {
				$ids[ $occurrence->recurrence_id ] ??= $occurrence;
			}

			return $ids;
		};
		$old         = $by_id( $before );
		$new         = $by_id( $after );
		$occurrences = array_values( $old );
		$position    = array_flip( array_keys( $old ) );
		$old_only    = array_filter( array_diff_key( $old, $new ), $gone ?? static fn(): bool => true );
		$new_only    = array_values( array_diff_key( $new, $old ) );
		$map         = array();
		$taken       = array();

		foreach ( $old_only as $removed ) {
			$at    = $position[ $removed->recurrence_id ];
			$prior = $occurrences[ $at - 1 ] ?? null;
			$next  = $occurrences[ $at + 1 ] ?? $beyond;
			$match = self::nearest( $new_only, $taken, $removed, $prior, $next );

			if ( null !== $match ) {
				$taken[ $match ]                = true;
				$map[ $removed->recurrence_id ] = $new_only[ $match ]->recurrence_id;
			}
		}

		return $map;
	}

	/**
	 * The added occurrence nearest a removed one, strictly between the removed occurrence's old neighbors.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]     $added   The added occurrences, in start order.
	 * @param array<int, true> $taken   The added occurrences already carried onto, by index.
	 * @param Occurrence       $removed The removed occurrence.
	 * @param Occurrence|null  $prior   The old schedule's occurrence before it, if any.
	 * @param Occurrence|null  $next    The old schedule's occurrence after it, if any.
	 * @phpstan-param list<Occurrence> $added
	 *
	 * @return int|null The added occurrence's index, or null when none fits.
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

		foreach ( $added as $index => $occurrence ) {
			// In start order, so every later occurrence is past the next old one too.
			if ( $next && $occurrence->start >= $next->start ) {
				break;
			}

			$distance = abs( $occurrence->start->getTimestamp() - $removed->start->getTimestamp() );

			if (
				! isset( $taken[ $index ] )
				&& ( ! $prior || $occurrence->start > $prior->start )
				&& $distance < $gap
			) {
				$match = $index;
				$gap   = $distance;
			}
		}

		return $match;
	}

	/**
	 * A schedule's occurrences from a moment, in start order.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $start   The earliest start to read from.
	 * @param callable          $keep    Which occurrences count, given each.
	 * @param array             $cut     Filled with the last occurrence read of each rule that reached `LIMIT`, by the
	 *                                   rule's place in the schedule, since the rule may have more.
	 * @phpstan-param array<array-key, DateTimeImmutable> $cut
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected static function upcoming(
		array $rules,
		int $post_id,
		DateTimeImmutable $start,
		callable $keep,
		array &$cut = array()
	): array {
		$occurrences = array();
		$offset      = sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS );

		foreach ( $rules as $index => $rule ) {
			// From the rule's own start when that's later, so a schedule years ahead is still compared.
			$from        = max( $start, $rule->starts_on->modify( $offset ) );
			$until       = $from->modify( self::WINDOW );
			$found       = $rule->starting( $from, $until, $post_id, Status::STATUS_SCHEDULED, self::LIMIT );
			$occurrences = array_merge( $occurrences, array_filter( $found, $keep ) );

			if ( self::LIMIT <= count( $found ) ) {
				$cut[ $index ] = end( $found )->start;
			}
		}

		usort( $occurrences, array( Occurrences::class, 'compare_start' ) );

		return array_slice( $occurrences, 0, self::LIMIT );
	}

	/**
	 * A schedule's first occurrence after a moment.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $after   The moment.
	 *
	 * @return Occurrence|null The occurrence, or null when the schedule has none later.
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
	 * Whether a schedule has an occurrence after a moment, however far off.
	 *
	 * `first_after()` looks only `WINDOW` ahead, which finds a later time on
	 * the same occurrence but misses a schedule whose occurrences are further apart, such
	 * as one that repeats every six years. So each rule is also asked for its
	 * next occurrence, which has no such limit.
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
			// The rule's occurrences are local ones at midnight UTC, so the day after the moment's local date.
			$local = $after->setTimezone( $rule->timezone )->format( Rule::DATE_FORMAT );
			$day   = ( new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' );

			if ( null !== $rule->next_date( $day ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A schedule's first occurrence's ID.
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
			$occurrence = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );
			$first      = null === $first || $occurrence->start < $first->start ? $occurrence : $first;
		}

		return $first?->recurrence_id;
	}
}
