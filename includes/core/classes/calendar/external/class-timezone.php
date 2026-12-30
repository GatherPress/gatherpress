<?php
/**
 * Local times and time zone definitions for iCal output.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;

/**
 * Class Timezone.
 *
 * A repeating `VEVENT` has its start in local time, so each occurrence keeps
 * its time of day across a clock change. Its time zone is named by a `TZID`,
 * which RFC 5545 §3.6.5 requires a `VTIMEZONE` block for in the same file.
 *
 * @since TBD
 *
 * @phpstan-type Observance array{
 *     first: int,
 *     last: int,
 *     year: int,
 *     count: int,
 *     from: int,
 *     to: int,
 *     name: string,
 *     is_dst: bool,
 *     ordinals: int[]
 * }
 */
final class Timezone {

	/**
	 * How many years from now clock changes are read for.
	 *
	 * Those that follow the same rule until then are written as repeating without an end.
	 *
	 * @since TBD
	 * @var int
	 */
	const HORIZON_YEARS = 10;

	/**
	 * The last year older versions of PHP know clock changes for.
	 *
	 * @since TBD
	 * @var int
	 */
	const LAST_KNOWN_YEAR = 2037;

	/**
	 * A date property's line, with its value type.
	 *
	 * @since TBD
	 *
	 * @param string       $name  The property's name, such as `DTSTART`.
	 * @param string       $value The local date, `Ymd`, or date and time, `Ymd\THis`. Several are separated by commas.
	 * @param DateTimeZone $zone  The time zone a time is in.
	 *
	 * @return string The content line.
	 */
	public static function line( string $name, string $value, DateTimeZone $zone ): string {
		if ( ! str_contains( $value, 'T' ) ) {
			return sprintf( '%s;VALUE=DATE:%s', $name, $value );
		}

		$tzid = self::tzid( $zone );

		return '' === $tzid
			? sprintf( '%s:%sZ', $name, str_replace( ',', 'Z,', $value ) )
			: sprintf( '%s;TZID=%s:%s', $name, $tzid, $value );
	}

