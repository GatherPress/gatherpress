<?php
/**
 * One repeat rule of an event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use Generator;

/**
 * Class Rule.
 *
 * One row of an event's `gatherpress_rule` meta: a start date, an optional end
 * date, a date pattern from a strict subset of RFC 5545 `RRULE`, the times of
 * day, a timezone and a duration. It turns the pattern into occurrences.
 *
 * Calendar arithmetic runs on dates at midnight UTC, which has no daylight
 * saving, and each occurrence is built from its own local date and time, so a
 * clock change on one date never shifts the dates after it.
 *
 * @since TBD
 *
 * @phpstan-type RulePattern array{
 *     frequency: ?string,
 *     interval: int,
 *     weekdays: string[],
 *     ordinal_weekday: ?array{0: int, 1: string},
 *     month_day: ?int,
 *     week_start: string
 * }
 */
final class Rule {

	/**
	 * Date format for local dates in a rule.
	 *
	 * @since TBD
	 * @var string
	 */
	const DATE_FORMAT = 'Y-m-d';

	/**
	 * Years after which every Gregorian calendar pattern repeats.
	 *
	 * Searches for a pattern date stop after this span, so a pattern that can
	 * never match, such as the 30th of February, can't loop forever.
	 *
	 * @since TBD
	 * @var int
	 */
	const CYCLE_YEARS = 400;

	/**
	 * Most dates a single expansion returns.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_DATES = 1000;

	/**
	 * Longest an occurrence can last, in minutes: 366 days.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_DURATION = 527040;

	/**
	 * Largest `INTERVAL` a rule accepts.
	 *
	 * Keeps period arithmetic within integers: a huge interval would push a
	 * date past what PHP can represent.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_INTERVAL = 1000;

	/**
	 * Most times of day a rule accepts by default: one an hour.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_TIMES = 24;

	/**
	 * The date pattern: `DAILY`, `WEEKLY`, `MONTHLY`, `YEARLY`, or null for one date.
	 *
	 * @since TBD
	 * @var string|null
	 */
	public readonly ?string $frequency;

	/**
	 * How many periods apart the dates are.
	 *
	 * @since TBD
	 * @var int
	 */
	public readonly int $interval;

	/**
	 * For `WEEKLY`, the weekdays (`MO` to `SU`), in week order.
	 *
	 * @since TBD
	 * @var string[]
	 */
	public readonly array $weekdays;

	/**
	 * For `WEEKLY`, the weekday (`MO` to `SU`) each week starts on, from `WKST`.
	 *
	 * It decides which dates share a week when the interval is more than one.
	 *
	 * @since TBD
	 * @var string
	 */
	public readonly string $week_start;

	/**
	 * For `MONTHLY`, an ordinal (1 to 4, or -1 for the last) and a weekday, such as `array( 2, 'FR' )`.
	 *
	 * @since TBD
	 * @var array{0: int, 1: string}|null
	 */
	public readonly ?array $ordinal_weekday;

	/**
	 * For `MONTHLY`, the day of the month.
	 *
	 * @since TBD
	 * @var int|null
	 */
	public readonly ?int $month_day;

	/**
	 * Build a rule. Use `from_meta()` to read one from a meta row.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $starts_on  The first date, at midnight UTC.
	 * @param DateTimeImmutable|null $ends_on    The last date it can produce, at midnight UTC, or null.
	 * @param array<string, mixed>   $pattern    The parsed date pattern, with its defaults filled in.
	 * @param bool                   $is_all_day Whether each occurrence lasts all day.
	 * @param string[]               $times      The local times of day, as `H:i`.
	 * @param DateTimeZone           $timezone   The timezone the dates and times are in.
	 * @param int                    $duration   Minutes, or whole days of 1440 minutes when all day.
	 * @param string                 $change_id  The schedule change that created the rule.
	 * @param int                    $venue      The ID of the venue term its occurrences are at, or 0 for the event's
	 *                                           venue.
	 * @phpstan-param RulePattern $pattern
	 */
	public function __construct(
		public readonly DateTimeImmutable $starts_on,
		public readonly ?DateTimeImmutable $ends_on,
		array $pattern,
		public readonly bool $is_all_day,
		public readonly array $times,
		public readonly DateTimeZone $timezone,
		public readonly int $duration,
		public readonly string $change_id = '',
		public readonly int $venue = 0
	) {
		$this->frequency       = $pattern['frequency'];
		$this->interval        = $pattern['interval'];
		$this->weekdays        = $pattern['weekdays'];
		$this->week_start      = $pattern['week_start'];
		$this->ordinal_weekday = $pattern['ordinal_weekday'];
		$this->month_day       = $pattern['month_day'];
	}

