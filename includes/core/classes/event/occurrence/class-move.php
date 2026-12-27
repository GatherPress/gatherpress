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
use GatherPress\Core\Event\Status as Event_Status;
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
	 * The dates an override sets for its occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return array<string, string>|null The local `start` and `end`, as `Y-m-d H:i:s`, or null when the occurrence
	 *                                    has the schedule's.
	 * @phpstan-return Dates|null
	 */
	public static function own( ?WP_Post $override ): ?array {
		$dates = $override ? get_post_meta( $override->ID, self::META_KEY, true ) : null;
		$start = is_array( $dates ) ? $dates['start'] ?? null : null;
		$end   = is_array( $dates ) ? $dates['end'] ?? null : null;

		// Meta can be written by an import, and a date that isn't one can't be shown.
		return self::is_datetime( $start ) && self::is_datetime( $end ) && $start < $end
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

		return array_filter( array_map( array( self::class, 'own' ), $overrides ) );
	}

	/**
	 * Whether an event repeats, or stopped, which put back its first occurrence after that had moved.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return bool True when it does, or when the one occurrence it has left had dates of its own.
	 */
	public static function has_moves_to_report( Event $event ): bool {
		$left = $event->rules()->all() ? null : $event->occurrences()->primary();

		return ! $left
			|| isset( self::of_occurrences( $left->series_post_id )[ strtolower( $left->recurrence_id ) ] );
	}

	/**
	 * Whether anyone is still going to an occurrence, so its move is worth telling.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence, before it moves.
	 *
	 * @return bool True unless it or its event is canceled, or it has ended.
	 */
	public static function affects_attendees( Occurrence $occurrence ): bool {
		return ! $occurrence->is_canceled()
			&& $occurrence->end->getTimestamp() > time()
			&& Event_Status::STATUS_CANCELED !== Status::of_series( $occurrence->series_post_id );
	}

	/**
	 * An occurrence at the dates its override sets.
	 *
	 * A schedule change can turn all day on or off for an occurrence that
	 * already moved. All day, it lasts the whole of the days it moved to.
	 *
	 * @since TBD
	 *
	 * @param Occurrence            $occurrence The occurrence, at the date the schedule gives it.
	 * @param array<string, string> $dates      The local `start` and `end`.
	 * @phpstan-param Dates $dates
	 *
	 * @return Occurrence The occurrence, with its recurrence ID, at its new dates.
	 */
	public static function apply( Occurrence $occurrence, array $dates ): Occurrence {
		$timezone = $occurrence->start->getTimezone();
		$start    = new DateTimeImmutable( $dates['start'], $timezone );
		$end      = new DateTimeImmutable( $dates['end'], $timezone );

		return $occurrence->is_all_day
			? $occurrence->with_dates( $start->setTime( 0, 0 ), $end->setTime( 23, 59, 59 ) )
			: $occurrence->with_dates( $start, $end );
	}

	/**
	 * Move an override's occurrence, or put it back at the date the schedule gives it.
	 *
	 * The occurrence shows its new date once the override is published.
	 *
	 * @since TBD
	 *
	 * @param WP_Post                    $override The override.
	 * @param array<string, string>|null $dates    The local `start` and `end`, as `Y-m-d H:i:s`, or null for the
	 *                                             schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return bool True if the dates were stored, or false for dates it can't have, a start another occurrence has, an
	 *              occurrence that isn't on the schedule, or while another save of the event holds its lock.
	 */
	public static function set( WP_Post $override, ?array $dates ): bool {
		$write = static function () use ( $override, $dates ): bool {
			// A schedule change can have finished while this waited for the lock.
			clean_post_cache( $override->ID );
			clean_post_cache( $override->post_parent );
			wp_cache_delete( $override->post_parent, Overrides::CACHE_GROUP );

			$fresh     = get_post( $override->ID );
			$scheduled = $fresh ? self::scheduled( $fresh ) : null;
			$moved     = $scheduled && $dates ? self::validate( $scheduled, $dates ) : null;

			return $fresh
				&& $scheduled
				&& ( $moved || ! $dates )
				&& ! self::taken_by( $fresh, $dates )
				&& self::store( $fresh, $scheduled, $moved );
		};

		// The email about an earlier move is queued under this lock too, so it can't drop what this one records.
		return (bool) ( new Lock( $override->post_parent, 'rules' ) )->run( $write );
	}

	/**
	 * An override's occurrence at dates it could move to.
	 *
	 * @since TBD
	 *
	 * @param WP_Post                    $override The override.
	 * @param array<string, string>|null $dates    The local `start` and `end`, or null for the schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return Occurrence|null The occurrence, or null for dates it can't have or when the schedule no longer has it.
	 */
	public static function to( WP_Post $override, ?array $dates ): ?Occurrence {
		$scheduled = self::scheduled( $override );

		return $scheduled && $dates ? self::validate( $scheduled, $dates ) : $scheduled;
	}

	/**
	 * The occurrence that already has the start another one would move to.
	 *
	 * An event can't take place twice at one time. An import or a schedule change can still
	 * put two occurrences at one, and those can be saved as long as neither moves.
	 *
	 * @since TBD
	 *
	 * @param WP_Post                    $override The override of the occurrence that moves.
	 * @param array<string, string>|null $dates    The local `start` and `end` it moves to, or null for the schedule's.
	 * @phpstan-param Dates|null $dates
	 *
	 * @return Occurrence|null The other occurrence, or null when the start is free, or is the one it has.
	 */
	public static function taken_by( WP_Post $override, ?array $dates ): ?Occurrence {
		$moved = self::to( $override, $dates );
		$now   = Occurrences::of_override( $override );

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
	 * Store the dates an override's occurrence moves to, or remove them when they are the schedule's.
	 *
	 * @since TBD
	 *
	 * @param WP_Post         $override  The override.
	 * @param Occurrence      $scheduled The occurrence, at the date the schedule gives it.
	 * @param Occurrence|null $moved     The occurrence at its new dates, or null for the schedule's.
	 *
	 * @return bool True if the override has the dates now.
	 */
	private static function store( WP_Post $override, Occurrence $scheduled, ?Occurrence $moved ): bool {
		$own = $moved && ! self::is_same( $moved, $scheduled )
			? array(
				'start' => $moved->start->format( Event::DATETIME_FORMAT ),
				'end'   => $moved->end->format( Event::DATETIME_FORMAT ),
			)
			: null;

		if ( self::own( $override ) === $own ) {
			return true;
		}

		// Meta doesn't change when the override was modified, which a calendar entry's sequence is read from.
		// First, so a move that is stored never lacks it.
		Move_Observer::mark_modified( $override->ID );

		if ( $own ) {
			update_post_meta( $override->ID, self::META_KEY, $own );
		} else {
			delete_post_meta( $override->ID, self::META_KEY );
		}

		return self::own( $override ) === $own;
	}

	/**
	 * An override's occurrence at the date the schedule gives it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The override.
	 *
	 * @return Occurrence|null The occurrence, or null for another post or when the schedule no longer has it.
	 */
	public static function scheduled( WP_Post $override ): ?Occurrence {
		$series = Editor::series_of( $override );

		// The slug is the recurrence ID in lowercase.
		return $series
			? ( new Event( $series->ID ) )->occurrences()->scheduled( strtoupper( $override->post_name ) )
			: null;
	}

	/**
	 * The occurrence of an event a page shows, at the date the page shows it.
	 *
	 * @since TBD
	 *
	 * @param Event  $event         The event.
	 * @param string $recurrence_id The occurrence's recurrence ID, from the URL.
	 *
	 * @return Occurrence|null The occurrence, or null if the event doesn't have it. A preview shows the date a draft
	 *                         moves it to.
	 */
	public static function shown( Event $event, string $recurrence_id ): ?Occurrence {
		$occurrence = $event->occurrences()->find( $recurrence_id );
		$override   = $occurrence && is_preview()
			? Overrides::get_instance()->find( $occurrence->series_post_id, $recurrence_id )
			: null;
		$dates      = self::own( $override ? Editor::get_instance()->shown( $override ) : null );

		return $occurrence && $dates ? self::apply( $occurrence, $dates ) : $occurrence;
	}

	/**
	 * Whether two occurrences start and end at the same moments.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $a An occurrence.
	 * @param Occurrence $b Another occurrence.
	 *
	 * @return bool True when they do.
	 */
	public static function is_same( Occurrence $a, Occurrence $b ): bool {
		return $a->start->getTimestamp() === $b->start->getTimestamp()
			&& $a->end->getTimestamp() === $b->end->getTimestamp();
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
	private static function validate( Occurrence $scheduled, array $dates ): ?Occurrence {
		$start = $dates['start'] ?? null;
		$end   = $dates['end'] ?? null;

		if ( ! self::is_datetime( $start ) || ! self::is_datetime( $end ) ) {
			return null;
		}

		$moved  = self::apply(
			$scheduled,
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
	private static function is_datetime( mixed $value ): bool {
		$date = is_string( $value )
			? DateTimeImmutable::createFromFormat( '!' . Event::DATETIME_FORMAT, $value, new DateTimeZone( 'UTC' ) )
			: false;

		// A day or time that isn't one rolls over, so it doesn't read back the same.
		return $date && $date->format( Event::DATETIME_FORMAT ) === $value;
	}
}
