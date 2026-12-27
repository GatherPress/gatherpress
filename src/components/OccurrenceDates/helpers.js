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
 * Read as UTC, so a clock change between them doesn't count.
 *
 * @since TBD
 *
 * @param {Object} dates       The dates.
 * @param {string} dates.start The local start.
 * @param {string} dates.end   The local end.
 *
 * @return {number} The length.
 */
const lengthOf = ( { start, end } ) => moment.utc( end ).diff( moment.utc( start ) );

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
 *
 * @return {Object} The new dates.
 */
export function withStart( dates, picked, isAllDay ) {
	const start = isAllDay ? toDayStart( picked ) : later( picked, 0 );

	return { start, end: later( start, lengthOf( dates ) ) };
}

/**
 * An occurrence's dates with a new end. An end that isn't after the start moves the start, to last as long as before.
 *
 * @since TBD
 *
 * @param {Object}  dates    The occurrence's dates, as `start` and `end`.
 * @param {string}  picked   The end picked.
 * @param {boolean} isAllDay Whether the occurrence is all day.
 *
 * @return {Object} The new dates.
 */
export function withEnd( dates, picked, isAllDay ) {
	const end = isAllDay ? toDayEnd( picked ) : later( picked, 0 );

	return { start: end > dates.start ? dates.start : later( end, -lengthOf( dates ) ), end };
}