	/**
	 * Read a rule from one row of `gatherpress_rule` meta.
	 *
	 * @since TBD
	 *
	 * @param mixed $row The meta row.
	 *
	 * @return Rule|null The rule, or null if the row is not a valid rule.
	 */
	public static function from_meta( mixed $row ): ?Rule {
		$fields = is_array( $row ) ? self::parse_row( $row ) : null;

		if ( null === $fields ) {
			return null;
		}

		$rule = new self(
			$fields['starts_on'],
			$fields['ends_on'],
			self::with_defaults( $fields['pattern'], $fields['starts_on'] ),
			$fields['is_all_day'],
			$fields['times'],
			$fields['timezone'],
			$fields['duration'],
			is_string( $row['change_id'] ?? null ) ? $row['change_id'] : '',
			is_int( $row['venue'] ?? null ) ? $row['venue'] : 0
		);

		return $rule->can_repeat() ? $rule : null;
	}

	/**
	 * The rule as a meta row, in canonical form.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The row.
	 */
	public function to_meta(): array {
		$row = array(
			'change_id'  => $this->change_id,
			'starts_on'  => $this->starts_on->format( self::DATE_FORMAT ),
			'ends_on'    => $this->ends_on?->format( self::DATE_FORMAT ),
			'rrule'      => $this->rrule(),
			'is_all_day' => $this->is_all_day,
			'times'      => $this->times,
			'timezone'   => $this->timezone->getName(),
			'duration'   => $this->duration,
		);

		// Only a rule with a venue of its own has the key, so one without follows the event's.
		return 0 === $this->venue ? $row : $row + array( 'venue' => $this->venue );
	}

	/**
	 * The rule's first occurrence, which is always on its start date.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The series post ID.
	 * @param string $status  The occurrence status.
	 *
	 * @return Occurrence The first occurrence.
	 */
	public function first_occurrence( int $post_id, string $status ): Occurrence {
		return $this->occurrences_on( $this->starts_on, $post_id, $status )[0];
	}

	/**
	 * The rule's pattern in canonical `RRULE` form, or null for a single date.
	 *
	 * Parts come in a fixed order, so two rules can be compared by this value.
	 *
	 * @since TBD
	 *
	 * @return string|null The pattern, such as `FREQ=MONTHLY;BYDAY=2FR`.
	 */
	public function rrule(): ?string {
		if ( null === $this->frequency ) {
			return null;
		}

		$parts = array( 'FREQ=' . $this->frequency );

		if ( 1 < $this->interval ) {
			$parts[] = 'INTERVAL=' . $this->interval;
		}

		if ( $this->weekdays ) {
			$parts[] = 'BYDAY=' . implode( ',', $this->weekdays );
		} elseif ( $this->ordinal_weekday ) {
			$parts[] = 'BYDAY=' . $this->ordinal_weekday[0] . $this->ordinal_weekday[1];
		} elseif ( null !== $this->month_day ) {
			$parts[] = 'BYMONTHDAY=' . $this->month_day;
		}

		// Monday is the default, so only another week start is written.
		if ( 'WEEKLY' === $this->frequency && 'MO' !== $this->week_start ) {
			$parts[] = 'WKST=' . $this->week_start;
		}

		return implode( ';', $parts );
	}

