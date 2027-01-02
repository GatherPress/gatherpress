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
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;

/**
 * Carries a repeating event's occurrences over a schedule change.
 *
 * An occurrence's recurrence ID is its local start, so a schedule change gives its occurrences
 * new IDs. After a change, occurrences both schedules have keep their IDs, and each
 * occurrence only the old schedule had carries over to one only the new schedule
 * has: on the same day, or else in the same week, or else the nearest day. One
 * that would go to a date with RSVPs, comments or changes of its own, kept from
 * before an earlier change removed it, stays where it is instead, so the two
 * never mix. The old ID is kept as an alias of the new one, so a bookmarked occurrence's page
 * still finds it, and the mapping is announced so whatever is bound to an
 * occurrence, such as its RSVPs, can follow it.
 *
 * @since TBD
 *
 * @phpstan-type Compared array{
 *     before: Occurrence[],
 *     after: Occurrence[],
 *     map: array<string, string>,
 *     blocked: ?array<string, string>,
 *     through: ?Occurrence
 * }
 */
final class Aliases {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The post meta holding an event's aliases, old recurrence ID to current one.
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
	 * How long after its old date an alias is kept.
	 *
	 * A link to an occurrence whose old date is further back no longer leads to
	 * its new one. Applied on each schedule change.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const RETENTION = '-1 year';

	/**
	 * The most aliases an event keeps.
	 *
	 * They load with the rest of the event's meta, so a long series whose
	 * schedule changes often can't keep them all. Those from earlier changes with
	 * old dates furthest from today go first, since links to them are the least
	 * likely in use. Above `LIMIT`, so the newest change's aliases always fit.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const MAX_ALIASES = 5000;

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
		add_filter( 'gatherpress_event_rules_write_result', array( $this, 'carry' ), 10, 4 );
	}

	/**
	 * Carry an event's occurrences over the schedule change just written.
	 *
	 * Hooked to `gatherpress_event_rules_write_result`. Only a published event's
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

		$compared = $this->compare( $post_id, $previous, $event->rules()->all(), $from, $gone );
		$map      = $compared['map'];

		// Without knowing which dates have records of their own, a move could mix them for good.
		if ( null === $compared['blocked'] ) {
			return false;
		}

		$published = in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true );

		// A draft's moves need no aliases, but one from when it was published can still lead to the wrong date.
		if ( ! $this->remember( $post_id, $published ? $map : array(), $compared['blocked'] ) ) {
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
		 * @param array<string, string> $map      Each carried occurrence's old recurrence ID to its new one. Empty
		 *                                        when none moved.
		 * @param string|null           $previous The first occurrence's recurrence ID before the change.
		 *
		 * @return true|WP_Error|false True once everything followed, or false or a WP_Error to undo the write.
		 */
		return apply_filters(
			'gatherpress_event_occurrences_carry_result',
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
	 * @return array<string, mixed> The occurrences each schedule has from the change on, as `before` and `after`. Each
	 *                              carried occurrence's old recurrence ID to its new one, as `map`, and those not
	 *                              carried because the new one has records of its own, as `blocked`. When those
	 *                              records couldn't be read, `blocked` is null and `map` is empty. The last
	 *                              occurrence both lists are complete to, as `through`, or null when neither schedule
	 *                              has occurrences its list lacks.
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
		$whole  = self::covered( $before, $previous, $post_id, $start, $cut['before'] );
		$beyond = $whole ? self::first_unlisted( $previous, $post_id, $whole ) : null;
		$map    = self::pair( $before, $after, $beyond, $gone, array_merge( $previous, $next ) );
		// Left out only once all are paired, so a date with records of its own doesn't change where the others go.
		$blocked = self::blocked( $post_id, $map );

		return array(
			'before'  => $before,
			'after'   => $after,
			'map'     => null === $blocked ? array() : array_diff_key( $map, $blocked ),
			'blocked' => $blocked,
			'through' => self::through(
				array_merge( $before, $after ),
				array_filter(
					array(
						$whole,
						self::covered( $after, $next, $post_id, $start, $cut['after'] ),
					)
				),
				$post_id
			),
		);
	}

