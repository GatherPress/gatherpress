<?php
/**
 * One occurrence of an event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Settings;
use GatherPress\Core\Utility;

/**
 * Class Occurrence.
 *
 * An event post is a series, and an occurrence is one of its occurrences. An event
 * without a repeat rule is a series of one, so it has exactly one occurrence.
 *
 * @since TBD
 */
final class Occurrence {

	/**
	 * Build an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int               $series_post_id The event post the occurrence belongs to.
	 * @param string            $recurrence_id  The occurrence's recurrence ID, which identifies it within its series.
	 * @param DateTimeImmutable $start          The start, in the event's timezone.
	 * @param DateTimeImmutable $end            The end, in the event's timezone.
	 * @param bool              $is_all_day     Whether the occurrence lasts all day.
	 * @param string            $status         The occurrence's status, one of the event status slugs.
	 * @param int               $venue          The ID of the venue term its repeat rule sets, or 0 when the rule
	 *                                          follows the event's venue.
	 */
	public function __construct(
		public readonly int $series_post_id,
		public readonly string $recurrence_id,
		public readonly DateTimeImmutable $start,
		public readonly DateTimeImmutable $end,
		public readonly bool $is_all_day = false,
		public readonly string $status = Event_Status::STATUS_SCHEDULED,
		public readonly int $venue = 0
	) {}

	/**
	 * Whether the occurrence is canceled.
	 *
	 * @since TBD
	 *
	 * @return bool True when the occurrence is canceled.
	 */
	public function is_canceled(): bool {
		return Event_Status::STATUS_CANCELED === $this->status;
	}

	/**
	 * The occurrence with a status.
	 *
	 * @since TBD
	 *
	 * @param string $status The status, one of the event status slugs.
	 *
	 * @return self The occurrence itself when it has the status, or a copy that does.
	 */
	public function with_status( string $status ): self {
		return $status === $this->status ? $this : new self(
			$this->series_post_id,
			$this->recurrence_id,
			$this->start,
			$this->end,
			$this->is_all_day,
			$status,
			$this->venue
		);
	}

	/**
	 * The occurrence at other dates, with the recurrence ID it has.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start, in the event's timezone.
	 * @param DateTimeImmutable $end   The end, in the event's timezone.
	 *
	 * @return self The copy.
	 */
	public function with_dates( DateTimeImmutable $start, DateTimeImmutable $end ): self {
		return new self(
			$this->series_post_id,
			$this->recurrence_id,
			$start,
			$end,
			$this->is_all_day,
			$this->status,
			$this->venue
		);
	}

	/**
	 * The occurrence at the dates its override sets.
	 *
	 * A schedule change can turn all day on or off for an occurrence that
	 * already moved. All day, it lasts the whole of the days it moved to.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $dates The local `start` and `end`, as `Move::own()` gives them.
	 * @phpstan-param array{start: string, end: string} $dates
	 *
	 * @return self The occurrence, with its recurrence ID, at its new dates.
	 */
	public function moved_to( array $dates ): self {
		$timezone = $this->start->getTimezone();
		$start    = new DateTimeImmutable( $dates['start'], $timezone );
		$end      = new DateTimeImmutable( $dates['end'], $timezone );

		return $this->is_all_day
			? $this->with_dates( $start->setTime( 0, 0 ), $end->setTime( 23, 59, 59 ) )
			: $this->with_dates( $start, $end );
	}

	/**
	 * Whether another occurrence starts and ends at the same moments.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $other The other occurrence.
	 *
	 * @return bool True when it does.
	 */
	public function is_same_time( Occurrence $other ): bool {
		return $this->start->getTimestamp() === $other->start->getTimestamp()
			&& $this->end->getTimestamp() === $other->end->getTimestamp();
	}

	/**
	 * Whether anyone is still going to the occurrence, so a move of it is worth telling.
	 *
	 * @since TBD
	 *
	 * @return bool True unless it or its event is canceled, or it has ended.
	 */
	public function is_still_attended(): bool {
		return ! $this->is_canceled()
			&& $this->end->getTimestamp() > time()
			&& Event_Status::STATUS_CANCELED !== Status::of_series( $this->series_post_id );
	}

	/**
	 * The occurrence's start, as the event's date blocks show it.
	 *
	 * GatherPress's date format, then its time format unless the occurrence
	 * lasts all day, so two occurrences on one day read differently. Like the occurrence
	 * blocks, a timed start is shown in the viewer's timezone and time format
	 * when they set one, and an all-day occurrence in the event's own.
	 *
	 * @since TBD
	 *
	 * @return string The start, such as "December 11, 2026 7:00 pm", or empty when the formats are.
	 */
	public function label(): string {
		$settings = Settings::get_instance();
		$format   = (string) apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) );
		$zone     = $this->start->getTimezone();

		if ( ! $this->is_all_day ) {
			$format .= ' ' . (string) apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) );
			$zone    = self::viewer_timezone( $zone );
		}

		/** This filter is documented in includes/core/classes/event/class-event.php */
		$format = (string) apply_filters( 'gatherpress_datetime_format', $format, 'start', true );

		return trim( (string) wp_date( $format, $this->start->getTimestamp(), $zone ) );
	}

	/**
	 * The timezone to show an event's time in.
	 *
	 * @since TBD
	 *
	 * @param DateTimeZone $zone The event's timezone.
	 *
	 * @return DateTimeZone The viewer's timezone when they set one, or else the event's.
	 */
	public static function viewer_timezone( DateTimeZone $zone ): DateTimeZone {
		/** This filter is documented in includes/core/classes/event/class-event.php */
		$viewer = (string) apply_filters( 'gatherpress_timezone', $zone->getName() );
		$viewer = Utility::maybe_convert_utc_offset( $viewer );

		return in_array( $viewer, Utility::list_timezone_and_utc_offsets(), true )
			? new DateTimeZone( Utility::normalize_timezone_string( $viewer ) )
			: $zone;
	}
}

// Load the short name, `GatherPress\Core\Event\Occurrence`, with the class. PHP doesn't autoload a name it only
// meets in a type declaration, so one using the short name would otherwise refuse an occurrence.
class_exists( 'GatherPress\\Core\\Event\\Occurrence' ); // @codeCoverageIgnore
