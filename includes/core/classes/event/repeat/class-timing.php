<?php
/**
 * The first date, time of day and length a repeating event's dates give its rule.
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
use GatherPress\Core\Utility;

/**
 * Class Timing.
 *
 * Works out a rule's first date, time of day and length from an event's dates. On the night the clocks go forward, the
 * dates show a time in the hour they skip as a later one, which the other occurrences don't have.
 *
 * @since TBD
 */
final class Timing {

	/**
	 * The first date and time, and the length by the clock, that an event's dates give a rule.
	 *
	 * A time in the hour the clocks skip is saved as the time after it, so an event at 2:30 am shows
	 * 3:30 am on that night. In Nuuk that hour ends at midnight, so the date is a day later too.
	 * A start the schedule already gives keeps its date and time, and with the same end its length, or
	 * saving them again would move or lengthen every occurrence.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event's post ID, or 0.
	 * @param string $start    The local start, as `Y-m-d H:i:s`, also one the clocks skip.
	 * @param string $end      The local end, as `Y-m-d H:i:s`.
	 * @param string $timezone The timezone.
	 *
	 * @return array{first: DateTimeImmutable, duration: int} The first date and time as entered, in UTC, which skips
	 *                                                        no hour, and the minutes, zero when the end is before
	 *                                                        the start.
	 */
	public static function of_dates( int $post_id, string $start, string $end, string $timezone ): array {
		$utc = new DateTimeZone( 'UTC' );

		// Without a post, `Event` would read the global one.
		foreach ( $post_id ? ( new Event( $post_id ) )->rules()->all() : array() as $rule ) {
			$first = $rule->first_occurrence( $post_id, Status::STATUS_SCHEDULED );
			$given = array( $first->start->format( Event::DATETIME_FORMAT ), $rule->timezone->getName() );

			if ( ! $rule->is_all_day && array( $start, $timezone ) === $given ) {
				return array(
					'first'    => new DateTimeImmutable(
						$rule->starts_on->format( Rule::DATE_FORMAT ) . ' ' . self::time_of( $rule, $first->start ),
						$utc
					),
					// Another end changes the length, not the start.
					'duration' => $first->end->format( Event::DATETIME_FORMAT ) === $end
						? $rule->duration
						: max( 0, Clock::minutes_between( $start, $end ) ),
				);
			}
		}

		return array(
			'first'    => new DateTimeImmutable( $start, $utc ),
			'duration' => max( 0, Clock::minutes_between( $start, $end ) ),
		);
	}

	/**
	 * The first date and time an event is saved with, as entered.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return DateTimeImmutable|null The date and time, in UTC, or null for an event without dates.
	 */
	public static function saved_first( Event $event ): ?DateTimeImmutable {
		$saved = $event->get_saved_datetime();

		return '' === $saved['datetime_start'] ? null : self::of_dates(
			(int) ( $event->post->ID ?? 0 ),
			$saved['datetime_start'],
			$saved['datetime_end'],
			Utility::normalize_timezone_string( $event->get_timezone() )
		)['first'];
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
