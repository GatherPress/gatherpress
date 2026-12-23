<?php
/**
 * One end of an event's RSVP window, as how long before the event it is.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateInterval;
use DateTimeImmutable;
use GatherPress\Core\Utility;

/**
 * Class Window_Offset.
 *
 * How long before an event starts its RSVPs open, or close: an amount of some unit, such
 * as days. A unit is its length in hours, so both parts are numbers and a unit
 * needs no name to be understood. They are stored together, such as `2*168`
 * for 2 weeks, so the unit someone chose is kept: 2 weeks doesn't come back as
 * 14 days.
 *
 * @since TBD
 */
final class Window_Offset {

	/**
	 * An hour, as a unit.
	 *
	 * @since TBD
	 * @var int
	 */
	public const HOUR = 1;

	/**
	 * A day, as a unit.
	 *
	 * @since TBD
	 * @var int
	 */
	public const DAY = 24;

	/**
	 * A week, as a unit.
	 *
	 * @since TBD
	 * @var int
	 */
	public const WEEK = 168;

	/**
	 * The largest amount, in any unit.
	 *
	 * @since TBD
	 * @var int
	 */
	public const MAX_AMOUNT = 999;

	/**
	 * The longest unit, a year of 365 days.
	 *
	 * @since TBD
	 * @var int
	 */
	public const MAX_UNIT = 8760;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int $amount How many of the unit.
	 * @param int $unit   The unit's length in hours.
	 */
	private function __construct( public readonly int $amount, public readonly int $unit ) {}

	/**
	 * The units to choose from, shortest first.
	 *
	 * @since TBD
	 *
	 * @return array<int, string> Names, keyed by the unit's length in hours.
	 */
	public static function units(): array {
		$hours = array( self::HOUR => __( 'Hours', 'gatherpress' ) );

		/**
		 * Filters the units of the RSVP window, for sites that plan in others, such as fortnights.
		 *
		 * A unit is a number and a name: its length in hours, and its plural.
		 * One made of whole days, such as 336, opens RSVPs at the beginning of
		 * a day and closes them at the end of one. Any other does so at a time
		 * of day. Taking a unit out doesn't change the window of an event using it.
		 *
		 * Hours are always there, since any length can be shown in them.
		 *
		 * @since TBD
		 *
		 * @example
		 * add_filter(
		 *     'gatherpress_rsvp_window_units',
		 *     function ( array $units ): array {
		 *         $units[336] = __( 'Fortnights', 'my-plugin' );
		 *
		 *         return $units;
		 *     }
		 * );
		 *
		 * @param array<int, string> $units Names, keyed by the unit's length in hours, up to 8760.
		 *
		 * @return array<int, string> The units to offer.
		 */
		$offered = apply_filters(
			'gatherpress_rsvp_window_units',
			$hours + array(
				self::DAY  => __( 'Days', 'gatherpress' ),
				self::WEEK => __( 'Weeks', 'gatherpress' ),
			)
		);

		/**
		 * A filter can return anything, whatever its documented type.
		 *
		 * @var array<mixed> $offered
		 */
		$offered = (array) $offered;

		$units = array_filter(
			$offered,
			static fn( mixed $name, int|string $unit ): bool => is_string( $name )
				&& is_int( $unit ) && 1 <= $unit && self::MAX_UNIT >= $unit,
			ARRAY_FILTER_USE_BOTH
		) + $hours;

		ksort( $units );

		return $units;
	}

	/**
	 * The unit to start with when there is no offset.
	 *
	 * @since TBD
	 *
	 * @return int Days when they're offered, or else hours.
	 */
	public static function default_unit(): int {
		return isset( self::units()[ self::DAY ] ) ? self::DAY : self::HOUR;
	}

