<?php
/**
 * How long before an event something happens to its RSVPs.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateInterval;
use DateTimeImmutable;

/**
 * Class Lead_Time.
 *
 * An amount of hours, days or weeks before an event starts. It is stored as
 * one ISO 8601 duration, such as `PT2H`, `P30D` or `P2W`, so the unit someone
 * chose is kept: two weeks doesn't come back as 14 days.
 *
 * @since TBD
 */
final class Lead_Time {

	/**
	 * The largest amount, in any unit.
	 *
	 * @since TBD
	 * @var int
	 */
	public const MAX_AMOUNT = 999;

	/**
	 * The units, and the duration each is stored as.
	 *
	 * @since TBD
	 * @var array<string, string>
	 */
	public const FORMATS = array(
		'hours' => 'PT%dH',
		'days'  => 'P%dD',
		'weeks' => 'P%dW',
	);

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int    $amount How many of the unit.
	 * @param string $unit   The unit, a key of `FORMATS`.
	 */
	private function __construct( public readonly int $amount, public readonly string $unit ) {}

	/**
	 * Read a stored duration.
	 *
	 * @since TBD
	 *
	 * @param mixed $duration The duration, such as `P30D`.
	 *
	 * @return self|null The lead time, or null when there is none.
	 */
	public static function parse( mixed $duration ): ?self {
		if ( ! is_string( $duration ) || ! preg_match( '/^P(T?)(\d+)([HDW])$/', $duration, $matches ) ) {
			return null;
		}

		$unit = match ( $matches[1] . $matches[3] ) {
			'TH'    => 'hours',
			'D'     => 'days',
			'W'     => 'weeks',
			default => '',
		};

		return self::create( $matches[2], $unit );
	}

	/**
	 * Make a value safe to store.
	 *
	 * @since TBD
	 *
	 * @param mixed $value A duration, or a form's `amount` and `unit`.
	 *
	 * @return string The duration, or empty for none.
	 */
	public static function sanitize( mixed $value ): string {
		$lead_time = is_array( $value )
			? self::create( $value['amount'] ?? '', $value['unit'] ?? '' )
			: self::parse( $value );

		return null === $lead_time ? '' : $lead_time->duration();
	}

	/**
	 * The duration to store.
	 *
	 * @since TBD
	 *
	 * @return string The duration, such as `P30D`.
	 */
	public function duration(): string {
		return sprintf( self::FORMATS[ $this->unit ], $this->amount );
	}

	/**
	 * Whether the lead time leads to a time of day, not a whole day.
	 *
	 * @since TBD
	 *
	 * @return bool True for hours.
	 */
	public function is_exact(): bool {
		return 'hours' === $this->unit;
	}

	/**
	 * The moment this long before a start.
	 *
	 * Hours count back to the minute. Days and weeks count whole days, so
	 * they give the beginning of the day, in the start's timezone.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start.
	 *
	 * @return DateTimeImmutable The moment, in the start's timezone.
	 */
	public function before( DateTimeImmutable $start ): DateTimeImmutable {
		$moment = $start->sub( new DateInterval( $this->duration() ) );

		return $this->is_exact() ? $moment : $moment->setTime( 0, 0 );
	}

	/**
	 * Build a lead time from its parts.
	 *
	 * @since TBD
	 *
	 * @param mixed $amount How many of the unit.
	 * @param mixed $unit   The unit.
	 *
	 * @return self|null The lead time, or null when the parts don't make one.
	 */
	private static function create( mixed $amount, mixed $unit ): ?self {
		if ( ! is_numeric( $amount ) || 1 > $amount || ! is_string( $unit ) || ! isset( self::FORMATS[ $unit ] ) ) {
			return null;
		}

		return new self( (int) min( self::MAX_AMOUNT, $amount ), $unit );
	}
}
