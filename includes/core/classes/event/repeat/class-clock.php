<?php
/**
 * Lengths of time as a clock on the wall shows them.
 *
 * @package GatherPress\Core\Event\Repeat
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;

/**
 * Class Clock.
 *
 * A timed rule's length counts time by the clock, so every occurrence ends at
 * the same local time: an event from 10:00 pm to 4:00 am is six hours long, also
 * on the night the clocks change. Both ways are worked out in UTC, where every
 * day has 24 hours, since adding to a local time counts elapsed time, or depends
 * on the PHP version.
 *
 * @since TBD
 */
final class Clock {

	/**
	 * The minutes from one local date and time to another.
	 *
	 * @since TBD
	 *
	 * @param string $start The local start, as `Y-m-d H:i:s`.
	 * @param string $end   The local end, as `Y-m-d H:i:s`.
	 *
	 * @return int The minutes, negative when the end is before the start.
	 */
	public static function minutes_between( string $start, string $end ): int {
		$utc     = new DateTimeZone( 'UTC' );
		$seconds = ( new DateTimeImmutable( $end, $utc ) )->getTimestamp()
			- ( new DateTimeImmutable( $start, $utc ) )->getTimestamp();

		return intdiv( $seconds, 60 );
	}

	/**
	 * The moment the clock shows a number of minutes later.
	 *
	 * Counts from the time the moment has. One that a spring-forward gap moved to
	 * after it counts from there, so the result is never before it.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start   The moment, in the timezone to count in, read from a local time. In an hour
	 *                                   the clocks repeat, that is the one PHP picks, as it does for the end.
	 * @param int               $minutes The minutes, zero or more.
	 *
	 * @return DateTimeImmutable The later moment, in the same timezone.
	 */
	public static function add_minutes( DateTimeImmutable $start, int $minutes ): DateTimeImmutable {
		$local = new DateTimeImmutable( $start->format( Event::DATETIME_FORMAT ), new DateTimeZone( 'UTC' ) );
		$end   = $local->modify( sprintf( '+%d minutes', $minutes ) );

		return new DateTimeImmutable( $end->format( Event::DATETIME_FORMAT ), $start->getTimezone() );
	}
}