	/**
	 * Read a stored offset.
	 *
	 * @since TBD
	 *
	 * @param mixed $value   The stored value, such as `2*168`.
	 * @param int   $minimum Optional. The smallest amount. Default 1.
	 *
	 * @return self|null The offset, or null when there is none.
	 */
	public static function parse( mixed $value, int $minimum = 1 ): ?self {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d+)\*(\d+)$/', $value, $matches ) ) {
			return null;
		}

		return self::create( $matches[1], $matches[2], $minimum );
	}

	/**
	 * Make a value safe to store.
	 *
	 * Any length of unit is kept, not only the ones to choose from, so a
	 * unit that is no longer offered doesn't clear the values that use it.
	 *
	 * @since TBD
	 *
	 * @param mixed $value   A stored value, or its `amount` and `unit`.
	 * @param int   $minimum Optional. The smallest amount. Default 1.
	 *
	 * @return string The value to store, or empty for none.
	 */
	public static function sanitize( mixed $value, int $minimum = 1 ): string {
		$offset = is_array( $value )
			? self::create( $value['amount'] ?? '', $value['unit'] ?? '', $minimum )
			: self::parse( $value, $minimum );

		return null === $offset ? '' : sprintf( '%d*%d', $offset->amount, $offset->unit );
	}

	/**
	 * Whether the offset leads to a time of day, not a whole day.
	 *
	 * @since TBD
	 *
	 * @return bool True when the unit isn't made of whole days, or the amount is 0, which is the start itself.
	 */
	public function is_exact(): bool {
		return 0 === $this->amount || 0 !== $this->unit % self::DAY;
	}

	/**
	 * The moment RSVPs open, this long before a start.
	 *
	 * Hours count back to the minute. Units made of whole days count those
	 * days, so they give the beginning of the day, in the start's timezone.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start.
	 *
	 * @return DateTimeImmutable The moment, in the start's timezone.
	 */
	public function opening( DateTimeImmutable $start ): DateTimeImmutable {
		$hours = $this->amount * $this->unit;

		return $this->is_exact()
			? $start->sub( new DateInterval( sprintf( 'PT%dH', $hours ) ) )
			: $start->sub( new DateInterval( sprintf( 'P%dD', intdiv( $hours, self::DAY ) ) ) )->setTime( 0, 0 );
	}

	/**
	 * The moment RSVPs close, this long before a start.
	 *
	 * Counts back as `opening()` does, to the end of the day.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start.
	 *
	 * @return DateTimeImmutable The moment, in the start's timezone.
	 */
	public function closing( DateTimeImmutable $start ): DateTimeImmutable {
		$opening = $this->opening( $start );

		return $this->is_exact() ? $opening : $opening->setTime( 23, 59, 59 );
	}

	/**
	 * The format to show the moment in.
	 *
	 * A time of day names its timezone, unless the format already does. A
	 * moment that is only a day loses its time, unless the format is only a
	 * time.
	 *
	 * @since TBD
	 *
	 * @param string $format         A PHP date format.
	 * @param bool   $shows_timezone Whether the event names the timezone of its times.
	 *
	 * @return string The format.
	 */
	public function display_format( string $format, bool $shows_timezone ): string {
		if ( '' === Utility::remove_non_time_format_chars( $format ) ) {
			return $format;
		}

		if ( ! $this->is_exact() ) {
			$date = Utility::remove_time_format_chars( $format );

			return '' === $date ? $format : $date;
		}

		// A backslash escapes the letter after it.
		$names_timezone = 1 === preg_match( '/[eTPpOcr]/', (string) preg_replace( '/\\\\./s', '', $format ) );

		return $format . ( $shows_timezone && ! $names_timezone ? ' T' : '' );
	}

	/**
	 * Build an offset from its parts.
	 *
	 * @since TBD
	 *
	 * @param mixed $amount  How many of the unit.
	 * @param mixed $unit    The unit's length in hours.
	 * @param int   $minimum The smallest amount.
	 *
	 * @return self|null The offset, or null when the parts don't make one.
	 */
	private static function create( mixed $amount, mixed $unit, int $minimum ): ?self {
		if (
			! is_numeric( $amount )
			|| ! is_numeric( $unit )
			|| $minimum > $amount
			|| 1 > $unit
			|| self::MAX_UNIT < $unit
		) {
			return null;
		}

		return new self( (int) min( self::MAX_AMOUNT, $amount ), (int) $unit );
	}
}
