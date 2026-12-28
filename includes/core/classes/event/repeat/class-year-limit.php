<?php
/**
 * The latest year a repeat rule's dates can be in.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Class Year_Limit.
 *
 * PHP can't parse a date string with a five-digit year, and code that walks
 * a rule reads years past the dates it asks for. So a rule's dates stop at
 * the end of `MAX_YEAR`, far enough below 9999 that no such read gets there.
 * A new rule can't have a date past it, and a stored end past it, such as an
 * imported one, reads as its last day.
 *
 * @since TBD
 */
final class Year_Limit {

	/**
	 * Latest year a rule's dates can be in.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_YEAR = 9000;

	/**
	 * The last day a rule can have.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable December 31 of `MAX_YEAR`, at midnight UTC.
	 */
	public static function last_day(): DateTimeImmutable {
		return new DateTimeImmutable( self::MAX_YEAR . '-12-31', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The earlier of a date and the last day a rule can have.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable|null $date A date at midnight UTC, or null for none.
	 *
	 * @return DateTimeImmutable The date, or the last day when there is none or it's later.
	 */
	public static function cap( ?DateTimeImmutable $date ): DateTimeImmutable {
		return min( $date ?? self::last_day(), self::last_day() );
	}

	/**
	 * Whether any of the dates is in a year past `MAX_YEAR`.
	 *
	 * @since TBD
	 *
	 * @param mixed ...$dates Dates, as `Y-m-d` strings or date objects, read in their own timezone.
	 *                        Anything else, such as null, isn't past.
	 *
	 * @return bool True when one is past.
	 */
	public static function is_past( mixed ...$dates ): bool {
		foreach ( $dates as $date ) {
			if ( $date instanceof DateTimeInterface ) {
				$date = $date->format( 'Y-m-d' );
			}

			// The year leads the string, so a cast reads it, five digits included.
			if ( is_string( $date ) && self::MAX_YEAR < (int) $date ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Why a date past the latest year can't be used, for the editor to show.
	 *
	 * @since TBD
	 *
	 * @return string The message.
	 */
	public static function message(): string {
		return sprintf(
			/* translators: %d: A year. */
			__( 'A repeating event\'s dates can\'t be after the year %d. Choose an earlier date.', 'gatherpress' ),
			self::MAX_YEAR
		);
	}
}
