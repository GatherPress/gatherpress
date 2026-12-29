<?php
/**
 * How long a repeating event's timed dates last.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Status;

/**
 * Class Length.
 *
 * Works out a rule's length from an event's dates, which show an end in the hour the clocks skip as a later time.
 *
 * @since TBD
 */
final class Length {

	/**
	 * The minutes by the clock that timed dates last.
	 *
	 * An end in the hour the clocks skip is saved as the time after it, so an event from 10:30 pm to
	 * 2:30 am shows 3:30 am on that night. Dates the schedule already gives keep its
	 * length, or saving them again would make every occurrence longer.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event's post ID, or 0.
	 * @param string $start    The local start, as `Y-m-d H:i:s`.
	 * @param string $end      The local end, as `Y-m-d H:i:s`.
	 * @param string $timezone The timezone.
	 *
	 * @return int The minutes, zero when the end is before the start.
	 */
	public static function of_dates( int $post_id, string $start, string $end, string $timezone ): int {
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
				return $rule->duration;
			}
		}

		return max( 0, Clock::minutes_between( $start, $end ) );
	}
}