	/**
	 * The occurrences that overlap a range, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from    Start of the range.
	 * @param DateTimeInterface $to      End of the range, exclusive.
	 * @param int               $post_id The event post ID.
	 * @param string            $status  The event status slug each occurrence takes.
	 * @param int               $limit   The most occurrences to return, earliest first.
	 *
	 * @return Occurrence[] The occurrences.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	public function occurrences(
		DateTimeInterface $from,
		DateTimeInterface $to,
		int $post_id,
		string $status,
		int $limit = PHP_INT_MAX
	): array {
		return $this->collect( $from, $to, $post_id, $status, $limit, true );
	}

	/**
	 * The occurrences that start in a range, in start order.
	 *
	 * Unlike `occurrences()`, one that started earlier and still runs isn't
	 * included, so a caller paging by start always moves forward.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from    Start of the range.
	 * @param DateTimeInterface $to      End of the range, exclusive.
	 * @param int               $post_id The event post ID.
	 * @param string            $status  The event status slug each occurrence takes.
	 * @param int               $limit   The most occurrences to return, earliest first.
	 *
	 * @return Occurrence[] The occurrences.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	public function starting(
		DateTimeInterface $from,
		DateTimeInterface $to,
		int $post_id,
		string $status,
		int $limit = PHP_INT_MAX
	): array {
		return $this->collect( $from, $to, $post_id, $status, $limit, false );
	}

	/**
	 * The occurrences in a range, by overlap or by start, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from        Start of the range.
	 * @param DateTimeInterface $to          End of the range, exclusive.
	 * @param int               $post_id     The event post ID.
	 * @param string            $status      The event status slug each occurrence takes.
	 * @param int               $limit       The most occurrences to return, earliest first.
	 * @param bool              $overlapping True for those that overlap the range, false for those that start in it.
	 *
	 * @return Occurrence[] The occurrences.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	protected function collect(
		DateTimeInterface $from,
		DateTimeInterface $to,
		int $post_id,
		string $status,
		int $limit,
		bool $overlapping
	): array {
		$occurrences = array();
		$dates       = 0;
		$full        = false;
		$before      = 0;
		$last        = $this->local_date( $to );
		// An occurrence that started before the range can still overlap it, and a
		// skipped local time can move one from the date before into the range.
		$first = $this->local_date( $from )->modify( sprintf( '-%d days', $overlapping ? $this->lookback_days() : 1 ) );

		// Only dates that add an occurrence count toward MAX_DATES, so the scan also
		// allows for the lookback dates, the range's partial ends and one more date.
		foreach ( $this->dates_from( $first, self::MAX_DATES + $this->lookback_days() + 3 ) as $date ) {
			if ( $date > $last ) {
				break;
			}

			$added = 0;

			foreach ( $this->occurrences_on( $date, $post_id, $status ) as $occurrence ) {
				// A day a timezone skipped, such as Samoa's 2011-12-30, lands on the next one.
				$id      = $occurrence->recurrence_id . '|' . $occurrence->start->getTimestamp();
				$reaches = $overlapping ? $occurrence->end >= $from : $occurrence->start >= $from;

				if ( $occurrence->start < $to && $reaches && ! isset( $occurrences[ $id ] ) ) {
					$occurrences[ $id ] = $occurrence;
					$added              = 1;
				}
			}

			$dates += $added;

			// A skipped local time can move a date's last showtimes past the next
			// date's first ones, so once full, read one more date before cutting.
			if ( $full ) {
				break;
			}

			$full   = count( $occurrences ) >= $limit || self::MAX_DATES <= $dates;
			$before = count( $occurrences );
		}

		$occurrences = array_values( $occurrences );

		if ( $full && $before ) {
			$occurrences = self::cut( $occurrences, $before );
		}

		usort( $occurrences, array( Occurrences::class, 'compare_start' ) );

		return array_slice( $occurrences, 0, $limit );
	}

	/**
	 * Keep the occurrences that start by the latest of the first ones found.
	 *
	 * The occurrences after those come from one more date, read so a showtime
	 * a skipped local time moved earlier isn't left out. Only the ones that
	 * start before the cut are kept, so the result has no gaps.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences, in the order their dates were read.
	 * @param int          $count       How many were found before the extra date, at least one.
	 *
	 * @return Occurrence[] The occurrences that start by the cut.
	 */
	protected static function cut( array $occurrences, int $count ): array {
		$cut = $occurrences[0]->start;

		foreach ( array_slice( $occurrences, 1, $count - 1 ) as $occurrence ) {
			$cut = max( $cut, $occurrence->start );
		}

		return array_values(
			array_filter( $occurrences, static fn( Occurrence $occurrence ): bool => $occurrence->start <= $cut )
		);
	}