	/**
	 * The line that says when a timed entry that is one date starts.
	 *
	 * A local time that a clock change repeats is read as the first of the two
	 * (RFC 5545 §3.3.5), so a start at the second is written in UTC.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start, in the entry's time zone.
	 *
	 * @return string The content line.
	 */
	public static function start_line( DateTimeImmutable $start ): string {
		if ( self::is_second_of_two( $start ) ) {
			$start = $start->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return self::line( 'DTSTART', $start->format( 'Ymd\THis' ), $start->getTimezone() );
	}

	/**
	 * Whether a moment's local time is one a clock change repeats, and it is the second of the two.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment, in the time zone to look at.
	 *
	 * @return bool True for the second.
	 */
	public static function is_second_of_two( DateTimeImmutable $moment ): bool {
		// False for a fixed offset. The first entry is the offset at the start of the span, not a change.
		$changes = $moment->getTimezone()->getTransitions(
			$moment->getTimestamp() - DAY_IN_SECONDS,
			// PHP leaves out a change at the very end of the span in some timezones, such as Casablanca's.
			$moment->getTimestamp() + 1
		);
		$changes = array_filter(
			$changes ? $changes : array(),
			static fn( array $change ): bool => $change['ts'] <= $moment->getTimestamp()
		);
		$last    = count( $changes ) - 1;

		return 0 < $last
			&& $moment->getTimestamp() - $changes[ $last ]['ts']
				< $changes[ $last - 1 ]['offset'] - $changes[ $last ]['offset'];
	}

	/**
	 * The line that says when a timed entry ends.
	 *
	 * A local time that a clock change repeats is read as the first of the two
	 * (RFC 5545 §3.3.5), so an end at the second would be an hour early, even
	 * before the start. Near a clock change, the line has the length instead.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start, in the entry's time zone.
	 * @param DateTimeImmutable $end   The end, in the entry's time zone.
	 *
	 * @return string The content line, `DTEND` or `DURATION`.
	 */
	public static function end_line( DateTimeImmutable $start, DateTimeImmutable $end ): string {
		$zone = $end->getTimezone();
		// False for a fixed offset. The first entry is the offset at the start of the span, not a change.
		$changes = $zone->getTransitions(
			$start->getTimestamp() - DAY_IN_SECONDS,
			$end->getTimestamp() + DAY_IN_SECONDS
		);

		return $changes && 1 < count( $changes )
			? sprintf( 'DURATION:PT%dS', $end->getTimestamp() - $start->getTimestamp() )
			: self::line( 'DTEND', $end->format( 'Ymd\THis' ), $zone );
	}

	/**
	 * The name a time zone has in a file.
	 *
	 * A fixed offset has no name in the time zone database, so it gets one its
	 * `VTIMEZONE` defines, without the colon that ends a parameter.
	 *
	 * @since TBD
	 *
	 * @param DateTimeZone $zone The time zone.
	 *
	 * @return string The name, such as `America/New_York` or `UTC+0530`, or an empty string for UTC.
	 */
	public static function tzid( DateTimeZone $zone ): string {
		$name = $zone->getName();

		if ( in_array( $name, array( 'UTC', '+00:00' ), true ) ) {
			return '';
		}

		return preg_match( '/^[+-]\d{2}:\d{2}$/', $name ) ? 'UTC' . str_replace( ':', '', $name ) : $name;
	}

	/**
	 * The `VTIMEZONE` blocks for the time zones that iCal data names.
	 *
	 * Read from the data, so a date line another plugin adds is covered too.
	 *
	 * @since TBD
	 *
	 * @param string $calendar_data The `VEVENT` blocks.
	 *
	 * @return string[] One block for each time zone.
	 */
	public static function definitions( string $calendar_data ): array {
		$years = array();

		// A line another plugin adds can have other parameters around it, which can take it past a fold.
		$unfolded = str_replace( "\r\n ", '', $calendar_data );

		preg_match_all(
			'/^[A-Z-]+(?:;[^:;\r\n]+)*?;TZID=([^:;\r\n]+)(?:;[^:;\r\n]+)*:(\d{4})/m',
			$unfolded,
			$matches,
			PREG_SET_ORDER
		);

		foreach ( $matches as list( , $tzid, $year ) ) {
			$years[ $tzid ] = min( $years[ $tzid ] ?? PHP_INT_MAX, (int) $year );
		}

		$blocks = array();

		foreach ( $years as $tzid => $year ) {
			$zone = self::zone( (string) $tzid );

			if ( $zone ) {
				$blocks[] = self::definition( (string) $tzid, $zone, $year );
			}
		}

		return $blocks;
	}

	/**
	 * The time zone a name in a file stands for.
	 *
	 * @since TBD
	 *
	 * @param string $tzid The name.
	 *
	 * @return DateTimeZone|null The time zone, or null for a name PHP doesn't know.
	 */
	private static function zone( string $tzid ): ?DateTimeZone {
		$offset = array();

		if ( preg_match( '/^UTC([+-]\d{2})(\d{2})$/', $tzid, $offset ) ) {
			return new DateTimeZone( $offset[1] . ':' . $offset[2] );
		}

		return in_array( $tzid, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true )
			? new DateTimeZone( $tzid )
			: null;
	}

	/**
	 * One time zone's `VTIMEZONE` block.
	 *
	 * @since TBD
	 *
	 * @param string       $tzid The name the file has for it.
	 * @param DateTimeZone $zone The time zone.
	 * @param int          $year The year of the earliest date in it.
	 *
	 * @return string The block.
	 */
	private static function definition( string $tzid, DateTimeZone $zone, int $year ): string {
		$until = self::known_until( max( $year, (int) gmdate( 'Y' ) ) + self::HORIZON_YEARS );
		$lines = array( 'BEGIN:VTIMEZONE', 'TZID:' . $tzid );

		foreach ( self::observances( $zone, $year - 1, $until ) as $observance ) {
			array_push( $lines, ...self::observance_lines( $observance, $until ) );
		}

		$lines[] = 'END:VTIMEZONE';

		return implode( "\r\n", $lines );
	}

	/**
	 * The last year up to a given one that PHP knows clock changes for.
	 *
	 * Newer versions know them for later years than `LAST_KNOWN_YEAR`.
	 *
	 * @since TBD
	 *
	 * @param int $year The year.
	 *
	 * @return int The year, or `LAST_KNOWN_YEAR` when PHP doesn't know that far.
	 */
	private static function known_until( int $year ): int {
		// New York changes its clocks every year. The first entry isn't a change.
		$changes = ( new DateTimeZone( 'America/New_York' ) )->getTransitions(
			(int) gmmktime( 0, 0, 0, 1, 1, $year ),
			(int) gmmktime( 23, 59, 59, 12, 31, $year )
		);

		return 1 < count( (array) $changes ) ? $year : min( $year, self::LAST_KNOWN_YEAR );
	}

	/**
	 * A time zone's offsets over a span of years, with the clock changes that follow one yearly rule as one.
	 *
	 * @since TBD
	 *
	 * @param DateTimeZone $zone The time zone.
	 * @param int          $from The first year.
	 * @param int          $to   The last year.
	 *
	 * @return array<int, array<string, mixed>> The offsets, by when each first applied.
	 * @phpstan-return array<int, Observance>
	 */
	private static function observances( DateTimeZone $zone, int $from, int $to ): array {
		$begin = (int) gmmktime( 0, 0, 0, 1, 1, $from );
		$end   = (int) gmmktime( 23, 59, 59, 12, 31, $to );

		// False for a fixed offset. The first entry is the offset at the start of the span, not a change.
		$changes = $zone->getTransitions( $begin, $end );
		$state   = $changes ? array_shift( $changes ) : array(
			'offset' => $zone->getOffset( new DateTimeImmutable( '@' . $begin ) ),
			'abbr'   => $zone->getName(),
			'isdst'  => false,
		);

		$found  = array();
		$latest = array();

		// Needed unless a clock change in the first year, which is before any date in the file, sets the offset.
		if ( ! $changes || (int) gmdate( 'Y', $changes[0]['ts'] ) > $from ) {
			$found[] = self::observance( $begin, $state['offset'], $state );
		}

		$offset = $state['offset'];

		foreach ( $changes as $change ) {
			$next = self::observance( $change['ts'], $offset, $change );
			// The same change each year: to the same offset, in the same month, on the same weekday, at the same time.
			$rule   = implode(
				'|',
				array( $offset, $next['to'], $next['name'], gmdate( 'n|D|His', $change['ts'] + $offset ) )
			);
			$merged = isset( $latest[ $rule ] ) ? self::merge( $found[ $latest[ $rule ] ], $next ) : null;

			if ( $merged ) {
				$found[ $latest[ $rule ] ] = $merged;
			} else {
				$found[]         = $next;
				$latest[ $rule ] = array_key_last( $found );
			}

			$offset = $change['offset'];
		}

		return $found;
	}

	/**
	 * A yearly rule with the next year's clock change added.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $observance The clock change so far.
	 * @param array<string, mixed> $next       The next one, in the same month, on the same weekday, at the same time.
	 * @phpstan-param Observance $observance
	 * @phpstan-param Observance $next
	 *
	 * @return array<string, mixed>|null The rule, or null when the next change is on another week of the month, or not
	 *                                   the year after.
	 * @phpstan-return Observance|null
	 */
	private static function merge( array $observance, array $next ): ?array {
		$ordinals = array_values( array_intersect( $observance['ordinals'], $next['ordinals'] ) );

		if ( ! $ordinals || $observance['year'] !== $next['year'] - 1 ) {
			return null;
		}

		$observance['ordinals'] = $ordinals;
		$observance['last']     = $next['last'];
		$observance['year']     = $next['year'];

		++$observance['count'];

		return $observance;
	}

	/**
	 * One clock change, as the start of a yearly rule.
	 *
	 * @since TBD
	 *
	 * @param int                  $timestamp When it happens.
	 * @param int                  $from      The offset before it, in seconds.
	 * @param array<string, mixed> $state     The offset, abbreviation and daylight saving flag after it.
	 *
	 * @phpstan-param array{offset: int, abbr: string, isdst: bool, ...} $state
	 *
	 * @return array<string, mixed> The change. Its `ordinals` are the places its weekday has in the month: counted
	 *                              from the start, and -1 for the last.
	 * @phpstan-return Observance
	 */
	private static function observance( int $timestamp, int $from, array $state ): array {
		$local = $timestamp + $from;
		$day   = (int) gmdate( 'j', $local );
		$nth   = intdiv( $day - 1, 7 ) + 1;

		return array(
			'first'    => $timestamp,
			'last'     => $timestamp,
			'year'     => (int) gmdate( 'Y', $local ),
			'count'    => 1,
			'from'     => $from,
			'to'       => $state['offset'],
			'name'     => $state['abbr'],
			'is_dst'   => $state['isdst'],
			// Not every month has a fifth, which is always the last.
			'ordinals' => array_merge(
				$day + 7 > (int) gmdate( 't', $local ) ? array( -1 ) : array(),
				$nth < 5 ? array( $nth ) : array()
			),
		);
	}

	/**
	 * The content lines of a `STANDARD` or `DAYLIGHT` part.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $observance The clock change.
	 * @param int                  $until      The last year clock changes were read for.
	 * @phpstan-param Observance $observance
	 *
	 * @return string[] The lines.
	 */
	private static function observance_lines( array $observance, int $until ): array {
		$local = $observance['first'] + $observance['from'];
		$part  = $observance['is_dst'] ? 'DAYLIGHT' : 'STANDARD';
		$lines = array(
			'BEGIN:' . $part,
			'TZOFFSETFROM:' . self::offset( $observance['from'] ),
			'TZOFFSETTO:' . self::offset( $observance['to'] ),
			'TZNAME:' . External::escape_ical_text( $observance['name'] ),
			'DTSTART:' . gmdate( 'Ymd\THis', $local ),
		);

		if ( 1 < $observance['count'] ) {
			$rule = sprintf(
				'RRULE:FREQ=YEARLY;BYMONTH=%s;BYDAY=%d%s',
				gmdate( 'n', $local ),
				$observance['ordinals'][0],
				strtoupper( substr( gmdate( 'D', $local ), 0, 2 ) )
			);

			// One that is still followed at the end of what was read has no end.
			$lines[] = $observance['year'] < $until
				? $rule . ';UNTIL=' . gmdate( 'Ymd\THis\Z', $observance['last'] )
				: $rule;
		}

		$lines[] = 'END:' . $part;

		return $lines;
	}

	/**
	 * An offset as iCal writes it.
	 *
	 * @since TBD
	 *
	 * @param int $seconds The offset in seconds.
	 *
	 * @return string The offset, such as `-0500`, with seconds only for one that has them.
	 */
	private static function offset( int $seconds ): string {
		$format = 0 === $seconds % MINUTE_IN_SECONDS ? 'Hi' : 'His';

		return ( 0 > $seconds ? '-' : '+' ) . gmdate( $format, abs( $seconds ) );
	}
}
