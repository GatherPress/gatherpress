<?php
/**
 * The new date of one occurrence of a repeating event.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Rsvp\Lock;
use WP_Post;

/**
 * Class Move.
 *
 * An occurrence can have a start and end of its own, such as a meeting pushed
 * back a day, stored as meta on its override. It keeps its recurrence ID, the
 * date its series' schedule gives it, as iCalendar's `RECURRENCE-ID` does, so
 * its RSVPs stay with it. `Schedule` puts it at its new date, and `Permalink`
 * gives its URL that date.
 *
 * @since TBD
 *
 * @phpstan-type Dates array{start: string, end: string}
 */
final class Move {

	/**
	 * The override meta holding the occurrence's own `start` and `end`.
	 *
	 * Local dates and times, in the timezone the schedule gives the occurrence.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const META_KEY = '_gatherpress_occurrence_dates';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The occurrence's override.
	 */
	public function __construct( private readonly WP_Post $override ) {}

	/**
	 * The dates the override sets for its occurrence.
	 *
	 * @since TBD
	 *
	 * @return array<string, string>|null The local `start` and `end`, as `Y-m-d H:i:s`, or null when the occurrence
	 *                                    has the schedule's.
	 * @phpstan-return Dates|null
	 */
	public function own(): ?array {
		$dates = get_post_meta( $this->override->ID, self::META_KEY, true );
		$start = is_array( $dates ) ? $dates['start'] ?? null : null;
		$end   = is_array( $dates ) ? $dates['end'] ?? null : null;

		// Meta can be written by an import, and a date that isn't one can't be shown.
		return $this->is_datetime( $start ) && $this->is_datetime( $end ) && $start < $end
			? array(
				'start' => $start,
				'end'   => $end,
			)
			: null;
	}

	/**
	 * The dates of each occurrence of a series that has published dates of its own.
	 *
	 * @since TBD
	 *
	 * @param int $series_id The event post ID.
	 *
	 * @return array<int|string, array<string, string>> Each occurrence's dates, by its recurrence ID in lowercase.
	 * @phpstan-return array<int|string, Dates>
	 */
	public static function of_occurrences( int $series_id ): array {
		$overrides = Overrides::get_instance()->published( $series_id );

		return array_filter(
			array_map( static fn( WP_Post $override ): ?array => ( new self( $override ) )->own(), $overrides )
		);
	}

	/**
	 * Move the override's occurrence, or put it back at the date the schedule gives it.
	 *
	 * The occurrence shows its new date once the override is published.
	 *
	 * @since TBD
	 *
	 * @param array<string, string>|null $dates The local `start` and `end`, as `Y-m-d H:i:s`, or null for the
	 *                                          schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return bool True if the dates were stored, or false for dates it can't have, a start another occurrence has, an
	 *              occurrence that isn't on the schedule, or while another save of the event holds its lock.
	 */
	public function set( ?array $dates ): bool {
		$write = function () use ( $dates ): bool {
			// A schedule change can have finished while this waited for the lock.
			clean_post_cache( $this->override->ID );
			clean_post_cache( $this->override->post_parent );
			wp_cache_delete( $this->override->post_parent, Overrides::CACHE_GROUP );

			$override  = get_post( $this->override->ID );
			$fresh     = $override ? new self( $override ) : null;
			$scheduled = $fresh?->scheduled();
			$moved     = $scheduled && $dates ? $this->validate( $scheduled, $dates ) : null;

			return $fresh
				&& $scheduled
				&& ( $moved || ! $dates )
				&& ! $fresh->taken_by( $dates )
				&& $this->store( $scheduled, $moved );
		};

		// The email about an earlier move is queued under this lock too, so it can't drop what this one records.
		return (bool) ( new Lock( $this->override->post_parent, 'rules' ) )->run( $write );
	}

	/**
	 * The override's occurrence at dates it could move to.
	 *
	 * @since TBD
	 *
	 * @param array<string, string>|null $dates The local `start` and `end`, or null for the schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return Occurrence|null The occurrence, or null for dates it can't have or when the schedule no longer has it.
	 */
	public function to( ?array $dates ): ?Occurrence {
		$scheduled = $this->scheduled();

		return $scheduled && $dates ? $this->validate( $scheduled, $dates ) : $scheduled;
	}