	/**
	 * The pairs whose new occurrence already has RSVPs, comments or changes of its own.
	 *
	 * The old schedule doesn't have the new occurrence, so whatever it has was kept when
	 * an earlier change removed it, and belongs to it now that it's back.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Old recurrence IDs to new ones, from `pair()`.
	 *
	 * @return array<string, string>|null The pairs, old recurrence IDs to new ones, or null when the records couldn't
	 *                                    be read.
	 */
	protected static function blocked( int $post_id, array $map ): ?array {
		$linked  = $map ? Occurrence_Link::get_instance()->occurrences_in_use( $post_id ) : array();
		$changed = $map ? self::override_slugs( $post_id ) : array();

		if ( null === $linked || null === $changed ) {
			return null;
		}

		// An override's slug is its occurrence's recurrence ID in lowercase.
		$taken = array_flip( array_map( 'strtolower', array_merge( $linked, $changed ) ) );

		return array_filter( $map, static fn( string $to ): bool => isset( $taken[ strtolower( $to ) ] ) );
	}

	/**
	 * The slugs of an event's overrides, read from the database so a failed read isn't taken for none.
	 *
	 * For a schedule change, which can't be undone once it has mixed two
	 * occurrences. `Overrides::find()` doesn't tell the two apart, and can answer from the cache.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[]|null Each override's slug, its occurrence's recurrence ID in lowercase, or null when they
	 *                       couldn't be read.
	 */
	protected static function override_slugs( int $post_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query doesn't report a failed query.
		$read = $wpdb->query(
			$wpdb->prepare(
				'SELECT o.post_name FROM %i AS o
				WHERE o.post_parent = %d AND o.post_type = %s AND o.post_status IN ( %s, %s )',
				$wpdb->posts,
				$post_id,
				Overrides::POST_TYPE,
				Overrides::STATUS,
				Overrides::DRAFT
			)
		);

		return false === $read ? null : wp_list_pluck( $wpdb->last_result, 'post_name' );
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

		if ( $last && self::first_after( $rules, $post_id, $last->start ) ) {
			$ends[] = $last->start;
		}

		foreach ( $rules as $index => $rule ) {
			// The last moment of the window `upcoming()` reads the rule's occurrences in, shown in the rule's timezone.
			$until = max( $start, $rule->starts_on->modify( $offset ) )->modify( self::WINDOW )->modify( '-1 second' );
			$stops = array_filter( array( $cut[ $index ] ?? null, $until->setTimezone( $rule->timezone ) ) );

			foreach ( $stops as $stop ) {
				if ( self::first_after( array( $rule ), $post_id, $stop ) ) {
					$ends[] = $stop;
				}
			}
		}

		return $ends ? min( $ends ) : null;
	}

	/**
	 * The recurrence ID an occurrence has now, if a schedule change carried it over.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The recurrence ID it had.
	 *
	 * @return string|null The current recurrence ID, or null if the one given was never carried over, or its alias is
	 *                     no longer kept.
	 */
	public function follow( int $post_id, string $recurrence_id ): ?string {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );

		$current = is_array( $aliases ) ? $aliases[ $recurrence_id ] ?? null : null;

