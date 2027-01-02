<?php
/**
 * One calendar entry of a repeating event: a rule at one of its times of day.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Repeat\Rule;

/**
 * Class Rule_Vevent.
 *
 * An `RRULE` can't say "4:00 PM and 6:30 PM", so a rule with several times of
 * day is an entry for each. A rule also counts its start date when its pattern
 * doesn't, such as one that starts on a Wednesday and repeats on Fridays, which
 * RFC 5545 §3.8.5.3 leaves undefined. That date is an entry of its own, and
 * the repeating one starts on the pattern's first date.
 *
 * @since TBD
 */
final class Rule_Vevent {

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Rule              $rule      The rule.
	 * @param DateTimeImmutable $starts_on The entry's first date, at midnight UTC.
	 * @param string            $time      The time of day, as `H:i`, or an empty string for all day.
	 * @param bool              $repeats   Whether it repeats, or is one date.
	 * @param string            $uid       The `UID` that names it in calendars.
	 */
	private function __construct(
		public readonly Rule $rule,
		private readonly DateTimeImmutable $starts_on,
		private readonly string $time,
		public readonly bool $repeats,
		public readonly string $uid
	) {}

	/**
	 * The entries of an event, in the order they start.
	 *
	 * Each needs a `UID` that stays the same for as long as its rule exists. The
	 * first has the one an event that doesn't repeat has, so a subscriber's copy
	 * becomes the series. Past rules are never rewritten, so it stays the first
	 * once the series is under way. The others add their first local start, which
	 * ending a rule doesn't change.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return self[] The entries, empty for an event that doesn't repeat.
	 */
	public static function all( Event $event ): array {
		$parts = array();

		foreach ( $event->rules()->all() as $rule ) {
			array_push( $parts, ...self::parts_of( $rule ) );
		}

		usort(
			$parts,
			static fn( array $a, array $b ): int =>
				self::local( $a[0], $a[1], $a[2] ) <=> self::local( $b[0], $b[1], $b[2] )
		);

		$base    = 'gatherpress_' . (int) ( $event->post->ID ?? 0 );
		$entries = array();

		foreach ( $parts as list( $rule, $starts_on, $time, $repeats ) ) {
			$start = $base . '_' . self::value( $starts_on, $time );
			$uid   = $entries ? $start : $base;

			// Two rules can start at the same time, such as every Tuesday and the first of each month.
			for ( $i = 2; isset( $entries[ $uid ] ); $i++ ) {
				$uid = $start . '_' . $i;
			}

			$entries[ $uid ] = new self( $rule, $starts_on, $time, $repeats, $uid );
		}

		return array_values( $entries );
	}

	/**
	 * The local start the entry gives an occurrence.
	 *
	 * This is the occurrence's recurrence ID, except for a time a clock change
	 * skips. The recurrence ID has the time after the gap, and an `RRULE` the one in it.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string|null The start, `Ymd\THis`, or `Ymd` for all day. Null when it isn't one of the entry's.
	 */
	public function instance( string $recurrence_id ): ?string {
		$date = DateTimeImmutable::createFromFormat(
			'!Ymd',
			substr( $recurrence_id, 0, 8 ),
			new DateTimeZone( 'UTC' )
		);

		// A skipped local time can move an occurrence onto the next date.
		foreach ( $date ? array( $date, $date->modify( '-1 day' ) ) : array() as $day ) {
			$start = self::local( $this->rule, $day, $this->time );

			if (
				$this->has_date( $day )
				&& Occurrences::recurrence_id( $start, $this->rule->is_all_day ) === $recurrence_id
			) {
				return self::value( $day, $this->time );
			}
		}

		return null;
	}

	/**
	 * The recurrence ID of the entry's first occurrence.
	 *
	 * @since TBD
	 *
	 * @return string The recurrence ID.
	 */
	public function first_id(): string {
		return Occurrences::recurrence_id(
			self::local( $this->rule, $this->starts_on, $this->time ),
			$this->rule->is_all_day
		);
	}

	/**
	 * How far ahead to look for the occurrences that a repeating entry gets wrong.
	 *
	 * As far as the occurrence index goes, and at least a year from the start.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $starts_on The first date to look at, at midnight UTC.
	 *
	 * @return DateTimeImmutable The moment to look until.
	 */
	public static function look_ahead( DateTimeImmutable $starts_on ): DateTimeImmutable {
		return max( Occurrence_Index::get_instance()->horizon(), $starts_on->modify( '+1 year' ) );
	}

	/**
	 * The recurrence IDs of the rule's occurrences that a clock change makes calendars show wrong.
	 *
	 * Calendars give each date of a repeating entry the same length, so an event from 10:00 pm to 4:00 am
	 * would end an hour off on the night the clocks change. They also read a start the clocks show twice
	 * as the first of the two, and PHP picks the second in some timezones, such as Berlin's. Looks as far
	 * ahead as `look_ahead()` from the rule's start.
	 *
	 * @since TBD
	 *
	 * @return string[] The recurrence IDs, none for an all-day rule, which has no times.
	 */
	public function clock_change_ids(): array {
		$rule = $this->rule;

		if ( $rule->is_all_day ) {
			return array();
		}

		$until   = self::look_ahead( $rule->starts_on );
		$changes = $rule->timezone->getTransitions(
			$rule->starts_on->modify( '-1 day' )->getTimestamp(),
			// An occurrence that starts before the end of the span can cross a change after it. The day
			// covers an hour the clocks repeat, which makes one longer than its rule's length.
			$until->modify( sprintf( '+1 day +%d minutes', $rule->duration ) )->getTimestamp()
		);
		$timezone = new Timezone( $rule->timezone );
		$ids      = array();

		// False for a fixed offset. The first entry is the offset at the start of the span, not a change.
		foreach ( array_slice( $changes ? $changes : array(), 1 ) as $index => $change ) {
			$moment = new DateTimeImmutable( '@' . $change['ts'] );
			// When the clocks go back, also those that start while they show the same times again.
			$again = max( 1, $changes[ $index ]['offset'] - $change['offset'] );
			$until = $moment->modify( sprintf( '+%d seconds', $again ) );

			foreach ( $rule->occurrences( $moment, $until, 0, '' ) as $occurrence ) {
				$seconds = $occurrence->end->getTimestamp() - $occurrence->start->getTimestamp();

				if (
					$rule->duration * MINUTE_IN_SECONDS !== $seconds
					|| $timezone->is_second_of_two( $occurrence->start )
				) {
					$ids[] = $occurrence->recurrence_id;
				}
			}
		}

		return $ids;
	}