	/**
	 * The occurrence a recurrence ID names, or null if the rule doesn't produce it.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The recurrence ID, `Ymd\THis` or `Ymd` when all day.
	 * @param int    $post_id       The event post ID.
	 * @param string $status        The event status slug the occurrence takes.
	 *
	 * @return Occurrence|null The occurrence.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	public function find( string $recurrence_id, int $post_id, string $status ): ?Occurrence {
		$ymd  = substr( $recurrence_id, 0, 8 );
		$date = DateTimeImmutable::createFromFormat( '!Ymd', $ymd, new DateTimeZone( 'UTC' ) );

		// The round trip rejects overflowing IDs such as 99991299, which land past year 9999.
		if ( ! $date || $date->format( 'Ymd' ) !== $ymd ) {
			return null;
		}

		// A skipped local time can move an occurrence onto the next date, so the date before can produce the ID.
		foreach ( array( $date, $date->modify( '-1 day' ) ) as $day ) {
			$next       = $this->next_date( $day )?->format( self::DATE_FORMAT );
			$candidates = $next === $day->format( self::DATE_FORMAT )
				? $this->occurrences_on( $day, $post_id, $status )
				: array();

			foreach ( $candidates as $occurrence ) {
				if ( $occurrence->recurrence_id === $recurrence_id ) {
					return $occurrence;
				}
			}
		}

		return null;
	}

	/**
	 * The first occurrence that hasn't ended by a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $now     The moment.
	 * @param int               $post_id The event post ID.
	 * @param string            $status  The event status slug the occurrence takes.
	 *
	 * @return Occurrence|null The occurrence, or null if every occurrence has ended.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	public function next_occurrence( DateTimeInterface $now, int $post_id, string $status ): ?Occurrence {
		$first = $this->local_date( $now )->modify( sprintf( '-%d days', $this->lookback_days() ) );

		return $this->pick(
			$this->dates_from( $first ),
			static fn( Occurrence $occurrence ): bool => $occurrence->end >= $now,
			false,
			$post_id,
			$status
		);
	}

	/**
	 * The last occurrence that ended before a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $now     The moment.
	 * @param int               $post_id The event post ID.
	 * @param string            $status  The event status slug the occurrence takes.
	 *
	 * @return Occurrence|null The occurrence, or null if none has ended.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	public function previous_occurrence( DateTimeInterface $now, int $post_id, string $status ): ?Occurrence {
		return $this->pick(
			$this->dates_before( $this->local_date( $now ) ),
			static fn( Occurrence $occurrence ): bool => $occurrence->end < $now,
			true,
			$post_id,
			$status
		);
	}

	/**
	 * The first date the rule produces on or after a date.
	 *
	 * The start date always counts, as RFC 5545 counts `DTSTART`, and the end
	 * date is the last that can. No date is past `Year_Limit::MAX_YEAR`, so a
	 * rule without an end date stops there.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 *
	 * @return DateTimeImmutable|null The date at midnight UTC, or null if there is none.
	 */
	public function next_date( DateTimeImmutable $date ): ?DateTimeImmutable {
		if ( $date <= $this->starts_on ) {
			$next = $this->starts_on;
		} else {
			$next = $this->next_pattern_date( $date );
		}

		return ( $next && $next <= $this->last_date() ) ? $next : null;
	}

	/**
	 * The first date the rule's pattern gives, which can be later than its start date.
	 *
	 * The rule counts its start date even when its pattern doesn't, such as one
	 * that starts on a Wednesday and repeats on Fridays. It can also be after
	 * the rule's end date.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable|null The date at midnight UTC, or null for a rule without a pattern.
	 */
	public function first_pattern_date(): ?DateTimeImmutable {
		return $this->next_pattern_date( $this->starts_on );
	}

	/**
	 * The last date the rule produces on or before a date.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 *
	 * @return DateTimeImmutable|null The date at midnight UTC, or null if there is none.
	 */
	public function previous_date( DateTimeImmutable $date ): ?DateTimeImmutable {
		$date = min( $date, $this->last_date() );

		if ( $date < $this->starts_on ) {
			return null;
		}

		$previous = $this->previous_pattern_date( $date );

		return ( $previous && $previous > $this->starts_on ) ? $previous : $this->starts_on;
	}

	/**
	 * The last date the rule can produce: its end date, or the last day of `Year_Limit::MAX_YEAR` if that is earlier.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The date at midnight UTC.
	 */
	protected function last_date(): DateTimeImmutable {
		return Year_Limit::cap( $this->ends_on );
	}

	/**
	 * The earliest or latest matching occurrence on a run of dates.
	 *
	 * A skipped local time can move a date's last showtimes onto the next
	 * date, past that date's first ones, so the date after the first match is
	 * read too.
	 *
	 * @since TBD
	 *
	 * @param Generator $dates   The dates, in the order to search.
	 * @param callable  $matches Whether an occurrence qualifies.
	 * @param bool      $latest  True for the latest start, false for the earliest.
	 * @param int       $post_id The event post ID.
	 * @param string    $status  The event status slug the occurrence takes.
	 * @phpstan-param Generator<int, DateTimeImmutable> $dates
	 * @phpstan-param callable( Occurrence ): bool $matches
	 *
	 * @return Occurrence|null The occurrence, or null if none matches.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	protected function pick(
		Generator $dates,
		callable $matches,
		bool $latest,
		int $post_id,
		string $status
	): ?Occurrence {
		$picked = null;
		$extra  = 1;

		foreach ( $dates as $date ) {
			$found     = array_values( array_filter( $this->occurrences_on( $date, $post_id, $status ), $matches ) );
			$candidate = $found ? $found[ $latest ? count( $found ) - 1 : 0 ] : null;
			$later     = $candidate && $picked && $candidate->start > $picked->start;

			if ( $candidate && ( ! $picked || $later === $latest ) ) {
				$picked = $candidate;
			}

			if ( $picked && --$extra < 0 ) {
				break;
			}
		}

		return $picked;
	}

	/**
	 * The rule's dates from a date on, at most `MAX_DATES` of them unless told otherwise.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 * @param int               $max  The most dates to produce.
	 *
	 * @return Generator<int, DateTimeImmutable> The dates at midnight UTC, in order.
	 */
	protected function dates_from( DateTimeImmutable $date, int $max = self::MAX_DATES ): Generator {
		for ( $i = 0; $i < $max; $i++ ) {
			$date = $this->next_date( $date );

			if ( ! $date ) {
				return;
			}

			yield $date;

			$date = $date->modify( '+1 day' );
		}
	}

