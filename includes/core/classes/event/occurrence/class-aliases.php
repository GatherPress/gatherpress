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
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Traits\Singleton;

/**
 * Carries a repeating event's occurrences over a schedule change.
 *
 * An occurrence's ID is its local start, so a schedule change gives its occurrences new
 * IDs. After a change, occurrences both schedules have keep their IDs, and each
 * occurrence only the old schedule had carries over to one only the new schedule
 * has: on the same day, or else in the same week, or else the nearest day. The
 * old ID is kept as an alias of the new one, so a bookmarked occurrence's page
 * still finds it, and the mapping is announced so whatever is bound to an
 * occurrence, such as its RSVPs, can follow it.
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
			'map'     => self::pair( $before, $after, $beyond, $gone, self::is_weekly( $previous, $next, $start ) ),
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
	 * The current IDs of the occurrences schedule changes moved from a day, for a URL that names just the day.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $day     The day, as `Ymd`.
	 *
	 * @return string[] The current IDs, each once. One can be gone from the schedule since.
	 */
	public function follow_day( int $post_id, string $day ): array {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );
		$targets = array();

		// An all-day ID is a numeric key, which PHP makes an int.
		foreach ( is_array( $aliases ) ? $aliases : array() as $key => $to ) {
			if ( is_string( $to ) && str_starts_with( (string) $key, $day . 'T' ) ) {
				$targets[] = $to;
			}
		}

		// Two aliases can have one target, when an occurrence moved more than once.
		return array_values( array_unique( $targets ) );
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
	 * Those on the same local day go together first, then those in the same week
	 * when both schedules go by the week, in order each time, so a week's
	 * occurrences move together. Any left go to the nearest day with an added occurrence, between
	 * the old schedule's days on either side. A removed occurrence without one keeps its
	 * RSVPs. So a schedule with fewer or more occurrences doesn't move RSVPs weeks
	 * away, and no occurrence is carried onto one the old schedule had, even past the end
	 * of a list cut short.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $before The old schedule's occurrences, in start order.
	 * @param Occurrence[]    $after  The new schedule's occurrences, in start order.
	 * @param Occurrence|null $beyond The old schedule's first occurrence after `$before`, if it has one.
	 * @param callable|null   $gone   Whether an occurrence missing from `$after` is gone from the new schedule too.
	 * @param bool            $weekly Whether both schedules go by the week.
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function pair(
		array $before,
		array $after,
		?Occurrence $beyond = null,
		?callable $gone = null,
		bool $weekly = true
	): array {
		$by_id = static function ( array $occurrences ): array {
			$ids = array();

			// Each ID once, at its first occurrence, in start order.
			foreach ( $occurrences as $occurrence ) {
				$ids[ $occurrence->recurrence_id ] ??= $occurrence;
			}

			return $ids;
		};
		$old   = $by_id( $before );
		$new   = $by_id( $after );
		$left  = array_filter( array_diff_key( $old, $new ), $gone ?? static fn(): bool => true );
		$added = array_diff_key( $new, $old );
		$map   = self::match_groups( $left, $added, array( self::class, 'day_number' ) );

		if ( $weekly ) {
			$start = self::week_start( array_merge( $before, $after ) );
			$week  = static fn( Occurrence $occurrence ): int =>
				(int) floor( ( self::day_number( $occurrence ) - $start ) / 7 );
			$map  += self::match_groups(
				array_diff_key( $left, $map ),
				array_diff_key( $added, array_flip( $map ) ),
				$week
			);
		}

		$days = array_map( array( self::class, 'day_number' ), array_values( $old ) );

		if ( $beyond ) {
			$days[] = self::day_number( $beyond );
		}

		return $map + self::match_nearest_days(
			array_diff_key( $left, $map ),
			array_diff_key( $added, array_flip( $map ) ),
			array_values( array_unique( $days ) )
		);
	}

	/**
	 * Whether two schedules go by the week, so a week's occurrences belong together.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $previous The schedule before the change.
	 * @param Rule[]            $next     The schedule after the change.
	 * @param DateTimeImmutable $start    The earliest start compared. A rule that ended before it doesn't count.
	 *
	 * @return bool True without a monthly or yearly rule in either.
	 */
	protected static function is_weekly( array $previous, array $next, DateTimeImmutable $start ): bool {
		$day = $start->format( Rule::DATE_FORMAT );

		foreach ( array_merge( $previous, $next ) as $rule ) {
			$ended = $rule->ends_on && $rule->ends_on->format( Rule::DATE_FORMAT ) < $day;

			if ( ! $ended && in_array( $rule->frequency, array( 'MONTHLY', 'YEARLY' ), true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An occurrence's local day, as a number of days, so days can be compared and put in weeks.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return int The days since Monday, January 5, 1970, so a multiple of 7 is a Monday.
	 */
	protected static function day_number( Occurrence $occurrence ): int {
		$day   = new DateTimeImmutable( $occurrence->start->format( Rule::DATE_FORMAT ), new DateTimeZone( 'UTC' ) );
		$first = new DateTimeImmutable( '1970-01-05', new DateTimeZone( 'UTC' ) );

		return (int) $first->diff( $day )->format( '%r%a' );
	}

	/**
	 * The weekday a week starts on, for keeping a week's occurrences together.
	 *
	 * The one after the longest break between the weekdays the occurrences are on. So
	 * an event that moves from Sundays to Mondays moves a day later, not six
	 * days earlier.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences Both schedules' occurrences.
	 *
	 * @return int The weekday, from 0 for Monday. Monday when breaks are as long.
	 */
	protected static function week_start( array $occurrences ): int {
		$used    = array();
		$start   = 0;
		$longest = 0;

		foreach ( $occurrences as $occurrence ) {
			$used[ ( self::day_number( $occurrence ) % 7 + 7 ) % 7 ] = true;
		}

		ksort( $used );

		$weekdays = array_keys( $used );
		$previous = (int) end( $weekdays ) - 7;

		foreach ( $weekdays as $weekday ) {
			if ( $weekday - $previous > $longest ) {
				$longest = $weekday - $previous;
				$start   = $weekday;
			}

			$previous = $weekday;
		}

		return $start;
	}

	/**
	 * Pair the removed and added occurrences of each group, such as a day or a week.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $removed The removed occurrences by ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by ID, in start order.
	 * @param callable                  $key     An occurrence's group, given the occurrence.
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function match_groups( array $removed, array $added, callable $key ): array {
		$map    = array();
		$groups = array();

		foreach ( $added as $occurrence ) {
			$groups[ $key( $occurrence ) ][] = $occurrence;
		}

		$sets = array();

		foreach ( $removed as $occurrence ) {
			$sets[ $key( $occurrence ) ][] = $occurrence;
		}

		foreach ( array_intersect_key( $sets, $groups ) as $group => $set ) {
			$map += self::match_in_order( $set, $groups[ $group ] );
		}

		return $map;
	}

	/**
	 * Pair the days left with removed occurrences with the nearest days left with added ones.
	 *
	 * Only a day strictly between the old schedule's days on either side, that no other day took.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $removed The removed occurrences by ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by ID, in start order.
	 * @param int[]                     $days    The old schedule's days, in order, from `day_number()`.
	 * @phpstan-param list<int>         $days
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function match_nearest_days( array $removed, array $added, array $days ): array {
		$map      = array();
		$from     = array();
		$to       = array();
		$position = array_flip( $days );

		foreach ( $removed as $occurrence ) {
			$from[ self::day_number( $occurrence ) ][] = $occurrence;
		}

		foreach ( $added as $occurrence ) {
			$to[ self::day_number( $occurrence ) ][] = $occurrence;
		}

		foreach ( $from as $day => $occurrences ) {
			$at    = $position[ $day ];
			$match = self::nearest( array_keys( $to ), $day, $days[ $at - 1 ] ?? null, $days[ $at + 1 ] ?? null );

			if ( null !== $match ) {
				$map += self::match_in_order( $occurrences, $to[ $match ] );

				unset( $to[ $match ] );
			}
		}

		return $map;
	}

	/**
	 * The day nearest another, strictly between the days on either side of that one.
	 *
	 * @since TBD
	 *
	 * @param int[]    $days  The days to pick from, in order.
	 * @param int      $day   The day.
	 * @param int|null $prior The day before it, if any.
	 * @param int|null $next  The day after it, if any.
	 *
	 * @return int|null The nearest day, the later of two as near, or null when none fits.
	 */
	protected static function nearest( array $days, int $day, ?int $prior, ?int $next ): ?int {
		$match = null;

		foreach ( $days as $candidate ) {
			// In order, so every later day is past the next one too.
			if ( null !== $next && $candidate >= $next ) {
				break;
			}

			if (
				( null === $prior || $candidate > $prior )
				&& ( null === $match || abs( $candidate - $day ) <= abs( $match - $day ) )
			) {
				$match = $candidate;
			}
		}

		return $match;
	}

	/**
	 * Pair two lists of occurrences in order, as many as both have, with the least time between them in all.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $removed The removed occurrences, in start order.
	 * @param Occurrence[] $added   The added occurrences, in start order.
	 * @phpstan-param list<Occurrence> $removed
	 * @phpstan-param list<Occurrence> $added
	 *
	 * @return array<string, string> Old IDs to new ones.
	 */
	protected static function match_in_order( array $removed, array $added ): array {
		$swap  = count( $removed ) > count( $added );
		$short = $swap ? $added : $removed;
		$long  = $swap ? $removed : $added;
		$last  = count( $long );
		$least = array( array_fill( 0, $last + 1, 0 ) );

		// The least time for the first so many of the short list, among the first so many of the long one.
		foreach ( $short as $row => $occurrence ) {
			$least[ $row + 1 ] = array( $row => PHP_INT_MAX );

			for ( $column = $row; $column < $last; $column++ ) {
				$gap = abs( $occurrence->start->getTimestamp() - $long[ $column ]->start->getTimestamp() );

				$least[ $row + 1 ][ $column + 1 ] = min(
					$least[ $row + 1 ][ $column ],
					$least[ $row ][ $column ] + $gap
				);
			}
		}

		$map    = array();
		$column = $last;

		// Back from the end, each to the earliest that keeps the least time.
		for ( $row = count( $short ); $row > 0; $row-- ) {
			while ( $least[ $row ][ $column - 1 ] === $least[ $row ][ $column ] ) {
				--$column;
			}

			--$column;

			$pair = array( $short[ $row - 1 ]->recurrence_id, $long[ $column ]->recurrence_id );

			$map[ $pair[ (int) $swap ] ] = $pair[ (int) ! $swap ];
		}

		return array_reverse( $map, true );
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
			$found       = $rule->starting( $from, $until, $post_id, Event_Status::STATUS_SCHEDULED, self::LIMIT );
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
			$found = $rule->starting( $from, $until, $post_id, Event_Status::STATUS_SCHEDULED, 1 )[0] ?? null;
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
			$occurrence = $rule->first_occurrence( $post_id, Event_Status::STATUS_SCHEDULED );
			$first      = null === $first || $occurrence->start < $first->start ? $occurrence : $first;
		}

		return $first?->recurrence_id;
	}
}
