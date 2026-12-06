<?php
/**
 * The repeat pattern the event's REST field takes, as a repeat rule.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Repeat_Pattern.
 *
 * Reads a pattern in the shape `Repeat_Field` takes it, such as
 * `{ "frequency": "WEEKLY", "weekdays": [ "TH" ] }`.
 *
 * @since TBD
 */
final class Repeat_Pattern {

	/**
	 * The `RRULE` a pattern describes.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern The pattern.
	 *
	 * @return string The pattern as an `RRULE` string, which `Rule` validates.
	 */
	public static function rrule( array $pattern ): string {
		$parts    = array( 'FREQ=' . strtoupper( (string) ( $pattern['frequency'] ?? '' ) ) );
		$interval = (int) ( $pattern['interval'] ?? 1 );
		$ordinal  = $pattern['ordinal_weekday'] ?? null;
		$week     = (string) ( $pattern['week_start'] ?? 'MO' );

		if ( 1 < $interval ) {
			$parts[] = 'INTERVAL=' . $interval;
		}

		if ( ! empty( $pattern['weekdays'] ) && is_array( $pattern['weekdays'] ) ) {
			$parts[] = 'BYDAY=' . implode( ',', array_map( 'strval', $pattern['weekdays'] ) );
		} elseif ( is_array( $ordinal ) && 2 === count( $ordinal ) ) {
			$parts[] = 'BYDAY=' . (int) $ordinal[0] . strtoupper( (string) $ordinal[1] );
		} elseif ( ! empty( $pattern['month_day'] ) ) {
			$parts[] = 'BYMONTHDAY=' . (int) $pattern['month_day'];
		}

		// Written the way `Rule::rrule()` writes it, so an unchanged pattern compares equal.
		if ( 'FREQ=WEEKLY' === $parts[0] && 'MO' !== $week ) {
			$parts[] = 'WKST=' . $week;
		}

		return implode( ';', $parts );
	}

	/**
	 * Whether a pattern names the days it repeats on, where its frequency needs them.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern The pattern.
	 *
	 * @return bool True for a daily or yearly pattern, or a weekly or monthly one with its days.
	 */
	public static function names_its_days( array $pattern ): bool {
		return match ( strtoupper( (string) ( $pattern['frequency'] ?? '' ) ) ) {
			'WEEKLY'  => ! empty( $pattern['weekdays'] ),
			'MONTHLY' => ! empty( $pattern['month_day'] ) || ! empty( $pattern['ordinal_weekday'] ),
			default   => true,
		};
	}
}
