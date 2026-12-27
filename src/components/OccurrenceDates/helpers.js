/**
 * External dependencies
 */
import moment from 'moment';

/**
 * Internal dependencies
 */
import { dateTimeDatabaseFormat, toDayEnd, toDayStart } from '../../helpers/datetime';

/**
 * How long dates last, in milliseconds by the clock.
 *
 * Read as UTC, so a clock change between them doesn't count. When the clocks
 * go back in between, the end can be at or before the start by the clock, so
 * the length is the time that passes.
 *
 * @since TBD
 *
 * @param {Object} dates       The dates.
 * @param {string} dates.start The local start.
 * @param {string} dates.end   The local end.
 * @param {number} seconds     How long the schedule has the occurrence last, in seconds.
 *
 * @return {number} The length.
 */
const lengthOf = ( { start, end }, seconds ) => {
	const length = moment.utc( end ).diff( moment.utc( start ) );

	return 0 < length ? length : seconds * 1000;
};

/**
 * A local date and time, some time later.
 *
 * @since TBD
 *
 * @param {string} dateTime The local date and time.
 * @param {number} length   How much later, in milliseconds.
 *
 * @return {string} The date and time, in the database format.
 */
const later = ( dateTime, length ) =>
	moment.utc( dateTime ).add( length, 'milliseconds' ).format( dateTimeDatabaseFormat );

/**
 * An occurrence's dates with a new start, lasting as long as before.
 *
 * @since TBD
 *
 * @param {Object}  dates    The occurrence's dates, as `start` and `end`.
 * @param {string}  picked   The start picked.
 * @param {boolean} isAllDay Whether the occurrence is all day.
 * @param {number}  seconds  How long the schedule has the occurrence last, in seconds.
 *
 * @return {Object} The new dates.
 */
export function withStart( dates, picked, isAllDay, seconds ) {
	const start = isAllDay ? toDayStart( picked ) : later( picked, 0 );

	return { start, end: later( start, lengthOf( dates, seconds ) ) };
}

/**
 * An occurrence's dates with a new end. An end that isn't after the start moves the start, to last as long as before.
 *
 * @since TBD
 *
 * @param {Object}  dates    The occurrence's dates, as `start` and `end`.
 * @param {string}  picked   The end picked.
 * @param {boolean} isAllDay Whether the occurrence is all day.
 * @param {number}  seconds  How long the schedule has the occurrence last, in seconds.
 *
 * @return {Object} The new dates.
 */
export function withEnd( dates, picked, isAllDay, seconds ) {
	const end = isAllDay ? toDayEnd( picked ) : later( picked, 0 );

	return { start: end > dates.start ? dates.start : later( end, -lengthOf( dates, seconds ) ), end };
}
