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
use GatherPress\Core\Validate;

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
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Event|null $event The event, or null for one not created yet.
	 */
	public function __construct( private readonly ?Event $event ) {}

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
	 * @param string $start      The local start, as `Y-m-d H:i:s`, also one the clocks skip.
	 * @param string $end        The local end, as `Y-m-d H:i:s`.
	 * @param string $timezone   The timezone.
	 * @param bool   $is_all_day Whether the dates are all day, which no timed rule gives.
	 *
	 * @return array{first: DateTimeImmutable, duration: int} The first date and time as entered, in UTC, which skips
	 *                                                        no hour, and the minutes, zero when the end is before
	 *                                                        the start.
	 */
	public function of_dates(
		string $start,
		string $end,
		string $timezone,
		bool $is_all_day = false
	): array {
		$utc   = new DateTimeZone( 'UTC' );
		$rules = $this->event && ! $is_all_day ? $this->event->rules()->all() : array();

		foreach ( $rules as $rule ) {
			$first = $rule->first_occurrence( (int) ( $this->event->post->ID ?? 0 ), Status::STATUS_SCHEDULED );
			$given = array( $first->start->format( Event::DATETIME_FORMAT ), $rule->timezone->getName() );

			if ( ! $rule->is_all_day && array( $start, $timezone ) === $given ) {
				return array(
					'first'    => new DateTimeImmutable(
						$rule->starts_on->format( Rule::DATE_FORMAT ) . ' ' . $this->time_of( $rule, $first->start ),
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
	 * The first date and time the event is saved with, as entered.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable|null The date and time, in UTC, or null without saved dates.
	 */
	public function saved_first(): ?DateTimeImmutable {
		if ( ! $this->event ) {
			return null;
		}

		$saved = $this->event->get_saved_datetime();
		$start = $saved['datetime_start'];

		if ( '' === $start ) {
			return null;
		}

		$post_id  = (int) ( $this->event->post->ID ?? 0 );
		$timezone = Utility::normalize_timezone_string( $this->event->get_timezone() );

		// An event that doesn't repeat yet has its start as entered only in its meta.
		$meta    = json_decode( (string) get_post_meta( $post_id, 'gatherpress_datetime', true ), true );
		$entered = is_array( $meta ) ? (string) ( $meta['dateTimeStart'] ?? '' ) : '';

		if ( Validate::datetime( $entered ) ) {
			$shown = new DateTimeImmutable( $entered, new DateTimeZone( $timezone ) );
			$start = $shown->format( Event::DATETIME_FORMAT ) === $start ? $entered : $start;
		}

		return $this->of_dates( $start, $saved['datetime_end'], $timezone )['first'];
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
	private function time_of( Rule $rule, DateTimeImmutable $start ): string {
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