	/**
	 * The rule's dates from a date back, at most `MAX_DATES` of them.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 *
	 * @return Generator<int, DateTimeImmutable> The dates at midnight UTC, latest first.
	 */
	protected function dates_before( DateTimeImmutable $date ): Generator {
		for ( $i = 0; $i < self::MAX_DATES; $i++ ) {
			$date = $this->previous_date( $date );

			if ( ! $date ) {
				return;
			}

			yield $date;

			$date = $date->modify( '-1 day' );
		}
	}

	/**
	 * Whether the pattern produces a date after the start date.
	 *
	 * A rule without a pattern is one date and always valid. One whose pattern
	 * finds nothing within a Gregorian cycle never will.
	 *
	 * @since TBD
	 *
	 * @return bool True when the rule is usable.
	 */
	protected function can_repeat(): bool {
		return null === $this->frequency || null !== $this->next_pattern_date( $this->starts_on->modify( '+1 day' ) );
	}

	/**
	 * The occurrences on one local date, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date    The date at midnight UTC.
	 * @param int               $post_id The event post ID.
	 * @param string            $status  The event status slug the occurrences take.
	 *
	 * @return Occurrence[] One per time of day, or one when all day.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	protected function occurrences_on( DateTimeImmutable $date, int $post_id, string $status ): array {
		$day = $date->format( self::DATE_FORMAT );

		if ( $this->is_all_day ) {
			$start = new DateTimeImmutable( $day . ' 00:00:00', $this->timezone );
			$end   = $start->modify( sprintf( '+%d days', $this->span_days() - 1 ) )->setTime( 23, 59, 59 );

			return array(
				new Occurrence(
					$post_id,
					Occurrences::recurrence_id( $start, true ),
					$start,
					$end,
					true,
					$status,
					$this->venue
				),
			);
		}

		$occurrences = array();

		foreach ( $this->times as $time ) {
			// Built from the local date and time, so PHP moves a time in a
			// spring-forward gap to after it and picks the first of a repeated hour.
			// Adding an interval counts elapsed time across a clock change, where
			// modify() would count wall-clock minutes. A spring-forward gap can
			// put two showtimes at one instant with one ID; it is kept once below.
			$start         = new DateTimeImmutable( $day . ' ' . $time, $this->timezone );
			$end           = $start->add( new DateInterval( sprintf( 'PT%dM', $this->duration ) ) );
			$recurrence_id = Occurrences::recurrence_id( $start );
			$occurrences[] = new Occurrence( $post_id, $recurrence_id, $start, $end, false, $status, $this->venue );
		}

		// A spring-forward gap can move an earlier time past a later one, or onto it.
		usort( $occurrences, array( Occurrences::class, 'compare_start' ) );

		$unique = array();

		foreach ( $occurrences as $occurrence ) {
			$unique[ $occurrence->recurrence_id . '|' . $occurrence->start->getTimestamp() ] ??= $occurrence;
		}

		return array_values( $unique );
	}

	/**
	 * How many days an occurrence can reach back across, at least one.
	 *
	 * @since TBD
	 *
	 * @return int The days.
	 */
	protected function span_days(): int {
		return max( 1, (int) ceil( $this->duration / 1440 ) );
	}

	/**
	 * How many days back an occurrence still running can have started.
	 *
	 * A timed occurrence's end counts elapsed time, so a clock change can push
	 * it a day past what its duration in days suggests.
	 *
	 * @since TBD
	 *
	 * @return int The number of days.
	 */
	protected function lookback_days(): int {
		return $this->span_days() + ( $this->is_all_day ? 0 : 1 );
	}

	/**
	 * A moment's local date in the rule's timezone, at midnight UTC.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $moment The moment.
	 *
	 * @return DateTimeImmutable The date.
	 */
	protected function local_date( DateTimeInterface $moment ): DateTimeImmutable {
		$local = DateTimeImmutable::createFromInterface( $moment )->setTimezone( $this->timezone );

		// Set from numbers, because PHP can't parse the date string of a moment past year 9999.
		return self::utc_date( '1970-01-01' )->setDate(
			(int) $local->format( 'Y' ),
			(int) $local->format( 'n' ),
			(int) $local->format( 'j' )
		);
	}

