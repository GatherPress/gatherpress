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
		add_filter( 'gatherpress_event_rules_written', array( $this, 'carry' ), 10, 4 );
	}

	/**
	 * Carry a published event's dates over the schedule change just written.
	 *
	 * Hooked to `gatherpress_event_rules_written`. Only a published event's
	 * old links are kept as aliases, but RSVPs follow their dates whatever
	 * the status, since an event taken back to draft keeps the RSVPs it had.
	 *
	 * @since TBD
	 *
	 * Part of the write: anything but true undoes it, so dates and what's
	 * bound to them never come apart.
	 *
	 * @param mixed       $carried  True so far, or why something couldn't follow.
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The rules before the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 *
	 * @return mixed True once the dates and what's bound to them followed, or why they couldn't.
	 */
	public function carry( mixed $carried, int $post_id, array $previous, ?string $from ): mixed {
		if ( true !== $carried ) {
			return $carried;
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

		$event  = new Event( $post_id );
		$before = self::upcoming( $previous, $post_id, $start, $keep );
		$after  = self::upcoming( $event->rules()->all(), $post_id, $start, $keep );
		$last   = end( $before );
		$beyond = $last ? self::first_after( $previous, $post_id, $last->start ) : null;

		// A date past the end of the new list may still be on the schedule, so only one it doesn't have moves.
		$dates = $event->occurrences();
		$gone  = static fn( Occurrence $date ): bool => null === $dates->find( $date->recurrence_id );
		$map   = self::pair( $before, $after, $beyond, $gone );

		$published = in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true );

		if ( $published && ! $this->remember( $post_id, $map ) ) {
			return false;
		}

		/**
		 * Filters whether what's bound to a repeating event's dates followed them over a schedule change.
		 *
		 * Part of the schedule's write, so anything but true undoes it.
		 *
		 * @since TBD
		 *
		 * @param true|WP_Error|false   $carried  True so far, or why something couldn't follow.
		 * @param int                   $post_id  The event post ID.
		 * @param array<string, string> $map      Each carried date's old ID to its new one. Empty when none moved.
		 * @param string|null           $previous The first date's ID before the change.
		 *
		 * @return true|WP_Error|false True once everything followed.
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
	 * Pair the dates only the old schedule has with those only the new one has, in order.
	 *
	 * A removed date carries over only to an added date between the old
	 * schedule's dates on either side of it, and pairing stops at the first
	 * that isn't. So a schedule with fewer or more dates doesn't move RSVPs
	 * weeks away, and no date is carried onto one the old schedule had, even
	 * past the end of a list cut short.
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
		$old_only = array_values( array_filter( array_diff_key( $old, $new ), $gone ?? static fn(): bool => true ) );
		$new_only = array_values( array_diff_key( $new, $old ) );
		$map      = array();

		foreach ( $old_only as $index => $removed ) {
			$added = $new_only[ $index ] ?? null;
			$at    = $position[ $removed->recurrence_id ];
			$prior = $dates[ $at - 1 ] ?? null;
			$next  = $dates[ $at + 1 ] ?? $beyond;

			$too_early = $prior && $added && $added->start <= $prior->start;
			$too_late  = $next && $added && $added->start >= $next->start;

			if ( ! $added || $too_early || $too_late ) {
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
		$dates  = array();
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
