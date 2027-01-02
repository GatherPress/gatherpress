<?php
/**
 * The repeat pattern the event's REST field takes, as a repeat rule.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;

/**
 * Class Pattern.
 *
 * Reads a pattern in the shape `Field` takes it, such as
 * `{ "frequency": "WEEKLY", "weekdays": [ "TH" ] }`.
 *
 * @since TBD
 */
final class Pattern {

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern The pattern.
	 */
	public function __construct( private readonly array $pattern ) {}

	/**
	 * The `RRULE` the pattern describes.
	 *
	 * @since TBD
	 *
	 * @return string The pattern as an `RRULE` string, which `Rule` validates.
	 */
	public function rrule(): string {
		$parts    = array( 'FREQ=' . strtoupper( (string) ( $this->pattern['frequency'] ?? '' ) ) );
		$interval = (int) ( $this->pattern['interval'] ?? 1 );
		$ordinal  = $this->pattern['ordinal_weekday'] ?? null;
		$week     = (string) ( $this->pattern['week_start'] ?? 'MO' );

		if ( 1 < $interval ) {
			$parts[] = 'INTERVAL=' . $interval;
		}

		if ( ! empty( $this->pattern['weekdays'] ) && is_array( $this->pattern['weekdays'] ) ) {
			$parts[] = 'BYDAY=' . implode( ',', array_map( 'strval', $this->pattern['weekdays'] ) );
		} elseif ( is_array( $ordinal ) && 2 === count( $ordinal ) ) {
			$parts[] = 'BYDAY=' . (int) $ordinal[0] . strtoupper( (string) $ordinal[1] );
		} elseif ( ! empty( $this->pattern['month_day'] ) ) {
			$parts[] = 'BYMONTHDAY=' . (int) $this->pattern['month_day'];
		}

		// Written the way `Rule::rrule()` writes it, so an unchanged pattern compares equal.
		if ( 'FREQ=WEEKLY' === $parts[0] && 'MO' !== $week ) {
			$parts[] = 'WKST=' . $week;
		}

		return implode( ';', $parts );
	}

	/**
	 * Whether the pattern names the days it repeats on, where its frequency needs them.
	 *
	 * @since TBD
	 *
	 * @return bool True for a daily or yearly pattern, or a weekly or monthly one with its days.
	 */
	public function names_its_days(): bool {
		return match ( strtoupper( (string) ( $this->pattern['frequency'] ?? '' ) ) ) {
			'WEEKLY'  => ! empty( $this->pattern['weekdays'] ),
			'MONTHLY' => ! empty( $this->pattern['month_day'] ) || ! empty( $this->pattern['ordinal_weekday'] ),
			default   => true,
		};
	}

	/**
	 * The pattern moved to a new first date, when its day is still the one its first date gives.
	 *
	 * A weekly pattern on its first date's weekday, or a monthly one on its
	 * first date's day or nth weekday, follows a moved first date. A day the
	 * author picked apart from the first date's stays.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $before The first date it was given for.
	 * @param DateTimeImmutable $after  The new first date.
	 *
	 * @return array<string, mixed> The pattern, its day moved where it was the first date's.
	 */
	public function follow_start( DateTimeImmutable $before, DateTimeImmutable $after ): array {
		$pattern = $this->pattern;
		$ordinal = $pattern['ordinal_weekday'] ?? null;

		// Days may come in lowercase, which `Rule` accepts.
		$weekdays = array_map( 'strtoupper', array_map( 'strval', (array) ( $pattern['weekdays'] ?? array() ) ) );

		if ( array( $this->weekday( $before ) ) === $weekdays ) {
			$pattern['weekdays'] = array( $this->weekday( $after ) );
		}

		if ( (int) $before->format( 'j' ) === (int) ( $pattern['month_day'] ?? 0 ) ) {
			$pattern['month_day'] = (int) $after->format( 'j' );
		}

		if ( is_array( $ordinal ) && in_array( $ordinal, $this->ordinals( $before ), true ) ) {
			// The same way of counting: the last weekday stays the last where the new date is the last.
			$counts                     = $this->ordinals( $after );
			$pattern['ordinal_weekday'] = -1 === $ordinal[0] && isset( $counts[1] ) ? $counts[1] : $counts[0];
		}

		return $pattern;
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
	private function weekday( DateTimeImmutable $date ): string {
		return strtoupper( substr( $date->format( 'D' ), 0, 2 ) );
	}

	/**
	 * The `ordinal_weekday` values a date is: its nth weekday of the month, and the last one if it is.
	 *
	 * A fifth weekday is only ever the last, so it counts as `-1`.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $date The date.
	 *
	 * @return array<int, array{0: int, 1: string}> The values.
	 */
	private function ordinals( DateTimeImmutable $date ): array {
		$weekday = $this->weekday( $date );
		$nth     = intdiv( (int) $date->format( 'j' ) - 1, 7 ) + 1;
		$values  = 5 === $nth ? array() : array( array( $nth, $weekday ) );

		if ( (int) $date->format( 'j' ) + 7 > (int) $date->format( 't' ) ) {
			$values[] = array( -1, $weekday );
		}

		return $values;
	}
}