	/**
	 * The first pattern date on or after a date, ignoring the start and end dates.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC, on or after the start date.
	 *
	 * @return DateTimeImmutable|null The date, or null if none falls within a Gregorian cycle.
	 */
	protected function next_pattern_date( DateTimeImmutable $date ): ?DateTimeImmutable {
		if ( null === $this->frequency ) {
			return null;
		}

		$period = $this->period_of( $date );
		$period = $period + ( ( $this->interval - ( $period % $this->interval ) ) % $this->interval );
		$limit  = $this->period_limit();

		for ( $i = 0; $i <= $limit; $i++, $period += $this->interval ) {
			foreach ( $this->dates_in_period( $period ) as $candidate ) {
				if ( $candidate >= $date ) {
					return $candidate;
				}
			}
		}

		return null;
	}

	/**
	 * The last pattern date on or before a date, ignoring the end date.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC, on or after the start date.
	 *
	 * @return DateTimeImmutable|null The date, or null if the pattern has none since the start date.
	 */
	protected function previous_pattern_date( DateTimeImmutable $date ): ?DateTimeImmutable {
		if ( null === $this->frequency ) {
			return null;
		}

		$period = $this->period_of( $date );
		$period = $period - ( $period % $this->interval );
		$limit  = $this->period_limit();

		for ( $i = 0; $i <= $limit && 0 <= $period; $i++, $period -= $this->interval ) {
			foreach ( array_reverse( $this->dates_in_period( $period ) ) as $candidate ) {
				if ( $candidate <= $date ) {
					return $candidate;
				}
			}
		}

		return null;
	}

	/**
	 * Which period a date falls in, counted from the start date's period.
	 *
	 * Weeks start on the rule's week start.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 *
	 * @return int The period, zero for the start date's.
	 */
	protected function period_of( DateTimeImmutable $date ): int {
		$start = $this->starts_on;

		return match ( $this->frequency ) {
			'DAILY'   => (int) $start->diff( $date )->format( '%r%a' ),
			'WEEKLY'  => intdiv( (int) $this->week_of( $start )->diff( $this->week_of( $date ) )->format( '%r%a' ), 7 ),
			'MONTHLY' => ( (int) $date->format( 'Y' ) - (int) $start->format( 'Y' ) ) * 12
				+ (int) $date->format( 'n' ) - (int) $start->format( 'n' ),
			default   => (int) $date->format( 'Y' ) - (int) $start->format( 'Y' ),
		};
	}

	/**
	 * How many periods to search before every aligned period has been seen.
	 *
	 * Periods a whole number of intervals from the start repeat their place
	 * in the Gregorian cycle every cycle / gcd( interval, cycle ) steps, so a
	 * pattern with no match in that many steps can never match.
	 *
	 * @since TBD
	 *
	 * @return int The number of periods to search.
	 */
	protected function period_limit(): int {
		// Periods in one 400-year Gregorian cycle: 146097 days, which is a whole number of weeks.
		$cycle = match ( $this->frequency ) {
			'DAILY'   => 146097,
			'WEEKLY'  => 20871,
			'MONTHLY' => self::CYCLE_YEARS * 12,
			default   => self::CYCLE_YEARS,
		};

		return intdiv( $cycle, self::gcd( $this->interval, $cycle ) ) + 1;
	}

	/**
	 * The greatest common divisor of two positive integers.
	 *
	 * @since TBD
	 *
	 * @param int $a A positive integer.
	 * @param int $b A positive integer.
	 *
	 * @return int The greatest common divisor.
	 */
	protected static function gcd( int $a, int $b ): int {
		while ( 0 !== $b ) {
			list( $a, $b ) = array( $b, $a % $b );
		}

		return $a;
	}

	/**
	 * The pattern's dates within one period, in order.
	 *
	 * @since TBD
	 *
	 * @param int $period The period, counted from the start date's.
	 *
	 * @return DateTimeImmutable[] The dates at midnight UTC.
	 */
	protected function dates_in_period( int $period ): array {
		$start = $this->starts_on;

		switch ( $this->frequency ) {
			case 'DAILY':
				return array( $start->modify( sprintf( '%+d days', $period ) ) );

			case 'WEEKLY':
				$first = $this->week_of( $start )->modify( sprintf( '%+d weeks', $period ) );
				$dates = array();

				for ( $offset = 0; $offset < 7; $offset++ ) {
					$date = $first->modify( sprintf( '+%d days', $offset ) );

					if ( in_array( self::weekday( $date ), $this->weekdays, true ) ) {
						$dates[] = $date;
					}
				}

				return $dates;

			case 'MONTHLY':
				$first = $start->modify( 'first day of this month' )->modify( sprintf( '%+d months', $period ) );

				if ( $this->ordinal_weekday ) {
					list( $ordinal, $weekday ) = $this->ordinal_weekday;

					return array( self::ordinal_weekday_in( $first, $ordinal, $weekday ) );
				}

				$year  = (int) $first->format( 'Y' );
				$month = (int) $first->format( 'n' );

				return checkdate( $month, (int) $this->month_day, $year )
					? array( $first->setDate( $year, $month, (int) $this->month_day ) )
					: array();

			default:
				$year = (int) $start->format( 'Y' ) + $period;

				return checkdate( (int) $start->format( 'n' ), (int) $start->format( 'j' ), $year )
					? array( $start->setDate( $year, (int) $start->format( 'n' ), (int) $start->format( 'j' ) ) )
					: array();
		}
	}