	/**
	 * The date lines of a repeating entry: its first start and end, its rule, and the dates left out of it.
	 *
	 * @since TBD
	 *
	 * @param string[] $excluded The local starts to leave out, as `instance()` gives them.
	 *
	 * @return string[] The content lines.
	 */
	public function date_lines( array $excluded ): array {
		$timezone = new Timezone( $this->rule->timezone );
		$start    = self::local( $this->rule, $this->starts_on, $this->time );
		$lines    = array(
			$timezone->line( 'DTSTART', self::value( $this->starts_on, $this->time ) ),
			$this->rule->is_all_day
				// The end is the day after the last.
				? $timezone->line(
					'DTEND',
					$this->starts_on->modify( sprintf( '+%d minutes', $this->rule->duration ) )->format( 'Ymd' )
				)
				// The length by the clock, which differs from the first occurrence's when a clock change is in it.
				: $timezone->end_line(
					$start,
					$start->add( new DateInterval( sprintf( 'PT%dM', $this->rule->duration ) ) )
				),
			'RRULE:' . $this->rule->rrule() . $this->until(),
		);

		if ( $excluded ) {
			sort( $excluded );

			$lines[] = $timezone->line( 'EXDATE', implode( ',', $excluded ) );
		}

		return $lines;
	}

	/**
	 * The end of the entry's rule, as part of its `RRULE`.
	 *
	 * RFC 5545 §3.3.10 wants a date for an all-day entry, and a time in UTC for one with a time zone.
	 *
	 * @since TBD
	 *
	 * @return string The part, or an empty string for a rule without an end.
	 */
	private function until(): string {
		$ends_on = $this->rule->ends_on;

		if ( ! $ends_on ) {
			return '';
		}

		return ';UNTIL=' . ( $this->rule->is_all_day
			? $ends_on->format( 'Ymd' )
			: self::local( $this->rule, $ends_on, '23:59:59' )
				->setTimezone( new DateTimeZone( 'UTC' ) )
				->format( 'Ymd\THis\Z' ) );
	}

	/**
	 * Whether the entry has an occurrence on a local date.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date The date, at midnight UTC.
	 *
	 * @return bool True when it has.
	 */
	private function has_date( DateTimeImmutable $date ): bool {
		return $this->repeats
			? $date >= $this->starts_on && $this->rule->next_date( $date )?->getTimestamp() === $date->getTimestamp()
			: $date->getTimestamp() === $this->starts_on->getTimestamp();
	}

	/**
	 * What a rule's entries are made of.
	 *
	 * @since TBD
	 *
	 * @param Rule $rule The rule.
	 *
	 * @return array<int, array{0: Rule, 1: DateTimeImmutable, 2: string, 3: bool}> Each entry's rule, first date, time
	 *                                                                              of day and whether it repeats.
	 */
	private static function parts_of( Rule $rule ): array {
		$repeats_from = $rule->first_pattern_date();
		$dates        = array();
		$parts        = array();

		if ( $repeats_from?->getTimestamp() !== $rule->starts_on->getTimestamp() ) {
			$dates[] = array( $rule->starts_on, false );
		}

		// A rule can end before its pattern's first date.
		if ( $repeats_from && ( ! $rule->ends_on || $repeats_from <= $rule->ends_on ) ) {
			$dates[] = array( $repeats_from, true );
		}

		foreach ( $rule->is_all_day ? array( '' ) : $rule->times as $time ) {
			foreach ( $dates as list( $date, $repeats ) ) {
				$parts[] = array( $rule, $date, $time, $repeats );
			}
		}

		return $parts;
	}

	/**
	 * A date and time of day in a rule's time zone.
	 *
	 * @since TBD
	 *
	 * @param Rule              $rule The rule.
	 * @param DateTimeImmutable $date The date, at midnight UTC.
	 * @param string            $time The time of day, or an empty string for midnight.
	 *
	 * @return DateTimeImmutable The moment.
	 */
	private static function local( Rule $rule, DateTimeImmutable $date, string $time ): DateTimeImmutable {
		return new DateTimeImmutable( trim( $date->format( 'Y-m-d ' ) . $time ), $rule->timezone );
	}

	/**
	 * A date and time of day as iCal writes them, whether or not a clock change skips the time.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date The date.
	 * @param string            $time The time of day, as `H:i`, or an empty string for all day.
	 *
	 * @return string The value, `Ymd\THis` or `Ymd`.
	 */
	private static function value( DateTimeImmutable $date, string $time ): string {
		return $date->format( 'Ymd' ) . ( '' === $time ? '' : 'T' . str_replace( ':', '', $time ) . '00' );
	}
}