	/**
	 * The occurrence that already has the start this one would move to.
	 *
	 * An event can't take place twice at one time. An import or a schedule change can still
	 * put two occurrences at one, and those can be saved as long as neither moves.
	 *
	 * @since TBD
	 *
	 * @param array<string, string>|null $dates The local `start` and `end` it moves to, or null for the schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return Occurrence|null The other occurrence, or null when the start is free, or is the one it has.
	 */
	public function taken_by( ?array $dates ): ?Occurrence {
		$moved = $this->to( $dates );
		$now   = Occurrences::of_override( $this->override );

		if ( ! $moved || $now?->start->getTimestamp() === $moved->start->getTimestamp() ) {
			return null;
		}

		$others = array_filter(
			( new Event( $moved->series_post_id ) )->occurrences()->starting_in(
				$moved->start,
				$moved->start->modify( '+1 second' )
			),
			// An all-day occurrence isn't at midnight, where it starts.
			static fn( Occurrence $other ): bool => $other->recurrence_id !== $moved->recurrence_id
				&& $other->is_all_day === $moved->is_all_day
		);

		return array_values( $others )[0] ?? null;
	}

	/**
	 * Store the dates the override's occurrence moves to, or remove them when they are the schedule's.
	 *
	 * @since TBD
	 *
	 * @param Occurrence      $scheduled The occurrence, at the date the schedule gives it.
	 * @param Occurrence|null $moved     The occurrence at its new dates, or null for the schedule's.
	 *
	 * @return bool True if the override has the dates now.
	 */
	private function store( Occurrence $scheduled, ?Occurrence $moved ): bool {
		$own = $moved && ! $moved->is_same_time( $scheduled )
			? array(
				'start' => $moved->start->format( Event::DATETIME_FORMAT ),
				'end'   => $moved->end->format( Event::DATETIME_FORMAT ),
			)
			: null;

		if ( $this->own() === $own ) {
			return true;
		}

		// Meta doesn't change when the override was modified, which a calendar entry's sequence is read from.
		// First, so a move that is stored never lacks it.
		Move_Observer::mark_modified( $this->override->ID );

		if ( $own ) {
			update_post_meta( $this->override->ID, self::META_KEY, $own );
		} else {
			delete_post_meta( $this->override->ID, self::META_KEY );
		}

		return $this->own() === $own;
	}

	/**
	 * The override's occurrence at the date the schedule gives it.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The occurrence, or null for another post or when the schedule no longer has it.
	 */
	public function scheduled(): ?Occurrence {
		$series = Editor::series_of( $this->override );

		// The slug is the recurrence ID in lowercase.
		return $series
			? ( new Event( $series->ID ) )->occurrences()->scheduled( strtoupper( $this->override->post_name ) )
			: null;
	}

	/**
	 * An occurrence at new dates, if it can have them.
	 *
	 * @since TBD
	 *
	 * @param Occurrence   $scheduled The occurrence, at the date the schedule gives it.
	 * @param array<mixed> $dates     The local `start` and `end` asked for.
	 *
	 * @return Occurrence|null The occurrence, or null when they aren't dates, it would end before it starts, or it
	 *                         would last longer than a schedule allows.
	 */
	private function validate( Occurrence $scheduled, array $dates ): ?Occurrence {
		$start = $dates['start'] ?? null;
		$end   = $dates['end'] ?? null;

		if ( ! $this->is_datetime( $start ) || ! $this->is_datetime( $end ) ) {
			return null;
		}

		$moved  = $scheduled->moved_to(
			array(
				'start' => $start,
				'end'   => $end,
			)
		);
		$length = $moved->end->getTimestamp() - $moved->start->getTimestamp();

		return 0 < $length && Rule::MAX_DURATION * MINUTE_IN_SECONDS >= $length ? $moved : null;
	}

	/**
	 * Whether a value is a date and time, as `Y-m-d H:i:s`.
	 *
	 * @since TBD
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool True when it is.
	 *
	 * @phpstan-assert-if-true string $value
	 */
	private function is_datetime( mixed $value ): bool {
		$date = is_string( $value )
			? DateTimeImmutable::createFromFormat( '!' . Event::DATETIME_FORMAT, $value, new DateTimeZone( 'UTC' ) )
			: false;

		// A day or time that isn't one rolls over, so it doesn't read back the same.
		return $date && $date->format( Event::DATETIME_FORMAT ) === $value;
	}
}