	/**
	 * The nth weekday of a month, or the last when the ordinal is -1.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $first   The first day of the month, at midnight UTC.
	 * @param int               $ordinal 1 to 4, or -1.
	 * @param string            $weekday `MO` to `SU`.
	 *
	 * @return DateTimeImmutable The date. Every month has a 4th of each weekday by the 28th.
	 */
	protected static function ordinal_weekday_in(
		DateTimeImmutable $first,
		int $ordinal,
		string $weekday
	): DateTimeImmutable {
		$offset = (int) array_search( $weekday, Rules::WEEKDAYS, true );

		if ( -1 === $ordinal ) {
			$last = $first->modify( 'last day of this month' );
			$back = ( (int) $last->format( 'N' ) - 1 - $offset + 7 ) % 7;

			return $last->modify( sprintf( '-%d days', $back ) );
		}

		$ahead = ( $offset - ( (int) $first->format( 'N' ) - 1 ) + 7 ) % 7;

		return $first->modify( sprintf( '+%d days', $ahead + 7 * ( $ordinal - 1 ) ) );
	}

	/**
	 * Validate and parse the fields of a meta row.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row The meta row.
	 *
	 * @return array<string, mixed>|null The parsed fields, or null if any is invalid.
	 * @phpstan-return array{
	 *     starts_on: DateTimeImmutable,
	 *     ends_on: ?DateTimeImmutable,
	 *     pattern: RulePattern,
	 *     is_all_day: bool,
	 *     times: string[],
	 *     timezone: DateTimeZone,
	 *     duration: int
	 * }|null
	 */
	protected static function parse_row( array $row ): ?array {
		$starts_on = self::parse_date( $row['starts_on'] ?? null );

		// A rule that starts past the latest year has no date to give.
		if ( ! $starts_on || Year_Limit::is_past( $starts_on ) ) {
			return null;
		}

		$ends_on = null;

		// The end date is optional, but one that is given must be a date on or after the start.
		if ( isset( $row['ends_on'] ) ) {
			$ends_on = self::parse_date( $row['ends_on'] );

			if ( ! $ends_on || $ends_on < $starts_on ) {
				return null;
			}

			// A stored end past the latest year, such as an imported one, reads as the last day of it, so the
			// dates before are kept. `Rules` and the planner refuse such an end in a new rule.
			$ends_on = Year_Limit::cap( $ends_on );
		}

		$timezone = is_string( $row['timezone'] ?? null ) ? $row['timezone'] : '';
		$pattern  = Rrule::parse( $row['rrule'] ?? null );
		$times    = self::parse_times( $row['times'] ?? array() );

		if ( null === $pattern || null === $times || ! Validate::timezone( $timezone ) ) {
			return null;
		}

		// The flag reads as REST reads booleans, so the string 'false' is false.
		$flag       = $row['is_all_day'] ?? false;
		$is_all_day = is_string( $flag )
			? ! in_array( strtolower( $flag ), array( '', '0', 'false' ), true )
			: (bool) $flag;
		$duration   = $row['duration'] ?? null;
		$is_integer = is_int( $duration ) || ( is_string( $duration ) && ctype_digit( $duration ) );
		$duration   = $is_integer ? (int) $duration : -1;

		if ( ! self::is_valid_length( $is_all_day, $times, $duration ) ) {
			return null;
		}

		return array(
			'starts_on'  => $starts_on,
			'ends_on'    => $ends_on,
			'pattern'    => $pattern,
			'is_all_day' => $is_all_day,
			'times'      => $is_all_day ? array() : $times,
			'timezone'   => new DateTimeZone( Utility::normalize_timezone_string( $timezone ) ),
			'duration'   => $duration,
		);
	}

