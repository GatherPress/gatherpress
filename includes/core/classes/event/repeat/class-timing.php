<?php
/**
 * The time of day and length a repeating event's timed dates give its rule.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status;

/**
 * Class Timing.
 *
 * Works out a rule's time of day and length from an event's dates. On the night the clocks go forward, the
 * dates show a time in the hour they skip as a later one, which the other occurrences don't have.
 *
 * @since TBD
 */
final class Timing {

	/**
	 * The time of day and the length by the clock that timed dates give a rule.
	 *
	 * A time in the hour the clocks skip is saved as the time after it, so an event at 2:30 am shows
	 * 3:30 am on that night. Dates the schedule already gives keep its time and length, or
	 * saving them again would move or lengthen every occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event's post ID, or 0.
	 * @param string $start    The local start, as `Y-m-d H:i:s`, also one the clocks skip.
	 * @param string $end      The local end, as `Y-m-d H:i:s`.
	 * @param string $timezone The timezone.
	 *
	 * @return array{time: string, duration: int} The time, as `H:i`, and the minutes, zero when the end is before
	 *                                            the start.
	 */
	public static function of_dates( int $post_id, string $start, string $end, string $timezone ): array {
		$dates = array( $start, $end, $timezone );

		// Without a post, `Event` would read the global one.
		foreach ( $post_id ? ( new Event( $post_id ) )->rules()->all() : array() as $rule ) {
			$first = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );
			$given = array(
				$first->start->format( Event::DATETIME_FORMAT ),
				$first->end->format( Event::DATETIME_FORMAT ),
				$rule->timezone->getName(),
			);

			if ( ! $rule->is_all_day && $given === $dates ) {
				return array(
					'time'     => self::time_of( $rule, $first->start ),
					'duration' => $rule->duration,
				);
			}
		}

		return array(
			// Read in UTC, which skips no hour.
			'time'     => ( new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) ) )->format( 'H:i' ),
			'duration' => max( 0, Clock::minutes_between( $start, $end ) ),
		);
	}

	/**
	 * The time of day a rule has for its first occurrence, which can be one the clocks skip.
	 *
	 * @since TBD
	 *
	 * @param Rule              $rule  The rule.
	 * @param DateTimeImmutable $start The occurrence's start.
	 *
	 * @return string The time, as `H:i`.
	 */
	private static function time_of( Rule $rule, DateTimeImmutable $start ): string {
		$day   = $rule->starts_on->format( Rule::DATE_FORMAT );
		$times = array_filter(
			$rule->times,
			static fn( string $time ): bool =>
				( new DateTimeImmutable( $day . ' ' . $time, $rule->timezone ) )->getTimestamp()
					=== $start->getTimestamp()
		);

		return (string) reset( $times );
	}
}