		return is_string( $current ) ? $current : null;
	}

	/**
	 * The current recurrence IDs of the occurrences schedule changes moved from a day, for a URL with just the day.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $day     The day, as `Ymd`.
	 *
	 * @return string[] The current recurrence IDs, each once. One can be gone from the schedule since.
	 */
	public function follow_day( int $post_id, string $day ): array {
		$aliases = get_post_meta( $post_id, self::META_KEY, true );
		$targets = array();

		// An all-day recurrence ID is a numeric key, which PHP makes an int.
		foreach ( is_array( $aliases ) ? $aliases : array() as $key => $to ) {
			if ( is_string( $to ) && str_starts_with( (string) $key, $day . 'T' ) ) {
				$targets[] = $to;
			}
		}

		// Two aliases can have one target, when an occurrence moved more than once.
		return array_values( array_unique( $targets ) );
	}

	/**
	 * Save a change's mapping with the event's earlier aliases, so each points at a current recurrence ID.
	 *
	 * Every change also drops the aliases no longer kept, even one that moves nothing.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $map     Old recurrence IDs to new ones.
	 * @param array<string, string> $blocked The pairs not carried, from `blocked()`. An alias an earlier change gave
	 *                                       one of their old IDs could lead to the date it's kept apart from.
	 *
	 * @return bool True once saved, or with nothing to save.
	 */
	protected function remember( int $post_id, array $map, array $blocked = array() ): bool {
		$saved = get_post_meta( $post_id, self::META_KEY, true );
		$saved = is_array( $saved ) ? $saved : array();
		// Only IDs, so a malformed value, such as an imported one, can't fail the save.
		$aliases = array_diff_key( array_filter( $saved, 'is_string' ), $blocked );

		// An earlier alias to an occurrence this change carried over follows it, so a lookup is one step.
		$aliases = array_map( static fn( string $to ): string => $map[ $to ] ?? $to, $aliases );
		// Replaced, not merged, so an all-day recurrence ID, a numeric key, keeps its key.
		$aliases = array_filter(
			array_replace( $aliases, $map ),
			static fn( string $to, string $key ): bool => $to !== $key,
			ARRAY_FILTER_USE_BOTH
		);
		$aliases = self::prune( $aliases, $map );

		// An update is false also when nothing changed, so only a value that didn't stick is a failure.
		return $aliases === $saved
			|| false !== update_post_meta( $post_id, self::META_KEY, $aliases )
			|| get_post_meta( $post_id, self::META_KEY, true ) === $aliases;
	}

	/**
	 * Drop the aliases past `RETENTION`, and those over `MAX_ALIASES`.
	 *
	 * By the old date, which is what an old link has. Each alias points straight
	 * at a current recurrence ID, so dropping one doesn't affect another.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $aliases Old recurrence IDs to current ones.
	 * @param array<string, string> $newest  The newest change's own, the last to go when there are too many.
	 *
	 * @return array<string, string> The aliases to keep, in the same order.
	 */
	protected static function prune( array $aliases, array $newest = array() ): array {
		$today  = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
		$oldest = $today->modify( self::RETENTION )->format( Occurrences::ALL_DAY_KEY_FORMAT );

		// Both forms of recurrence ID start with the date. An all-day one is a numeric key, which PHP makes an int.
		$aliases = array_filter(
			$aliases,
			static fn( int|string $key ): bool => substr( (string) $key, 0, 8 ) >= $oldest,
			ARRAY_FILTER_USE_KEY
		);

		if ( count( $aliases ) <= self::MAX_ALIASES ) {
			return $aliases;
		}

		$distances = array();

		foreach ( array_keys( $aliases ) as $key ) {
			$date              = (int) strtotime( substr( (string) $key, 0, 8 ) . ' UTC' );
			$distances[ $key ] = isset( $newest[ $key ] ) ? -1 : abs( $date - $today->getTimestamp() );
		}

		asort( $distances );

		return array_intersect_key( $aliases, array_slice( $distances, 0, self::MAX_ALIASES, true ) );
	}

	/**
	 * Pair the occurrences only the old schedule has with those only the new one has.
	 *
	 * Those on the same local day go together first, then those in the same week
	 * when both schedules go by the week, in order each time, so a week's
	 * occurrences move together. Any left on a day that keeps none of its
	 * occurrences go to the nearest day with an added one, between the old
	 * schedule's days on either side. A removed occurrence without one keeps its RSVPs. So a schedule
	 * with fewer or more occurrences doesn't move RSVPs weeks away, and no
	 * occurrence is carried onto one the old schedule had, even past the end of a
	 * list cut short.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $before The old schedule's occurrences, in start order.
	 * @param Occurrence[]    $after  The new schedule's occurrences, in start order.
	 * @param Occurrence|null $beyond The old schedule's first occurrence `$before` lacks, by local time, if cut short.
	 * @param callable|null   $gone   Whether an occurrence missing from `$after` is gone from the new schedule too.
	 * @param Rule[]          $rules  Both schedules' rules.
	 *
	 * @return array<string, string> Old recurrence IDs to new ones.
	 */
	protected static function pair(
		array $before,
		array $after,
		?Occurrence $beyond = null,
		?callable $gone = null,
		array $rules = array()
	): array {
		$by_id = static function ( array $occurrences ): array {
			$ids = array();

			// Each ID once, at its first occurrence.
			foreach ( $occurrences as $occurrence ) {
				$ids[ $occurrence->recurrence_id ] ??= $occurrence;
			}

			// In local order, as days are, since rules in distant timezones can start in another order.
			uasort(
				$ids,
				static fn( Occurrence $a, Occurrence $b ): int => self::local_time( $a ) <=> self::local_time( $b )
			);

			return $ids;
		};
		$old   = $by_id( $before );
		$new   = $by_id( $after );
		$left  = array_filter( array_diff_key( $old, $new ), $gone ?? static fn(): bool => true );
		$kept  = array_diff_key( $old, $left );
		// From `$beyond` on, the old list can't tell an added occurrence from one the old schedule has too. By local
		// time, as IDs are, so a change of timezone doesn't let one through.
		$added = array_filter(
			array_diff_key( $new, $old ),
			static fn( Occurrence $occurrence ): bool =>
				! $beyond || self::local_time( $occurrence ) < self::local_time( $beyond )
		);
		$map   = self::match_groups( $left, $added, array( self::class, 'day_number' ) );
		$left  = array_diff_key( $left, $map );
		$added = array_diff_key( $added, array_flip( $map ) );

		if ( $left && $added && self::is_weekly( $rules, $left + $added ) ) {
			$weeks = self::match_groups( $left, $added, self::week_from( self::week_start( $left, $added ) ) );
			$map  += $weeks;
			$left  = array_diff_key( $left, $weeks );
			$added = array_diff_key( $added, array_flip( $weeks ) );
		}

		$days = array_map( array( self::class, 'day_number' ), array_values( $old ) );
		// A day that keeps one of its occurrences didn't move, so times dropped from it have no other day to go to.
		$kept = array_flip( array_map( array( self::class, 'day_number' ), array_values( $kept ) ) );
		$left = array_filter(
			$left,
			static fn( Occurrence $occurrence ): bool => ! isset( $kept[ self::day_number( $occurrence ) ] )
		);

		return $map + self::match_nearest_days( $left, $added, array_values( array_unique( $days ) ) );
	}

	/**
	 * Whether the schedules go by the week where they differ, so a week's occurrences belong together.
	 *
	 * @since TBD
	 *
	 * @param Rule[]       $rules       Both schedules' rules.
	 * @param Occurrence[] $occurrences The occurrences only one schedule has. A rule that ended before them all, or
	 *                                  starts after them all, doesn't count.
	 *
	 * @return bool True when each rule that counts is weekly, daily without a gap, or a single date.
	 */
	protected static function is_weekly( array $rules, array $occurrences ): bool {
		$days = array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->start->format( Rule::DATE_FORMAT ),
			$occurrences
		);

		foreach ( $rules as $rule ) {
			$counts = $days
				&& $rule->starts_on->format( Rule::DATE_FORMAT ) <= max( $days )
				&& ( ! $rule->ends_on || $rule->ends_on->format( Rule::DATE_FORMAT ) >= min( $days ) );
			$weekly = in_array( $rule->frequency, array( null, 'WEEKLY' ), true )
				|| ( 'DAILY' === $rule->frequency && 1 === $rule->interval );

			if ( $counts && ! $weekly ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An occurrence's local date and time, as seconds, so two can be compared whatever their timezones.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return int The seconds from January 1, 1970 to that date and time, both local.
	 */
	protected static function local_time( Occurrence $occurrence ): int {
		return $occurrence->start->getTimestamp() + $occurrence->start->getOffset();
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
		return (int) floor( self::local_time( $occurrence ) / DAY_IN_SECONDS ) - 4;
	}

	/**
	 * What tells an occurrence's week, for weeks that start on a weekday.
	 *
	 * @since TBD
	 *
	 * @param int $start The weekday, from 0 for Monday.
	 *
	 * @return callable The week's number, given the occurrence.
	 */
	protected static function week_from( int $start ): callable {
		return static fn( Occurrence $occurrence ): int =>
			(int) floor( ( self::day_number( $occurrence ) - $start ) / 7 );
	}

	/**
	 * The weekday to start weeks on: Monday, unless weeks from another suit the change better.
	 *
	 * With weeks from Monday, an event that moves from Sundays to Mondays would move
	 * six days earlier, not a day later. `suits_better()` says when to take another.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $removed The removed occurrences by recurrence ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by recurrence ID, in start order.
	 *
	 * @return int The weekday, from 0 for Monday.
	 */
	protected static function week_start( array $removed, array $added ): int {
		$costs = array();

		foreach ( range( 0, 6 ) as $start ) {
			$costs[ $start ] = self::week_cost( $removed, $added, $start );
		}

		$monday = $costs[0];
		$better = array_filter( $costs, static fn( array $cost ): bool => self::suits_better( $cost, $monday ) );

		return $better ? (int) array_search( min( $better ), $better, true ) : 0;
	}

	/**
	 * Whether weeks from another weekday suit a change better than weeks from Monday.
	 *
	 * Only when they match as many occurrences, or one fewer, since the first or last
	 * week can be cut short. Then when they leave fewer of the soonest occurrences
	 * without a match, for at most a day farther on average. Or, leaving as many, when
	 * they move occurrences both less far and less far earlier, or move them all
	 * earlier and at least two days less far on average.
	 *
	 * @since TBD
	 *
	 * @param array{int, float, float, int, int} $cost   The other weekday's cost, from `week_cost()`.
	 * @param array{int, float, float, int, int} $monday Monday's cost.
	 *
	 * @return bool True when they do.
	 */
	protected static function suits_better( array $cost, array $monday ): bool {
		list( $missed, $far, $earlier, $matched, $later ) = $cost;

		if ( $matched < max( 1, $monday[3] - 1 ) || $missed > $monday[0] ) {
			return false;
		}

		if ( $missed < $monday[0] ) {
			return $far <= $monday[1] + 1;
		}

		return ( $far < $monday[1] && $earlier < $monday[2] )
			|| ( 0 === $later && $far <= $monday[1] - 2 );
	}

	/**
	 * How badly weeks that start on a weekday suit a change.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $removed The removed occurrences by recurrence ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by recurrence ID, in start order.
	 * @param int                       $start   The weekday, from 0 for Monday.
	 *
	 * @return array{int, float, float, int, int} How many of the first seven days' removed occurrences go without a
	 *                                            match, how many days the matched ones move on average, in all and
	 *                                            earlier, how many are matched, and how many of those move later.
	 */
	protected static function week_cost( array $removed, array $added, int $start ): array {
		$map     = self::match_groups( $removed, $added, self::week_from( $start ) );
		$pairs   = max( 1, count( $map ) );
		$far     = 0;
		$earlier = 0;
		$later   = 0;

		foreach ( $map as $from => $to ) {
			$days = self::day_number( $added[ $to ] ) - self::day_number( $removed[ $from ] );

			$far     += abs( $days );
			$earlier += max( 0, -$days );
			$later   += (int) ( $days > 0 );
		}

		$days = array_map( array( self::class, 'day_number' ), array_diff_key( $removed, $map ) );
		$soon = $removed ? self::day_number( current( $removed ) ) + 7 : 0;

		// Rounded, so a week cut short at either end doesn't decide between two that suit as well.
		return array(
			count( array_filter( $days, static fn( int $day ): bool => $day < $soon ) ),
			round( $far / $pairs, 1 ),
			round( $earlier / $pairs, 1 ),
			count( $map ),
			$later,
		);
	}

	/**
	 * Pair the removed and added occurrences of each group, such as a day or a week.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $removed The removed occurrences by recurrence ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by recurrence ID, in start order.
	 * @param callable                  $key     An occurrence's group, given the occurrence.
	 *
	 * @return array<string, string> Old recurrence IDs to new ones.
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
	 * @param array<string, Occurrence> $removed The removed occurrences by recurrence ID, in start order.
	 * @param array<string, Occurrence> $added   The added occurrences by recurrence ID, in start order.
	 * @param int[]                     $days    The old schedule's days, in order, from `day_number()`.
	 * @phpstan-param list<int>         $days
	 *
	 * @return array<string, string> Old recurrence IDs to new ones.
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
	 * By local time, since a day's or week's occurrences are grouped by it. Of two
	 * ways with as little, the one that moves an occurrence later.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $removed The removed occurrences, in start order.
	 * @param Occurrence[] $added   The added occurrences, in start order.
	 * @phpstan-param list<Occurrence> $removed
	 * @phpstan-param list<Occurrence> $added
	 *
	 * @return array<string, string> Old recurrence IDs to new ones.
	 */
	protected static function match_in_order( array $removed, array $added ): array {
		$swap  = count( $removed ) > count( $added );
		$short = $swap ? $added : $removed;
		$long  = $swap ? $removed : $added;
		$last  = count( $long );
		$least = array( array_fill( 0, $last + 1, 0 ) );
		$gap   = static fn( int $row, int $column ): int =>
			abs( self::local_time( $short[ $row ] ) - self::local_time( $long[ $column ] ) );

		// The least time for the first so many of the short list, among the first so many of the long one.
		foreach ( array_keys( $short ) as $row ) {
			$least[ $row + 1 ] = array( $row => PHP_INT_MAX );

			for ( $column = $row; $column < $last; $column++ ) {
				$least[ $row + 1 ][ $column + 1 ] = min(
					$least[ $row + 1 ][ $column ],
					$least[ $row ][ $column ] + $gap( $row, $column )
				);
			}
		}

		$map    = array();
		$column = $last;

		// Back from the end, each to the latest added one, or from the earliest removed one, that keeps the least time.
		for ( $row = count( $short ); $row > 0; $row-- ) {
			$total = $least[ $row ][ $column ];

			while (
				$least[ $row ][ $column - 1 ] === $total
				&& ( $swap || $least[ $row - 1 ][ $column - 1 ] + $gap( $row - 1, $column - 1 ) !== $total )
			) {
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
	 * A schedule's first occurrence after a moment, however far off.
	 *
	 * A rule's occurrences can be further apart than `WINDOW`, such as every six
	 * years, so a rule without one that soon is asked for its next date, which has
	 * no such limit.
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

			if ( ! $found ) {
				// The rule's dates are local ones at midnight UTC, so the day after the moment's local date.
				$local = $after->setTimezone( $rule->timezone )->format( Rule::DATE_FORMAT );
				$day   = ( new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' );
				$day   = $rule->next_date( $day );
				$early = $day?->modify( sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS ) );
				$late  = $early?->modify( '+3 days' );
				$found = $early && $late
					? $rule->starting( $early, $late, $post_id, Event_Status::STATUS_SCHEDULED, 1 )
					: array();
				$found = $found[0] ?? null;
			}

			$first = $found && ( ! $first || $found->start < $first->start ) ? $found : $first;
		}

		return $first;
	}

	/**
	 * The occurrence with the earliest local time among each rule's first one after a moment.
	 *
	 * Rules can have different timezones, so the first of a schedule's occurrences
	 * after a moment isn't always the one with the earliest local time.
	 *
	 * @since TBD
	 *
	 * @param Rule[]            $rules   The schedule.
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $after   The moment.
	 *
	 * @return Occurrence|null The occurrence, or null when the schedule has none later.
	 */
	protected static function first_unlisted( array $rules, int $post_id, DateTimeImmutable $after ): ?Occurrence {
		$first = null;

		foreach ( $rules as $rule ) {
			$found = self::first_after( array( $rule ), $post_id, $after );

			if ( $found && ( ! $first || self::local_time( $found ) < self::local_time( $first ) ) ) {
				$first = $found;
			}
		}

		return $first;
	}

	/**
	 * The recurrence ID of a schedule's first occurrence.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $rules   The schedule.
	 * @param int    $post_id The event post ID.
	 *
	 * @return string|null The recurrence ID, or null without rules.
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