	/**
	 * Whether the times and duration fit the kind of rule.
	 *
	 * A timed rule needs at least one time and a duration of zero or more
	 * minutes. An all-day rule lasts a whole number of days. Neither lasts
	 * longer than `MAX_DURATION`, so a lookup never reaches back years.
	 *
	 * @since TBD
	 *
	 * @param bool     $is_all_day Whether the rule is all day.
	 * @param string[] $times      The times of day.
	 * @param int      $duration   The duration in minutes, -1 when missing.
	 *
	 * @return bool True when they fit.
	 */
	protected static function is_valid_length( bool $is_all_day, array $times, int $duration ): bool {
		if ( self::MAX_DURATION < $duration ) {
			return false;
		}

		if ( $is_all_day ) {
			return 1440 <= $duration && 0 === $duration % 1440;
		}

		return ! empty( $times ) && 0 <= $duration;
	}

	/**
	 * Fill in the parts a pattern leaves out from the start date, as RFC 5545 does.
	 *
	 * A weekly pattern repeats on the start date's weekday, and a monthly one
	 * on its day of the month.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern   The parsed pattern.
	 * @param DateTimeImmutable    $starts_on The start date.
	 * @phpstan-param RulePattern $pattern
	 *
	 * @return array<string, mixed> The pattern with its defaults.
	 * @phpstan-return RulePattern
	 */
	protected static function with_defaults( array $pattern, DateTimeImmutable $starts_on ): array {
		if ( 'WEEKLY' === $pattern['frequency'] && empty( $pattern['weekdays'] ) ) {
			$pattern['weekdays'] = array( self::weekday( $starts_on ) );
		}

		$by_month_day = null === $pattern['month_day'] && null === $pattern['ordinal_weekday'];

		if ( 'MONTHLY' === $pattern['frequency'] && $by_month_day ) {
			$pattern['month_day'] = (int) $starts_on->format( 'j' );
		}

		return $pattern;
	}

	/**
	 * Parse the times of day.
	 *
	 * @since TBD
	 *
	 * @param mixed $times The times, as `H:i` strings.
	 *
	 * @return string[]|null The unique times in order, or null if any is not a valid time
	 *                       or there are more than the limit.
	 */
	protected static function parse_times( mixed $times ): ?array {
		if ( ! is_array( $times ) ) {
			return null;
		}

		foreach ( $times as $time ) {
			if ( ! is_string( $time ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
				return null;
			}
		}

		$times = array_values( array_unique( $times ) );
		sort( $times );

		return count( $times ) > self::max_times() ? null : $times;
	}

	/**
	 * The most times of day a rule accepts.
	 *
	 * @since TBD
	 *
	 * @return int The most times of day.
	 */
	public static function max_times(): int {
		/**
		 * Filters the most times of day a repeat rule accepts.
		 *
		 * Every time of day adds work to each date lookup, so a page that
		 * shows a series slows down as a rule gains times. Raise the limit
		 * for events that need more showtimes a day, such as half-hour
		 * slots. A rule with more times is invalid and adds no dates.
		 *
		 * @since TBD
		 *
		 * @param int $max_times The most times of day, 24 by default.
		 *
		 * @return int The most times of day.
		 */
		return (int) apply_filters( 'gatherpress_event_rule_max_times', self::MAX_TIMES );
	}

	/**
	 * Parse a local date.
	 *
	 * @since TBD
	 *
	 * @param mixed $date The date, as `Y-m-d`.
	 *
	 * @return DateTimeImmutable|null The date at midnight UTC, or null if it is not a real date.
	 */
	protected static function parse_date( mixed $date ): ?DateTimeImmutable {
		if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}

		$parsed = DateTimeImmutable::createFromFormat( '!' . self::DATE_FORMAT, $date, new DateTimeZone( 'UTC' ) );

		// The round trip rejects month 13 and overflowing dates such as 2026-02-31.
		return $parsed && $parsed->format( self::DATE_FORMAT ) === $date ? $parsed : null;
	}

	/**
	 * A `Y-m-d` date at midnight UTC.
	 *
	 * @since TBD
	 *
	 * @param string $date The date.
	 *
	 * @return DateTimeImmutable The date.
	 *
	 * @throws Exception If the date cannot be parsed.
	 */
	protected static function utc_date( string $date ): DateTimeImmutable {
		return new DateTimeImmutable( $date . ' 00:00:00', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The first day of a date's week, by the rule's week start.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date A date at midnight UTC.
	 *
	 * @return DateTimeImmutable The first day.
	 */
	protected function week_of( DateTimeImmutable $date ): DateTimeImmutable {
		$start = (int) array_search( $this->week_start, Rules::WEEKDAYS, true );

		return $date->modify( sprintf( '-%d days', ( (int) $date->format( 'N' ) - 1 - $start + 7 ) % 7 ) );
	}

	/**
	 * A date's weekday code.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date The date.
	 *
	 * @return string `MO` to `SU`.
	 */
	protected static function weekday( DateTimeImmutable $date ): string {
		return Rules::WEEKDAYS[ (int) $date->format( 'N' ) - 1 ];
	}
}
